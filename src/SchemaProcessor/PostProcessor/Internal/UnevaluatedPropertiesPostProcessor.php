<?php

declare(strict_types=1);

namespace PHPModelGenerator\SchemaProcessor\PostProcessor\Internal;

use PHPModelGenerator\Draft\Draft;
use PHPModelGenerator\Exception\UnsupportedSchemaFeatureException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\MethodInterface;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Model\Validator\AbstractComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\AbstractUnevaluatedPropertiesValidator;
use PHPModelGenerator\Model\Validator\ArrayContainsValidator;
use PHPModelGenerator\Model\Validator\Factory\Composition\NotValidatorFactory;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\Model\Validator\UnevaluatedPropertiesValidator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;
use PHPModelGenerator\Traits\CompositionEvaluationTrait;
use PHPModelGenerator\Utils\ArrayItemsCoverage;
use PHPModelGenerator\Utils\EvaluatedItemsScope;
use PHPModelGenerator\Utils\RenderHelper;

/**
 * Detects whether unevaluatedProperties or unevaluatedItems is evaluated by a schema's generated
 * class and, when it is, activates evaluation tracking on that schema's composition validators.
 *
 * Activation emits the _compositionEvaluations cache field on the generated class and marks
 * each composition validator with per-branch slot writes. A schema whose class evaluates
 * neither keyword is left untouched; a nested class activates its own tracking when this post
 * processor processes it.
 *
 * The validation of updates (setters, populate(), the additional and unevaluated property
 * accessors) is *not* handled here: the update paths call _executePostCompositionValidators
 * against the candidate state (see SetterValidationRenderer and the populate / accessor update
 * templates), and a rejected update restores the complete model state, including the
 * evaluation caches. The unevaluatedProperties validator participates in that pass simply by
 * being registered as a post-composition validator on the schema; this post processor's only
 * responsibility is the activation-side work that makes the cache available to it.
 */
class UnevaluatedPropertiesPostProcessor extends PostProcessor
{
    /**
     * Monotonically increasing counter scoped to a single ($schema, $property) activation
     * pass. Reset per property of the model at the start of its walk so each property's compositions
     * (and the compositions of the arrays nested in it) receive `<propertyName>_0`,
     * `<propertyName>_1`, ... slot keys. Tracked on the instance so the recursive activation
     * helpers do not need to thread a by-reference parameter through every call.
     */
    private int $slotKeyCounter = 0;

    /**
     * Object ids of composition validators already activated in the current property
     * walk. Two branches referencing the same definition (`anyOf: [{$ref: "#/$defs/x"},
     * {$ref: "#/$defs/x"}]`) share the property of the definition and with it the composition
     * validators of the definition. Activating such a validator a second time would assign it
     * a second slot key and emit its slot writes twice.
     *
     * @var array<int, true>
     */
    private array $activatedCompositions = [];

    public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
    {
        if (!$this->needsActivation($schema)) {
            return;
        }

        $this->assertNoUnsupportedDownPropagation($schema, $generatorConfiguration);

        // A schema with a non-false `unevaluatedProperties` validator tracks each key the
        // validator successfully evaluates in `_evaluatedPropertyKeys`. That field is read
        // by `_getEvaluatedProperties()` on nested branch classes so an enclosing
        // `unevaluatedProperties` sees those keys as evaluated.
        $this->addEvaluatedPropertyKeysField($schema);

        // The nested branch schemas may already be queued — adding the method here, before any
        // render() runs, ensures every branch class carries _getEvaluatedProperties() regardless
        // of whether the outer or inner schema was processed first. RenderQueue::execute runs
        // process() over every job before render() begins.
        $this->addGetEvaluatedPropertiesToNestedBranchSchemas($schema, $generatorConfiguration);

        // The schema's own accumulator consults what its dependent subschemas declare. A schema which merely
        // activates because a branch or a property further down uses an unevaluated keyword has no accumulator
        // of its own, so it keeps its shortfalls until an enclosing schema reaches it as a branch.
        $ownUnevaluatedProperties = $schema->getJsonSchema()->getJson()['unevaluatedProperties'] ?? true;
        if ($ownUnevaluatedProperties !== true) {
            $this->reportDependentContributionShortfalls($schema, $generatorConfiguration);
        }

        // The trait carries collectUnevaluatedKeys(), which every generated unevaluatedProperties
        // validator calls regardless of whether the schema also has composition validators. It
        // must therefore be attached on every activation-triggering schema, not only on ones that
        // declare allOf/anyOf/oneOf/if-then-else.
        $schema->addTrait(CompositionEvaluationTrait::class);

        $this->activateSchemaLevelTracking($schema);
        $this->activateArrayPropertyTracking($schema);
    }

