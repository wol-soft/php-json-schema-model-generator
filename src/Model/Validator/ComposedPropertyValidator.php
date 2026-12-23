<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Utils\RenderHelper;

class ComposedPropertyValidator extends AbstractComposedPropertyValidator
{
    public function __construct(
        GeneratorConfiguration $generatorConfiguration,
        PropertyInterface $property,
        array $composedProperties,
        string $compositionProcessor,
        string $exceptionClass,
        array $validatorVariables,
    ) {
        $schema = $validatorVariables['schema'];

        $this->initModifiedValuesMethod($schema, $property);
        $this->isResolved = true;

        parent::__construct(
            $generatorConfiguration,
            $property,
            DIRECTORY_SEPARATOR . 'Validator' . DIRECTORY_SEPARATOR . 'ComposedItem.phptpl',
            array_merge($validatorVariables, [
                // Set by getCheck(), see getProvidedPropertyCheck().
                'providedPropertyCheck' => '',
                'modifiedValuesMethod' => $this->modifiedValuesMethod,
                // Set by getCheck(), see getFilterSourceMap() and setupMergedBranchPropertyHelpers().
                'filterSourceMap' => '',
                'mergedBranchProperties' => [],
                // Rendered as its own template and embedded via viewHelper.indent() instead of being inlined
                // directly: the shared per-composition-element validation body sits at a different real nesting
                // depth depending on whether isMutableBaseValidator holds (it wraps the body in an extra
                // "} else {" for its cache-check) - one literal indentation can't be correct for both, so the
                // body is written once, at its own canonical depth, and the two call sites in ComposedItem.phptpl
                // each indent the rendered result to their own real depth. Rendered once per composition
                // property, so it must be a closure invoked from inside the {% foreach %} loop rather than a
                // value precomputed here.
                // The template hands over the schema whose class renders the composition (see setScope()): the
                // branches add the methods of their validators to it. The schema the validator was created for
                // was rejected: the composition of a definition of another file is created for the schema of that
                // file, the methods of its branches ended up in a class which never calls them. Reading the scope
                // of the validator in here was rejected as well: the closure is bound to the validator which
                // created it, the validator which is rendered may be a clone of it (see withProperty()).
                'renderComposedItemBody' => function (
                    Schema $renderingSchema,
                    $compositionProperty,
                    $isMutableBaseValidator,
                    $hasModifiedValuesMethod,
                    $modifiedValuesMethod,
                    $postPropose,
                    $filterSourceMap,
                    $mergedBranchProperties,
                ) use ($generatorConfiguration): string {
                    return $this->getRenderer()->renderTemplate(
                        DIRECTORY_SEPARATOR . 'Validator' . DIRECTORY_SEPARATOR . 'ComposedItemBody.phptpl',
                        [
                            'compositionProperty' => $compositionProperty,
                            'schema' => $renderingSchema,
                            'generatorConfiguration' => $generatorConfiguration,
                            'viewHelper' => new RenderHelper($generatorConfiguration),
                            'isMutableBaseValidator' => $isMutableBaseValidator,
                            'hasModifiedValuesMethod' => $hasModifiedValuesMethod,
                            'modifiedValuesMethod' => $modifiedValuesMethod,
                            'postPropose' => $postPropose,
                            'filterSourceMap' => $filterSourceMap,
                            'mergedBranchProperties' => $mergedBranchProperties,
                        ],
                    );
                },
            ]),
            $exceptionClass,
            ['&$succeededCompositionElements', '&$compositionErrorCollection'],
            $schema,
        );

        $this->compositionProcessor = $compositionProcessor;
        $this->composedProperties = $composedProperties;
    }

