<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Composition;

use Closure;
use PHPModelGenerator\Draft\Draft;
use PHPModelGenerator\Draft\Producer\ExclusiveProducer;
use PHPModelGenerator\Exception\Generic\DeniedPropertyException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\Factory\AbstractValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\BranchTypeConflictChecker;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\CompositionTypeTransfer;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\ClearTypeHintDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\CompositionTypeHintDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\TypeHintDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\TypeNamesTypeHintDecorator;
use PHPModelGenerator\PropertyProcessor\Filter\CompositionCompatibilityChecker;
use PHPModelGenerator\PropertyProcessor\NumberRetyper;
use PHPModelGenerator\PropertyProcessor\PropertyFactory;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\BranchNameResolver;

abstract class AbstractCompositionValidatorFactory extends AbstractValidatorFactory
{
    /**
     * Keywords that constrain validation but are registered on a Type via addModifier() rather
     * than addValidator() (TypeCheckModifier for 'type', ConstModifier for 'const' - see
     * Draft_07::getDefinition()), so Draft::getTypesForKeyword() cannot see them: Type::$modifiers
     * only exposes addValidator() entries as keyword => factory pairs; addModifier() entries are
     * appended with plain numeric keys. Without this list, isVacuousSchema() would incorrectly
     * treat a schema containing only e.g. {"const": "foo"} as vacuous.
     */
    private const array MODIFIER_ONLY_VALIDATION_KEYWORDS = ['type', 'const'];

    /**
     * Derives the type of $property from its allOf / anyOf / oneOf branches once every branch is resolved. The order is
     * fixed: the type conflicts are checked against the type the property declares before the transfer replaces it,
     * and a number is retyped once the transfer narrowed it to int or int | float (the retyping reads the narrowed
     * type).
     *
     * @param CompositionPropertyDecorator[] $compositionProperties
     *
     * @throws SchemaException when the branch types make the schema unsatisfiable
     */
    protected function resolveBranchTypes(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        array $compositionProperties,
    ): void {
        (new BranchTypeConflictChecker($schemaProcessor->getGeneratorConfiguration()))
            ->assertSatisfiable($property, $compositionProperties, $this->key);
        (new CompositionTypeTransfer())->transfer($property, $compositionProperties, $this->key === 'allOf');
        (new NumberRetyper($schemaProcessor))->retypeForNarrowedType($property);
    }

    /**
     * The name handed to the property factory for the branches of a composition. The class name
     * generation derives the class name of a branch which has no explicit name (title, $id, ...)
     * from it.
     *
     * The root property of a schema is named like the class of the schema. Passing that name on
     * would make the name of a branch class contain the name of its parent class, and the branch
     * classes nested one level deeper would again contain the name of the branch class: the length
     * of the class names (and file names) would grow with every level of nesting until the file name
     * exceeds the limit of the file system. Renaming the root property was rejected: its name is
     * part of the exception messages of the object level validators. Only the name used for the
     * branches is therefore replaced; the composition and the exception messages keep the name of
     * the root property.
     *
     * The replacement is the key of the property or definition the schema lives in, taken from the
     * JSON pointer (see BranchNameResolver), so the branches of a nested object are named like the
     * branches of a composition declared directly on that property. Using a fixed name for every
     * branch was rejected: it discards the property name which makes the class names readable.
     * A property inside of a schema keeps its own name, the length of a property name is bounded
     * by the schema.
     */
    protected function getBranchPropertyName(PropertyInterface $property): string
    {
        return $property instanceof BaseProperty
            ? BranchNameResolver::resolve($property->getJsonSchema()->getPointer())
            : $property->getName();
    }

    /**
     * Emit a generation-time warning for always-unsatisfiable composition schemas.
     */
    protected function warnIfAlwaysFalse(
        SchemaProcessor $schemaProcessor,
        PropertyInterface $property,
        string $reason,
    ): void {
        $schemaProcessor->getGeneratorConfiguration()->getLogger()->warning(
            "Always-unsatisfiable schema for property '{property}': {reason}",
            ['property' => $property->getName(), 'reason' => $reason],
        );
    }

