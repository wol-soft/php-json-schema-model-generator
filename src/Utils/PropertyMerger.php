<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use LogicException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Model\Validator\AbstractPropertyValidator;
use PHPModelGenerator\Model\Validator\Factory\AbstractValidatorFactory;
use PHPModelGenerator\Model\Validator\MultiTypeCheckValidator;
use PHPModelGenerator\Model\Validator\TypeCheckInterface;
use PHPModelGenerator\Model\Validator\TypeCheckValidator;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\CompositionTypeHintDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\UnionMemberTypeHintDecorator;
use PHPModelGenerator\PropertyProcessor\NumberRetyper;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;

/**
 * Merges an incoming property into an already-registered slot on a Schema.
 *
 * Handles the four distinct merge paths:
 *  - Root-precedence guard (anyOf/oneOf must not widen a root-registered property)
 *  - Nullable-branch merge (incoming has no scalar type)
 *  - Existing-null promotion (existing slot is a null/untyped placeholder)
 *  - allOf intersection (narrow to the common type set) + default reconciliation
 *  - anyOf/oneOf union (widen to the combined type set)
 */
class PropertyMerger
{
    /** @var array<string, int> Number of branches that conflicted with the root type, keyed by property name */
    private array $rootConflictCounts = [];

    public function __construct(private ?GeneratorConfiguration $generatorConfiguration = null)
    {}

    /**
     * Merge $incoming into the $existing slot already registered on the schema.
     *
     * $isAllOf must be true when the merge originates from an allOf composition, false for anyOf,
     * oneOf, if/then/else, or any non-composition context (null compositionProcessor in Schema).
     *
     * $isRootRegistered must be true when the property was first registered from the root
     * (compositionProcessor === null in Schema::addProperty), which gives the root definition
     * precedence over anyOf/oneOf branch definitions.
     *
     * Returns early (no-op) when:
     * - Either property of an allOf merge has a nested schema (object merging is handled elsewhere)
     * - Root-precedence guard blocks a non-allOf composition branch
     *
     * $rebuildFrom, $schemaProcessor, and $schema are only needed for $ref-driven allOf merges
     * (base-level and property-level $ref+sibling merging): whenever a branch below strips
     * $existing's type-check validator because the merge changed its effective type,
     * $rebuildFrom's JSON (typically $incoming's own JsonSchema) is re-run through the draft's
     * type-specific modifiers to rebuild it and re-transfer range constraints (minimum, maximum,
     * …) using the narrowed type's own comparison function. Leave all three null for merges with
     * no such single, re-derivable source (composition-branch arrays validate each branch
     * independently at runtime instead, so they don't need this).
     *
     * $incomingIsRoot must be true when $incoming is declared by the schema itself. A root declaration takes
     * precedence over a property which was only transferred from a composition branch or a dependency schema
     * ($isRootRegistered is false), independent of the order in which the properties are registered: the merge
     * is not performed and true is returned, the caller has to let $incoming take over the slot of $existing. The
     * property which is already registered keeps precedence over a transferred one (see guardRootPrecedence()).
     *
     * @return bool Whether $incoming replaces $existing instead of being merged into it
     *
     * @throws SchemaException when allOf branches define conflicting types or conflicting defaults
     */
    public function merge(
        PropertyInterface $existing,
        PropertyInterface $incoming,
        bool $isAllOf,
        bool $isRootRegistered = false,
        ?JsonSchema $rebuildFrom = null,
        ?SchemaProcessor $schemaProcessor = null,
        ?Schema $schema = null,
        bool $incomingIsRoot = false,
    ): bool {
        if ($incomingIsRoot && !$isRootRegistered) {
            return true;
        }

        // Nested-object merging of allOf branches is owned by the merged-property system; don't interfere. The other
        // compositions hand over the object of the active branch (see
        // AbstractComposedPropertyValidator::publishesBranchValueOf()): the property holds an instance of the class
        // of any declaring branch, so the classes are merged into a union like scalar types.
        if (
            ($isAllOf && ($existing->getNestedSchema() !== null || $incoming->getNestedSchema() !== null))
            || $this->guardRootPrecedence($existing, $incoming, $isAllOf, $isRootRegistered)
        ) {
            return false;
        }

        if (!$isAllOf) {
            $this->mergeIntoUnion($existing, $incoming);

            return false;
        }

        // Use getType(true) for the stored output type.
        // getType(false) returns a synthesised union type and cannot be decomposed into its parts.
        //
        // For allOf: a truly-untyped incoming branch (no type keyword; an explicit null-type branch
        // is typed 'null') adds no type constraint — all allOf branches apply simultaneously, so the
        // existing type is unaffected. Skip mergeNullableBranch in that case to avoid wrongly
        // wiping the existing type. Defaults still need reconciliation even for untyped branches.
        // reapplyTypeSpecificConstraintsIfNeeded() is still called here (even though $existing's
        // type-check validator itself is untouched): $incoming may carry range constraints
        // (minimum, minLength, …) that $existing never received, since $existing was built
        // independently from the sibling's own JSON with no knowledge of $incoming's. Its own
        // effective-type guard makes this a no-op whenever there's nothing to reapply.
        if ($incoming->getType(true) === null) {
            $this->reconcileAllOfDefaults($existing, $incoming);
            $this->reapplyTypeSpecificConstraintsIfNeeded(
                $existing,
                $incoming,
                $rebuildFrom,
                $schemaProcessor,
                $schema,
            );
            return false;
        }

        // allOf: a null-type declaration constrains the other one like any other type, so it takes the
        // intersection below. Widening the other declaration to nullable (the anyOf semantics of the two
        // methods) was rejected: a `$ref` to a string with a `{"type": "null"}` sibling accepted every
        // string, which the null sibling rejects. An untyped existing declaration has no type set to intersect
        // with: it keeps the property untyped (mergeNullableBranch()), like a declaration of any other type
        // next to it, while the null declaration still rejects every other value through its own branch.
        $nullTypeInAllOf = $existing->getType(true) !== null
            && (self::isNullType($existing->getType(true)) || self::isNullType($incoming->getType(true)));

        if (
            !$nullTypeInAllOf
            && ($this->mergeNullableBranch($existing, $incoming) || $this->mergeIntoExistingNull($existing, $incoming))
        ) {
            $this->reconcileAllOfDefaults($existing, $incoming);
            $this->reapplyTypeSpecificConstraintsIfNeeded(
                $existing,
                $incoming,
                $rebuildFrom,
                $schemaProcessor,
                $schema,
            );

            return false;
        }

        $this->narrowToIntersection(
            $existing,
            $incoming,
            sprintf(
                "Property '%s' is defined with conflicting types across allOf branches: allOf requires all"
                    . ' constraints to hold simultaneously, making this schema unsatisfiable',
                $incoming->getName(),
            ),
            $rebuildFrom,
            $schemaProcessor,
            $schema,
        );
        $this->reconcileAllOfDefaults($existing, $incoming);

        return false;
    }