    /**
     * Rejects a composition branch's `unevaluatedProperties`/`unevaluatedItems` when it cannot
     * possibly be evaluated correctly: the branch renders as its own, separately-constructed
     * class with no visibility into the enclosing schema's own declarations or a sibling
     * branch's claims (only the reverse direction - branch claims propagating up - is
     * implemented). Silently computing a wrong "unevaluated" set would either reject valid
     * input or accept invalid input, so this fails loudly at generation time instead. A general
     * fix was rejected as either unsound (anyOf/oneOf: two sibling branches each gating on the
     * other's claims can have no unique consistent answer at all, not just an expensive one to
     * compute) or out of proportion to a pattern of unknown real-world frequency (allOf, where
     * a fix is sound but non-trivial).
     *
     * `true` is exempt: it never rejects anything regardless of what the branch believes is
     * evaluated, so the gap has no observable effect on validation outcomes. `not` is exempt
     * because it already blocks annotations from crossing its boundary in both directions by
     * design (see `not.rst`) - nothing about its own outcome depends on outside annotations.
     */
    private function assertNoUnsupportedDownPropagation(
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
    ): void {
        foreach ($schema->getBaseValidators() as $validator) {
            if ($validator instanceof AbstractComposedPropertyValidator) {
                $this->checkBranchesForUnsupportedDownPropagation(
                    $validator,
                    $schema->getJsonSchema()->getJson(),
                    $schema->getClassName(),
                    $generatorConfiguration->getBuiltDraft($schema->getJsonSchema()),
                );
            }
        }

        foreach ($this->arrayPropertiesOf($schema) as $arrayProperty) {
            foreach ($arrayProperty->getOrderedValidators() as $validator) {
                if ($validator instanceof AbstractComposedPropertyValidator) {
                    $this->checkBranchesForUnsupportedDownPropagation(
                        $validator,
                        $arrayProperty->getJsonSchema()->getJson(),
                        $arrayProperty->getName(),
                        $generatorConfiguration->getBuiltDraft($arrayProperty->getJsonSchema()),
                    );
                }
            }
        }
    }

    /**
     * Every property of the schema which may hold an array validated by this schema's generated class: the
     * properties of the model and the properties which validate the values of its additional, pattern and
     * unevaluated properties, followed by the properties which validate the elements of those arrays on any level
     * (the items of an array which is an item of another array, ...). The class owns the evaluation of all of them,
     * an element which is an object is validated by a class of its own.
     *
     * @return PropertyInterface[]
     */
    private function arrayPropertiesOf(Schema $schema): array
    {
        $arrayProperties = [];

        foreach ([...$schema->getProperties(), ...EvaluatedItemsScope::valuePropertiesOf($schema)] as $rootProperty) {
            array_push($arrayProperties, $rootProperty, ...EvaluatedItemsScope::elementPropertiesOf($rootProperty));
        }

        return $arrayProperties;
    }

    /**
     * @param array<string, mixed> $enclosingJson The JSON of the schema/property the composition
     *                                             keyword itself sits on - not any one branch's.
     * @param Draft                $draft         The draft the enclosing schema/property is evaluated
     *                                             under; it decides which keywords found in the
     *                                             enclosing JSON and in the branches claim anything.
     */
    private function checkBranchesForUnsupportedDownPropagation(
        AbstractComposedPropertyValidator $validator,
        array $enclosingJson,
        string $contextName,
        Draft $draft,
    ): void {
        if (is_a($validator->getCompositionProcessor(), NotValidatorFactory::class, true)) {
            return;
        }

        $composedProperties = $validator->getComposedProperties();
        $branchJsonList = [];
        $seen = [];

        foreach ($composedProperties as $index => $composedProperty) {
            $branchJsonList[$index] = $this->collectBranchOwnJson($composedProperty, $seen);
        }

        $enclosingHasObjectClaims = $this->declaresObjectClaimingKeyword($enclosingJson);
        $enclosingHasArrayClaims = $this->declaresArrayClaimingKeyword($enclosingJson, $draft);

        foreach ($branchJsonList as $index => $branchJson) {
            $somethingElseHasObjectClaims = $enclosingHasObjectClaims;
            $somethingElseHasArrayClaims = $enclosingHasArrayClaims;

            foreach ($branchJsonList as $siblingIndex => $siblingJson) {
                if ($siblingIndex === $index) {
                    continue;
                }

                $somethingElseHasObjectClaims =
                    $somethingElseHasObjectClaims || $this->declaresObjectClaimingKeyword($siblingJson);
                $somethingElseHasArrayClaims =
                    $somethingElseHasArrayClaims || $this->declaresArrayClaimingKeyword($siblingJson, $draft);
            }

            $this->assertKeywordNotUnsupported(
                $branchJson,
                'unevaluatedProperties',
                $somethingElseHasObjectClaims,
                $composedProperties[$index]->getBranchSchema(),
                $contextName,
                $index,
                $draft,
            );
            $this->assertKeywordNotUnsupported(
                $branchJson,
                'unevaluatedItems',
                $somethingElseHasArrayClaims,
                $composedProperties[$index]->getBranchSchema(),
                $contextName,
                $index,
                $draft,
            );
        }
    }

    /**
     * A branch's own JSON, or - when it has no nested `Schema` of its own (true for every
     * array-typed branch, and for a self/mutually-referencing `$ref` branch) - the JSON of
     * whatever composition is nested directly inside it instead, recursing the same way
     * `propertyHasBranchUnevaluatedItems()` does. `$seen` is shared by the branches of the
     * composition: a definition referenced by two branches has its nested JSON collected by the
     * first one only. Keyed on file+pointer, not object identity - `getOrderedValidators()`
     * returns fresh clones on every call.
     *
     * @param array<string, bool> $seen
     */
    private function collectBranchOwnJson(CompositionPropertyDecorator $composedProperty, array &$seen): array
    {
        $branchJson = $composedProperty->getBranchSchema()->getJson();

        if ($composedProperty->getNestedSchema() !== null) {
            return $branchJson;
        }

        $wrappedProperty = $composedProperty->getWrappedProperty();
        $propertyKey = $wrappedProperty->getJsonSchema()->getFile()
            . '#' . $wrappedProperty->getJsonSchema()->getPointer();

        if (array_key_exists($propertyKey, $seen)) {
            return $branchJson;
        }

        $seen[$propertyKey] = true;

        foreach ($wrappedProperty->getOrderedValidators() as $nestedValidator) {
            if (!$nestedValidator instanceof AbstractComposedPropertyValidator) {
                continue;
            }

            foreach ($nestedValidator->getComposedProperties() as $nestedComposedProperty) {
                $branchJson = array_merge($branchJson, $this->collectBranchOwnJson($nestedComposedProperty, $seen));
            }
        }

        return $branchJson;
    }

