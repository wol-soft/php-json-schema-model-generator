<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Composition;

use PHPModelGenerator\Exception\Generic\DeniedPropertyException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\ConditionalPropertyValidator;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\BranchTypeConflictChecker;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\BranchTypeInheritance;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\CompositionTypeTransfer;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\PropertyProcessor\Filter\CompositionCompatibilityChecker;
use PHPModelGenerator\PropertyProcessor\NumberRetyper;
use PHPModelGenerator\PropertyProcessor\PropertyFactory;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\ArrayItemFilterScope;
use PHPModelGenerator\Utils\RenderHelper;

class IfValidatorFactory
    extends AbstractCompositionValidatorFactory
    implements ComposedPropertiesValidatorFactoryInterface
{
    /**
     * @throws SchemaException
     */
    public function modify(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        if (!isset($propertySchema->getJson()[$this->key]) || $this->shouldSkip($property, $propertySchema)) {
            return;
        }

        $this->assertSingleBranchSchemasAreWellFormed($property, $propertySchema, ['if', 'then', 'else']);
        $this->assertNoCompositionCycle($schemaProcessor, $schema, $property, $propertySchema);

        $json = $propertySchema->getJson();

        // resolveBooleanBranches() validates the `else` of the condition `false` as the `then` of a condition which
        // always holds: the branch is located at the `else` of the schema all the same.
        $sourceKeywords = ($json['if'] ?? null) === false ? ['then' => 'else'] : [];

        $json = $this->resolveBooleanBranches($json, $property, $schemaProcessor);

        if ($json === null) {
            return;
        }

        // An `if` without an effective then/else can't change the validation result, but the items and properties it
        // evaluates still count for an enclosing unevaluatedItems/unevaluatedProperties when the condition matches.
        // Rejecting the schema with a SchemaException was rejected: the schema is valid. Dropping the conditional
        // was rejected as well: the evaluated items and properties would be lost, a valid instance would be
        // rejected as having unevaluated items.
        if (!isset($json['then']) && !isset($json['else'])) {
            $schemaProcessor->getGeneratorConfiguration()->getLogger()->warning(
                "'if' for property '{property}' has no effective 'then' or 'else' branch: it doesn't change the"
                    . ' validation result and only credits the items or properties it evaluates to an enclosing'
                    . ' unevaluatedItems or unevaluatedProperties',
                ['property' => $property->getName()],
            );
        }

        // Inherit the parent type into if/then/else sub-schemas before the filter check so
        // that sub-schemas that inherit 'object' are correctly recognised as object-typed.
        // Object-typed sub-schemas create nested schemas whose properties are processed
        // independently and are not subject to ComposedItem $value reset.
        [$propertySchema] = (new BranchTypeInheritance($schemaProcessor, $schema, $this->key))
            ->inherit($propertySchema->withJson($json));
        $json = $propertySchema->getJson();

        // Check for filter keywords in if/then/else sub-schemas after type inheritance.
        // TODO: filters inside if/then/else sub-schemas cannot be correctly applied
        // (ComposedItem.phptpl resets $value to $originalModelData after each branch).
        // Proper per-branch filter chaining is deferred to a follow-up topic.
        foreach (['if', 'then', 'else'] as $keyword) {
            if (
                isset($json[$keyword])
                && is_array($json[$keyword])
                && CompositionCompatibilityChecker::branchContainsFilter($json[$keyword])
            ) {
                throw new SchemaException(
                    sprintf(
                        "A filter keyword inside the '%s' sub-schema of an 'if/then/else' composition is not"
                            . " supported for property '%s' in file %s",
                        $keyword,
                        $property->getName(),
                        $property->getJsonSchema()->getFile(),
                    ),
                    $property->getJsonSchema(),
                );
            }
        }

        $propertyFactory = new PropertyFactory();

        $onlyForDefinedValues = !($property instanceof BaseProperty)
            && (!$property->isRequired()
                && $schemaProcessor->getGeneratorConfiguration()->isImplicitNullAllowed());

        /** @var array<string, CompositionPropertyDecorator|null> $properties */
        $properties = [];

        foreach (['if', 'then', 'else'] as $keyword) {
            if (!isset($json[$keyword])) {
                $properties[$keyword] = null;
                continue;
            }

            $sourceKeyword = $sourceKeywords[$keyword] ?? $keyword;

            if ($json[$keyword] === false) {
                $properties[$keyword] = $this->createAlwaysFailingBranchProperty(
                    $schemaProcessor,
                    $schema,
                    $property,
                    $propertySchema,
                    $sourceKeyword,
                );
                continue;
            }

            // The sub-schemas validate the very value of their owner, so they assert an object if the owner does.
            $compositionSchema = $propertySchema
                ->navigate($keyword)
                ->withPointer($propertySchema->getPointer() . "/$sourceKeyword")
                ->withObjectAssertedByContext($propertySchema->assertsObject());

            $compositionProperty = new CompositionPropertyDecorator(
                $property->getName(),
                $compositionSchema,
                $propertyFactory->create(
                    $schemaProcessor,
                    $schema,
                    $this->getBranchPropertyName($property),
                    $compositionSchema,
                    $property->isRequired(),
                ),
                $schemaProcessor->getGeneratorConfiguration()->getBuiltDraft($compositionSchema),
                $schema->getSchemaDictionary()->getReferencedSchemaChain($compositionSchema, $schemaProcessor),
            );

            // The InstanceOfValidator-for-empty-object exclusion for this branch is handled by
            // CompositionPropertyDecorator::getOrderedValidators() at render time — see that
            // method's docblock for why it must not be a destructive, schema-processing-time
            // filterValidators() call, and for why a branch's own nested composition/conditional
            // validator is deliberately never excluded there.

            $properties[$keyword] = $compositionProperty;
        }

        // The condition only selects the branch: the filters of its items run inside the condition and never
        // transform the stored value, unlike the filters of the items of the then and else branches.
        if ($properties['if'] !== null) {
            ArrayItemFilterScope::assertNoItemFilterInValidationOnlyBranch(
                $properties['if'],
                $property,
                "the 'if' condition of an 'if/then/else' composition",
            );
        }

        $this->applyIfThenElseTypeSemantics($schemaProcessor, $property, $properties);

        $conditionalSchemas = array_values(array_filter($properties));
        $resolvedConditionalSchemas = 0;
        foreach ($conditionalSchemas as $conditionalSchema) {
            $conditionalSchema->onResolve(function () use (
                &$resolvedConditionalSchemas,
                $conditionalSchemas,
                $schemaProcessor,
                $schema,
                $property,
            ): void {
                if (++$resolvedConditionalSchemas === count($conditionalSchemas)) {
                    (new NumberRetyper($schemaProcessor))->retypeForIntegerSchemas($property, $conditionalSchemas);
                }
            });
        }

        $property->addValidator(
            (new ConditionalPropertyValidator(
                $schemaProcessor->getGeneratorConfiguration(),
                $property,
                array_values(array_filter($properties)),
                array_values(array_filter([$properties['then'], $properties['else']])),
                [
                    'ifProperty' => $properties['if'],
                    'thenProperty' => $properties['then'],
                    'elseProperty' => $properties['else'],
                    'schema' => $schema,
                    'generatorConfiguration' => $schemaProcessor->getGeneratorConfiguration(),
                    'viewHelper' => new RenderHelper($schemaProcessor->getGeneratorConfiguration()),
                    'onlyForDefinedValues' => $onlyForDefinedValues,
                ],
            ))->withJsonPointer($propertySchema->getPointer() . '/if'),
            100,
        );
    }

    /**
     * Create a composition branch that always fails, used for boolean `false` if/then/else branches.
     *
     * Unlike the allOf/anyOf/oneOf false-branch (which uses array_key_exists to guard absent
     * optional properties), here the outer ConditionalComposedItem template's onlyForDefinedValues
     * guard already prevents the entire conditional from running for absent properties. So the
     * branch itself just needs to always throw regardless of the value. The denial is located at
     * the `false` of $keyword, as the branch has no keyword which could reject the value.
     */
    private function createAlwaysFailingBranchProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
        string $keyword,
    ): CompositionPropertyDecorator {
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

        $branchProperty->markAsAlwaysFalseBranch();

        // The InstanceOfValidator-for-empty-object exclusion for this branch is handled by
        // CompositionPropertyDecorator::getOrderedValidators() at render time.
        $branchPointer = $propertySchema->getPointer() . "/$keyword";

        $branchProperty->onResolve(function () use ($branchProperty, $branchPointer): void {
            $branchProperty->addValidator(
                (new PropertyValidator(
                    $branchProperty,
                    'true',
                    DeniedPropertyException::class,
                ))->withJsonPointer($branchPointer),
            );
        });

        return $branchProperty;
    }

    /**
     * Resolve boolean `if`/`then`/`else` branches into concrete schema arrays or return-null signals.
     *
     * Returns null when the entire if/then/else imposes no constraint and modify() should return
     * early. Returns the (possibly rewritten) $json array otherwise. Always-false branches are left
     * as boolean false values in the returned array so the foreach loop in modify() can handle them.
     */
    private function resolveBooleanBranches(
        array $json,
        PropertyInterface $property,
        SchemaProcessor $schemaProcessor,
    ): ?array {
        if (is_bool($json['if'])) {
            if ($json['if'] === false) {
                if (!isset($json['else'])) {
                    if (isset($json['then'])) {
                        $schemaProcessor->getGeneratorConfiguration()->getLogger()->warning(
                            "if: false for property '{property}' — then branch will never apply"
                                . " (condition never matches); no constraint generated",
                            ['property' => $property->getName()],
                        );
                    }
                    return null;
                }

                if ($json['else'] === true) {
                    return null;
                }

                if ($json['else'] === false) {
                    $this->warnIfAlwaysFalse(
                        $schemaProcessor,
                        $property,
                        'if: false with else: false means the composition is always unsatisfiable',
                    );
                    // Rewrite as if: {} (always passes), then: false (always fails).
                    // The false then-branch is handled in the foreach loop below.
                    $json['if'] = [];
                    $json['then'] = false;
                    unset($json['else']);
                    return $json;
                }

                // Rewrite if: false, else: X as if: {}, then: X.
                // An empty if schema always passes so then always applies.
                // The ConditionalException will say "Condition: Valid" which is accurate
                // for if: {} but won't mention "else"; the message still correctly names
                // the failing branch constraint.
                $json['if'] = [];
                $json['then'] = $json['else'];
                unset($json['else']);

                return $json;
            }

            if (!isset($json['then'])) {
                if (isset($json['else'])) {
                    $schemaProcessor->getGeneratorConfiguration()->getLogger()->warning(
                        "if: true for property '{property}' — else branch will never apply"
                            . " (condition always matches); no constraint generated",
                        ['property' => $property->getName()],
                    );
                }
                return null;
            }

            if ($json['then'] === true) {
                return null;
            }

            if ($json['then'] === false) {
                $this->warnIfAlwaysFalse(
                    $schemaProcessor,
                    $property,
                    'if: true with then: false means the composition is always unsatisfiable',
                );
            }

            // Rewrite if: true, then: Y as if: {}, then: Y (removing else — it never applies).
            // If then is false the false-branch is handled in the foreach loop below.
            $json['if'] = [];
            unset($json['else']);

            return $json;
        }

        // A false then/else branch only rejects the values entering it (e.g. if: {required: [kind]}, then: false
        // denies kind) and is left in place for the always-failing branch. Rejecting the schema as unsatisfiable was
        // wrong: the values the branch doesn't apply to are valid. Only both branches false reject every value.
        if (($json['then'] ?? null) === false && ($json['else'] ?? null) === false) {
            $this->warnIfAlwaysFalse(
                $schemaProcessor,
                $property,
                'then: false with else: false means the composition is always unsatisfiable',
            );
        }

        foreach (['then', 'else'] as $keyword) {
            if (($json[$keyword] ?? null) === true) {
                unset($json[$keyword]);
            }
        }

        return $json;
    }

    /**
     * The type handling of the then and else branches, once every existing one of them is resolved:
     *
     * - The `type` of each branch is checked against the type declared on the property, see
     *   BranchTypeConflictChecker::assertConditionalSatisfiable(). This applies to a lone then or else branch and to
     *   the branches of an object-level if/then/else as well, as the check reads the `type` keywords.
     * - Without a declared type the property is widened to the union of the then and else types (anyOf-like
     *   semantics). An absent branch accepts any value when it is selected, so the type can't be narrowed without
     *   both branches. Object-level branches create nested schemas whose type merging is owned by PropertyMerger.
     *
     * The parent type is captured at call time (before branch resolution) to avoid reading a
     * value that may have been mutated by concurrent onResolve side-effects.
     *
     * @param array<string, CompositionPropertyDecorator|null> $properties
     *
     * @throws SchemaException
     */
    private function applyIfThenElseTypeSemantics(
        SchemaProcessor $schemaProcessor,
        PropertyInterface $property,
        array $properties,
    ): void {
        $thenProperty = $properties['then'];
        $elseProperty = $properties['else'];
        $branches = array_filter([$thenProperty, $elseProperty]);

        if ($branches === []) {
            return;
        }

        // Capture before any branch-resolution callback can mutate the parent type.
        $originalParentType = $property->getType(true);

        $resolvedBranches = 0;
        $onBranchesResolved = function () use (
            &$resolvedBranches,
            $schemaProcessor,
            $property,
            $branches,
            $thenProperty,
            $elseProperty,
            $originalParentType,
        ): void {
            if (++$resolvedBranches < count($branches)) {
                return;
            }

            (new BranchTypeConflictChecker($schemaProcessor->getGeneratorConfiguration()))
                ->assertConditionalSatisfiable($property, $thenProperty, $elseProperty);

            if (
                $originalParentType !== null
                || $thenProperty === null
                || $elseProperty === null
                || $thenProperty->getNestedSchema() !== null
                || $elseProperty->getNestedSchema() !== null
            ) {
                return;
            }

            (new CompositionTypeTransfer())->transfer($property, [$thenProperty, $elseProperty], false);
        };

        foreach ($branches as $branch) {
            $branch->onResolve($onBranchesResolved);
        }
    }
}
