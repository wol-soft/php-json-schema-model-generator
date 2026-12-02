<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Composition;

use PHPModelGenerator\Exception\ComposedValue\AllOfException;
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

class AllOfValidatorFactory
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

        if (in_array(false, $propertySchema->getJson()[$this->key], true)) {
            $this->warnIfAlwaysFalse(
                $schemaProcessor,
                $property,
                'allOf contains a false branch which can never be satisfied',
            );
        }

        $this->warnIfEmpty($schemaProcessor, $property, $propertySchema);
        $branchTypeInheritance = new BranchTypeInheritance($schemaProcessor, $schema, $this->key);
        [$propertySchema, $injectedTypeBranchIndices] = $branchTypeInheritance->inherit($propertySchema);
        $this->checkForFilterInBranches($property, $propertySchema);

        $wrappedSchema = $propertySchema->withJson([
            'type' => $this->key,
            'propertySchema' => $propertySchema,
            'onlyForDefinedValues' => false,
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
                        (new CompositionTypeTransfer())->transfer($property, $compositionProperties, true);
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
                AllOfException::class,
                [
                    'compositionProperties' => $compositionProperties,
                    'schema' => $schema,
                    'generatorConfiguration' => $schemaProcessor->getGeneratorConfiguration(),
                    'viewHelper' => new RenderHelper($schemaProcessor->getGeneratorConfiguration()),
                    'availableAmount' => $availableAmount,
                    'composedValueValidation' => "\$succeededCompositionElements === $availableAmount",
                    'postPropose' => true,
                    'mergedProperty' => &$mergedProperty,
                    'onlyForDefinedValues' => false,
                ],
            ))->withJsonPointer($propertySchema->getPointer() . '/' . $this->key),
            100,
        );
    }
}