    private function declaresObjectClaimingKeyword(array $json): bool
    {
        return array_key_exists('properties', $json)
            || array_key_exists('patternProperties', $json)
            || array_key_exists('additionalProperties', $json);
    }

    /**
     * Whether the JSON carries a keyword that evaluates array indices under the given draft.
     * `prefixItems` counts only where the draft registers it: before Draft 2020-12 it is an
     * unknown keyword that is ignored, and counting it would reject a schema as unsupported
     * because of an annotation source that does not exist. `contains` counts only where its
     * matches are evaluated (Draft 2020-12 on) for the same reason.
     *
     * @param array<string, mixed> $json
     */
    private function declaresArrayClaimingKeyword(array $json, Draft $draft): bool
    {
        return (array_key_exists('contains', $json) && ArrayItemsCoverage::containsEvaluatesItems($draft))
            || array_intersect(ArrayItemsCoverage::positionalKeywords($draft), array_keys($json)) !== [];
    }

    private function assertKeywordNotUnsupported(
        array $branchJson,
        string $keyword,
        bool $somethingElseClaims,
        JsonSchema $branchSchema,
        string $contextName,
        int $branchIndex,
        Draft $draft,
    ): void {
        // A keyword the draft does not register is ignored by the generated class altogether
        // (Draft 7 knows neither unevaluated keyword), so the branch computes no "unevaluated" set
        // that could be wrong. Rejecting it would turn an ignorable keyword into a generation
        // failure.
        if (
            !array_key_exists($keyword, $branchJson)
            || $branchJson[$keyword] === true
            || !$somethingElseClaims
            || $draft->getTypesForKeyword($keyword) === []
        ) {
            return;
        }

        throw new UnsupportedSchemaFeatureException(
            sprintf(
                "Branch #%d of the composition for '%s' declares '%s', which cannot yet see "
                    . 'property names or indices declared by the enclosing schema or a sibling '
                    . "branch - remove '%s' from the branch, or restructure the schema so it is "
                    . 'declared only at the level that needs it',
                $branchIndex + 1,
                $contextName,
                $keyword,
                $keyword,
            ),
            $branchSchema,
        );
    }

    /**
     * Enables evaluation tracking on every schema-level composition validator and declares
     * the `_compositionEvaluations` cache field if any composition was activated.
     *
     * Each activated branch writes its success bit and the property names it claimed into
     * `_compositionEvaluations[$validatorIndex][$componentIndex]`. The unevaluatedProperties
     * validator reads those slots via the trait's `collectUnevaluatedKeys`. Schemas without
     * any composition skip the field declaration — the trait's reads use `?? []`, so the
     * absence is safe.
     *
     * @return bool Whether any composition was activated, i.e. whether the cache field now exists
     */
    private function activateSchemaLevelTracking(Schema $schema): bool
    {
        $activated = false;
        foreach ($schema->getBaseValidators() as $baseValidator) {
            if ($baseValidator instanceof AbstractComposedPropertyValidator) {
                $baseValidator->enableEvaluationTracking();
                $activated = true;
            }
        }

        if (!$activated) {
            return false;
        }

        $schema->addProperty(
            (new Property(
                'compositionEvaluations',
                new PropertyType('array'),
                new JsonSchema(__FILE__, []),
            ))
                ->setInternal(true)
                ->setDefaultValue(DefaultValue::fromValue([])),
        );

        return true;
    }