    /**
     * Reject a composition keyword whose value is not a list of branch schemas before anything
     * downstream indexes into it.
     *
     * Both defects are otherwise only noticed as a raw PHP error deep inside the pipeline, which
     * the "reject invalid schemas at generation time" contract rules out:
     *
     * - a keyword given as a JSON object rather than an array (`{"allOf": {"first": {...}}}`)
     *   yields string branch keys, and every branch-numbering site computes `$index + 1` on them
     *   ("Unsupported operand types: string + int");
     * - a branch that is not a schema at all (`{"allOf": ["notASchema"]}`) is indexed into as an
     *   array by the branch processing that follows, and a branch given as a JSON array rather
     *   than an object (`{"allOf": [[1, 2]]}`) yields integer keyword names there.
     *
     * Only the list-shaped keywords (allOf/anyOf/oneOf) call this. `not` and `if`/`then`/`else`
     * take a single branch schema rather than an array, so neither defect applies to them.
     *
     * @throws SchemaException
     */
    protected function assertCompositionBranchesAreWellFormed(
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        $branches = $propertySchema->getJson()[$this->key];

        if (!is_array($branches) || !array_is_list($branches)) {
            throw new SchemaException(
                sprintf(
                    "Composition keyword '%s' for property '%s' in file %s must be a list of branch schemas",
                    $this->key,
                    $property->getName(),
                    $property->getJsonSchema()->getFile(),
                ),
                $property->getJsonSchema(),
            );
        }

        foreach ($branches as $index => $branch) {
            if (!$this->isBooleanOrSchemaObject($branch)) {
                throw new SchemaException(
                    sprintf(
                        "Branch #%d of composition keyword '%s' for property '%s' in file %s must be a schema"
                            . ' or a boolean, got %s',
                        $index + 1,
                        $this->key,
                        $property->getName(),
                        $property->getJsonSchema()->getFile(),
                        gettype($branch),
                    ),
                    $property->getJsonSchema(),
                );
            }
        }
    }

    /**
     * Reject a composition which leads back to the schema it composes without descending into the value: the schema
     * requires itself for the very same value and the generated validation never terminates. Every composition
     * validates all of its branches, so the cycle is rejected for any composition keyword (also for the branch of a
     * not or an if/then/else) and for any chain of references and compositions, not only for a direct self reference.
     *
     * The walk starts at the schema of the composed property and covers all composition keywords of it, the first
     * composition factory which processes the property reports the cycle.
     *
     * @throws SchemaException
     */
    protected function assertNoCompositionCycle(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        $cycle = $schemaProcessor->getCompositionCycleDetector()
            ->findCycle($propertySchema, $schema->getSchemaDictionary());

        if ($cycle === []) {
            return;
        }

        throw new SchemaException(
            sprintf(
                "Composition of property '%s' in file %s references itself without descending into the value: %s",
                $property->getName(),
                $propertySchema->getFile(),
                implode(' -> ', array_map(static fn(string $location): string => "'$location'", $cycle)),
            ),
            $propertySchema,
        );
    }

    /**
     * Reject a single-schema composition keyword whose value is neither a schema nor a boolean.
     *
     * The array-shaped counterpart of assertCompositionBranchesAreWellFormed(), for the keywords
     * that take one branch instead of a list: `not`, and `if`/`then`/`else`. A scalar there is
     * indexed into as an array by the type inheritance that follows, which surfaces as a raw
     * TypeError from JsonSchema rather than a schema error naming the offending keyword; a JSON
     * array rather than an object yields integer keyword names and a TypeError of its own.
     *
     * @param string[] $keywords
     *
     * @throws SchemaException
     */
    protected function assertSingleBranchSchemasAreWellFormed(
        PropertyInterface $property,
        JsonSchema $propertySchema,
        array $keywords,
    ): void {
        $json = $propertySchema->getJson();

        foreach ($keywords as $keyword) {
            if (!array_key_exists($keyword, $json) || $this->isBooleanOrSchemaObject($json[$keyword])) {
                continue;
            }

            throw new SchemaException(
                sprintf(
                    "Composition keyword '%s' for property '%s' in file %s must be a schema or a boolean, got %s",
                    $keyword,
                    $property->getName(),
                    $property->getJsonSchema()->getFile(),
                    gettype($json[$keyword]),
                ),
                $property->getJsonSchema(),
            );
        }
    }

