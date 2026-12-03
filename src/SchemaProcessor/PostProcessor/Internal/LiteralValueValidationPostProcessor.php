<?php

declare(strict_types=1);

namespace PHPModelGenerator\SchemaProcessor\PostProcessor\Internal;

use PHPModelGenerator\Exception\MessageFormatter;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyProxy;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Model\Validator\AbstractComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\AdditionalPropertiesValidator;
use PHPModelGenerator\Model\Validator\ArrayItemValidator;
use PHPModelGenerator\Model\Validator\ArrayTupleValidator;
use PHPModelGenerator\Model\Validator\ConditionalPropertyValidator;
use PHPModelGenerator\Model\Validator\ConstValidator;
use PHPModelGenerator\Model\Validator\EnumValidator;
use PHPModelGenerator\Model\Validator\Evaluation\PropertyValueEvaluator;
use PHPModelGenerator\Model\Validator\Evaluation\ValueEvaluation;
use PHPModelGenerator\Model\Validator\PatternPropertiesValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;
use PHPModelGenerator\Utils\CompositionBranchPosition;
use PHPModelGenerator\Utils\RenderedDefault;
use Throwable;
use WeakMap;

/**
 * Validates the values a schema lists itself (`const`, `enum`, `default`) against the validators of their property
 * (see PropertyValueEvaluator), so a schema which can never be satisfied fails the generation instead of producing a
 * class which rejects every value:
 *
 * - every enum value which can never be accepted is reported with a warning;
 * - an enum without any acceptable value, a const or a default which can never be accepted fails the generation;
 *   inside a branch of an anyOf, oneOf, not, if, then or else it only makes that branch dead, so it is reported with a
 *   warning instead (an allOf branch fails the generation like the property itself).
 *
 * A value is only reported when it is certain to be rejected: an undecided value (a validator which can't be executed
 * at generation time) is accepted.
 *
 * Runs as a post processor, once every schema is processed: a property can still change after it is resolved (the
 * merge of a `$ref` with its siblings, the merge of allOf branches narrow its type and rebuild its validators), so
 * validating it at resolve time was rejected. A declared property matching a pattern property is narrowed by the
 * ExtendObjectPropertiesMatchingPatternPropertiesPostProcessor, which runs before; validating before it was rejected:
 * an enum value 2.5 of a number narrowed to integer would look valid. It runs before the other post processors, so e.g.
 * the EnumPostProcessor hasn't replaced the enum validator yet.
 */
class LiteralValueValidationPostProcessor extends PostProcessor
{
    private PropertyValueEvaluator $evaluator;

    /**
     * The properties which were validated already. Every reference to a definition sharing one property (see
     * SchemaDefinition::resolveReference()) shares its validators, so the definition is validated once per property.
     * Keying by the file and the pointer of the schema was rejected: a definition referenced by an optional and by a
     * required property becomes two properties with different validators (implicit null), and only the one referenced
     * first was validated.
     *
     * @var WeakMap<PropertyInterface, true>
     */
    private WeakMap $validatedProperties;

    public function __construct()
    {
        $this->evaluator = new PropertyValueEvaluator();
        $this->validatedProperties = new WeakMap();
    }

    public function preProcess(): void
    {
        $this->validatedProperties = new WeakMap();
    }

    /**
     * @throws SchemaException
     */
    public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
    {
        foreach ($schema->getProperties() as $property) {
            $this->validateProperty($property, $generatorConfiguration);
        }

        foreach ($schema->getBaseValidators() as $validator) {
            $this->validateNestedProperties($validator, $generatorConfiguration);
        }
    }