    /**
     * Registers the helper method that propagates filter-transformed values from nested
     * composition objects back to the merged model, but only when at least one composition
     * branch has a nested schema with declared properties (the only case where the method
     * would ever produce non-empty results).
     */
    public function getCheck(): string
    {
        // Make this validator instance available to the template so the unevaluatedProperties
        // tracking guards (hasEvaluationTrackingEnabled, isNotComposition) can be evaluated.
        $this->templateValues['compositionValidator'] = $this;
        $this->templateValues['evaluationGuard'] = $this->buildEvaluationGuard();
        $this->templateValues['providedPropertyCheck'] = $this->getProvidedPropertyCheck();
        // Exactly one branch has a nested schema, see SchemaProcessor::createMergedProperty(). Resolved by the
        // factories after the validator is created, so it can't be decided in the constructor.
        $this->templateValues['mergedPropertyIsBranch'] =
            ($this->templateValues['mergedProperty'] ?? null) instanceof CompositionPropertyDecorator;

        $filteredKeyMap = $this->getBranchFilteredKeyMap();

        $this->setupBranchDefaultHelpers($filteredKeyMap, $this->setupFilterSourceTemplateValues());

        $this->templateValues['publishesFilteredValues'] = $filteredKeyMap !== [];
        $this->templateValues['filteredKeyLookup'] = $this->createFilteredKeyLookup($filteredKeyMap);
        $this->templateValues['mergedBranchProperties'] = $this->setupMergedBranchPropertyHelpers($filteredKeyMap);

        return parent::getCheck();
    }

    /**
     * The check whether the validated value is provided, rendered in front of a composition which denies a provided
     * value (a `not`, a `false` branch): an absent optional property isn't validated, the presence of its key decides
     * (an explicitly provided null is a value). Empty for a value which is always provided: a required property, the
     * object of a class (the composition of a schema, also the one of a definition transferred to a class, see
     * SchemaProcessor::transferComposedPropertiesToSchema()) and a value without a name of its own (an additional
     * property, a property matching a pattern, an item: they are created as required).
     *
     * Decided when the composition is rendered, for the property the validator is bound to. Deciding it when the
     * composition was built was rejected: a composition transferred to a class is bound to the class afterwards (see
     * withProperty()), the class looked up a key named like the referencing property inside the object, took the object
     * for absent and skipped the denial. Checking the key inside each false branch was rejected as well: the branches
     * are shared by the validator and its copies, a branch can't tell which property it is rendered for.
     */
    private function getProvidedPropertyCheck(): string
    {
        $deniesAProvidedValue = $this->isNotComposition() || array_filter(
            $this->composedProperties,
            static fn(CompositionPropertyDecorator $branch): bool => $branch->isAlwaysFalseBranch(),
        ) !== [];

        if (!$deniesAProvidedValue || $this->property instanceof BaseProperty || $this->property->isRequired()) {
            return '';
        }

        return 'array_key_exists(' . RenderHelper::exportScalar($this->property->getName()) . ', $modelData)';
    }

