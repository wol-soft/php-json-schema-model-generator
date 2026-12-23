<?php

declare(strict_types=1);

namespace PHPModelGenerator\SchemaProcessor\PostProcessor;

use PHPModelGenerator\Accessor\AdditionalPropertiesAccessor;
use PHPModelGenerator\Accessor\ImmutableAdditionalPropertiesAccessor;
use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Exception\Object\MinPropertiesException;
use PHPModelGenerator\Exception\Object\RegularPropertyAsAdditionalPropertyException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\Validator\AdditionalPropertiesValidator;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\SchemaProcessor\Hook\SchemaHookResolver;
use PHPModelGenerator\SchemaProcessor\ModelUpdate\DependencyValidation;
use PHPModelGenerator\SchemaProcessor\ModelUpdate\ModelStateRollback;
use PHPModelGenerator\SchemaProcessor\PostProcessor\Internal\AdditionalPropertiesPostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\Internal\SerializationPostProcessor;
use PHPModelGenerator\Utils\JsonSchema as JsonSchemaUtil;
use PHPModelGenerator\Utils\RenderHelper;
use ReflectionClass;

class AdditionalPropertiesAccessorPostProcessor extends PostProcessor
{
    use CompanionGeneratorTrait;

    /**
     * @param bool $addForModelsWithoutAdditionalPropertiesDefinition By default, the accessor is added only to schemas
     *             that declare an additionalProperties constraint. Set to true to also add it to schemas that don't.
     */
    public function __construct(private readonly bool $addForModelsWithoutAdditionalPropertiesDefinition = false)
    {}

    /**
     * Add the additionalProperties() accessor method to the provided schema.
     *
     * @throws SchemaException
     */
    public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
    {
        $json = $schema->getJsonSchema()->getJson();

        if (
            (!$this->addForModelsWithoutAdditionalPropertiesDefinition && !isset($json['additionalProperties']))
            || (isset($json['additionalProperties']) && $json['additionalProperties'] === false)
            || (!isset($json['additionalProperties']) && $generatorConfiguration->denyAdditionalProperties())
        ) {
            return;
        }

        $validationProperty = null;
        foreach ($schema->getBaseValidators() as $validator) {
            if (is_a($validator, AdditionalPropertiesValidator::class)) {
                $validationProperty = $validator->getValidationProperty();
            }
        }

        // When the flag is set and no additionalProperties is defined in the schema, ensure the infrastructure exists.
        if ($this->addForModelsWithoutAdditionalPropertiesDefinition && !isset($json['additionalProperties'])) {
            (new AdditionalPropertiesPostProcessor())->addAdditionalPropertiesCollectionProperty($schema);
        }
        if (
            $generatorConfiguration->hasSerializationEnabled() &&
            $this->addForModelsWithoutAdditionalPropertiesDefinition &&
            !isset($json['additionalProperties'])
        ) {
            (new SerializationPostProcessor())->addAdditionalPropertiesTransformingFilterSerializer(
                $schema,
                $generatorConfiguration,
            );
        }

        $hasCompanion = $validationProperty && $validationProperty->getType();
        $isImmutable = $generatorConfiguration->isImmutable();

        $schema->addProperty(
            (new Property(
                'additionalPropertiesAccessor',
                null,
                $schema->getJsonSchema(),
                'Cached accessor instance for additional properties',
            ))
                ->setDefaultValue(DefaultValue::fromCode('null'))
                ->setInternal(true),
        );
        $schema->addAccessorCacheProperty('_additionalPropertiesAccessor');

        $this->addAccessorMethod($schema, $generatorConfiguration, $hasCompanion);

        if (!$isImmutable) {
            $this->addSetAdditionalPropertyMethod($schema, $generatorConfiguration, $validationProperty);
            $this->addRemoveAdditionalPropertyMethod($schema, $generatorConfiguration);
        }

        if ($hasCompanion) {
            $this->pendingCompanions[] = [
                'schema' => $schema,
                'generatorConfiguration' => $generatorConfiguration,
                'validationProperty' => $validationProperty,
            ];
        }
    }

    /**
     * @throws FileSystemException
     */
    protected function renderCompanionFromEntry(array $entry): void
    {
        $this->renderCompanionClass($entry['schema'], $entry['generatorConfiguration'], $entry['validationProperty']);
    }