    /**
     * Widens the type of $existing to hold the values of $incoming as well: an untyped declaration leaves the
     * property untyped, a null type makes it nullable, other types are united (classes included).
     */
    public function mergeIntoUnion(PropertyInterface $existing, PropertyInterface $incoming): void
    {
        if (!$this->mergeNullableBranch($existing, $incoming) && !$this->mergeIntoExistingNull($existing, $incoming)) {
            $this->applyAnyOfOneOfUnion($existing, $incoming);
        }
    }

    /**
     * Detect and reconcile default values for direct allOf-style property merges.
     *
     * For composition-branch merges via SchemaProcessor::transferComposedPropertiesToSchema,
     * branch property defaults are cleared to null before addProperty is called (so this
     * check is a no-op for those paths — the composition validator handles branch defaults
     * separately). This method has effect only for direct allOf merges that bypass the
     * composition machinery: $ref + sibling at base level and object×object property-level
     * merges in PropertyFactory. PropertyFactory calls it on its own for a $ref + sibling which
     * leaves several types, as nothing but the default is left to merge.
     *
     * When both sides declare non-identical non-null defaults the schema is contradictory.
     * When only the incoming side carries a default it is propagated to the existing slot.
     *
     * @throws SchemaException when both sides declare non-identical non-null defaults
     */
    public function reconcileAllOfDefaults(
        PropertyInterface $existing,
        PropertyInterface $incoming,
    ): void {
        $existingDefault = $existing->getDefaultValue();
        $incomingDefault = $incoming->getDefaultValue();
        $existingAssignedDefault = DefaultValue::assignedTo($existing);
        $incomingAssignedDefault = DefaultValue::assignedTo($incoming);

        if (
            $existingAssignedDefault !== null
            && $incomingAssignedDefault !== null
            && !$existingAssignedDefault->declaresSameValueAs($incomingAssignedDefault)
        ) {
            throw new SchemaException(sprintf(
                "Conflicting default values for property '%s': %s declared at '%s'"
                    . " conflicts with %s declared at '%s' in file %s",
                $existing->getName(),
                $existingAssignedDefault->format(),
                $existing->getJsonSchema()->getPointer(),
                $incomingAssignedDefault->format(),
                $incoming->getJsonSchema()->getPointer(),
                $existing->getJsonSchema()->getFile(),
            ));
        }

        // A null default is no conflict with a default of the other declaration (see above): an assigned default
        // replaces it. It is still taken over by a declaration without any default, so the literal value validation
        // checks it against the merged property.
        if (
            $incomingDefault !== null
            && ($existingDefault === null || ($existingDefault->isNull() && !$incomingDefault->isNull()))
        ) {
            // The incoming default was converted for the type of the incoming declaration (5.0 for a `number`), which
            // the merged property may not hold (an `integer` sibling of the referenced number): it is fitted to the
            // merged property. Taking it over as converted was rejected: the int property rejected its default 5.0.
            $existing->setDefaultValue(NumericLiteral::fitDefault($existing, $incomingDefault));
        }
    }