    /**
     * Walks array properties carrying `unevaluatedItems`, activates evaluation tracking on
     * any composition validator attached to such a property, and declares the two transient
     * array-side fields when their respective write sites are reachable:
     *   - `_compositionAnnotated` — only when at least one property-level composition was
     *     activated. The composition template wholesale-overwrites the property's slot at
     *     the end of every chain run.
     *   - `_evaluatedItemIndices` — whenever at least one array property carries
     *     `unevaluatedItems`. The unevaluatedItems template writes a `[propertyName =>
     *     [index => true]]` entry after each successful per-index validation.
     *
     * The walk covers the properties of the model, the properties which validate the values of the additional,
     * pattern and unevaluated properties and the properties which validate the elements of those arrays on any level
     * (an array which is an item of another array). An element is validated by the very same class, its validators
     * read and write the same fields; the evaluation scope rendered around the validation of an element
     * (see RenderHelper::renderValidators()) isolates the indices of the elements.
     */
    private function activateArrayPropertyTracking(Schema $schema): void
    {
        $evaluatedItemIndicesNeeded = false;
        $compositionActivated = false;

        // The slot keys of the compositions of a property and of its elements are numbered together, an element
        // shares the name of its enclosing property. The values of the additional, pattern and unevaluated properties
        // continue the numbering, their names are unique per kind of property.
        $rootProperties = $schema->getProperties();
        $valueProperties = EvaluatedItemsScope::valuePropertiesOf($schema);

        foreach ([...$rootProperties, ...$valueProperties] as $rootProperty) {
            if (in_array($rootProperty, $rootProperties, true)) {
                $this->slotKeyCounter = 0;
            }

            foreach ([$rootProperty, ...EvaluatedItemsScope::elementPropertiesOf($rootProperty)] as $arrayProperty) {
                [$propertyNeedsIndices, $propertyActivatedComposition] = $this->activateArrayProperty($arrayProperty);

                $evaluatedItemIndicesNeeded = $evaluatedItemIndicesNeeded || $propertyNeedsIndices;
                $compositionActivated = $compositionActivated || $propertyActivatedComposition;
            }
        }

        if ($compositionActivated) {
            // Transient bridge between property-level array compositions and a sibling
            // unevaluatedItems validator. Wholesale-overwritten per chain run; never registered
            // with the rollback registry, never snapshotted across setter calls.
            $schema->addProperty(
                (new Property(
                    'compositionAnnotated',
                    new PropertyType('array'),
                    new JsonSchema(__FILE__, []),
                ))
                    ->setInternal(true)
                    ->setDefaultValue(DefaultValue::fromValue([])),
            );
        }

        if ($evaluatedItemIndicesNeeded) {
            // Per-array-property index map of indices the property's UnevaluatedItems validator
            // successfully evaluated, shaped as [propertyName => [index => true]]. A composition
            // branch and an array which is an element of another array evaluate in an evaluation
            // scope of their own (see ComposedItem.phptpl and RenderHelper::renderValidators()), the
            // indices of a branch reach the entry of the array once its composition succeeded.
            // Transient: every chain run overwrites it; never registered with the rollback registry,
            // never snapshotted across setter calls.
            $schema->addProperty(
                (new Property(
                    'evaluatedItemIndices',
                    new PropertyType('array'),
                    new JsonSchema(__FILE__, []),
                ))
                    ->setInternal(true)
                    ->setDefaultValue(DefaultValue::fromValue([])),
            );
        }
    }

    /**
     * Activates the evaluation tracking for a single array property.
     *
     * @return array{0: bool, 1: bool} Whether the property needs the `_evaluatedItemIndices` field, whether a
     *                                 property-level composition was activated
     */
    private function activateArrayProperty(PropertyInterface $arrayProperty): array
    {
        // The unevaluatedItems factory is registered on the `array` type only, so a
        // property whose type cannot hold an array never produces an unevaluatedItems
        // validator at runtime. Activating compositions in that case would write
        // `_compositionAnnotated` slots that nobody reads — wasted state.
        $typeNames = $arrayProperty->getType()?->getNames() ?? [];
        if ($typeNames !== [] && !in_array('array', $typeNames, true)) {
            return [false, false];
        }

        $propertyJson = $arrayProperty->getJsonSchema()->getJson();
        $hasDirectUnevaluatedItems = array_key_exists('unevaluatedItems', $propertyJson);
        // A composition branch may carry unevaluatedItems even when the array property itself
        // does not (e.g. allOf: [{unevaluatedItems: {schema}}]). The branch's validator still
        // needs the _evaluatedItemIndices field declared on the class.
        $hasBranchUnevaluatedItems = $this->propertyHasBranchUnevaluatedItems($arrayProperty);

        if (!$hasDirectUnevaluatedItems && !$hasBranchUnevaluatedItems) {
            return [false, false];
        }

        $this->activatedCompositions = [];

        // Composition activation and sibling crediting of the property itself are only relevant when the property
        // carries an unevaluatedItems check that reads those annotations. A branch-only unevaluatedItems validates
        // within its own branch and needs no outer crediting, but it still evaluates the items of the contains and
        // of the compositions of its own branch.
        if (!$hasDirectUnevaluatedItems) {
            return [true, $this->activateBranchEvaluation($arrayProperty)];
        }

        // A direct-sibling `contains` credits its matched indices to the property's evaluated
        // set so the sibling unevaluatedItems check sees them as evaluated.
        $this->enableDirectSiblingContainsTracking($arrayProperty);

        $compositionActivated = false;

        foreach ($this->getSourceValidators($arrayProperty) as $validator) {
            if ($validator instanceof AbstractComposedPropertyValidator) {
                $this->activateArrayComposition($validator, $arrayProperty);
                $compositionActivated = true;
            }
        }

        return [true, $compositionActivated];
    }

    /**
     * The validator objects of the property. The ordered validators of a PropertyProxy are clones which are created on
     * every call: a flag set on a clone is invisible at render time. The validators of the proxy are the validator
     * objects of the property it stands for, in the order of their priority like getOrderedValidators().
     *
     * @return PropertyValidatorInterface[]
     */
    private function getSourceValidators(PropertyInterface $property): array
    {
        $validators = $property->getValidators();

        usort(
            $validators,
            static fn(Validator $validator, Validator $comparedValidator): int =>
                $validator->getPriority() <=> $comparedValidator->getPriority(),
        );

        return array_map(
            static fn(Validator $validator): PropertyValidatorInterface => $validator->getValidator(),
            $validators,
        );
    }

