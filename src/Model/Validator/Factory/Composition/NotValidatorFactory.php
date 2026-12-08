<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Composition;

use PHPModelGenerator\Exception\ComposedValue\NotException;
use PHPModelGenerator\Exception\Generic\DeniedPropertyException;
use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Model\Validator\ComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\BranchTypeInheritance;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\Model\Validator\RequiredPropertyValidator;
use PHPModelGenerator\Model\Validator\TypeCheckInterface;
use PHPModelGenerator\PropertyProcessor\NumberRetyper;
use PHPModelGenerator\PropertyProcessor\PropertyFactory;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\ArrayItemFilterScope;
use PHPModelGenerator\Utils\RenderHelper;

class NotValidatorFactory extends AbstractCompositionValidatorFactory
{
    public function modify(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        if (!isset($propertySchema->getJson()[$this->key]) || $this->shouldSkip($property, $propertySchema)) {
            return;
        }

        $this->assertSingleBranchSchemasAreWellFormed($property, $propertySchema, [$this->key]);
        $this->assertNoCompositionCycle($schemaProcessor, $schema, $property, $propertySchema);

        $notSchema = $propertySchema->getJson()[$this->key];
        if (is_bool($notSchema)) {
            if ($notSchema === true) {
                $this->warnIfAlwaysFalse(
                    $schemaProcessor,
                    $property,
                    'not: true negates the always-valid schema; no value is accepted',
                );
                $this->buildNotTrueComposition($schemaProcessor, $schema, $property, $propertySchema);
            }

            // not: false is the negation of always-invalid, so every value is accepted — no validator needed.
            return;
        }

        // Inherit the parent type into the not branch before wrapping in array.
        // BranchTypeInheritance for 'not' treats $json['not'] as a single schema object,
        // so it must run before we wrap it in an array for iteration.
        $branchTypeInheritance = new BranchTypeInheritance($schemaProcessor, $schema, $this->key);
        [$propertySchema, $injectedTypeBranchIndices] = $branchTypeInheritance->inherit($propertySchema);
        // Check for filter keywords after type inheritance so that branches that inherit
        // 'object' from the parent are correctly treated as object-typed (their properties
        // are processed as a nested schema and are not subject to ComposedItem $value reset).
        $this->checkForFilterInBranches($property, $propertySchema);
        $json = $propertySchema->getJson();

        // Wrap the single 'not' schema in an array so getCompositionProperties can iterate it.
        $json[$this->key] = [$json[$this->key]];
        $wrappedOuter = $propertySchema->withJson($json);

        // The branch is a required property: a null value (an explicitly provided null) does not satisfy the type
        // of the branch. Making the property which owns the not required instead was rejected: it validates
        // (and fails on) an optional property which isn't provided and makes the getter of the property non-nullable.
        $wrappedSchema = $wrappedOuter->withJson([
            'type' => $this->key,
            'propertySchema' => $wrappedOuter,
            'onlyForDefinedValues' => false,
        ]);

        $compositionProperties = $this->getCompositionProperties(
            $schemaProcessor,
            $schema,
            $property,
            $wrappedSchema,
            false,
            $injectedTypeBranchIndices,
            requiredBranches: true,
        );

        foreach ($compositionProperties as $compositionProperty) {
            ArrayItemFilterScope::assertNoItemFilterInValidationOnlyBranch(
                $compositionProperty,
                $property,
                "a 'not' composition branch",
            );
        }

        foreach ($compositionProperties as $compositionProperty) {
            $compositionProperty->onResolve(
                static fn() => (new NumberRetyper($schemaProcessor, $schema))->retypeForIntegerSchemas(
                    $property,
                    $compositionProperties,
                    self::acceptsEveryInteger($compositionProperty),
                ),
            );
        }

        $availableAmount = count($compositionProperties);

        // An optional property which isn't provided isn't validated. The presence of the key decides, the check of
        // the other compositions ($value !== null) was rejected: it also skips an explicitly provided null, which is a
        // value the not validates (`"not": {"type": "null"}` rejects it).
        $providedPropertyCheck = $property instanceof BaseProperty || $property->isRequired()
            ? ''
            : 'array_key_exists(' . RenderHelper::exportScalar($property->getName()) . ', $modelData)';

        $property->addValidator(
            (new ComposedPropertyValidator(
                $schemaProcessor->getGeneratorConfiguration(),
                $property,
                $compositionProperties,
                static::class,
                NotException::class,
                [
                    'compositionProperties' => $compositionProperties,
                    'schema' => $schema,
                    'generatorConfiguration' => $schemaProcessor->getGeneratorConfiguration(),
                    'viewHelper' => new RenderHelper($schemaProcessor->getGeneratorConfiguration()),
                    'availableAmount' => $availableAmount,
                    'composedValueValidation' => '$succeededCompositionElements === 0',
                    'postPropose' => false,
                    'mergedProperty' => null,
                    'onlyForDefinedValues' => false,
                    'providedPropertyCheck' => $providedPropertyCheck,
                ],
            ))->withJsonPointer($propertySchema->getPointer() . '/not'),
            100,
        );
    }