    /**
     * Guard: anyOf/oneOf branches must not widen a property already registered by the root.
     * Emits an optional warning when the branch declares a type that differs from the root type,
     * and tracks the conflict count so checkForTotalConflict can detect unsatisfiable schemas.
     *
     * Returns true when the caller should return early (the guard handled this call).
     */
    private function guardRootPrecedence(
        PropertyInterface $existing,
        PropertyInterface $incoming,
        bool $isAllOf,
        bool $isRootRegistered,
    ): bool {
        if (!$isRootRegistered || $isAllOf) {
            return false;
        }

        $existingOutput = $existing->getType(true);
        $incomingOutput = $incoming->getType(true);

        $intersection = $incomingOutput && $existingOutput
            ? TypeIntersection::compute($incomingOutput->getNames(), $existingOutput->getNames())
            : null;

        if ($intersection === []) {
            $this->rootConflictCounts[$incoming->getName()] =
                ($this->rootConflictCounts[$incoming->getName()] ?? 0) + 1;

            $this->generatorConfiguration?->getLogger()->warning(
                "Composition branch defines property '{property}' with type {incomingType} which differs"
                    . ' from root type {rootType}: the root definition takes precedence',
                [
                    'property' => $incoming->getName(),
                    'incomingType' => TypeNameFormatter::fromPhpTypes($incomingOutput->getNames()),
                    'rootType' => TypeNameFormatter::fromPhpTypes($existingOutput->getNames()),
                ],
            );
        }

        return true;
    }

    /**
     * Throw a SchemaException if all $branchCount branches that define $propertyName conflicted
     * with the root type. When every branch is incompatible the schema is unsatisfiable.
     *
     * @throws SchemaException
     */
    public function checkForTotalConflict(string $propertyName, int $branchCount, JsonSchema $jsonSchema): void
    {
        if (
            isset($this->rootConflictCounts[$propertyName]) &&
            $this->rootConflictCounts[$propertyName] >= $branchCount
        ) {
            throw new SchemaException(
                sprintf(
                    "Property '%s' is defined in root with a type that conflicts with all composition branches, " .
                    "making this schema unsatisfiable.",
                    $propertyName,
                ),
                $jsonSchema,
            );
        }
    }

    /**
     * Handle the case where the incoming branch carries no scalar type (null-type or truly untyped).
     * Not used for a null-type declaration of an allOf, which is intersected instead (see merge()).
     *
     * - Explicit null-type branch (`{"type":"null"}`): adds nullable=true to the existing type.
     * - Truly untyped branch (`{}`): the combined type is unbounded — remove the type hint entirely.
     *
     * Returns true when the caller should return early (this method fully handled the merge).
     */
    private function mergeNullableBranch(
        PropertyInterface $existing,
        PropertyInterface $incoming,
    ): bool {
        $incomingOutput = $incoming->getType(true);

        if ($incomingOutput !== null && !self::isNullType($incomingOutput)) {
            return false;
        }

        $existingOutput = $existing->getType(true);

        if ($incomingOutput !== null) {
            // Explicit null-type branch: treat as nullable=true with no added scalar names. An existing slot typed
            // null already holds null only and an untyped existing slot holds every value, so both are kept.
            if ($existingOutput && !self::isNullType($existingOutput)) {
                $existing->setType(
                    new PropertyType($existingOutput->getNames(), true),
                    new PropertyType($existingOutput->getNames(), true),
                );
                $existing->filterValidators(
                    static fn(Validator $validator): bool =>
                        !($validator->getValidator() instanceof TypeCheckInterface),
                );
            }
        } else {
            // Truly untyped branch: combined type is unbounded — remove the type hint.
            $existing->setType(null, null);
        }

        return true;
    }

