<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Composition;

use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\ComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\BranchTypeConflictChecker;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\BranchTypeInheritance;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\CompositionTypeTransfer;
use PHPModelGenerator\PropertyProcessor\NumberRetyper;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\RenderHelper;

class AnyOfValidatorFactory
    extends AbstractCompositionValidatorFactory
    implements ComposedPropertiesValidatorFactoryInterface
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

        $this->assertCompositionBranchesAreWellFormed($property, $propertySchema);

        $branches = $propertySchema->getJson()[$this->key];
        if (!empty($branches) && array_filter($branches, static fn($branch) => $branch !== false) === []) {
            $this->warnIfAlwaysFalse(
                $schemaProcessor,
                $property,
                'all anyOf branches are false; no value can satisfy the schema',
            );
        }

        $this->warnIfEmpty($schemaProcessor, $property, $propertySchema);
        $branchTypeInheritance = new BranchTypeInheritance($schemaProcessor, $schema, $this->key);
        [$propertySchema, $injectedTypeBranchIndices] = $branchTypeInheritance->inherit($propertySchema);
        $this->checkForFilterInBranches($property, $propertySchema);

        $onlyForDefinedValues = !($property instanceof BaseProperty)
            && (!$property->isRequired()
                && $schemaProcessor->getGeneratorConfiguration()->isImplicitNullAllowed());

        $wrappedSchema = $propertySchema->withJson([
            'type' => $this->key,
            'propertySchema' => $propertySchema,
            'onlyForDefinedValues' => $onlyForDefinedValues,
        ]);

        $compositionProperties = $this->getCompositionProperties(
            $schemaProcessor,
            $schema,
            $property,
            $wrappedSchema,
            true,
            $injectedTypeBranchIndices,
        );

        $resolvedCompositions = 0;
        $mergedProperty = null;
        foreach ($compositionProperties as $compositionProperty) {
            $compositionProperty->onResolve(
                function () use (
                    &$resolvedCompositions,
                    &$mergedProperty,
                    $property,
                    $compositionProperties,
                    $wrappedSchema,
                    $schemaProcessor,
                    $schema,
                ): void {
                    if (++$resolvedCompositions === count($compositionProperties)) {
                        (new BranchTypeConflictChecker($schemaProcessor->getGeneratorConfiguration()))
                            ->assertSatisfiable($property, $compositionProperties, $this->key);
                        (new CompositionTypeTransfer())->transfer($property, $compositionProperties, false);
                        (new NumberRetyper($schemaProcessor, $schema))
                            ->retypeForNarrowedType($property, $compositionProperties);

                        $mergedProperty = !($property instanceof BaseProperty)
                            ? $schemaProcessor->createMergedProperty(
                                $schema,
                                $property,
                                $compositionProperties,
                                $wrappedSchema,
                            )
                            : null;
                    }
                },
            );
        }

        $availableAmount = count($compositionProperties);

        $property->addValidator(
            (new ComposedPropertyValidator(
                $schemaProcessor->getGeneratorConfiguration(),
                $property,
                $compositionProperties,
                static::class,
                AnyOfException::class,
                [
                    'compositionProperties' => $compositionProperties,
                    'schema' => $schema,
                    'generatorConfiguration' => $schemaProcessor->getGeneratorConfiguration(),
                    'viewHelper' => new RenderHelper($schemaProcessor->getGeneratorConfiguration()),
                    'availableAmount' => $availableAmount,
                    'composedValueValidation' => '$succeededCompositionElements > 0',
                    'postPropose' => true,
                    'mergedProperty' => &$mergedProperty,
                    'onlyForDefinedValues' => $onlyForDefinedValues,
                ],
            ))->withJsonPointer($propertySchema->getPointer() . '/' . $this->key),
            100,
        );
    }
}