    /**
     * @throws SchemaException
     */
    private function validateProperty(PropertyInterface $property, GeneratorConfiguration $generatorConfiguration): void
    {
        $validatedProperty = $property instanceof PropertyProxy ? $property->getProxiedProperty() : $property;

        if (isset($this->validatedProperties[$validatedProperty])) {
            return;
        }

        $this->validatedProperties[$validatedProperty] = true;

        // The literals are read from the validators of the property instead of its schema: a `$ref` with sibling
        // keywords (Draft 2019-09 on) holds the validators of the definition together with the ones of the siblings,
        // while its schema holds the siblings only, so a const of the definition violating a sibling keyword was
        // never checked.
        // The consts are validated before the enums: an unsatisfiable const is the more specific report.
        $validators = array_map(
            static fn(Validator $validatorWrapper): PropertyValidatorInterface => $validatorWrapper->getValidator(),
            $property->getValidators(),
        );

        foreach ($validators as $validator) {
            if ($validator instanceof ConstValidator) {
                $this->validateConst($property, $validator->getConst(), $generatorConfiguration);
            }
        }

        foreach ($validators as $validator) {
            if ($validator instanceof EnumValidator && $validator->getSchemaValues() !== []) {
                $this->validateEnum($property, $validator->getSchemaValues(), $generatorConfiguration);
            }
        }

        $this->validateDefault($property);

        foreach ($property->getValidators() as $validator) {
            $this->validateNestedProperties($validator->getValidator(), $generatorConfiguration);
        }

        if ($property->getNestedSchema() !== null) {
            $this->process($property->getNestedSchema(), $generatorConfiguration);
        }
    }

    /**
     * Validates the properties a validator holds: the branches of a composition, the items of an array, the
     * additional and pattern properties of an object.
     *
     * @throws SchemaException
     */
    private function validateNestedProperties(
        PropertyValidatorInterface $validator,
        GeneratorConfiguration $generatorConfiguration,
    ): void {
        $nestedProperties = match (true) {
            $validator instanceof ConditionalPropertyValidator => array_filter([
                $validator->getIfBranch(),
                $validator->getThenBranch(),
                $validator->getElseBranch(),
            ]),
            $validator instanceof AbstractComposedPropertyValidator => $validator->getComposedProperties(),
            $validator instanceof ArrayItemValidator => [$validator->getNestedProperty()],
            $validator instanceof ArrayTupleValidator => $validator->getTupleProperties(),
            $validator instanceof AdditionalPropertiesValidator,
                $validator instanceof PatternPropertiesValidator => [$validator->getValidationProperty()],
            default => [],
        };

        foreach ($nestedProperties as $nestedProperty) {
            $this->validateProperty($nestedProperty, $generatorConfiguration);
        }
    }

    /**
     * @throws SchemaException
     */
    private function validateConst(
        PropertyInterface $property,
        mixed $const,
        GeneratorConfiguration $generatorConfiguration,
    ): void {
        $evaluation = $this->evaluateSchemaValue($property, $const);

        if ($evaluation->isViolated()) {
            $this->reportUnsatisfiable(
                $property,
                sprintf('its const %s violates %s', MessageFormatter::format($const), $evaluation->getViolation()),
                $generatorConfiguration,
            );
        }
    }

    /**
     * @throws SchemaException
     */
    private function validateEnum(
        PropertyInterface $property,
        array $enumValues,
        GeneratorConfiguration $generatorConfiguration,
    ): void {
        $violations = [];

        foreach ($enumValues as $enumValue) {
            $evaluation = $this->evaluateSchemaValue($property, $enumValue);

            if (!$evaluation->isViolated()) {
                continue;
            }

            $violations[] = [$enumValue, $evaluation->getViolation()];
        }

        if ($violations === []) {
            return;
        }

        if (count($violations) === count($enumValues)) {
            $this->reportUnsatisfiable(
                $property,
                'every enum value violates the schema of the property: ' . implode(', ', array_map(
                    static fn(array $violation): string => sprintf(
                        '%s (%s)',
                        MessageFormatter::format($violation[0]),
                        $violation[1],
                    ),
                    $violations,
                )),
                $generatorConfiguration,
            );

            return;
        }

        foreach ($violations as [$enumValue, $violation]) {
            $generatorConfiguration->getLogger()->warning(
                "Enum value {value} of property '{property}' in file {file} violates {violation} and can never be"
                    . ' accepted',
                [
                    'value' => MessageFormatter::format($enumValue),
                    'property' => $property->getName(),
                    'file' => $property->getJsonSchema()->getFile(),
                    'violation' => $violation,
                ],
            );
        }
    }