    /**
     * Handle the case where the existing slot was claimed first by a null-type or truly-untyped
     * branch, and a concrete-typed branch arrives second. Not used for a null-type declaration of
     * an allOf, which is intersected instead (see merge()).
     *
     * - If the existing slot is typed 'null' (explicit null-type branch): promote to nullable
     *   scalar using the incoming type names.
     * - If the existing slot is truly untyped: keep as-is (no type hint — it was already widened
     *   to unbounded by the untyped branch).
     *
     * Returns true when the caller should return early (this method fully handled the merge).
     */
    private function mergeIntoExistingNull(
        PropertyInterface $existing,
        PropertyInterface $incoming,
    ): bool {
        $existingOutput = $existing->getType(true);

        if ($existingOutput !== null && !self::isNullType($existingOutput)) {
            return false;
        }

        $incomingOutput = $incoming->getType(true);

        if ($existingOutput !== null) {
            $existing->setType(
                new PropertyType($incomingOutput->getNames(), true),
                new PropertyType($incomingOutput->getNames(), true),
            );
            $existing->filterValidators(
                static fn(Validator $validator): bool =>
                    !($validator->getValidator() instanceof TypeCheckInterface),
            );
        }
        // For a truly untyped existing slot: keep as-is (already unbounded, no type hint).

        return true;
    }

    /**
     * Whether $type is the type of an explicit null-type declaration (`{"type": "null"}`), which holds null only.
     */
    private static function isNullType(?PropertyType $type): bool
    {
        return $type?->getNames() === ['null'];
    }

    /**
     * Narrow $existing's type to its intersection with $incoming's type.
     *
     * Intended for allOf branch merging: both properties' required flags and explicit nullable
     * flags are respected, and an explicitly nullable existing type is preserved unless the
     * incoming type explicitly denies nullability.
     *
     * Throws SchemaException with $conflictMessage when the declared intersection is empty
     * (the schema is unsatisfiable).
     *
     * See merge()'s docblock for $rebuildFrom/$schemaProcessor/$schema.
     *
     * @throws SchemaException
     */
    public function narrowToIntersection(
        PropertyInterface $existing,
        PropertyInterface $incoming,
        string $conflictMessage,
        ?JsonSchema $rebuildFrom = null,
        ?SchemaProcessor $schemaProcessor = null,
        ?Schema $schema = null,
    ): void {
        $existingOutput = $existing->getType(true);
        $incomingOutput = $incoming->getType(true);

        $intersection = $this->resolveEffectiveIntersection(
            $existingOutput,
            $existing->isRequired(),
            $incomingOutput,
            $incoming->isRequired(),
            $conflictMessage,
            $existing->getJsonSchema(),
        );

        // Reapply even when the intersection is a no-op (returns null: the effective type set
        // is already correct, nothing to narrow): $incoming may still carry range constraints
        // (minimum, minLength, …) that were never transferred onto $existing, since $existing
        // was built independently from its own JSON with no knowledge of $incoming's. Guarded by
        // reapplyTypeSpecificConstraints()'s own effective-type check, so this is a no-op
        // whenever there's genuinely nothing to reapply.
        if ($intersection === null) {
            $this->reapplyTypeSpecificConstraintsIfNeeded(
                $existing,
                $incoming,
                $rebuildFrom,
                $schemaProcessor,
                $schema,
            );

            return;
        }

        $hasNull = in_array('null', $intersection, true);

        // If the existing type is explicitly nullable (nullable=true) and the incoming type does
        // not explicitly deny nullability (nullable=false), preserve the explicit nullable.
        if (!$hasNull && $existingOutput->isNullable() === true && $incomingOutput->isNullable() !== false) {
            $hasNull = true;
        }

        $acceptsNull = self::declaresNull($existing) && self::declaresNull($incoming);
        $typeCheckPointer = self::locateNarrowedType(
            $existing->getJsonSchema(),
            $incoming->getJsonSchema(),
            $intersection,
        );

        $this->applyNarrowedType(
            $existing,
            $existingOutput,
            $intersection,
            $hasNull,
            $acceptsNull,
            $schemaProcessor,
            $typeCheckPointer,
        );

        // The transfer of an allOf branch passes no schema to rebuild the type-specific keywords from, and the rebuild
        // skips a type list, so the removed type check is replaced by the check of the narrowed type: a value of a
        // type only the branch declares passed both otherwise (true for `["string", "integer"]` narrowed by
        // `["integer", "boolean"]`). Passing the JSON of the branch to rebuild from was rejected: it added the keywords
        // the branch validates itself a second time and still left a narrowed type list unchecked.
        // Added before the rebuild, which keeps an existing type check: it builds the check of a single type, which
        // rejects the null both declarations allow (`["string", "integer", "null"]` narrowed by `["string", "null"]`).
        if ($schemaProcessor !== null) {
            $this->addTypeCheckOfNarrowedType($existing, $acceptsNull, $schemaProcessor, $typeCheckPointer);
        }

        $this->reapplyTypeSpecificConstraintsIfNeeded(
            $existing,
            $incoming,
            $rebuildFrom,
            $schemaProcessor,
            $schema,
        );
    }