    /**
     * Activates the evaluation of the branches of the compositions of the property which carry an unevaluatedItems
     * keyword: such a branch evaluates the items of its own contains and of the compositions nested in the branch.
     * The walk covers the compositions nested in the branches.
     *
     * The walk needs no guard against a cycle: a composition which leads back to a schema on the way without
     * descending into the value is rejected when the schema is processed (CompositionCycleDetector). A guard on the
     * path was rejected: no schema the generator accepts can trigger it. A definition reached by two branches is
     * walked twice, activateArrayComposition() activates each composition once.
     *
     * @return bool Whether a composition was activated: the model requires the field of the compositions then
     */
    private function activateBranchEvaluation(PropertyInterface $property): bool
    {
        $compositionActivated = false;

        foreach ($this->getSourceValidators($property) as $validator) {
            if (!$validator instanceof AbstractComposedPropertyValidator) {
                continue;
            }

            foreach ($validator->getComposedProperties() as $composedProperty) {
                $wrappedProperty = $composedProperty->getWrappedProperty();

                if ($composedProperty->getEvaluatedItemsKey() !== null) {
                    $this->enableDirectSiblingContainsTracking($wrappedProperty);

                    foreach ($this->getSourceValidators($wrappedProperty) as $branchValidator) {
                        if ($branchValidator instanceof AbstractComposedPropertyValidator) {
                            $this->activateArrayComposition($branchValidator, $wrappedProperty);
                            $compositionActivated = true;
                        }
                    }
                }

                $compositionActivated = $this->activateBranchEvaluation($wrappedProperty) || $compositionActivated;
            }
        }

        return $compositionActivated;
    }

    /**
     * True when any composition validator directly on the property carries a branch declaring
     * `unevaluatedItems` — either directly in the branch's own JSON, or nested one or more
     * levels deeper inside a composition the branch itself carries. Such a branch's validator
     * writes and reads `_evaluatedItemIndices`, so the field must be declared even though the
     * array property itself has no unevaluatedItems.
     *
     * An array-typed branch never gets its own nested `Schema` (unlike an object-typed branch,
     * which always routes through `processSchema()`), so a further composition keyword nested
     * inside the branch's own JSON — e.g. the branch is itself `{oneOf: [{unevaluatedItems:
     * ...}]}` — has no `Schema` object for `getNestedSchema()` to recurse into. Recursing
     * through the branch's wrapped property's own validators instead mirrors how
     * `activateValidatorsInBranch()` already walks this exact structure for the activation step
     * itself.
     *
     * `$seen` holds the answer for each property already walked: a definition referenced by two
     * branches (`anyOf: [{$ref: "#/$defs/x"}, {$ref: "#/$defs/x"}]`) is walked once. Keyed on
     * file+pointer rather than object identity because `getOrderedValidators()` returns fresh
     * clones on every call (see `activateValidatorsInBranch()`'s own comment on this), so the
     * wrapped `PropertyInterface` instance is not guaranteed stable across recursive calls even
     * for the same schema location.
     */
    private function propertyHasBranchUnevaluatedItems(PropertyInterface $property, array &$seen = []): bool
    {
        $propertyKey = $property->getJsonSchema()->getFile() . '#' . $property->getJsonSchema()->getPointer();

        if (array_key_exists($propertyKey, $seen)) {
            return $seen[$propertyKey];
        }

        $seen[$propertyKey] = false;

        foreach ($property->getOrderedValidators() as $validator) {
            if (!$validator instanceof AbstractComposedPropertyValidator) {
                continue;
            }

            foreach ($validator->getComposedProperties() as $composedProperty) {
                // The validator is looked up as well: the branch may be a reference to a definition which declares
                // the keyword, which is not part of the JSON of the branch.
                if (
                    array_key_exists('unevaluatedItems', $composedProperty->getBranchSchema()->getJson())
                    || $composedProperty->getEvaluatedItemsKey() !== null
                ) {
                    return $seen[$propertyKey] = true;
                }

                if (
                    $composedProperty->getNestedSchema() === null
                    && $this->propertyHasBranchUnevaluatedItems($composedProperty->getWrappedProperty(), $seen)
                ) {
                    return $seen[$propertyKey] = true;
                }
            }
        }

        return false;
    }

    /**
     * Enable direct-sibling index crediting on any `contains` validator sitting directly on the
     * property, so a sibling unevaluatedItems check sees the matched indices as evaluated. Only a
     * `contains` of a draft which annotates the matched items (Draft 2020-12 on) evaluates them.
     */
    private function enableDirectSiblingContainsTracking(PropertyInterface $property): void
    {
        foreach ($this->getSourceValidators($property) as $validator) {
            if ($validator instanceof ArrayContainsValidator && $validator->evaluatesItems()) {
                $validator->setTrackEvaluatedItems();
            }
        }
    }

    /**
     * Enable evaluation tracking on a property-level composition validator on an array
     * property and recurse into its branches. The slot-key counter on the post-processor
     * instance is shared across the recursion so an outer composition and a nested one
     * inside one of its branches receive monotonically increasing keys (e.g. `tags_0` for
     * the outer allOf, `tags_1` for an inner oneOf). Within each branch, any ArrayContains
     * validator gets its trackBranchMatches flag set so the contains template exports per-
     * index match results to the surrounding composition body.
     *
     * The instance-level `$activatedCompositions` set activates a validator shared by two
     * branches referencing the same definition once; activating it twice would double-emit slot
     * writes and confuse the rebuild.
     */
    private function activateArrayComposition(
        AbstractComposedPropertyValidator $compositionValidator,
        PropertyInterface $parentProperty,
    ): void {
        $compositionId = spl_object_id($compositionValidator);
        if (isset($this->activatedCompositions[$compositionId])) {
            return;
        }
        $this->activatedCompositions[$compositionId] = true;

        $compositionValidator->enableEvaluationTracking();
        $compositionValidator->setSlotKey($parentProperty->getName() . '_' . $this->slotKeyCounter++);

        foreach ($compositionValidator->getComposedProperties() as $composedProperty) {
            $this->activateValidatorsInBranch($composedProperty, $parentProperty);
        }
    }

