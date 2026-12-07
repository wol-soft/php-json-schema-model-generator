<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Filter\TransformingFilterInterface;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\Validator\Factory\Composition\AllOfValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\AnyOfValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\NotValidatorFactory;
use PHPModelGenerator\SchemaProcessor\PostProcessor\RenderedMethod;
use PHPModelGenerator\Utils\RenderHelper;

abstract class AbstractComposedPropertyValidator extends ExtractedMethodValidator
{
    /** @var string */
    protected $compositionProcessor;
    /** @var CompositionPropertyDecorator[] */
    protected $composedProperties;
    protected string $modifiedValuesMethod = '';

    private bool $evaluationTrackingEnabled = false;

    private ?string $slotKey = null;

    /**
     * @var array<string, array{PropertyInterface, array<int, PropertyInterface>, string}> See addMergedBranchProperty()
     */
    private array $mergedBranchProperties = [];

    public function getCompositionProcessor(): string
    {
        return $this->compositionProcessor;
    }

    /**
     * Whether the composition is skipped for null: the anyOf, oneOf and if / then / else of an optional property with
     * implicit null are rendered behind a `$value !== null` guard, as the property accepts null on its own.
     */
    public function isSkippedForNull(): bool
    {
        return (bool) ($this->templateValues['onlyForDefinedValues'] ?? false);
    }

    public function isAllOf(): bool
    {
        return is_a($this->compositionProcessor, AllOfValidatorFactory::class, true);
    }

    public function isAnyOf(): bool
    {
        return is_a($this->compositionProcessor, AnyOfValidatorFactory::class, true);
    }

    /**
     * The property the composition validates. A composition of a schema itself (stored as a base validator of the
     * schema) validates the base property built for the schema, which is named like the class of the schema.
     */
    public function getProperty(): PropertyInterface
    {
        return $this->property;
    }

    /**
     * @return CompositionPropertyDecorator[]
     */
    public function getComposedProperties(): array
    {
        return $this->composedProperties;
    }

    /**
     * How the result of the composition may change with an update of the key: the strongest dependency of its branches,
     * see CompositionPropertyDecorator::getObjectUpdateDependency().
     */
    public function getObjectUpdateDependency(string $key): ObjectUpdateDependency
    {
        $dependency = ObjectUpdateDependency::None;

        foreach ($this->composedProperties as $composedProperty) {
            $dependency = $dependency->strongest($composedProperty->getObjectUpdateDependency($key));
        }

        return $dependency;
    }

    /**
     * Whether a branch transforms array items by a filter (see CompositionPropertyDecorator::filtersArrayItems()). The
     * composition then adopts the transformed items of every branch which succeeded. A `not` composition never does:
     * its branches only decide whether the value is valid.
     */
    public function hasItemFilteringBranches(): bool
    {
        if ($this->isNotComposition()) {
            return false;
        }

        foreach ($this->composedProperties as $composedProperty) {
            if ($composedProperty->filtersArrayItems()) {
                return true;
            }
        }

        return false;
    }

    /**
     * When true, this validator's rendered output will emit the _compositionEvaluations
     * cache field and per-branch slot writes needed for unevaluatedProperties tracking.
     */
    public function enableEvaluationTracking(): void
    {
        $this->evaluationTrackingEnabled = true;
    }

    public function hasEvaluationTrackingEnabled(): bool
    {
        return $this->evaluationTrackingEnabled;
    }

    /**
     * Identifier under which this validator's per-call result (the union of indices claimed
     * by successful array-side branches) is cached on the model instance. When set, the
     * composition template writes the result wholesale to `$this->_compositionAnnotated[$slotKey]`
     * at end-of-IIFE: `[]` on whole-composition failure, the union otherwise. Null when the
     * validator is not part of an array-side tracking chain — the template then takes its
     * pre-existing object-side path against `$this->_compositionEvaluations[$validatorIndex]`
     * instead.
     */
    public function setSlotKey(string $slotKey): void
    {
        $this->slotKey = $slotKey;
        $this->templateValues['slotKey'] = $slotKey;
    }

