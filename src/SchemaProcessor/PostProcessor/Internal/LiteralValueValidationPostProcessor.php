<?php

declare(strict_types=1);

namespace PHPModelGenerator\SchemaProcessor\PostProcessor\Internal;

use PHPModelGenerator\Exception\MessageFormatter;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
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
use PHPModelGenerator\Model\Validator\Evaluation\UnsatisfiableReason;
use PHPModelGenerator\Model\Validator\Evaluation\ValueEvaluation;
use PHPModelGenerator\Model\Validator\Factory\Composition\AnyOfValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\OneOfValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\BranchTypeConflictChecker;
use PHPModelGenerator\Model\Validator\PatternPropertiesValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;
use PHPModelGenerator\Utils\CompositionBranchPosition;
use PHPModelGenerator\Utils\NumericLiteral;
use WeakMap;

/**
 * Validates the values a schema lists itself (`const`, `enum`, `default`) against the validators of their property
 * (see PropertyValueEvaluator), so a schema which can never be satisfied fails the generation instead of producing a
 * class which rejects every value:
 *
 * - every enum value which can never be accepted is reported with a warning;
 * - an enum without any acceptable value, a const or a default which can never be accepted fails the generation;
 * - an anyOf or oneOf whose every branch can never be satisfied (through its values, its type, or as it accepts no
 *   value by design: `false`, or the `not` of a schema accepting every value), and an if / then / else whose then and
 *   else branch both can't, fails the generation like the values it consists of. This applies to the compositions of
 *   a schema itself (the base validators of the schema) like to the ones of a property.
 *
 * A schema accepting no value by design (see UnsatisfiableReason::denial()) is how a property is denied: `false`,
 * `{"not": {}}`, an allOf with a `false` branch, an anyOf whose every branch is `false`. It only makes a branch holding
 * it dead and is never reported itself, a composition of denials only is left to the warning of its factory. Failing
 * the generation for it was rejected: denying a property this way is intended, unlike a const contradicting the type.
 *
 * Below a branch of an anyOf, oneOf, not, if, then or else (also as a property of an object, or the items of an array,
 * inside the branch) such a schema only makes the branch dead, so it is reported with a warning instead (see
 * CompositionBranchPosition); an allOf branch fails the generation like the property itself.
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
     * The properties which were validated already, with the reason they can never be valid (false if they can). Every
     * reference to a definition sharing one property (see SchemaDefinition::resolveReference()) shares its validators,
     * so the definition is validated once per property. Keying by the file and the pointer of the schema was rejected:
     * a definition referenced by an optional and by a required property becomes two properties with different
     * validators (implicit null), and only the one referenced first was validated.
     *
     * @var WeakMap<PropertyInterface, UnsatisfiableReason|false>
     */
    private WeakMap $validatedProperties;

    /**
     * The schemas which were validated already: a nested schema is validated with the property holding it and is
     * processed as a schema of its own as well. Its own compositions aren't cached like its properties, without this
     * their warnings were reported twice.
     *
     * @var WeakMap<Schema, true>
     */
    private WeakMap $validatedSchemas;

    public function __construct()
    {
        $this->evaluator = new PropertyValueEvaluator();
        $this->validatedProperties = new WeakMap();
        $this->validatedSchemas = new WeakMap();
    }

    public function preProcess(): void
    {
        $this->validatedProperties = new WeakMap();
        $this->validatedSchemas = new WeakMap();
    }

    /**
     * @throws SchemaException
     */
    public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
    {
        // Checked here instead of leaving the post processor out in the ModelGenerator constructor: the configuration
        // may still be changed after the ModelGenerator is constructed.
        if (
            !$generatorConfiguration->isGenerationTimeValueValidationEnabled()
            || $this->validatedSchemas->offsetExists($schema)
        ) {
            return;
        }

        $this->validatedSchemas[$schema] = true;

        foreach ($schema->getProperties() as $property) {
            $this->validateProperty($property, $generatorConfiguration);
        }

        // A composition of the schema itself is validated for the base property it was built for, like the composition
        // of a property: validating its branches only was rejected, an anyOf whose every branch is dead through its
        // values got a warning per branch while the class rejected every object.
        foreach ($schema->getBaseValidators() as $validator) {
            $validator instanceof AbstractComposedPropertyValidator
                ? $this->validateComposition($validator->getProperty(), $validator, $generatorConfiguration)
                : $this->validateNestedProperties($validator, $generatorConfiguration);
        }
    }

    /**
     * @return UnsatisfiableReason|null why $property itself (its own values, or its own compositions) can never be
     *                                  valid, null if it can. A property, item or branch it holds which can never be
     *                                  valid doesn't count: an object without the property, an empty array, ... is
     *                                  still valid.
     *
     * @throws SchemaException
     */
    private function validateProperty(
        PropertyInterface $property,
        GeneratorConfiguration $generatorConfiguration,
    ): ?UnsatisfiableReason {
        $validatedProperty = $property instanceof PropertyProxy ? $property->getProxiedProperty() : $property;

        if ($this->validatedProperties->offsetExists($validatedProperty)) {
            return $this->validatedProperties[$validatedProperty] ?: null;
        }

        // Marked before the nested properties are validated, so a recursive schema ends here.
        $this->validatedProperties[$validatedProperty] = false;
        $unsatisfiableReason = null;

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
                $unsatisfiableReason ??= $this->validateConst(
                    $property,
                    $validator->getConst(),
                    $generatorConfiguration,
                );
            }
        }

        foreach ($validators as $validator) {
            if ($validator instanceof EnumValidator && $validator->getSchemaValues() !== []) {
                $unsatisfiableReason ??= $this->validateEnum(
                    $property,
                    $validator->getSchemaValues(),
                    $generatorConfiguration,
                );
            }
        }

        $this->validateDefault($property, $generatorConfiguration);

        foreach ($validators as $validator) {
            $unsatisfiableReason ??= $this->validateComposition($property, $validator, $generatorConfiguration);
        }

        if ($property->getNestedSchema() !== null) {
            $this->process($property->getNestedSchema(), $generatorConfiguration);
        }

        $this->validatedProperties[$validatedProperty] = $unsatisfiableReason ?? false;

        return $unsatisfiableReason;
    }

    /**
     * Validates the properties a validator of $property holds and combines the results of its branches like the
     * composition combines them: every allOf branch has to hold, one anyOf / oneOf branch has to, and the then or the
     * else branch, whichever the condition selects. A branch is dead through its values (see validateProperty()),
     * through its type (BranchTypeConflictChecker) or as it is `false`. A composition dead through the types of its
     * branches alone was reported when it was processed already, so it is not reported again.
     *
     * A `not` of a schema accepting every value accepts no value: like a dead allOf it makes $property dead without
     * being reported, so a branch holding it is dead while a property denied by it (`{"not": {}}`) is valid.
     *
     * @return UnsatisfiableReason|null why the composition can never be satisfied, null if it can (or $validator is
     *                                  none)
     *
     * @throws SchemaException
     */
    private function validateComposition(
        PropertyInterface $property,
        PropertyValidatorInterface $validator,
        GeneratorConfiguration $generatorConfiguration,
    ): ?UnsatisfiableReason {
        if ($validator instanceof ConditionalPropertyValidator) {
            $this->validateProperty($validator->getIfBranch(), $generatorConfiguration);

            $branches = array_filter(['then' => $validator->getThenBranch(), 'else' => $validator->getElseBranch()]);
            $deadBranchReasons = $this->getDeadBranchReasons($property, $branches, $generatorConfiguration);

            if ($deadBranchReasons === null || count($deadBranchReasons) < 2) {
                return null;
            }

            return $this->reportDeadBranches(
                $property,
                'neither the then nor the else branch can be satisfied: '
                    . self::listDeadBranches($deadBranchReasons, ''),
                $deadBranchReasons,
                $generatorConfiguration,
            );
        }

        if (!$validator instanceof AbstractComposedPropertyValidator) {
            $this->validateNestedProperties($validator, $generatorConfiguration);

            return null;
        }

        $branches = $validator->getComposedProperties();
        $deadBranchReasons = $this->getDeadBranchReasons($property, $branches, $generatorConfiguration);

        // A not with a dead schema always holds, which never makes the property unsatisfiable. A not of a schema
        // accepting every value never holds: a denial.
        if ($validator->isNotComposition()) {
            $negatedSchema = reset($branches);

            return $negatedSchema->isVacuousBranch() || $negatedSchema->isAlwaysTrueBranch()
                ? UnsatisfiableReason::denial('its not schema accepts every value')
                : null;
        }

        if ($deadBranchReasons === null) {
            return null;
        }

        // A dead allOf branch was reported as such (or is a denial), the property can never be valid with it.
        if ($validator->isAllOf()) {
            $deadBranchReason = reset($deadBranchReasons);
            $reason = sprintf(
                'allOf branch #%d can never be satisfied: %s',
                array_key_first($deadBranchReasons) + 1,
                $deadBranchReason->getReason(),
            );

            return $deadBranchReason->isDenial()
                ? UnsatisfiableReason::denial($reason)
                : UnsatisfiableReason::contradiction($reason);
        }

        $compositionProcessor = $validator->getCompositionProcessor();
        $keyword = match (true) {
            is_a($compositionProcessor, AnyOfValidatorFactory::class, true) => 'anyOf',
            is_a($compositionProcessor, OneOfValidatorFactory::class, true) => 'oneOf',
            default => null,
        };

        if ($keyword === null || count($deadBranchReasons) < count($branches)) {
            return null;
        }

        return $this->reportDeadBranches(
            $property,
            "no $keyword branch can be satisfied: " . self::listDeadBranches($deadBranchReasons, '#'),
            $deadBranchReasons,
            $generatorConfiguration,
        );
    }

    /**
     * Reports a composition whose every branch is dead (see reportUnsatisfiable()), unless every branch is a denial: a
     * composition of denials only (e.g. `{"anyOf": [false, false]}`) denies the property like `false` does, which its
     * factory warns about already.
     *
     * @param array<int|string, UnsatisfiableReason> $deadBranchReasons
     *
     * @throws SchemaException
     */
    private function reportDeadBranches(
        PropertyInterface $property,
        string $reason,
        array $deadBranchReasons,
        GeneratorConfiguration $generatorConfiguration,
    ): UnsatisfiableReason {
        foreach ($deadBranchReasons as $deadBranchReason) {
            if (!$deadBranchReason->isDenial()) {
                return $this->reportUnsatisfiable($property, $reason, $generatorConfiguration);
            }
        }

        return UnsatisfiableReason::denial($reason);
    }

    /**
     * Validates the branches and returns why each dead branch can never be satisfied, keyed like $branches
     *
     * @param array<int|string, CompositionPropertyDecorator> $branches
     *
     * @return array<int|string, UnsatisfiableReason>|null the reasons, null if no branch is dead through its values or
     *                                                     as a denial (so the composition is satisfiable, or dead
     *                                                     through its types alone, which was reported already)
     *
     * @throws SchemaException
     */
    private function getDeadBranchReasons(
        PropertyInterface $property,
        array $branches,
        GeneratorConfiguration $generatorConfiguration,
    ): ?array {
        $typeConflictChecker = new BranchTypeConflictChecker($generatorConfiguration);
        $deadBranchReasons = [];
        $deadBeyondTypes = false;

        foreach ($branches as $key => $branch) {
            // A false branch is modeled without a type, the type check doesn't see it.
            $reason = $branch->isAlwaysFalseBranch()
                ? UnsatisfiableReason::denial('it is false and accepts no value')
                : $this->validateProperty($branch, $generatorConfiguration);
            $deadBeyondTypes = $deadBeyondTypes || $reason !== null;

            if ($reason === null) {
                $typeConflict = $typeConflictChecker->describeDisjointBranch($property, $branch);
                $reason = $typeConflict !== null ? UnsatisfiableReason::contradiction($typeConflict) : null;
            }

            if ($reason !== null) {
                $deadBranchReasons[$key] = $reason;
            }
        }

        return $deadBeyondTypes ? $deadBranchReasons : null;
    }

    /**
     * @param array<int|string, UnsatisfiableReason> $deadBranchReasons
     */
    private static function listDeadBranches(array $deadBranchReasons, string $prefix): string
    {
        return implode(', ', array_map(
            static fn(int | string $key, UnsatisfiableReason $reason): string => sprintf(
                '%s (%s)',
                is_int($key) ? $prefix . ($key + 1) : $key,
                $reason->getReason(),
            ),
            array_keys($deadBranchReasons),
            $deadBranchReasons,
        ));
    }

    /**
     * Validates the properties a validator holds: the items of an array, the additional and pattern properties of an
     * object, and the branches of a composition of the schema root.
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
     * @return UnsatisfiableReason|null why the const can never be accepted, null if it can
     *
     * @throws SchemaException
     */
    private function validateConst(
        PropertyInterface $property,
        mixed $const,
        GeneratorConfiguration $generatorConfiguration,
    ): ?UnsatisfiableReason {
        $evaluation = $this->evaluateSchemaValue($property, $const);

        if (!$evaluation->isViolated()) {
            return null;
        }

        return $this->reportUnsatisfiable(
            $property,
            sprintf('its const %s violates %s', MessageFormatter::format($const), $evaluation->getViolation()),
            $generatorConfiguration,
        );
    }

    /**
     * @return UnsatisfiableReason|null why no enum value can ever be accepted, null if one can
     *
     * @throws SchemaException
     */
    private function validateEnum(
        PropertyInterface $property,
        array $enumValues,
        GeneratorConfiguration $generatorConfiguration,
    ): ?UnsatisfiableReason {
        $violations = [];

        foreach ($enumValues as $enumValue) {
            $evaluation = $this->evaluateSchemaValue($property, $enumValue);

            if (!$evaluation->isViolated()) {
                continue;
            }

            $violations[] = [$enumValue, $evaluation->getViolation()];
        }

        if ($violations === []) {
            return null;
        }

        if (count($violations) === count($enumValues)) {
            return $this->reportUnsatisfiable(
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

        return null;
    }

    /**
     * The default is validated as the generated class assigns it (an int default of a number is the float the class
     * holds), which is the value of the default of the property. A null default is validated as well, although the
     * class doesn't assign it: the schema states it. A default built from code (e.g. a case of a generated enum) has
     * no value known at generation time and is not validated, neither is a default the generator assigns although
     * the schema states none (see DefaultValue::fromGeneratedValue()). A null default of an optional property which
     * rejects null (no implicit null) is reported with a warning only. The default of a scalar composition branch is
     * dropped by DefaultValueModifier, so only a property of an object (or array items) can sit below a branch: there
     * it is reported with a warning like every other schema below a branch of an anyOf, oneOf, not, if, then or else.
     *
     * @throws SchemaException
     */
    private function validateDefault(PropertyInterface $property, GeneratorConfiguration $generatorConfiguration): void
    {
        $defaultValue = $property->getDefaultValue();

        if ($defaultValue === null || !$defaultValue->hasValue() || !$defaultValue->isStatedBySchema()) {
            return;
        }

        $default = $defaultValue->getValue();
        $evaluation = $this->evaluator->evaluate($property, $default);

        if (!$evaluation->isViolated()) {
            return;
        }

        $jsonSchema = $property->getJsonSchema();
        $enclosingBranch = CompositionBranchPosition::getEnclosingNonAllOfBranch($jsonSchema->getPointer());

        if ($enclosingBranch !== null) {
            $generatorConfiguration->getLogger()->warning(
                "Invalid default value {value} for property '{property}' at '{pointer}' below the composition branch"
                    . " at '{branch}' in file {file}: it violates {violation}",
                [
                    'value' => MessageFormatter::format($default),
                    'property' => $property->getName(),
                    'pointer' => $jsonSchema->getPointer(),
                    'branch' => $enclosingBranch,
                    'file' => $jsonSchema->getFile(),
                    'violation' => $evaluation->getViolation(),
                ],
            );

            return;
        }

        // The class doesn't assign a null default and an optional property which isn't provided is null anyway, so the
        // default changes nothing. Failing the generation was rejected: the class behaves like the schema without the
        // default. A required property is always provided, its null default contradicts the schema.
        if ($default === null && !$property->isRequired()) {
            $generatorConfiguration->getLogger()->warning(
                "Null default of optional property '{property}' in file {file} violates {violation}: it is ignored,"
                    . ' the property is null whenever it is not provided',
                [
                    'property' => $property->getName(),
                    'file' => $jsonSchema->getFile(),
                    'violation' => $evaluation->getViolation(),
                ],
            );

            return;
        }

        throw new SchemaException(
            sprintf(
                "Invalid default value %s for property '%s' in file %s: it violates %s",
                MessageFormatter::format($default),
                $property->getName(),
                $jsonSchema->getFile(),
                $evaluation->getViolation(),
            ),
            $jsonSchema,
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
        } elseif (is_float($value) && NumericLiteral::toInteger($value) !== null) {
            $representations[] = NumericLiteral::toInteger($value);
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
     * Reports that $property can never be valid: with a warning below a branch of an anyOf, oneOf, not, if, then or
     * else (see CompositionBranchPosition), with a SchemaException anywhere else.
     *
     * @return UnsatisfiableReason $reason as the contradiction which makes the property invalid
     *
     * @throws SchemaException when the schema doesn't sit below a branch of an anyOf, oneOf, not, if, then or else
     */
    private function reportUnsatisfiable(
        PropertyInterface $property,
        string $reason,
        GeneratorConfiguration $generatorConfiguration,
    ): UnsatisfiableReason {
        $jsonSchema = $property->getJsonSchema();
        $pointer = $jsonSchema->getPointer();
        $enclosingBranch = CompositionBranchPosition::getEnclosingNonAllOfBranch($pointer);

        if ($enclosingBranch !== null) {
            // A property of an object inside the branch names the branch it belongs to: the property itself is dead,
            // which only narrows the branch to the values without it. Reporting it like the branch was rejected: an
            // optional property doesn't make the branch dead.
            CompositionBranchPosition::isDirectNonAllOfBranch($pointer)
                ? $generatorConfiguration->getLogger()->warning(
                    "Composition branch at '{pointer}' of property '{property}' in file {file} can never be"
                        . ' satisfied: {reason}',
                    [
                        'pointer' => $pointer,
                        'property' => $property->getName(),
                        'file' => $jsonSchema->getFile(),
                        'reason' => $reason,
                    ],
                )
                : $generatorConfiguration->getLogger()->warning(
                    "Property '{property}' at '{pointer}' below the composition branch at '{branch}' in file {file}"
                        . ' can never be valid: {reason}',
                    [
                        'property' => $property->getName(),
                        'pointer' => $pointer,
                        'branch' => $enclosingBranch,
                        'file' => $jsonSchema->getFile(),
                        'reason' => $reason,
                    ],
                );

            return UnsatisfiableReason::contradiction($reason);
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
                CompositionBranchPosition::isCompositionBranch($pointer) => sprintf(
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