    /**
     * Constrain $existing's type to its intersection with $constraintType.
     *
     * Intended for patternProperties enforcement: uses strict intersection semantics —
     * nullability is determined solely by what survives the intersection, without
     * preserving any existing explicit nullable flag.
     *
     * Throws SchemaException with $conflictMessage when the declared intersection is empty
     * (the schema is unsatisfiable).
     *
     * A number narrowed to int is retyped like by narrowToIntersection(), so $schemaProcessor is
     * required. $constraintPointer is the schema pointer of the keyword which declares $constraintType, the type check
     * of the narrowed type is located there.
     *
     * @throws SchemaException
     */
    public function applyTypeConstraint(
        PropertyInterface $existing,
        PropertyType $constraintType,
        string $conflictMessage,
        SchemaProcessor $schemaProcessor,
        string $constraintPointer,
    ): void {
        $existingOutput = $existing->getType(true);

        $intersection = $this->resolveEffectiveIntersection(
            $existingOutput,
            $existing->isRequired(),
            $constraintType,
            $existing->isRequired(),
            $conflictMessage,
            $existing->getJsonSchema(),
        );

        if ($intersection === null) {
            return;
        }

        $acceptsNull = self::declaresNull($existing) && $constraintType->isNullable() === true;

        $this->applyNarrowedType(
            $existing,
            $existingOutput,
            $intersection,
            in_array('null', $intersection, true),
            $acceptsNull,
            $schemaProcessor,
            $constraintPointer,
        );

        // A pattern property declares no schema of the property to rebuild the type-specific keywords from (see
        // reapplyTypeSpecificConstraints()), so the removed type check is replaced by the check of the narrowed type.
        $this->addTypeCheckOfNarrowedType($existing, $acceptsNull, $schemaProcessor, $constraintPointer);
    }

    /**
     * Compute the effective type-name intersection of two sides, throwing when the declared
     * (scalar-only) intersection is empty.
     *
     * Returns null when the effective intersection equals the existing effective set (no-op).
     *
     * @return string[]|null null = no change needed; array = effective intersection to apply
     * @throws SchemaException
     */
    private function resolveEffectiveIntersection(
        PropertyType $existingType,
        bool $existingIsRequired,
        PropertyType $incomingType,
        bool $incomingIsRequired,
        string $conflictMessage,
        JsonSchema $jsonSchema,
    ): ?array {
        $implicitNull = $this->generatorConfiguration?->isImplicitNullAllowed() ?? false;

        // The declared types conflict when no value satisfies both of them. A type declaring null itself (`null`,
        // or a type list containing it) contributes null to the check: `["string", "null"]` and `null` hold null
        // together. Implicit null does not: it widens an optional property for absent values, two declarations
        // contradicting each other in what they accept (`string` and `integer`, `string` and `null`) are an
        // authoring error, also when implicit null makes both of them accept null.
        if (!TypeIntersection::compute(self::declaredTypeSet($existingType), self::declaredTypeSet($incomingType))) {
            throw new SchemaException($conflictMessage, $jsonSchema);
        }

        $existingEffective = $this->buildEffectiveTypeSet($existingType, $existingIsRequired, $implicitNull);
        $incomingEffective = $this->buildEffectiveTypeSet($incomingType, $incomingIsRequired, $implicitNull);

        $intersection = TypeIntersection::compute($existingEffective, $incomingEffective);

        // No-op when the intersection already equals the existing effective set.
        if (!array_diff($existingEffective, $intersection) && !array_diff($intersection, $existingEffective)) {
            return null;
        }

        return $intersection;
    }