    /**
     * Whether a branch of the composition is skipped as long as the composition doesn't reject the value: a plain
     * condition denies it (see getDenialCondition()) or the state of the branch is known (see keepsBranchState())
     */
    public function deniesBranches(): bool
    {
        foreach ($this->composedProperties as $compositionProperty) {
            if (
                $this->keepsBranchState($compositionProperty)
                || $this->getDenialCondition($compositionProperty) !== ''
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a mutable model remembers if the branch accepted its data: an update of properties which don't affect the
     * branch is answered from the state.
     *
     * A branch which declares an object of a merged branch property (see addMergedBranchProperty()) is evaluated on
     * each update: the merged object is built from the values the objects of all successful branches produced, and a
     * branch answered from the state produces none, so the filtered values and defaults of its object were dropped
     * whenever an update evaluated another declaring branch only. Sharing the affected properties among the branches
     * declaring the same merged property was rejected: the branches would have to share their dependency on added keys
     * and on undeclared values as well, and the sharing would have to follow every chain of branches linked by merged
     * properties, a single missed link dropped the values again.
     */
    public function keepsBranchState(CompositionPropertyDecorator $branch): bool
    {
        return ($this->templateValues['isBaseValidator'] ?? false)
            && !$this->generatorConfiguration->isImmutable()
            && !$branch->dependsOnUndeclaredValues()
            && !$this->declaresMergedBranchProperty($branch);
    }

    /**
     * A condition which is only fulfilled by a value the branch rejects, without any side effect and without creating
     * an exception. Empty if there is none, or if the evaluation of the branch has to leave a trace:
     *
     * - each branch of an allOf has to match, there is no valid value which is denied by one of them
     * - the evaluated properties and items, the filtered values and the filtered items are collected for each branch
     */
    public function getDenialCondition(CompositionPropertyDecorator $branch): string
    {
        if (
            $this->isAllOf()
            || $this->hasEvaluationTrackingEnabled()
            || $this->tracksEvaluatedItems()
            || $this->hasItemFilteringBranches()
            || $this->getBranchFilteredKeyMap() !== []
        ) {
            return '';
        }

        return (new BranchDenial($this->generatorConfiguration))->getCondition($branch);
    }

    /**
     * Initialize all variables which are required to execute a composed property validator.
     */
    public function getValidatorSetUp(): string
    {
        $setUp = ['$succeededCompositionElements = 0;', '$compositionErrorCollection = [];'];

        if ($this->deniesBranches()) {
            $setUp[] = '$deniedBranches = [];';
        }

        if ($this->getBranchFilteredKeyMap() !== []) {
            // The published values and the components which were evaluated (not answered from the state of the
            // previous evaluation) by this validation.
            $setUp[] = '$publishedValues = null;';
            $setUp[] = '$evaluatedComponents = [];';

            // The producing filters of the published values, see getFilterSourceMap().
            if ($this->getFilterSourceMap() !== []) {
                $setUp[] = '$publishedSources = [];';
            }
        }

        return implode("\n", $setUp);
    }

    protected function getBranchExceptionsExpression(): string
    {
        return '$compositionErrorCollection';
    }

    /**
     * Create a subset of this validator containing only the composition branches at the
     * given indices. Used by FilterProcessor to split an allOf validator whose branches
     * span both input-space and output-space around a transforming filter.
     *
     * @param int[]  $branchIndices Branch indices (0-based) to retain.
     * @param string $methodSuffix  Appended to the extracted method name to keep
     *                              the subset validators distinct in the generated class.
     *
     * @return self
     */
    public function createSubsetValidator(array $branchIndices, string $methodSuffix): self
    {
        $filteredProperties = array_values(
            array_intersect_key($this->composedProperties, array_flip($branchIndices)),
        );
        $availableAmount = count($filteredProperties);

        $subsetValidator = clone $this;

        // Give the subset validator a unique extracted method name so it generates
        // its own method in the target class instead of colliding with the original.
        $subsetValidator->deriveExtractedMethod($methodSuffix);

        // Regenerate the modifiedValuesMethod name so the subset validator's helper
        // method is distinct from the original's.
        $subsetValidator->modifiedValuesMethod = $this->modifiedValuesMethod . $methodSuffix;

        $subsetValidator->composedProperties = $filteredProperties;
        $subsetValidator->templateValues = array_merge($this->templateValues, [
            'compositionProperties' => $filteredProperties,
            'availableAmount'       => $availableAmount,
            'composedValueValidation' => "\$succeededCompositionElements === $availableAmount",
            'mergedProperty'        => null,
            'modifiedValuesMethod'  => $subsetValidator->modifiedValuesMethod,
        ]);

        return $subsetValidator;
    }

    /**
     * Creates a copy of the validator and strips all nested composition validations from the composed properties.
     * See usage in BaseProcessor for more details why the nested validators can be filtered out.
     *
     * @return $this
     */
    public function withoutNestedCompositionValidation(): self
    {
        $validator = clone $this;

        // Only a branch with a nested schema has a class which validates the nested composition. A branch which is a
        // reference to a definition without a type (a definition consisting of a composition) has none, its nested
        // composition is validated nowhere else. Stripping the composition of every branch was rejected: each object
        // which violates the composition of such a definition was accepted.
        /** @var CompositionPropertyDecorator $composedProperty */
        foreach ($validator->composedProperties as $composedProperty) {
            $composedProperty->onResolve(static function () use ($composedProperty): void {
                if ($composedProperty->getNestedSchema() === null) {
                    return;
                }

                $composedProperty->filterValidators(
                    static fn(Validator $validator): bool =>
                        !is_a($validator->getValidator(), AbstractComposedPropertyValidator::class),
                );
            });
        }

        return $validator;
    }
}