    private function activateValidatorsInBranch(
        CompositionPropertyDecorator $composedProperty,
        PropertyInterface $parentProperty,
    ): void {
        // Iterate the source validators of the wrapped property. The decorator's
        // getOrderedValidators() (and the one of a proxy) returns fresh withProperty() clones every call, so a
        // mutation on those clones would be invisible at render time.
        $evaluatesItsOwnItems = $composedProperty->getEvaluatedItemsKey() !== null;

        foreach ($this->getSourceValidators($composedProperty->getWrappedProperty()) as $validator) {
            if ($validator instanceof AbstractComposedPropertyValidator) {
                $this->activateArrayComposition($validator, $parentProperty);
                continue;
            }

            if ($validator instanceof ArrayContainsValidator && $validator->evaluatesItems()) {
                $validator->setTrackBranchMatches(true);

                // The unevaluatedItems of the branch itself sees the matched items too, see
                // enableDirectSiblingContainsTracking()
                if ($evaluatesItsOwnItems) {
                    $validator->setTrackEvaluatedItems();
                }
            }
        }
    }

    /**
     * Adds the `_evaluatedPropertyKeys` collection field to a schema that carries the
     * schema-form `UnevaluatedPropertiesValidator`. Nested branch schemas reach this code
     * through their own `process()` call (RenderQueue calls each job's processors), so no
     * recursion across branches is required here.
     */
    private function addEvaluatedPropertyKeysField(Schema $schema): void
    {
        foreach ($schema->getPostCompositionValidators() as $postCompositionValidator) {
            if ($postCompositionValidator instanceof UnevaluatedPropertiesValidator) {
                $schema->addProperty(
                    (new Property(
                        'evaluatedPropertyKeys',
                        new PropertyType('array'),
                        new JsonSchema(__FILE__, []),
                    ))
                        ->setInternal(true)
                        ->setDefaultValue(DefaultValue::fromValue([])),
                );

                return;
            }
        }
    }

    /**
     * For each composition branch that produces a nested object class, adds an internal
     * `_getEvaluatedProperties()` method the enclosing schema's unevaluatedProperties
     * validator queries to learn which keys the nested class evaluated.
     *
     * The method name uses an underscore prefix so it cannot collide with a user-declared
     * schema property called `evaluatedProperties` (whose generated getter would be
     * `getEvaluatedProperties()` without the underscore) and so its internal-only role is
     * visible at the call site.
     *
     * Activation recurses through the branch's own composition branches. A branch class can only
     * answer what it evaluated if its own compositions record their outcomes, and its `process()`
     * pass will not enable that: the walk that decides activation looks for an unevaluated keyword
     * reachable from the schema being processed, and a branch class that merely sits under an
     * enclosing `unevaluatedProperties` has none of its own. Without recursing here, a branch whose
     * body is itself a composition answers from a static name list — crediting names its losing
     * branches happened to declare and missing what its winning ones actually claimed.
     *
     * `hasMethod()` doubles as the already-activated marker, so a branch class shared between
     * several enclosing schemas is set up exactly once.
     */
    private function addGetEvaluatedPropertiesToNestedBranchSchemas(
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
    ): void {
        foreach ($schema->getBaseValidators() as $baseValidator) {
            if (!$baseValidator instanceof AbstractComposedPropertyValidator) {
                continue;
            }

            foreach ($baseValidator->getComposedProperties() as $composedProperty) {
                $nestedSchema = $composedProperty->getNestedSchema();

                if ($nestedSchema === null || $nestedSchema->hasMethod('_getEvaluatedProperties')) {
                    continue;
                }

                $nestedSchema->addMethod(
                    '_getEvaluatedProperties',
                    $this->buildGetEvaluatedPropertiesMethod($nestedSchema),
                );

                // The enclosing schema's accumulator now consults this branch class.
                $this->reportDependentContributionShortfalls($nestedSchema, $generatorConfiguration);

                // Only a branch class that has compositions of its own needs the trait: its own
                // branches call collectEvaluatedProperties() from it when they write their slots.
                // A branch class without compositions would just carry an unused trait and import.
                if ($this->activateSchemaLevelTracking($nestedSchema)) {
                    $nestedSchema->addTrait(CompositionEvaluationTrait::class);
                }

                $this->addGetEvaluatedPropertiesToNestedBranchSchemas($nestedSchema, $generatorConfiguration);
            }
        }
    }

    /**
     * Reports what the dependent subschemas of a schema evaluate through keywords the dependent contribution cannot
     * credit (see PropertyDependencyTrait::recordDependentContributionShortfall()). Called once an
     * unevaluatedProperties accumulator is known to consult the schema, and only where the draft knows the keyword:
     * on a draft which ignores it no validator exists and nothing can over-reject.
     *
     * The shortfalls are taken either way, so a schema reached from several enclosing schemas reports once.
     */
    private function reportDependentContributionShortfalls(
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
    ): void {
        $shortfalls = $schema->takeDependentContributionShortfalls();

        if (
            $shortfalls === []
            || $generatorConfiguration->getBuiltDraft($schema->getJsonSchema())
                ->getTypesForKeyword('unevaluatedProperties') === []
        ) {
            return;
        }

        foreach ($shortfalls as $shortfall) {
            $generatorConfiguration->getLogger()->warning(
                "The dependent schema of '{property}' on {class} evaluates properties through {keywords},"
                    . ' which unevaluatedProperties cannot credit — those keys are reported as'
                    . ' unevaluated even when the dependent schema evaluates them',
                [
                    'property' => $shortfall['trigger'],
                    'class' => $schema->getClassName(),
                    'keywords' => implode(', ', $shortfall['keywords']),
                ],
            );
        }
    }