    /**
     * Apply the result of a type intersection to $existing: update its PropertyType and strip stale
     * type-check validators. A number narrowed to int gets the type check of the narrowed type right
     * away, and is retyped by NumberRetyper like a number narrowed by its own composition: an integer
     * default stays an int. The numeric cast follows the narrowed type by itself (see
     * NumericCastDecorator). Leaving the type check to the rebuild of the type-specific keywords was
     * rejected: a pattern property has no schema to rebuild them from, so the int property accepted
     * 7.5. Keeping the default was rejected: it stayed the float the number converted it to, which
     * the getter of the int property can't return.
     *
     * @param string[] $intersection effective type name set after intersection (may include 'null')
     * @param bool $hasNull whether the property may hold null, e.g. as it is absent
     * @param bool $acceptsNull whether both declarations allow a null value (see addTypeCheckOfNarrowedType())
     * @param string $typeCheckPointer schema pointer of the keyword which declares the narrowed type (see
     *     locateNarrowedType())
     *
     * @throws LogicException when a number is narrowed to int without $schemaProcessor
     */
    private function applyNarrowedType(
        PropertyInterface $existing,
        PropertyType $existingOutput,
        array $intersection,
        bool $hasNull,
        bool $acceptsNull,
        ?SchemaProcessor $schemaProcessor,
        string $typeCheckPointer,
    ): void {
        $nonNull = array_values(array_filter($intersection, fn(string $typeName): bool => $typeName !== 'null'));

        // Only null survives (`["string", "null"]` and `null`): the property is typed `null`, like a `null`
        // property and like a composition narrowing a property to null only.
        $narrowedType = $nonNull ? new PropertyType($nonNull, $hasNull ? true : null) : new PropertyType('null');

        $existing->setType($narrowedType, $narrowedType);
        $existing->filterValidators(
            static fn(Validator $validator): bool =>
                !($validator->getValidator() instanceof TypeCheckInterface),
        );

        if (!$nonNull) {
            return;
        }

        if (!in_array('float', $existingOutput->getNames(), true) || !in_array('int', $nonNull, true)) {
            return;
        }

        // Every merge which can narrow (the allOf transfer of a composition, the merge of a `$ref` with its
        // siblings, the merged schema of a `$ref` object and the pattern property constraint) passes the schema
        // processor. Falling back to keeping the default was rejected: the int property rejected the float default.
        if ($schemaProcessor === null) {
            throw new LogicException(
                sprintf(
                    "The number property '%s' is narrowed to int without a schema processor to retype it",
                    $existing->getName(),
                ),
            );
        }

        // The default is fitted to the type checks of the property, so the check is added before the retyping
        $this->addTypeCheckOfNarrowedType($existing, $acceptsNull, $schemaProcessor, $typeCheckPointer);
        (new NumberRetyper($schemaProcessor))->retypeForNarrowedType($existing);
    }

    /**
     * Adds the type check of the type $existing was narrowed to, unless a type check is left: a single type is
     * checked like a declared `type`, several types (or a type and an explicit null) like a type list. The draft
     * skips its own type check later for a type this check accepts (see TypeCheckModifier), so the rebuild of the
     * type-specific keywords adds no second one.
     *
     * $acceptsNull states whether both declarations allow null. Reading it from the nullability of the narrowed type
     * was rejected: a composition marks the type of an optional property as nullable, as the getter returns null for an
     * absent property, so the check accepted a null no declaration allows.
     */
    private function addTypeCheckOfNarrowedType(
        PropertyInterface $existing,
        bool $acceptsNull,
        SchemaProcessor $schemaProcessor,
        string $typeCheckPointer,
    ): void {
        foreach ($existing->getValidators() as $validator) {
            if ($validator->getValidator() instanceof TypeCheckInterface) {
                return;
            }
        }

        // Every caller runs applyNarrowedType() first, which types $existing
        $typeNames = $existing->getType()->getNames();
        $allowImplicitNull = $schemaProcessor->getGeneratorConfiguration()->isImplicitNullAllowed()
            && !$existing->isRequired();

        // Null is checked as a type of its own only where no implicit null lets it pass, like the draft checks a
        // declared `type`.
        if ($acceptsNull && !$allowImplicitNull && !in_array('null', $typeNames, true)) {
            $typeNames[] = 'null';
        }

        $typeCheck = count($typeNames) === 1
            ? new TypeCheckValidator($typeNames[0], $existing, $allowImplicitNull)
            : new MultiTypeCheckValidator($typeNames, $existing, $allowImplicitNull);

        $existing->addValidator($typeCheck->withJsonPointer($typeCheckPointer), 2);
    }

    /**
     * The schema pointer of the keyword which declares the type two declarations are narrowed to: the `type` which
     * declares no type outside of the narrowed one, else a `type`, the one of the property itself first, else the
     * `const` or `enum` the type is derived from. The type check of the narrowed type is located there.
     *
     * Locating it at the `type` of the property itself was rejected: a property whose type is derived from an `enum`
     * and narrowed by the `type` of an allOf branch or of a referenced definition declares no `type`, the pointer led
     * to nothing, and a `number` narrowed by an `integer` branch pointed to the `number`, which the rejected 2.5
     * satisfies. Two type lists which only overlap (`["string", "integer"]` and `["integer", "boolean"]`) both
     * declare more than the narrowed type, each one accepts some of the rejected values. The schema of the property is
     * the fallback for a type no keyword of the two declarations declares directly (it is derived from their
     * compositions).
     *
     * @param string[] $narrowedTypes the type names of the narrowed type (may include 'null')
     */
    private static function locateNarrowedType(
        JsonSchema $existingSchema,
        JsonSchema $incomingSchema,
        array $narrowedTypes,
    ): string {
        $narrowedJsonTypes = array_map(TypeConverter::phpToJsonSchema(...), $narrowedTypes);

        foreach ([$existingSchema, $incomingSchema] as $declaration) {
            $declaredType = $declaration->getJson()['type'] ?? null;

            if ($declaredType !== null && !array_diff((array) $declaredType, $narrowedJsonTypes)) {
                return $declaration->getPointer() . '/type';
            }
        }

        foreach (['type', 'const', 'enum'] as $keyword) {
            foreach ([$existingSchema, $incomingSchema] as $declaration) {
                if (array_key_exists($keyword, $declaration->getJson())) {
                    return $declaration->getPointer() . '/' . $keyword;
                }
            }
        }

        return $existingSchema->getPointer();
    }