    /**
     * Emit a warning when the composition array for the current keyword is empty.
     */
    protected function warnIfEmpty(
        SchemaProcessor $schemaProcessor,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        if (empty($propertySchema->getJson()[$this->key])) {
            $schemaProcessor->getGeneratorConfiguration()->getLogger()->warning(
                "Empty composition for '{property}' may lead to unexpected results",
                ['property' => $property->getName()],
            );
        }
    }

    /**
     * Marks a composition branch which carries no validation/assertion keyword at all and therefore
     * matches any value (see CompositionPropertyDecorator::markAsVacuousBranch(): a `not` of it accepts
     * no value) and emits a generation-time warning. The warning is purely informational and does not
     * change generated behavior - a vacuous branch keeps its full (odd but spec-correct) effect on
     * the composition regardless of this warning.
     *
     * @param array<string, mixed>                    $branchJson      The branch as the author wrote it, without
     *                                                                 a type the branch inherited
     * @param Closure(string): (array|bool|null)|null $referencePeeker Resolves a `$ref` to the raw JSON of its
     *                                                                 target, see isVacuousSchema()
     */
    private function markVacuousBranch(
        SchemaProcessor $schemaProcessor,
        PropertyInterface $property,
        CompositionPropertyDecorator $branch,
        int $oneBasedBranchIndex,
        array $branchJson,
        Draft $draft,
        ?Closure $referencePeeker = null,
    ): void {
        if (!$this->isVacuousSchema($branchJson, $draft, $referencePeeker)) {
            return;
        }

        $branch->markAsVacuousBranch();

        $schemaProcessor->getGeneratorConfiguration()->getLogger()->warning(
            "Composition branch #{index} for '{property}' carries no validation keyword and"
                . ' matches any value',
            ['index' => $oneBasedBranchIndex, 'property' => $property->getName()],
        );
    }