    /**
     * Builds a MethodInterface that emits `_getEvaluatedProperties()` for the given nested
     * schema. The method returns the union of declared property names present in the instance's
     * raw model data, the keys matched by the schema's own `patternProperties`, and the keys
     * recorded in `_evaluatedPropertyKeys` (populated by the nested schema's own
     * unevaluatedProperties validator). Together these are the keys the branch evaluated, so an
     * enclosing unevaluatedProperties check must credit them.
     */
    private function buildGetEvaluatedPropertiesMethod(Schema $nestedSchema): MethodInterface
    {
        return new class ($nestedSchema) implements MethodInterface {
            public function __construct(private readonly Schema $nestedSchema)
            {
            }

            public function getCode(): string
            {
                $json = $this->nestedSchema->getJsonSchema()->getJson();

                // A non-false additionalProperties claims every key the schema did not otherwise
                // evaluate, so nothing is left to compute — the whole instance is covered. Only a
                // branch that succeeded is ever queried, so its claim definitely applied. The claim
                // may also have arrived through a `$ref` to a schema declaring it.
                if (
                    (isset($json['additionalProperties']) && $json['additionalProperties'] !== false)
                    || $this->nestedSchema->claimsEveryKeyThroughReference()
                ) {
                    return implode("\n", [
                        '#[Internal]',
                        'public function _getEvaluatedProperties(): array',
                        '{',
                        '    // additionalProperties claims every remaining key.',
                        '    return array_keys($this->_rawModelDataInput);',
                        '}',
                    ]);
                }

                // The schema's own `properties` keyword, not getProperties(): the latter also holds
                // names transferred from anyOf/oneOf/if branches purely so the generated class can
                // expose getters for them, and those are evaluated only when their branch wins —
                // reading them as declared credits a losing branch's properties. Names materialised
                // from `required` land in getProperties() too, and `required` evaluates nothing.
                $declaredPropertyNames = array_values(array_unique(array_merge(
                    array_map(strval(...), array_keys($json['properties'] ?? [])),
                    $this->nestedSchema->getUnconditionallyEvaluatedPropertyNames(),
                )));

                // The dependent subschemas of the branch apply while their trigger is present, the same
                // trigger-guarded contribution the unevaluatedProperties check of a schema renders.
                $dependentNameLists = array_map(
                    RenderHelper::varExportArray(...),
                    $this->nestedSchema->getDependentEvaluatedNamesByTrigger(),
                );

                $lines = [
                    '#[Internal]',
                    'public function _getEvaluatedProperties(): array',
                    '{',
                ];

                // A dependent subschema declaring a non-false additionalProperties claims every
                // remaining key, but only while its trigger is present.
                $allKeysTriggerNames = $this->nestedSchema->getDependentAllKeysTriggerNames();
                if ($allKeysTriggerNames !== []) {
                    array_push(
                        $lines,
                        '    if (array_intersect_key('
                            . RenderHelper::varExportArray(array_fill_keys($allKeysTriggerNames, true))
                            . ', $this->_rawModelDataInput)) {',
                        '        return array_keys($this->_rawModelDataInput);',
                        '    }',
                        '',
                    );
                }

                // Only the blocks which can add to the accumulator are emitted. A loop over a name list the
                // generator already knows to be empty is dead code, and a branch class without any block
                // contributes nothing at all, which is then said directly instead of computing an empty list
                // through an empty accumulator.
                $contributions = [];

                if ($declaredPropertyNames !== [] || $dependentNameLists !== []) {
                    array_push(
                        $contributions,
                        '    foreach (' . AbstractUnevaluatedPropertiesValidator::buildNameListExpression(
                            RenderHelper::varExportArray($declaredPropertyNames),
                            $dependentNameLists,
                            '$this->_rawModelDataInput',
                        ) . ' as $declaredName) {',
                        '        if (array_key_exists($declaredName, $this->_rawModelDataInput)) {',
                        '            $evaluated[$declaredName] = true;',
                        '        }',
                        '    }',
                    );
                }

                // Both fields are added by post processors, and RenderQueue::execute() runs every
                // process() before the first render(), so by now the nested schema's final field
                // set is known. Emitting a runtime property_exists() guard instead would leave
                // generated code probing for a field the generator already knows is absent.
                if ($this->declaresInternalProperty('patternProperties')) {
                    // Keys matched by this schema's own patternProperties (with passing values) are
                    // evaluated too, so an enclosing schema must see them. Only the keys matter
                    // (the result is array_keys($evaluated)), so the maps are unioned.
                    array_push(
                        $contributions,
                        '    foreach ($this->_patternProperties as $patternMatches) {',
                        '        $evaluated += $patternMatches;',
                        '    }',
                    );
                }

                if ($this->declaresInternalProperty('evaluatedPropertyKeys')) {
                    // Keys evaluated by this schema's own unevaluatedProperties: {schema} validator
                    // are tracked so an enclosing schema can see them.
                    $contributions[] = '    $evaluated += $this->_evaluatedPropertyKeys;';
                }

                array_push($contributions, ...$this->renderCompositionContribution());

                if ($contributions === []) {
                    $lines[] = '    return [];';
                } else {
                    $lines = array_merge(
                        $lines,
                        ['    $evaluated = [];'],
                        $contributions,
                        ['', '    return array_keys($evaluated);'],
                    );
                }

                $lines[] = '}';

                return implode("\n", $lines);
            }

            /**
             * The lines that fold in whatever this schema's own composition branches claimed, read
             * from `_compositionEvaluations` with the slot conventions `collectUnevaluatedKeys()`
             * uses. Only branches that succeeded hold a slot value, so a losing branch's
             * declarations stay out — which no static name list could express.
             *
             * Empty for a schema without compositions: the cache field is not declared there, so
             * the loop would iterate an empty key list to no effect.
             *
             * @return string[]
             */
            private function renderCompositionContribution(): array
            {
                $compositionValidatorKeys = $this->nestedSchema->getCompositionValidatorKeys();

                if ($compositionValidatorKeys === []) {
                    return [];
                }

                return [
                    '    foreach (' . RenderHelper::varExportArray($compositionValidatorKeys)
                        . ' as $validatorIndex) {',
                    '        foreach ($this->_compositionEvaluations[$validatorIndex] ?? [] as $slot) {',
                    '            if ($slot === null) {',
                    '                continue;',
                    '            }',
                    '            if ($slot === true) {',
                    '                return array_keys($this->_rawModelDataInput);',
                    '            }',
                    '            if (is_object($slot)) {',
                    '                foreach ($slot->_getEvaluatedProperties() as $branchPropertyName) {',
                    '                    $evaluated[$branchPropertyName] = true;',
                    '                }',
                    '                continue;',
                    '            }',
                    '            foreach ($slot as $branchPropertyName) {',
                    '                $evaluated[$branchPropertyName] = true;',
                    '            }',
                    '        }',
                    '    }',
                ];
            }

            private function declaresInternalProperty(string $propertyName): bool
            {
                foreach ($this->nestedSchema->getProperties() as $property) {
                    if ($property->isInternal() && $property->getName() === $propertyName) {
                        return true;
                    }
                }

                return false;
            }
        };
    }