    /**
     * The default is validated as the generated class assigns it (an int default of a number is the float the class
     * holds), so it is read from the rendered default value. A default is never part of a composition branch (the
     * default of a scalar branch is dropped by DefaultValueModifier), so it always fails the generation.
     *
     * @throws SchemaException
     */
    private function validateDefault(PropertyInterface $property): void
    {
        $renderedDefault = $property->getDefaultValue();

        if ($renderedDefault !== null) {
            try {
                $default = RenderedDefault::evaluate($renderedDefault);
            } catch (Throwable) {
                return;
            }
        } elseif ($property->isNullDefaultDeclared()) {
            // A null default isn't rendered (it is the value of an unset property), so the property records it
            // separately. Treating the missing rendered default as "no default" was rejected: an explicit
            // `default: null` of a property which rejects null would never be checked. Reading it from the schema of
            // the property was rejected: a property merged from several declarations (a `$ref` with sibling keywords)
            // holds the schema of one of them only.
            $default = null;
        } else {
            return;
        }

        $evaluation = $this->evaluator->evaluate($property, $default);

        if (!$evaluation->isViolated()) {
            return;
        }

        throw new SchemaException(
            sprintf(
                "Invalid default value %s for property '%s' in file %s: it violates %s",
                MessageFormatter::format($default),
                $property->getName(),
                $property->getJsonSchema()->getFile(),
                $evaluation->getViolation(),
            ),
            $property->getJsonSchema(),
        );
    }

    /**
     * A value of the schema is a JSON value: a number equal to an int (1 and 1.0) is one value, which the generated
     * class accepts in either representation. It is only violated when every representation is.
     */
    private function evaluateSchemaValue(PropertyInterface $property, mixed $value): ValueEvaluation
    {
        $representations = [$value];

        if (is_int($value)) {
            $representations[] = (float) $value;
        } elseif (is_float($value) && floor($value) === $value && abs($value) <= PHP_INT_MAX) {
            $representations[] = (int) $value;
        }

        $firstEvaluation = null;

        foreach ($representations as $representation) {
            $evaluation = $this->evaluator->evaluate($property, $representation);

            if (!$evaluation->isViolated()) {
                return $evaluation;
            }

            $firstEvaluation ??= $evaluation;
        }

        return $firstEvaluation;
    }

    /**
     * @throws SchemaException when the schema doesn't sit inside a branch of an anyOf, oneOf, not, if, then or else
     */
    private function reportUnsatisfiable(
        PropertyInterface $property,
        string $reason,
        GeneratorConfiguration $generatorConfiguration,
    ): void {
        $jsonSchema = $property->getJsonSchema();
        $pointer = $jsonSchema->getPointer();

        if (CompositionBranchPosition::isInsideNonAllOfBranch($pointer)) {
            $generatorConfiguration->getLogger()->warning(
                "Composition branch at '{pointer}' of property '{property}' in file {file} can never be satisfied:"
                    . ' {reason}',
                [
                    'pointer' => $pointer,
                    'property' => $property->getName(),
                    'file' => $jsonSchema->getFile(),
                    'reason' => $reason,
                ],
            );

            return;
        }

        throw new SchemaException(
            match (true) {
                // A definition is rejected wherever it is referenced. Naming the referencing property was rejected: the
                // property may still be satisfiable (the definition being one anyOf branch of it), and the message
                // named whichever property referenced the definition first.
                $jsonSchema->isReferenced() => sprintf(
                    "Definition at '%s' referenced by property '%s' in file %s can never be valid: %s",
                    $pointer,
                    $property->getName(),
                    $jsonSchema->getFile(),
                    $reason,
                ),
                CompositionBranchPosition::isInsideBranch($pointer) => sprintf(
                    "Composition branch at '%s' of property '%s' in file %s can never be satisfied: %s",
                    $pointer,
                    $property->getName(),
                    $jsonSchema->getFile(),
                    $reason,
                ),
                default => sprintf(
                    "Property '%s' in file %s can never be valid: %s",
                    $property->getName(),
                    $jsonSchema->getFile(),
                    $reason,
                ),
            },
            $jsonSchema,
        );
    }
}