    public function getSlotKey(): ?string
    {
        return $this->slotKey;
    }

    /**
     * Returns true when this validator implements `not` composition semantics.
     *
     * When true, composition templates unconditionally roll back _compositionEvaluations
     * after the not-branch runs so that any annotations it wrote cannot leak to the parent.
     */
    public function isNotComposition(): bool
    {
        return $this->compositionProcessor === NotValidatorFactory::class;
    }

    /**
     * Names the helper method that computes branch-default values. Must run before the parent
     * constructor, which receives the name as a template value. The name is reserved on the
     * class so two composition validators on the same property never share a helper, without
     * depending on object identity (see ExtractedMethodValidator for why that is avoided).
     */
    protected function initModifiedValuesMethod(Schema $schema, PropertyInterface $property): void
    {
        $this->modifiedValuesMethod = $schema->reserveMethodName(
            '_getModifiedValues_' . substr(
                md5($property->getAttribute() . json_encode($property->getJsonSchema()->getJson())),
                0,
                5,
            ),
        );
    }

    /**
     * Returns true when at least one composition branch has a nested schema with declared
     * properties, meaning the modified-values helper method may produce non-empty results.
     * Internal properties (e.g. the composition validation state of a mutable branch class) are no
     * branch data and don't count, like in the branch default map below.
     */
    protected function hasNestedSchemaWithProperties(): bool
    {
        foreach ($this->composedProperties as $compositionProperty) {
            $nestedSchema = $compositionProperty->getNestedSchema();

            if ($nestedSchema === null) {
                continue;
            }

            foreach ($nestedSchema->getProperties() as $branchProperty) {
                if (!$branchProperty->isInternal()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the active branch hands the value it produced for the given branch property (the value transformed by
     * a filter, or the instance of the class of a nested object) over to the given schema, which contains the
     * composition.
     *
     * Nested objects: every nested object of a branch, unless the schema declares the property itself (the
     * declaration of the schema takes precedence and instantiates its own class). If several branches of an anyOf or
     * allOf declare different objects, the composition hands over an instance of a merged class instead (see
     * addMergedBranchProperty()). Instantiating the object on the schema instead was rejected: the schema can only
     * instantiate one class, but each branch may declare a different object for the property, so valid data for any
     * other branch was rejected by the class of the first branch.
     *
     * Filtered values:
     * - anyOf: never. A filter which every branch declares in the same way keeps being executed on the schema, any
     *   other filtered property in a branch of an anyOf is rejected at generation time.
     * - allOf: only filtered values forwarded from a nested composition. A property which is filtered directly in an
     *   allOf branch keeps its executed filter on the schema, all branches of an allOf are always active.
     * - oneOf, if/then/else: every filtered property of a branch.
     *
     * The condition of an if/then/else only selects the branch and never hands over values. A not composition only
     * decides whether the value is valid: it is satisfied if its branch fails, so it would hand over nothing and reset
     * the value another composition handed over.
     */
    public function publishesBranchValueOf(
        Schema $schema,
        CompositionPropertyDecorator $branch,
        PropertyInterface $property,
    ): bool {
        if (
            $this->isNotComposition()
            || ($this instanceof ConditionalPropertyValidator && $branch === $this->getIfBranch())
        ) {
            return false;
        }

        if ($property->getNestedSchema() !== null && !$schema->isRootRegistered($property->getName())) {
            return true;
        }

        if (!$schema->isRootRegistered($property->getName()) && $this->publishesConvertedValueOf($property)) {
            return true;
        }

        // A property which every anyOf branch filters in the same way keeps its executed filter on the schema, like
        // a property which is filtered directly in an allOf branch. Other filters in an anyOf are rejected.
        if ($this->isAnyOf()) {
            return false;
        }

        foreach (FilterValidator::of($property) as $filterValidator) {
            if (!$this->isAllOf() || !$filterValidator->isExecuted()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the branch class converts the value of the property with a validator besides its filters (the items of
     * an array, a composition or condition on the property). Like a nested object the converted value is handed over,
     * the schema doesn't validate the property itself (see SchemaProcessor::cloneTransferredProperty()). Also counts
     * a validator which only describes the conversion: the branch received the converted value from a composition
     * nested in it.
     *
     * Not if the schema executes a filter of the property itself (the filter of an allOf branch, the identical filter
     * of every anyOf branch): the schema then filters the value as provided and executes the validators which follow
     * the filter itself. Handing over the value of the branch was rejected for that case: the schema would execute
     * the filter a second time on the value which the branch already filtered.
     */
    private function publishesConvertedValueOf(PropertyInterface $property): bool
    {
        $convertsValue = false;

        foreach ($property->getValidators() as $wrapper) {
            $validator = $wrapper->getValidator();

            if ($validator instanceof FilterValidator) {
                if (($this->isAllOf() || $this->isAnyOf()) && $validator->isExecuted()) {
                    return false;
                }

                continue;
            }

            $convertsValue = $convertsValue
                || (
                    $validator instanceof PropertyTemplateValidator
                    && !$validator instanceof DependencyValidatorInterface
                    && !$validator instanceof BranchFilteredValueValidator
                );
        }

        return $convertsValue;
    }

    /**
     * Several branches of this composition declare the property with different objects (see
     * SchemaProcessor::mergeBranchObjects()). The composition hands over an instance of the merged class instead of
     * the object of a single branch: it is built from the provided value and the values which the objects of all
     * successful branches produced, like a composition on a property builds its merged value. For an array whose
     * items the branches declare with different objects each item is merged that way.
     *
     * @param array<int, PropertyInterface> $branchProperties Component index => the property declared by the
     *                                                        component (the item property for array items)
     * @param bool $mergesItems Whether the merged class merges the items of the array property
     */
    public function addMergedBranchProperty(
        Schema $schema,
        string $propertyName,
        PropertyInterface $mergedProperty,
        array $branchProperties,
        bool $mergesItems,
    ): void {
        $this->mergedBranchProperties[$propertyName] = [
            $mergedProperty,
            $branchProperties,
            $schema->reserveMethodName('_getMergedValues_' . substr(md5($propertyName), 0, 5)),
            $mergesItems,
        ];
    }

    /**
     * Registers the helper methods which collect the values the objects of the successful branches produced for the
     * merged branch properties (see addMergedBranchProperty()) and returns the template data of the merged branch
     * properties: the property name as PHP code, the name of the helper method, the merged property and whether it
     * merges the items of the array.
     *
     * @param array<int, array<string, array{string, string}>> $filteredKeyMap See getBranchFilteredKeyMap()
     *
     * @return array<int, array{key: string, method: string, property: PropertyInterface, items: bool}>
     */
    protected function setupMergedBranchPropertyHelpers(array $filteredKeyMap): array
    {
        $publishedKeys = array_replace([], ...array_values($filteredKeyMap));
        $mergedBranchProperties = [];

        foreach (
            $this->mergedBranchProperties as $propertyKey => [$mergedProperty, $branchProperties, $method, $mergesItems]
        ) {
            // PHP stores a numeric property name ("1000") as an integer key of the map.
            $propertyName = (string) $propertyKey;

            if (!array_key_exists($propertyName, $publishedKeys)) {
                continue;
            }

            $componentDefaultValueMap = [];
            $propertyAccessors = [];

            foreach ($branchProperties as $componentIndex => $branchProperty) {
                foreach ($branchProperty->getNestedSchema()->getProperties() as $objectProperty) {
                    if ($objectProperty->isInternal()) {
                        continue;
                    }

                    $propertyAccessors[$objectProperty->getName()] = 'get' . ucfirst($objectProperty->getAttribute());

                    if ($objectProperty->getDefaultValue() !== null) {
                        $componentDefaultValueMap[$componentIndex][] = $objectProperty->getName();
                    }
                }
            }

            $this->scope->addMethod(
                $method,
                new RenderedMethod(
                    $this->scope,
                    $this->generatorConfiguration,
                    'GetModifiedValues.phptpl',
                    [
                        'modifiedValuesMethod' => $method,
                        'componentDefaultValueMap' => RenderHelper::varExportArray($componentDefaultValueMap),
                        'propertyAccessors' => RenderHelper::varExportArray($propertyAccessors),
                        'filteredKeys' => RenderHelper::varExportArray([]),
                        'sourceTrackedKeys' => RenderHelper::varExportArray([]),
                    ],
                ),
            );

            $mergedBranchProperties[] = [
                'key' => var_export($propertyName, true),
                'method' => $method,
                'property' => $mergedProperty,
                'items' => $mergesItems,
            ];
        }

        return $mergedBranchProperties;
    }

    /**
     * Describes the properties for which the active branch of this composition hands the value it produced over to
     * the schema which contains the composition (see publishesBranchValueOf()): component index => property name =>
     * [attribute, name of the method validating the property].
     *
     * Only the compositions of a schema (base validators) hand values over. A composition on a named property
     * compiles its branches to classes of their own, nothing is transferred to the containing schema. Without a scope
     * there is no schema to hand values over to.
     *
     * The map and the handover it drives (BranchFilteredValueValidator, the staged branch filtered values) are named
     * after the filtered values they were introduced for, they hand over the nested objects of a branch as well.
     *
     * @return array<int, array<string, array{string, string}>>
     */
    public function getBranchFilteredKeyMap(): array
    {
        if ($this->scope === null || !($this->templateValues['isBaseValidator'] ?? false)) {
            return [];
        }

        $filteredKeyMap = [];

        foreach ($this->composedProperties as $branchIndex => $compositionProperty) {
            $nestedSchema = $compositionProperty->getNestedSchema();

            if ($nestedSchema === null) {
                continue;
            }

            foreach ($nestedSchema->getProperties() as $branchProperty) {
                if (
                    $branchProperty->isInternal()
                    || $this->scope->getProperty($branchProperty->getName()) === null
                    || !$this->publishesBranchValueOf($this->scope, $compositionProperty, $branchProperty)
                ) {
                    continue;
                }

                // The class attribute (a name starting with a digit is prefixed) and the validation method, which
                // is derived from the plain attribute name.
                $filteredKeyMap[$branchIndex][$branchProperty->getName()] = [
                    $branchProperty->getAttribute(true),
                    '_validate' . ucfirst($branchProperty->getAttribute()),
                ];
            }
        }

        return $filteredKeyMap;
    }

    /**
     * The published properties of all components: property name => [attribute, validation method].
     *
     * @return array<string, array{string, string}>
     */
    public function getFilteredKeys(): array
    {
        $filteredKeys = [];

        foreach ($this->getBranchFilteredKeyMap() as $componentFilteredKeys) {
            $filteredKeys += $componentFilteredKeys;
        }

        return $filteredKeys;
    }

    /**
     * How the active branch hands over which filter produced a published value, for the published properties which
     * have to remember the producing filter on the schema (see FilterValidator::requiresSourceTracking()):
     * component index => property name => the identifier of the filter if the branch property is transformed by a
     * single filter, true if the branch class remembers the producing filter itself (it receives the value from a
     * nested composition with several filters) - it is read from the branch object.
     *
     * @return array<int, array<string, string|true>>
     */
    public function getFilterSourceMap(): array
    {
        $filterSourceMap = [];

        foreach ($this->getBranchFilteredKeyMap() as $componentIndex => $componentFilteredKeys) {
            $nestedSchema = $this->composedProperties[$componentIndex]->getNestedSchema();

            // A numeric property name ("1000") is an integer key of the map: the names are cast back.
            foreach (array_map(strval(...), array_keys($componentFilteredKeys)) as $propertyName) {
                $scopeProperty = $this->scope?->getProperty($propertyName);

                if ($scopeProperty === null || !FilterValidator::requiresSourceTracking($scopeProperty)) {
                    continue;
                }

                $identifiers = [];
                foreach (FilterValidator::of($nestedSchema->getProperty($propertyName)) as $filterValidator) {
                    if ($filterValidator->getFilter() instanceof TransformingFilterInterface) {
                        $identifiers[$filterValidator->getIdentifier()] = true;
                    }
                }

                if ($identifiers !== []) {
                    $filterSourceMap[$componentIndex][$propertyName] = count($identifiers) === 1
                        ? array_key_first($identifiers)
                        : true;
                }
            }
        }

        return $filterSourceMap;
    }

    /**
     * Sets the template values for the hand over of the producing filters, see getFilterSourceMap().
     *
     * @return string[] The published properties which have to remember the producing filter
     */
    protected function setupFilterSourceTemplateValues(): array
    {
        $filterSourceMap = $this->getFilterSourceMap();

        $this->templateValues['filterSourceMap'] = $filterSourceMap === []
            ? ''
            : RenderHelper::varExportArray($filterSourceMap);

        return array_keys(array_replace([], ...array_values($filterSourceMap)));
    }

    /**
     * The components which own a published property: property name => component indices. A composition which keeps
     * the result of a component from its previous evaluation (the properties of the component are not part of the
     * update) doesn't hand the value of that component over again, the schema keeps the value it already holds.
     *
     * @return array<string, int[]>
     */
    public function getFilteredKeyComponents(): array
    {
        $filteredKeyComponents = [];

        foreach ($this->getBranchFilteredKeyMap() as $componentIndex => $componentFilteredKeys) {
            foreach (array_keys($componentFilteredKeys) as $propertyName) {
                $filteredKeyComponents[$propertyName][] = $componentIndex;
            }
        }

        return $filteredKeyComponents;
    }

    /**
     * @param array<int, array<string, array{string, string}>> $filteredKeyMap See getBranchFilteredKeyMap()
     * @param int[]|null $componentIndices Restrict the lookup to the given components, null for all components
     *
     * @return string PHP code of an array containing the published property names as keys
     */
    protected function createFilteredKeyLookup(array $filteredKeyMap, ?array $componentIndices = null): string
    {
        $lookup = [];

        foreach ($filteredKeyMap as $componentIndex => $filteredKeys) {
            if ($componentIndices === null || in_array($componentIndex, $componentIndices, true)) {
                $lookup += array_fill_keys(array_keys($filteredKeys), true);
            }
        }

        return RenderHelper::varExportArray($lookup);
    }

    /**
     * Sets up the allBranchDefaultAttributeMap template variable and registers the
     * _getModifiedValues_* helper method on the schema scope. Properties that already carry
     * a root-level (unconditional) default in the parent schema are excluded from the map;
     * those defaults are applied via PHP field initializers and must not be reset by the
     * per-branch mechanism.
     *
     * Returns true when the helper method was registered (at least one branch has a nested
     * schema with properties), false otherwise.
     *
     * @param array<int, array<string, array{string, string}>> $filteredKeyMap See getBranchFilteredKeyMap()
     * @param string[] $sourceTrackedKeys The published properties which have to remember the producing filter: the
     *                                    active branch hands them over also if the filter didn't change the value
     */
    protected function setupBranchDefaultHelpers(array $filteredKeyMap, array $sourceTrackedKeys = []): bool
    {
        $hasNestedSchemaWithProperties = $this->hasNestedSchemaWithProperties();

        $this->templateValues['hasModifiedValuesMethod'] = $hasNestedSchemaWithProperties;

        if (!$hasNestedSchemaWithProperties) {
            $this->templateValues['allBranchDefaultAttributeMap'] = RenderHelper::varExportArray([]);

            return false;
        }

        $isBaseValidator = $this->scope !== null && in_array($this, $this->scope->getBaseValidators(), true);
        $allBranchDefaultAttributeMap = [];
        $componentDefaultValueMap = [];
        $propertyAccessors = [];

        foreach ($this->composedProperties as $branchIndex => $compositionProperty) {
            if (!$compositionProperty->getNestedSchema()) {
                continue;
            }

            foreach ($compositionProperty->getNestedSchema()->getProperties() as $branchProperty) {
                // Internal machinery properties are never real branch data and must not be
                // transferred as a branch default of the outer composition. This covers both the
                // composition state tracker propertyValidationState of a re-routed composition
                // branch class and bookkeeping properties such as _skipNotProvidedPropertiesMap
                // added by SerializationPostProcessor - neither gets a getter generated, and
                // misreading their default values as a branch default both clobbers the outer
                // schema's own internal attributes and, for a mixed object/scalar composition,
                // feeds a non-array scalar input into the branch-default array_key_exists lookup.
                if ($branchProperty->isInternal()) {
                    continue;
                }

                $propertyAccessors[$branchProperty->getName()] = 'get' . ucfirst($branchProperty->getAttribute());

                if (DefaultValue::assignedTo($branchProperty) === null) {
                    continue;
                }

                $componentDefaultValueMap[$branchIndex][] = $branchProperty->getName();

                // Only the branch properties of a base validator (a composition of the schema itself) are transferred
                // onto the containing schema (via SchemaProcessor::transferComposedPropertiesToSchema()) and are real
                // attributes of $this. A composition on a named property (e.g. `target: {"oneOf": [...]}`) never
                // transfers its branches' properties - an object-typed branch compiles to its own generated class
                // which applies its defaults in its own constructor, so no external reset is needed.
                // Deciding by a name lookup of the branch property on the scope was rejected: it also matches an
                // unrelated sibling property of the outer schema with the same name, whose value would be
                // overwritten with the default of the nested branch.
                if (!$isBaseValidator) {
                    continue;
                }

                $scopeProperty = $this->scope->getProperty($branchProperty->getName());

                // The branch properties of a `not` composition are never transferred onto the scope (only
                // compositions of a ComposedPropertiesValidatorFactoryInterface are), so they are no attributes of
                // $this: resetting them would create a dynamic property.
                if ($scopeProperty === null) {
                    continue;
                }

                // Do not include properties that already have a root-level default on the
                // parent schema — root defaults are applied unconditionally via PHP field
                // initializers and must not be overwritten or reset by the branch mechanism.
                if (DefaultValue::assignedTo($scopeProperty) !== null) {
                    continue;
                }

                // The generated code writes to the attribute declared on $this, which belongs to the scope property
                // (not to the branch property of the nested schema). A name starting with a digit is prefixed there,
                // writing to the plain attribute name would create a dynamic property.
                $allBranchDefaultAttributeMap[$branchProperty->getName()] = $scopeProperty->getAttribute(true);
            }
        }

        $this->templateValues['allBranchDefaultAttributeMap'] = RenderHelper::varExportArray(
            $allBranchDefaultAttributeMap,
        );
        $this->templateValues['modifiedValuesMethod'] = $this->modifiedValuesMethod;

        $this->scope->addMethod(
            $this->modifiedValuesMethod,
            new RenderedMethod(
                $this->scope,
                $this->generatorConfiguration,
                'GetModifiedValues.phptpl',
                [
                    'modifiedValuesMethod' => $this->modifiedValuesMethod,
                    'componentDefaultValueMap' => RenderHelper::varExportArray($componentDefaultValueMap),
                    'propertyAccessors' => RenderHelper::varExportArray($propertyAccessors),
                    'filteredKeys' => RenderHelper::varExportArray(
                        array_keys(array_replace([], ...array_values($filteredKeyMap))),
                    ),
                    'sourceTrackedKeys' => RenderHelper::varExportArray($sourceTrackedKeys),
                ],
            ),
        );

        return true;
    }
}