    private function addAccessorMethod(
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
        bool $hasCompanion,
    ): void {
        $isImmutable = $generatorConfiguration->isImmutable();

        if (!$hasCompanion) {
            $schema->addUsedClass($isImmutable
                ? ImmutableAdditionalPropertiesAccessor::class
                : AdditionalPropertiesAccessor::class);
        }

        $accessorType = $hasCompanion
            ? $schema->getClassName() . 'AdditionalProperties'
            : (new ReflectionClass($isImmutable
                ? ImmutableAdditionalPropertiesAccessor::class
                : AdditionalPropertiesAccessor::class))->getShortName();

        $schema->addMethod(
            'additionalProperties',
            new RenderedMethod(
                $schema,
                $generatorConfiguration,
                'AdditionalProperties/AdditionalPropertiesAccessorMethod.phptpl',
                [
                    'accessorType' => $accessorType,
                    'immutable' => $isImmutable,
                ],
            )
        );
    }

    private function addSetAdditionalPropertyMethod(
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
        ?PropertyInterface $validationProperty,
    ): void {
        [$refusedProperties, $typedProperties] = $this->classifyProperties($schema);

        $objectProperties = array_map(
            static fn(PropertyInterface $property): string => $property->getName(),
            $refusedProperties,
        );

        $objectPropertyPointers = array_combine(
            $objectProperties,
            array_map(
                static fn(PropertyInterface $property): string => JsonSchemaUtil::resolvePrimaryJsonPointer($property),
                $refusedProperties,
            ),
        );

        $hasObjectProperties = $objectProperties !== [];
        if ($hasObjectProperties) {
            $schema->addUsedClass(RegularPropertyAsAdditionalPropertyException::class);
        }

        $schemaHookResolver = new SchemaHookResolver($schema);

        $schema->addMethod(
            '_setAdditionalProperty',
            new RenderedMethod(
                $schema,
                $generatorConfiguration,
                'AdditionalProperties/SetAdditionalProperty.phptpl',
                [
                    'validationProperty' => $validationProperty,
                    'hasObjectProperties' => $hasObjectProperties,
                    'objectProperties' => RenderHelper::varExportArray($objectProperties),
                    'objectPropertyPointers' => RenderHelper::varExportArray($objectPropertyPointers),
                    'typedProperties' => $typedProperties,
                    'schemaHookResolver' => $schemaHookResolver,
                    'modelStateRollback' => new ModelStateRollback($generatorConfiguration),
                    // the update is rendered on its own to be wrapped into the model state rollback
                    'renderUpdate' => static fn(): string => RenderedMethod::renderPart(
                        $schema,
                        $generatorConfiguration,
                        'AdditionalProperties' . DIRECTORY_SEPARATOR . 'SetAdditionalPropertyUpdate.phptpl',
                        [
                            'validationProperty' => $validationProperty,
                            'typedProperties' => $typedProperties,
                            'schemaHookResolver' => $schemaHookResolver,
                        ],
                    ),
                ],
            )
        );
    }

    /**
     * Splits the properties of the model into the properties the accessor refuses and the typed properties it keeps
     * in sync. A property declared by the root properties keyword isn't an additional property (the root
     * additionalProperties keyword doesn't apply to it); a readOnly property has no setter, which the accessor must
     * not bypass. Every other property (declared by a composition branch, a dependency, a base level reference or
     * only listed as required) is an additional property which is also represented by a typed attribute.
     *
     * @return array{0: PropertyInterface[], 1: PropertyInterface[]}
     */
    private function classifyProperties(Schema $schema): array
    {
        $rootProperties = array_map(
            'strval',
            array_keys($schema->getJsonSchema()->getJson()['properties'] ?? []),
        );

        $refusedProperties = [];
        $typedProperties = [];

        foreach ($schema->getProperties() as $property) {
            if ($property->isInternal()) {
                continue;
            }

            if ($property->isReadOnly() || in_array($property->getName(), $rootProperties, true)) {
                $refusedProperties[] = $property;
            } else {
                $typedProperties[] = $property;
            }
        }

        return [$refusedProperties, $typedProperties];
    }

