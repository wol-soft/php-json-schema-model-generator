<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Model\GeneratorConfiguration;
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
            array_merge(['providedPropertyCheck' => ''], $validatorVariables, [
                'modifiedValuesMethod' => $this->modifiedValuesMethod,
                // Set by getCheck(), see getFilterSourceMap().
                'filterSourceMap' => '',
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
        $this->templateValues['typeGuard'] = $this->buildTypeGuard();

        $filteredKeyMap = $this->getBranchFilteredKeyMap();

        $this->setupBranchDefaultHelpers($filteredKeyMap, $this->setupFilterSourceTemplateValues());

        $this->templateValues['publishesFilteredValues'] = $filteredKeyMap !== [];
        $this->templateValues['filteredKeyLookup'] = $this->createFilteredKeyLookup($filteredKeyMap);

        return parent::getCheck();
    }

    /**
     * Initialize all variables which are required to execute a composed property validator.
     */
    public function getValidatorSetUp(): string
    {
        $setUp = ['$succeededCompositionElements = 0;', '$compositionErrorCollection = [];'];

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
        $subsetValidator->renameExtractedMethod($this->getExtractedMethodName() . $methodSuffix);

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

        // A branch of a class-root composition (the only case reaching this method - see the
        // caller) can never carry its own nested composed/conditional validator while also
        // lacking a nested schema: the class-root property is always forced to "type": "object"
        // (PropertyFactory::createBaseProperty()), so AbstractCompositionValidatorFactory::
        // BranchTypeInheritance injects that "object" type into every untyped branch, routing it
        // through PropertyFactory::createObjectProperty() into its own generated class - where a
        // branch with a nested schema is never given a composed validator of its own in the first
        // place (its composition is processed entirely inside that nested class instead). A branch
        // that instead declares its own explicit non-object type to escape this inheritance is
        // rejected outright by transferComposedPropertiesToSchema()'s "No nested schema for
        // composed property" check before generation ever completes. So the strip below always
        // targets a branch with a nested schema, and unconditionally removing its (never
        // co-occurring) composed validator is safe.
        /** @var CompositionPropertyDecorator $composedProperty */
        foreach ($validator->composedProperties as $composedProperty) {
            $composedProperty->onResolve(static function () use ($composedProperty): void {
                $composedProperty->filterValidators(
                    static fn(Validator $validator): bool =>
                        !is_a($validator->getValidator(), AbstractComposedPropertyValidator::class),
                );
            });
        }

        return $validator;
    }
}