    /**
     * Returns true when unevaluatedProperties or unevaluatedItems is evaluated by this schema's own
     * generated class: declared by the schema itself, by one of its properties or by a branch of
     * one of its compositions, meaning composition validators on this schema must emit the
     * _compositionEvaluations cache.
     *
     * A nested schema (the class of an object property, of an object element of an array or of an
     * object-typed branch) is not searched: it is processed by this post processor on its own and
     * activates its own tracking if the keyword is reachable from it. Searching the nested schemas
     * as well was rejected: a keyword deep inside a nested class activated the tracking of every
     * enclosing class, which no unevaluated keyword of the enclosing classes reads.
     */
    private function needsActivation(Schema $schema): bool
    {
        $json = $schema->getJsonSchema()->getJson();

        if (array_key_exists('unevaluatedProperties', $json) || array_key_exists('unevaluatedItems', $json)) {
            return true;
        }

        if ($this->compositionValidatorsNeedActivation($schema->getBaseValidators())) {
            return true;
        }

        // Check each array property: its own JSON and any composition sitting directly on it. Array
        // properties never carry a nested schema — their unevaluatedItems lives in the property's
        // own JSON or in a composition branch on the property (e.g.
        // {tags: {type: array, allOf: [{unevaluatedItems: {schema}}]}}), so both must be checked.
        // The same holds for the arrays nested in those properties (the items of an array which is
        // an item of another array, ...): this class validates them.
        foreach ($this->arrayPropertiesOf($schema) as $arrayProperty) {
            $propertyJson = $arrayProperty->getJsonSchema()->getJson();

            if (array_key_exists('unevaluatedItems', $propertyJson)) {
                return true;
            }

            if ($this->compositionValidatorsNeedActivation($arrayProperty->getOrderedValidators())) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when any composition validator in the given list carries a branch that declares an
     * unevaluated keyword — either in the branch-level JSON or in a further composition nested
     * inside the branch's own JSON. Shared by the schema-level (base validators) and
     * property-level checks.
     *
     * An object-typed branch always gets its own nested `Schema` (routed through
     * `processSchema()`), which detects the keywords nested inside it itself (see
     * `needsActivation()`). An array-typed branch never gets one, so a branch shaped like
     * `{oneOf: [{unevaluatedItems: ...}]}` — a composition nested directly inside another branch,
     * with no intervening object type — belongs to this schema's class. Recursing through the
     * branch's wrapped property's own validators mirrors how `activateValidatorsInBranch()`
     * already walks this exact structure for the activation step itself. Without this, the
     * branch's own nested validator still renders (schema processing is not gated by this
     * detection), but the class it renders into never receives `CompositionEvaluationTrait` or
     * the `_evaluatedItemIndices` field the rendered code calls into — a fatal
     * `Error: Call to undefined method`, not a silent gap.
     *
     * @param iterable<mixed> $validators
     */
    private function compositionValidatorsNeedActivation(iterable $validators): bool
    {
        foreach ($validators as $validator) {
            if (!$validator instanceof AbstractComposedPropertyValidator) {
                continue;
            }

            foreach ($validator->getComposedProperties() as $composedProperty) {
                $branchJson = $composedProperty->getBranchSchema()->getJson();

                if (
                    array_key_exists('unevaluatedProperties', $branchJson)
                    || array_key_exists('unevaluatedItems', $branchJson)
                ) {
                    return true;
                }

                if (
                    $composedProperty->getNestedSchema() === null
                    && $this->compositionValidatorsNeedActivation(
                        $composedProperty->getWrappedProperty()->getOrderedValidators(),
                    )
                ) {
                    return true;
                }
            }
        }

        return false;
    }
}