    /**
     * @throws SchemaException
     */
    private function addRemoveAdditionalPropertyMethod(
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
    ): void {
        $minPropertyValidator = null;
        $json = $schema->getJsonSchema()->getJson();
        if (isset($json['minProperties'])) {
            $minPropertyValidator = (new PropertyValidator(
                new BaseProperty($schema->getClassName(), null, $schema->getJsonSchema()),
                sprintf(
                    '($updatedPropertiesCount = count($this->_rawModelDataInput) - 1) < %d',
                    $json['minProperties'],
                ),
                MinPropertiesException::class,
                [$json['minProperties'], '&$updatedPropertiesCount'],
            ))->withJsonPointer($schema->getJsonSchema()->getPointer() . '/minProperties');
        }

        [$refusedProperties, $typedProperties] = $this->classifyProperties($schema);
        $readOnlyProperties = array_filter(
            $refusedProperties,
            static fn(PropertyInterface $property): bool => $property->isReadOnly(),
        );
        $readOnlyPropertyNames = array_map(
            static fn(PropertyInterface $property): string => $property->getName(),
            $readOnlyProperties,
        );
        $readOnlyPropertyPointers = array_combine(
            $readOnlyPropertyNames,
            array_map(
                static fn(PropertyInterface $property): string => JsonSchemaUtil::resolvePrimaryJsonPointer($property),
                $readOnlyProperties,
            ),
        );
        if ($readOnlyPropertyNames !== []) {
            $schema->addUsedClass(RegularPropertyAsAdditionalPropertyException::class);
        }

        // Every composition is validated again: a removed key may be required by any branch, also by a branch which
        // only declares properties (a property declared only inside a branch is stored as additional property).
        // Validating only the compositions with a branch depending on keys it doesn't declare was rejected: it
        // accepted removals the constructor rejects.
        $compositionValidatorKeys = $schema->getCompositionValidatorKeys();
        // A dependency of a declared property may require the removed key: the removal checks the dependencies against
        // the remaining data like the constructor does.
        $dependencyValidators = $schema->getDependencyValidators() !== [];
        if ($dependencyValidators) {
            (new DependencyValidation($generatorConfiguration))->addMethod($schema);
        }

        $schema->addMethod(
            '_removeAdditionalProperty',
            new RenderedMethod(
                $schema,
                $generatorConfiguration,
                'AdditionalProperties/RemoveAdditionalProperty.phptpl',
                [
                    'minPropertyValidator' => $minPropertyValidator,
                    'compositionValidatorKeys' => $compositionValidatorKeys,
                    'dependencyValidators' => $dependencyValidators,
                    'typedProperties' => $typedProperties,
                    'hasReadOnlyProperties' => $readOnlyPropertyNames !== [],
                    'readOnlyProperties' => RenderHelper::varExportArray($readOnlyPropertyNames),
                    'readOnlyPropertyPointers' => RenderHelper::varExportArray($readOnlyPropertyPointers),
                    'modelStateRollback' => new ModelStateRollback($generatorConfiguration),
                    // the update is rendered on its own to be wrapped into the model state rollback
                    'renderUpdate' => static fn(): string => RenderedMethod::renderPart(
                        $schema,
                        $generatorConfiguration,
                        'AdditionalProperties' . DIRECTORY_SEPARATOR . 'RemoveAdditionalPropertyUpdate.phptpl',
                        [
                            'compositionValidatorKeys' => $compositionValidatorKeys,
                            'dependencyValidators' => $dependencyValidators,
                            'typedProperties' => $typedProperties,
                        ],
                    ),
                ],
            )
        );
    }

    /**
     * Render and write the typed companion class for the given schema.
     *
     * @throws FileSystemException
     */
    private function renderCompanionClass(
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
        PropertyInterface $validationProperty,
    ): void {
        $renderHelper = new RenderHelper($generatorConfiguration);
        $isImmutable = $generatorConfiguration->isImmutable();
        $companionClassName = $schema->getClassName() . 'AdditionalProperties';

        $namespace = $this->resolveCompanionNamespace($schema, $generatorConfiguration);

        // Nullable clone for get() — the property might not exist, so null is always possible.
        $nullableProperty = (clone $validationProperty)->setType(
            $validationProperty->getType(),
            new PropertyType($validationProperty->getType(true)->getNames(), true),
        );

        $use = RenderHelper::filterClassImports(
            $isImmutable ? [] : ['Closure'],
            $namespace,
        );

        $this->writeAndRequireCompanionFile(
            $schema,
            $companionClassName,
            $namespace,
            join(DIRECTORY_SEPARATOR, ['Companion', 'AdditionalPropertiesCompanion.phptpl']),
            [
                'namespace' => $namespace,
                'use' => $use,
                'companionClassName' => $companionClassName,
                'immutable' => $isImmutable,
                'getReturnType' => $renderHelper->getTypeHintAnnotation($nullableProperty, true),
                'getNullablePhpType' => $renderHelper->getType($nullableProperty, true),
                'getAllReturnAnnotation' => $this->buildGetAllReturnAnnotation(
                    $renderHelper->getTypeHintAnnotation($validationProperty, true),
                ),
                'setParameterType' => $renderHelper->getType($validationProperty),
                'setParameterAnnotation' => $renderHelper->getTypeHintAnnotation($validationProperty),
            ],
        );
    }

    private function buildGetAllReturnAnnotation(string $typeAnnotation): string
    {
        // Wrap union types in parentheses so that e.g. 'DateTime|null' becomes '(DateTime|null)[]',
        // not 'DateTime[]|null[]' — the latter means "an array of nulls" to static analysers.
        if (str_contains($typeAnnotation, '|')) {
            return '(' . $typeAnnotation . ')[]';
        }

        return $typeAnnotation . '[]';
    }
}