    /**
     * Build the composition that implements `not: true` semantics via NotException.
     *
     * The composition contains one branch with a `!array_key_exists` validator. That validator
     * fires (throws) when the property is ABSENT from $modelData, causing the branch to fail and
     * the not constraint to be satisfied (no exception). When the property IS present, the
     * validator does not fire, the branch succeeds, and the not constraint is violated — throwing
     * NotException.
     *
     * For `not: true` on the schema itself the branch never fails: the validated object is always
     * present. Checking the absence there was rejected: the check looked for a key named like the
     * class, `not: true` accepted any object without such a key.
     */
    private function buildNotTrueComposition(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        $propertyFactory = new PropertyFactory();
        $branchSchema = $propertySchema->withJson([]);

        $branchProperty = new CompositionPropertyDecorator(
            $property->getName(),
            $branchSchema,
            $propertyFactory->create(
                $schemaProcessor,
                $schema,
                $property->getName(),
                $branchSchema,
                $property->isRequired(),
            ),
            $schemaProcessor->getGeneratorConfiguration()->getBuiltDraft($branchSchema),
        );

        // The negated schema is `true`, which accepts every value.
        $branchProperty->markAsVacuousBranch();

        $absenceCheck = $property instanceof BaseProperty
            ? 'false'
            : '!array_key_exists(' . RenderHelper::exportScalar($property->getName()) . ', $modelData)';

        $branchProperty->onResolve(
            function () use ($branchProperty, $absenceCheck): void {
                $branchProperty->filterValidators(
                    static fn(Validator $validator): bool =>
                        !is_a($validator->getValidator(), RequiredPropertyValidator::class) &&
                        !is_a($validator->getValidator(), ComposedPropertyValidator::class),
                );
                $branchProperty->addValidator(
                    new PropertyValidator(
                        $branchProperty,
                        $absenceCheck,
                        DeniedPropertyException::class,
                    ),
                );
            },
        );

        $compositionProperties = [$branchProperty];

        $property->addValidator(
            (new ComposedPropertyValidator(
                $schemaProcessor->getGeneratorConfiguration(),
                $property,
                $compositionProperties,
                static::class,
                NotException::class,
                [
                    'compositionProperties' => $compositionProperties,
                    'schema' => $schema,
                    'generatorConfiguration' => $schemaProcessor->getGeneratorConfiguration(),
                    'viewHelper' => new RenderHelper($schemaProcessor->getGeneratorConfiguration()),
                    'availableAmount' => 1,
                    'composedValueValidation' => '$succeededCompositionElements === 0',
                    'postPropose' => false,
                    'mergedProperty' => null,
                    'onlyForDefinedValues' => false,
                ],
            ))->withJsonPointer($propertySchema->getPointer() . '/not'),
            100,
        );
    }

    /**
     * Whether the negated schema accepts every int: it validates nothing but a type which admits an int (e.g.
     * `{"type": "integer"}`), so the `not` rejects every int and the property never holds one. A schema with any
     * other validator (e.g. a `minimum`) may reject an int, which the `not` then accepts.
     */
    private static function acceptsEveryInteger(PropertyInterface $negatedSchema): bool
    {
        $validators = $negatedSchema->getOrderedValidators();

        return $validators !== [] && array_filter(
            $validators,
            static fn(PropertyValidatorInterface $validator): bool => !$validator instanceof TypeCheckInterface
                || !in_array('int', $validator->getTypes(), true),
        ) === [];
    }
}