    private function reapplyTypeSpecificConstraintsIfNeeded(
        PropertyInterface $existing,
        PropertyInterface $incoming,
        ?JsonSchema $rebuildFrom,
        ?SchemaProcessor $schemaProcessor,
        ?Schema $schema,
    ): void {
        if ($rebuildFrom === null || $schemaProcessor === null || $schema === null) {
            return;
        }

        $this->reapplyTypeSpecificConstraints($existing, $incoming, $rebuildFrom, $schemaProcessor, $schema);
    }

    /**
     * After allOf-style type narrowing strips $existing's TypeCheckValidator (it no longer
     * reflects the merged, possibly-narrower type), re-run the draft's type-specific modifiers
     * from $rebuildFrom's JSON with 'type' overridden to $existing's merged effective type. This
     * rebuilds the TypeCheckValidator and re-transfers range constraints (minimum, maximum, …)
     * using the correct type-check function for the effective type (e.g. is_int after narrowing
     * from number to integer).
     *
     * The keywords of an array are taken over from $incoming instead (see takeOverArrayKeywords()).
     *
     * Only operates for single scalar types. Multi-type and untyped results use different
     * validation paths and are left untouched.
     */
    private function reapplyTypeSpecificConstraints(
        PropertyInterface $existing,
        PropertyInterface $incoming,
        JsonSchema $rebuildFrom,
        SchemaProcessor $schemaProcessor,
        Schema $schema,
    ): void {
        $effectiveType = $existing->getType(true);

        if ($effectiveType === null || count($effectiveType->getNames()) !== 1) {
            return;
        }

        $effectiveTypeName           = $effectiveType->getNames()[0];
        $effectiveTypeJsonSchemaName = TypeConverter::phpToJsonSchema($effectiveTypeName);
        $rebuildFromWithEffectiveType = $rebuildFrom->withJson(
            array_merge($rebuildFrom->getJson(), ['type' => $effectiveTypeJsonSchemaName]),
        );

        $builtDraft = $schemaProcessor->getGeneratorConfiguration()->getBuiltDraft($rebuildFromWithEffectiveType);

        foreach ($builtDraft->getCoveredTypes($effectiveTypeJsonSchemaName) as $coveredType) {
            if ($coveredType->getType() === 'any') {
                continue;
            }

            foreach ($coveredType->getModifiers() as $modifier) {
                if ($effectiveTypeName === 'array' && $modifier instanceof AbstractValidatorFactory) {
                    continue;
                }

                $countBefore = count($existing->getValidators());
                $modifier->modify($schemaProcessor, $schema, $existing, $rebuildFromWithEffectiveType);

                if ($modifier instanceof AbstractValidatorFactory && ($modifierKey = $modifier->getKey()) !== null) {
                    foreach (array_slice($existing->getValidators(), $countBefore) as $validatorWrapper) {
                        $validatorWrapper->setSource($modifierKey, $rebuildFromWithEffectiveType);
                    }
                }
            }
        }

        if ($effectiveTypeName === 'array') {
            $this->takeOverArrayKeywords($existing, $incoming, $schemaProcessor->getGeneratorConfiguration());
        }
    }

    /**
     * Adds the validators of the array keywords of $incoming to $existing. The checks of an array don't depend on the
     * type the merge results in, so nothing has to be rebuilt for a narrowed type.
     *
     * Building them once more from the JSON of $incoming was rejected: the JSON says less than the property. A `$ref`
     * inside of the keywords (`items`, `contains`, ...) is relative to the document of $incoming, $existing may belong
     * to another document, where the same reference leads to a different definition or to none. The JSON of a reference
     * next to other keywords doesn't hold the reference, so a rebuilt unevaluatedItems rejected the items the
     * referenced definition evaluates.
     *
     * The draft of the schema a validator was built from decides whether its keyword belongs to an array, not the
     * draft of $incoming: the property of a Draft 2019-09 schema holds the validator of the `prefixItems` of a Draft
     * 2020-12 definition it references, a keyword its own draft doesn't know.
     */
    private function takeOverArrayKeywords(
        PropertyInterface $existing,
        PropertyInterface $incoming,
        GeneratorConfiguration $generatorConfiguration,
    ): void {
        foreach ($incoming->getValidators() as $validatorWrapper) {
            $validator = $validatorWrapper->getValidator();
            $keywordSchema = $validator instanceof AbstractPropertyValidator ? $validator->getKeywordSchema() : null;
            $draft = $generatorConfiguration->getBuiltDraft($keywordSchema ?? $incoming->getJsonSchema());

            if (!in_array($validatorWrapper->getSourceKey(), $draft->getKeywordsForType('array'), true)) {
                continue;
            }

            $existing->addValidator(
                $validator->withProperty($existing),
                $validatorWrapper->getPriority(),
                $validatorWrapper->getSourceKey(),
            );
        }
    }