    /**
     * Whether a schema matches any value because none of its keys constrains one.
     *
     * A key constrains when it is an actually-registered validation keyword - driven by the Draft
     * itself rather than a hardcoded list of "known safe" keywords, so an unrecognized or
     * misspelled key is correctly treated as non-constraining (the same as a genuine annotation
     * keyword) instead of being mistaken for a real constraint merely because it wasn't
     * anticipated.
     *
     * A `$ref` constrains nothing by itself, it forwards to its target: the schema is as vacuous
     * as the target is (a boolean target is vacuous if it is `true`). The keywords next to the
     * `$ref` only count in the drafts which apply them together with the reference - the same
     * sibling policy PropertyFactory and ObjectShapeResolver follow. The target is read from the
     * source through $referencePeeker. Judging the property built for the branch instead was
     * rejected: for a `$ref` with sibling keywords (which includes the type the enclosing schema
     * passes down) that property is a merge target which carries the siblings only, so every
     * such branch looked vacuous no matter what it references.
     *
     * Whenever the target can't be determined (no peeker, unresolvable or cyclic reference) the
     * schema is not claimed to be vacuous: the warning is only emitted for a provable case.
     *
     * @param array<string, mixed>|bool               $schemaJson
     * @param Closure(string): (array|bool|null)|null $referencePeeker
     * @param string[]                                $visitedReferences `$ref` strings on the current path
     */
    private function isVacuousSchema(
        array | bool $schemaJson,
        Draft $draft,
        ?Closure $referencePeeker,
        array $visitedReferences = [],
    ): bool {
        if (is_bool($schemaJson)) {
            return $schemaJson;
        }

        $siblingJson = $schemaJson;

        if (array_key_exists('$ref', $schemaJson)) {
            $reference = $schemaJson['$ref'];
            unset($siblingJson['$ref']);

            if (!is_string($reference) || $referencePeeker === null || in_array($reference, $visitedReferences, true)) {
                return false;
            }

            $targetJson = $referencePeeker($reference);

            if (
                $targetJson === null
                || !$this->isVacuousSchema($targetJson, $draft, $referencePeeker, [...$visitedReferences, $reference])
            ) {
                return false;
            }

            if ($draft->getProducerForKeyword('$ref') instanceof ExclusiveProducer) {
                return true;
            }
        }

        foreach (array_keys($siblingJson) as $keyword) {
            if (
                in_array($keyword, self::MODIFIER_ONLY_VALIDATION_KEYWORDS, true)
                || $draft->getTypesForKeyword($keyword) !== []
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns true when composition processing should be skipped for this property.
     *
     * For non-root object-typed properties, composition keywords are processed inside
     * the nested schema by processSchema (with the type=base path). Adding a composition
     * validator at the parent level would duplicate validation and inject a _Merged_ type
     * hint that overrides the correct nested-class type.
     */
    protected function shouldSkip(PropertyInterface $property, JsonSchema $propertySchema): bool
    {
        return !($property instanceof BaseProperty)
            && ($propertySchema->getJson()['type'] ?? '') === 'object';
    }

    /**
     * Check the (post-type-inheritance) composition branches for filter keywords.
     *
     * Must be called AFTER BranchTypeInheritance::inherit() in each modify() method. A branch that
     * inherits "object" from the parent is genuinely object-typed: PropertyFactory routes
     * it through processSchema, producing a nested class whose properties are processed
     * independently and are not subject to ComposedItem $value reset. branchContainsFilter()
     * correctly skips the properties scan for such branches.
     *
     * For "not", the value is a single branch schema (not an array); all other keywords
     * use an array of branches.
     *
     * TODO: filters inside composition branches cannot be correctly applied
     * (ComposedItem.phptpl resets $value to $originalModelData after each branch).
     * Proper per-branch filter chaining is deferred to a follow-up topic.
     *
     * @throws SchemaException
     */
    protected function checkForFilterInBranches(
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        $json = $propertySchema->getJson();

        if ($this->key === 'not') {
            $branch = $json['not'] ?? null;
            if (
                is_array($branch)
                && CompositionCompatibilityChecker::branchContainsFilter($branch)
            ) {
                throw new SchemaException(
                    sprintf(
                        "A filter keyword inside a 'not' composition branch is not supported"
                            . " for property '%s' in file %s",
                        $property->getName(),
                        $property->getJsonSchema()->getFile(),
                    ),
                    $property->getJsonSchema(),
                );
            }
            return;
        }

        foreach ($json[$this->key] ?? [] as $index => $compositionElement) {
            if (
                is_array($compositionElement)
                && CompositionCompatibilityChecker::branchContainsFilter($compositionElement)
            ) {
                throw new SchemaException(
                    sprintf(
                        "A filter keyword inside branch #%d of the '%s' composition is not supported"
                            . " for property '%s' in file %s",
                        $index + 1,
                        $this->key,
                        $property->getName(),
                        $property->getJsonSchema()->getFile(),
                    ),
                    $property->getJsonSchema(),
                );
            }
        }
    }

    /**
     * Build composition sub-properties for the current keyword's branches.
     *
     * @param bool             $merged                   Whether to suppress
     *                                                    CompositionTypeHintDecorators for
     *                                                    object branches.
     * @param array<int, true> $injectedTypeBranchIndices Branch indices whose 'type' was
     *                                                    inherited rather than author-declared
     *                                                    (see BranchTypeInheritance) - excluded
     *                                                    from the vacuous-branch check below.
     * @param bool             $requiredBranches         Whether the branches are built as required
     *                                                    properties (a null value does not satisfy
     *                                                    the type of a branch) although the property
     *                                                    which owns the composition may be optional.
     *
     * @return CompositionPropertyDecorator[]
     *
     * @throws SchemaException
     */
    protected function getCompositionProperties(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
        bool $merged,
        array $injectedTypeBranchIndices = [],
        bool $requiredBranches = false,
    ): array {
        $propertyFactory = new PropertyFactory();
        $compositionProperties = [];
        $ownerSchema = $propertySchema->getJson()['propertySchema'];
        $json = $ownerSchema->getJson();
        $draft = $schemaProcessor->getGeneratorConfiguration()->getBuiltDraft($ownerSchema);

        $branchesAnnotateTheProperty = $this->branchesAnnotateTheProperty($property);

        if ($branchesAnnotateTheProperty) {
            $property->addTypeHintDecorator(new ClearTypeHintDecorator());
        }

        foreach ($json[$this->key] as $index => $compositionElement) {
            // The single schema of a `not` is wrapped into a list for the iteration (see NotValidatorFactory), which
            // the schema doesn't contain: its pointer is the `not` itself, not `/not/0`.
            $branchPointer = $ownerSchema->getPointer() . ($this->key === 'not' ? '/not' : "/$this->key/$index");

            if ($compositionElement === false) {
                $compositionProperties[] = $this->createAlwaysFalseBranchProperty(
                    $schemaProcessor,
                    $schema,
                    $property,
                    $ownerSchema,
                    $branchPointer,
                );
                continue;
            }

            if ($compositionElement === true) {
                $trueBranchProperty = $this->createAlwaysTrueBranchProperty(
                    $schemaProcessor,
                    $schema,
                    $property,
                    $ownerSchema,
                );
                $compositionProperties[] = $trueBranchProperty;

                // The branch accepts every type of the property, so the annotation names them all (`int|float` for a
                // number). Contributing no type hint was rejected: the annotation only named the types of the other
                // branches (`int` above `int | float`).
                if ($branchesAnnotateTheProperty) {
                    $property->addTypeHintDecorator(new TypeNamesTypeHintDecorator($property));
                }

                // A literal `true` branch is modeled as an empty-json branch (see
                // createAlwaysTrueBranchProperty()) - byte-identical to the empty-`{}` branch shape
                // handled below, so it is routed through the same markVacuousBranch() check rather
                // than a second, parallel warning call. `false` deliberately does NOT get this
                // treatment: it is the opposite of vacuous (rejects everything) and already has its
                // own diagnostic via warnIfAlwaysFalse().
                if ($trueBranchProperty->isResolved()) {
                    $this->markVacuousBranch(
                        $schemaProcessor,
                        $property,
                        $trueBranchProperty,
                        $index + 1,
                        $trueBranchProperty->getJsonSchema()->getJson(),
                        $draft,
                    );
                }

                continue;
            }

            // The branches validate the very value of their owner: if the owner asserts an object, so do they. This
            // includes a branch which is a reference, where the type injected by BranchTypeInheritance is ignored or
            // merged into a separate property and says nothing about the definition behind the reference.
            $compositionSchema = $ownerSchema
                ->navigate("$this->key/$index")
                ->withPointer($branchPointer)
                ->withObjectAssertedByContext($ownerSchema->assertsObject());

            $compositionProperty = new CompositionPropertyDecorator(
                $property->getName(),
                $compositionSchema,
                $propertyFactory->create(
                    $schemaProcessor,
                    $schema,
                    $this->getBranchPropertyName($property),
                    $compositionSchema,
                    $requiredBranches || $property->isRequired(),
                ),
                $draft,
                $schema->getSchemaDictionary()->getReferencedSchemaChain($compositionSchema, $schemaProcessor),
            );

            // The branch is judged as the author wrote it, not by the property which was built for
            // it: for a `$ref` that property is the referenced target in the drafts which ignore
            // siblings, but a merge target holding the sibling keywords only in the drafts which
            // apply them (which includes the type passed down by the enclosing schema) - see
            // isVacuousSchema(). The property isn't touched, so a branch which is still awaiting
            // its resolution (part of a recursive $ref chain) can be judged as well.
            $branchJson = $compositionSchema->getJson();

            // An inherited 'type' isn't an author-declared constraint - strip it so
            // vacuousness is judged on what the branch actually declares.
            if (isset($injectedTypeBranchIndices[$index])) {
                unset($branchJson['type']);
            }

            $this->markVacuousBranch(
                $schemaProcessor,
                $property,
                $compositionProperty,
                $index + 1,
                $branchJson,
                $draft,
                static fn(string $reference): array | bool | null => $schema->getSchemaDictionary()->peekReference(
                    $reference,
                    $schemaProcessor,
                    $compositionSchema->getBaseId(),
                ),
            );

            // The InstanceOfValidator-for-empty-object exclusion for this
            // branch is handled by CompositionPropertyDecorator::getOrderedValidators() at render
            // time, not here — see that method's docblock for why it must not be a destructive,
            // schema-processing-time filterValidators() call.
            if ($branchesAnnotateTheProperty) {
                $compositionProperty->onResolve(function () use ($compositionProperty, $property, $merged): void {
                    if (!($merged && $compositionProperty->getNestedSchema())) {
                        $property->addTypeHintDecorator(new CompositionTypeHintDecorator($compositionProperty));
                    } elseif ($compositionProperty->getType() === null) {
                        // The merged class stands for the objects of a merged branch. A branch without a type
                        // accepts every other value as well (`{"required": ["name"]}` accepts 5), which only mixed
                        // names. Leaving the branch to the merged class entirely was rejected: the annotation named
                        // the merged class only, while the getter returned 5.
                        $property->addTypeHintDecorator(new TypeHintDecorator(['mixed']));
                    }
                });
            }

            $compositionProperties[] = $compositionProperty;
        }

        return $compositionProperties;
    }

    /**
     * Whether the branches of the composition make up the annotation of the property. They describe the value of the
     * property, except:
     *
     * - the branch of a `not` describes the values the property rejects. Annotating a `not` by its branch was rejected:
     *   the property announced the very type it rejects (`@return int` for
     *   `{"type": ["string", "integer"], "not": {"type": "integer"}}`).
     * - a property without a type which holds the model of its own class for an object value (object keywords without a
     *   type, see PropertyFactory::wireGuardedObjectClass()) keeps the annotation of its class and mixed: the class
     *   validates the objects, the compositions validate the other values only. Annotating it by the branches was
     *   rejected: the annotation named the merged class of the branches, which no value of the property is an
     *   instance of, and dropped the values which aren't objects.
     */
    protected function branchesAnnotateTheProperty(PropertyInterface $property): bool
    {
        return $this->key !== 'not' && !($property->getType() === null && $property->getNestedSchema() !== null);
    }

    /**
     * Create a composition branch for a boolean `false` schema element.
     *
     * The branch fails for every value. The composition holding it isn't validated for an absent optional property
     * (see ComposedPropertyValidator::getProvidedPropertyCheck()). Used for false branches in allOf/anyOf/oneOf
     * compositions. The denial is located at the branch ($branchPointer): the branch has no keyword which could
     * reject the value, the schema `false` itself does.
     */
    protected function createAlwaysFalseBranchProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $parentSchema,
        string $branchPointer,
    ): CompositionPropertyDecorator {
        $propertyFactory = new PropertyFactory();
        $branchSchema = $parentSchema->withJson([]);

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
        $branchProperty->onResolve(
            function () use ($branchProperty, $branchPointer): void {
                $branchProperty->addValidator(
                    (new PropertyValidator(
                        $branchProperty,
                        'true',
                        DeniedPropertyException::class,
                    ))->withJsonPointer($branchPointer),
                );
            },
        );

        return $branchProperty;
    }

    /**
     * Create a composition branch for a boolean `true` schema element.
     *
     * The branch always succeeds (no validators) and is marked as an always-true branch so that
     * type inference excludes it from type narrowing. Used for true branches in allOf/anyOf/oneOf.
     */
    protected function createAlwaysTrueBranchProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $parentSchema,
    ): CompositionPropertyDecorator {
        $propertyFactory = new PropertyFactory();
        $branchSchema = $parentSchema->withJson([]);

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

        $branchProperty->markAsAlwaysTrueBranch();

        // No validator added — true schema always succeeds.
        // No type hint decorator on the branch — see getCompositionProperties() for the hint of the property.
        // The InstanceOfValidator-for-empty-object exclusion for this branch is handled by
        // CompositionPropertyDecorator::getOrderedValidators() at render time.

        return $branchProperty;
    }
}