    /**
     * anyOf / oneOf: widen the existing type to the union of all observed branch types.
     *
     * 'null' in the name list is promoted to nullable=true rather than kept as a type name,
     * so the render pipeline does not emit "string|null|null". Any nullable=true already set
     * on either side (e.g. from cloneTransferredProperty) is propagated.
     */
    private function applyAnyOfOneOfUnion(
        PropertyInterface $existing,
        PropertyInterface $incoming,
    ): void {
        $existingOutput = $existing->getType(true);
        $incomingOutput = $incoming->getType(true);

        $allNames = array_merge($existingOutput->getNames(), $incomingOutput->getNames());

        $hasNull = in_array('null', $allNames, true)
            || $existingOutput->isNullable() === true
            || $incomingOutput->isNullable() === true;
        $nonNullNames = array_values(array_filter($allNames, fn(string $typeName): bool => $typeName !== 'null'));

        if (!$nonNullNames) {
            return;
        }

        $mergedType = new PropertyType($nonNullNames, $hasNull ? true : null);

        // Declarations of the same type may still describe different values: the branches validate the items of an
        // array against their own item schemas, the property holds the items of the branch which accepts the array.
        // The type hint lists the items of every declaration. Keeping the type hint of the first declaration was
        // rejected: it announced the items of the first branch for an array which another branch accepted.
        if ($mergedType->getNames() === $existingOutput->getNames()) {
            $existing->addTypeHintDecorator(new CompositionTypeHintDecorator($incoming));
        }

        if (
            $mergedType->getNames() === $existingOutput->getNames()
            && $mergedType->isNullable() === $existingOutput->isNullable()
        ) {
            return;
        }

        $existing->setType($mergedType, $mergedType);
        $existing->filterValidators(
            static fn(Validator $validator): bool =>
                !($validator->getValidator() instanceof TypeCheckInterface),
        );

        // The members which the incoming declaration contributes are annotated by the incoming declaration, e.g. an
        // array by its items ("string|int[]", not "string|array"), whether it declares one type or a type list.
        // Transferring the ArrayTypeHintDecorator of the incoming declaration was rejected: a type list carries none,
        // its items were dropped ("bool|array|string").
        $contributedMembers = array_diff($incomingOutput->getNames(), $existingOutput->getNames());

        if ($contributedMembers) {
            $existing->addTypeHintDecorator(
                new UnionMemberTypeHintDecorator($existing, array_fill_keys($contributedMembers, $incoming)),
            );
        }
    }

    /**
     * Whether a declaration allows a null value. Its type check knows the declared types, its type doesn't (see
     * addTypeCheckOfNarrowedType()). A property without a type check is typed by its composition, whose branches check
     * the value.
     */
    private static function declaresNull(PropertyInterface $property): bool
    {
        foreach ($property->getValidators() as $validator) {
            $validator = $validator->getValidator();

            if ($validator instanceof TypeCheckInterface) {
                return in_array('null', $validator->getTypes(), true);
            }
        }

        return $property->getType(true)?->isNullable() === true;
    }

    /**
     * The names of $type with 'null' when the type declares null itself (nullable=true for a type list containing
     * null). Undecided nullability (implicit null) is not taken into account, see resolveEffectiveIntersection().
     *
     * @return string[]
     */
    private static function declaredTypeSet(PropertyType $type): array
    {
        return $type->isNullable() === true ? [...$type->getNames(), 'null'] : $type->getNames();
    }

    /**
     * Build the effective type name set for one side of an allOf intersection.
     *
     * The effective set is the declared names plus 'null' when:
     * - the PropertyType explicitly marks itself as nullable (nullable=true), or
     * - the PropertyType has undecided nullability (nullable=null), implicitNull is enabled,
     *   and the property is not required (so the render layer would add null anyway).
     *
     * @return string[]
     */
    private function buildEffectiveTypeSet(
        PropertyType $type,
        bool $isRequired,
        bool $implicitNull,
    ): array {
        $names = $type->getNames();

        if (
            $type->isNullable() === true
            || ($type->isNullable() === null && $implicitNull && !$isRequired)
        ) {
            $names[] = 'null';
        }

        return $names;
    }
}
