<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Composition\Type;

use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Utils\CompositionBranchPosition;
use PHPModelGenerator\Utils\TypeIntersection;
use PHPModelGenerator\Utils\TypeNameFormatter;

/**
 * The generation-time type conflicts of a composition: allOf branches contradicting each other, and branch types which
 * don't overlap the type the property declares itself.
 */
class BranchTypeConflictChecker
{
    public function __construct(private readonly GeneratorConfiguration $generatorConfiguration)
    {}

    /**
     * The single entry point for the generation-time type conflicts of a composition, called once
     * every branch is resolved and before CompositionTypeTransfer::transfer(). For allOf, the branches are
     * checked against each other first (see assertNoAllOfConflict()). Then the `type` of every
     * branch is checked against the `type` declared on the property the composition belongs to.
     * The property validates its own declared type independently of the composition, so a branch
     * type which does not overlap it can never match:
     *
     * - allOf: every branch must hold, so one disjoint branch makes the schema unsatisfiable and
     *   is rejected.
     * - anyOf / oneOf: a disjoint branch is dead but another branch may still match, so it is
     *   reported with a warning. Only when every branch is dead no value can be valid and the
     *   schema is rejected. Rejecting every dead branch was considered and dropped: a partly
     *   irrelevant branch is valid JSON Schema.
     *
     * The declared type is read from the `type` keyword of the property schema, not from
     * PropertyInterface::getType(): the latter may already have been replaced by a filter's output
     * type or by an earlier composition, while a branch `type` always validates the raw input.
     * Comparing against the output type of a filter was rejected - a `{type: integer}` branch under
     * a string-to-int filter must validate the raw input, so matching it against the output type
     * would let the string '50' pass a `type: integer` check after the transformation.
     *
     * Implicit null widens the declared type to "T | null" for exactly the properties it applies
     * to: implicit null enabled and the property not required. For any other property a `null`
     * branch stays a contradiction.
     *
     * Branches without a `type` keyword (and always-true branches) constrain no type and never
     * conflict. A branch which inherited the property type (see BranchTypeInheritance) overlaps
     * the declared type by construction.
     *
     * A composition which belongs to a branch of an anyOf, oneOf, not, if, then or else - directly,
     * or through the properties and items of an object or array schema in the branch - only makes
     * that branch dead (or the not always hold) while the schema stays satisfiable, so its
     * conflicts are reported with a warning for each disjoint branch instead of failing the
     * generation - see CompositionBranchPosition::isInsideNonAllOfBranch(). Failing the generation
     * there was rejected: `{"type": "string", "not": {"allOf": [{"type": "integer"}]}}` accepts
     * every string. The warnings name the pointer of the dead branch, as the property name alone
     * doesn't locate a branch nested in further compositions.
     *
     * The conflict of allOf branches with each other keeps failing the generation in every position:
     * branches which contradict each other are an authoring error whatever encloses them, while a
     * branch disjoint from the declared type may be a deliberately tolerant variant.
     *
     * @param CompositionPropertyDecorator[] $compositionProperties
     *
     * @throws SchemaException when an allOf branch is disjoint from the declared type, or when no
     *                         anyOf / oneOf branch overlaps it, unless the composition belongs to
     *                         a branch of another composition.
     */
    public function assertSatisfiable(
        PropertyInterface $property,
        array $compositionProperties,
        string $keyword,
    ): void {
        // Branches contradicting each other is the more specific diagnostic and has to win over a
        // conflict with the declared type: the declared type of a schema which becomes a class is
        // the internal object marker, so e.g. an object branch next to a string branch conflicts
        // with the declared type as well, but the cause is the two branches.
        if ($keyword === 'allOf') {
            $this->assertNoAllOfConflict($property, $compositionProperties);
        }

        $disjointBranches = $this->getBranchesDisjointFromDeclaredType($property, $compositionProperties);

        if ($disjointBranches === []) {
            return;
        }

        // The messages name the types as the author wrote them (`number`, not the PHP type `float`),
        // formatted like the other composition diagnostics.
        $declaredType = TypeNameFormatter::fromJsonTypes($property->getJsonSchema()->getJson()['type']);
        $isFatal = !CompositionBranchPosition::isInsideNonAllOfBranch($property->getJsonSchema()->getPointer());

        if ($isFatal && $keyword === 'allOf') {
            throw new SchemaException(
                sprintf(
                    "Property '%s' is declared with type %s which conflicts with the type %s of allOf branch #%d"
                        . ' (file %s): allOf requires all constraints to hold simultaneously,'
                        . ' making this schema unsatisfiable',
                    $property->getName(),
                    $declaredType,
                    self::formatBranchType(reset($disjointBranches)),
                    key($disjointBranches) + 1,
                    $property->getJsonSchema()->getFile(),
                ),
                $property->getJsonSchema(),
            );
        }

        if ($isFatal && count($disjointBranches) === count($compositionProperties)) {
            throw new SchemaException(
                sprintf(
                    "Property '%s' is declared with type %s which conflicts with the types %s of all %s branches"
                        . ' (file %s): %s requires at least one branch to be satisfied,'
                        . ' making this schema unsatisfiable',
                    $property->getName(),
                    $declaredType,
                    implode(', ', array_map(self::formatBranchType(...), $disjointBranches)),
                    $keyword,
                    $property->getJsonSchema()->getFile(),
                    $keyword,
                ),
                $property->getJsonSchema(),
            );
        }

        foreach ($disjointBranches as $index => $disjointBranch) {
            $this->generatorConfiguration->getLogger()->warning(
                "{keyword} branch #{branch} at '{pointer}' for property '{property}' in file {file} declares the"
                    . ' type {branchType} which does not overlap the declared type {declaredType} and can never be'
                    . ' satisfied',
                [
                    'keyword' => $keyword,
                    'branch' => $index + 1,
                    'pointer' => $disjointBranch->getBranchSchema()->getPointer(),
                    'property' => $property->getName(),
                    'file' => $property->getJsonSchema()->getFile(),
                    'branchType' => self::formatBranchType($disjointBranch),
                    'declaredType' => $declaredType,
                ],
            );
        }
    }

    /**
     * The generation-time type conflicts of an if / then / else: a `then` or `else` whose `type` doesn't overlap the
     * type declared on the property, read and widened by implicit null like for assertSatisfiable(). Such a branch
     * only rejects the values which select it, so it is dead like a disjoint anyOf / oneOf branch and reported with a
     * warning, also when the other branch is absent. Rejecting the schema for a single dead branch was rejected: the
     * values selecting the other branch are valid. When both branches are dead every value fails the branch its
     * condition selects and the schema is rejected, unless the if / then / else belongs to a branch of an anyOf,
     * oneOf, not, if, then or else, which it only makes dead.
     *
     * The declared type is read from the `type` keyword, not from PropertyInterface::getType(): reading the type of
     * the property was rejected, it is the output type of a filter and it ignores implicit null, so a `null` then of
     * an optional property was rejected although the generated class accepts null there.
     *
     * The `if` itself is not checked: a condition which never holds makes the then branch unreachable rather than
     * rejecting a value, a diagnostic which needs its own decision (like a `not` which always holds).
     *
     * @throws SchemaException when both the then and the else branch are disjoint from the declared type
     */
    public function assertConditionalSatisfiable(
        PropertyInterface $property,
        ?CompositionPropertyDecorator $thenProperty,
        ?CompositionPropertyDecorator $elseProperty,
    ): void {
        $disjointBranches = $this->getBranchesDisjointFromDeclaredType(
            $property,
            array_filter(['then' => $thenProperty, 'else' => $elseProperty]),
        );

        if ($disjointBranches === []) {
            return;
        }

        $declaredType = TypeNameFormatter::fromJsonTypes($property->getJsonSchema()->getJson()['type']);

        if (
            count($disjointBranches) === 2
            && !CompositionBranchPosition::isInsideNonAllOfBranch($property->getJsonSchema()->getPointer())
        ) {
            throw new SchemaException(
                sprintf(
                    "Property '%s' is declared with type %s which conflicts with the type %s of the then branch and"
                        . ' the type %s of the else branch (file %s): every value fails the branch its condition'
                        . ' selects, making this schema unsatisfiable',
                    $property->getName(),
                    $declaredType,
                    self::formatBranchType($disjointBranches['then']),
                    self::formatBranchType($disjointBranches['else']),
                    $property->getJsonSchema()->getFile(),
                ),
                $property->getJsonSchema(),
            );
        }

        foreach ($disjointBranches as $keyword => $disjointBranch) {
            $this->generatorConfiguration->getLogger()->warning(
                "'{keyword}' branch at '{pointer}' for property '{property}' in file {file} declares the type"
                    . ' {branchType} which does not overlap the declared type {declaredType} and can never be'
                    . ' satisfied',
                [
                    'keyword' => $keyword,
                    'pointer' => $disjointBranch->getBranchSchema()->getPointer(),
                    'property' => $property->getName(),
                    'file' => $property->getJsonSchema()->getFile(),
                    'branchType' => self::formatBranchType($disjointBranch),
                    'declaredType' => $declaredType,
                ],
            );
        }
    }

    /**
     * The branches whose own `type` doesn't overlap the type declared on $property (see isDisjointFromDeclaredType())
     *
     * @param array<int|string, CompositionPropertyDecorator> $compositionProperties
     *
     * @return array<int|string, CompositionPropertyDecorator> the disjoint branches with their keys
     */
    private function getBranchesDisjointFromDeclaredType(
        PropertyInterface $property,
        array $compositionProperties,
    ): array {
        return array_filter(
            $compositionProperties,
            fn(CompositionPropertyDecorator $branch): bool => $this->isDisjointFromDeclaredType($property, $branch),
        );
    }

    /**
     * Why $branch can never be satisfied by a value of the type declared on $property (its own `type` doesn't overlap
     * the declared one), null if its type overlaps the declared type or one of them declares none
     */
    public function describeDisjointBranch(PropertyInterface $property, CompositionPropertyDecorator $branch): ?string
    {
        if (!$this->isDisjointFromDeclaredType($property, $branch)) {
            return null;
        }

        return sprintf(
            'its type %s does not overlap the declared type %s',
            self::formatBranchType($branch),
            TypeNameFormatter::fromJsonTypes($property->getJsonSchema()->getJson()['type']),
        );
    }

    /**
     * Whether the own `type` of $branch doesn't overlap the type declared on $property. Implicit null widens the
     * declared type to "T | null" for exactly the properties it applies to: implicit null enabled and the property not
     * required. A branch without a `type` keyword constrains no type and never conflicts.
     */
    private function isDisjointFromDeclaredType(PropertyInterface $property, CompositionPropertyDecorator $branch): bool
    {
        $effectiveTypeNames = DeclaredTypeNames::ofProperty($property);
        $branchTypeNames = DeclaredTypeNames::ofBranch($branch);

        if ($effectiveTypeNames === null || $branchTypeNames === null) {
            return false;
        }

        if (
            !($property instanceof BaseProperty)
            && !$property->isRequired()
            && $this->generatorConfiguration->isImplicitNullAllowed()
        ) {
            $effectiveTypeNames[] = 'null';
        }

        return TypeIntersection::compute($effectiveTypeNames, $branchTypeNames) === [];
    }

    private static function formatBranchType(CompositionPropertyDecorator $branch): string
    {
        return TypeNameFormatter::fromJsonTypes($branch->getJsonSchema()->getJson()['type']);
    }

    /**
     * Single entry point for "do these allOf branches contradict each other". allOf requires
     * every branch to hold simultaneously for the same value, so a contradiction can arise in two
     * distinct ways, depending on whether any branch resolved to a nested schema:
     *
     * - At least one branch has a nested schema: an object-ASSERTING branch (nested schema plus a
     *   non-null getType()) can never be satisfied at the same time as an explicit scalar-typed
     *   sibling branch — see assertNoObjectScalarTypeConflict(). A branch with a nested schema
     *   that does NOT assert object-ness (an object-describing branch, vacuously satisfied by
     *   non-objects) does not conflict with anything and is handled inside that check too.
     * - No branch has a nested schema: every typed branch's declared type must have a non-empty
     *   intersection with every other typed branch's — see assertScalarTypeIntersectionIsNonEmpty().
     *
     * These two cases are mutually exclusive, decided purely by whether any branch in
     * $compositionProperties carries a nested schema, so exactly one of the two checks below ever
     * runs for a given call. Unifying them behind one method - rather than reaching each
     * independently from a different call site, as before - keeps "are these allOf branches in
     * conflict" a single assertion topic with a single entry point.
     *
     * @param CompositionPropertyDecorator[] $compositionProperties
     *
     * @throws SchemaException when allOf branches declare conflicting types, including an
     *                          object-shaped branch conflicting with a scalar-typed branch.
     */
    private function assertNoAllOfConflict(
        PropertyInterface $property,
        array $compositionProperties,
    ): void {
        foreach ($compositionProperties as $compositionProperty) {
            if ($compositionProperty->getNestedSchema() !== null) {
                $this->assertNoObjectScalarTypeConflict($property, $compositionProperties);
                return;
            }
        }

        $this->assertScalarTypeIntersectionIsNonEmpty($property, $compositionProperties);
    }

    /**
     * A branch that genuinely ASSERTS object-ness always requires the value to be an object.
     * allOf requires every branch to hold simultaneously for the same value, so any sibling
     * branch with an explicit scalar type (string, integer, number, boolean, array, or null) can
     * never be satisfied at the same time as an object-asserting branch — the schema is
     * unsatisfiable.
     *
     * A resolved nested schema alone does not mean a branch asserts object-ness: a guarded
     * (object-describing) branch - e.g. a bare `properties`/`required` shape with no `type` -
     * also gets a nested schema (PropertyFactory::createObjectProperty()), but is vacuously
     * satisfied by non-object values, so it does not conflict with a scalar sibling. The guarded
     * wiring PropertyFactory::createObjectProperty() applies for such a branch (an ObjectModifier
     * built with asserting: false) resets its type to null, while PropertyFactory::wireObjectProperty()
     * types an asserting branch as 'object' - getType() is therefore the signal that distinguishes
     * the two, not getNestedSchema() alone.
     *
     * This case is invisible to assertScalarTypeIntersectionIsNonEmpty()'s type intersection,
     * which only inspects branches with a scalar getType() and is only ever reached (via
     * assertNoAllOfConflict()) when no branch has a nested schema. Without this check the
     * conflict previously went undetected: at the schema root it instead surfaced as a confusing
     * generic "No nested schema for composed property" crash (the scalar branch has no nested
     * schema, which SchemaProcessor::transferComposedPropertiesToSchema() requires
     * unconditionally), and nested inside a property it produced no generation-time diagnostic at
     * all — only an allOf validator that rejects every possible input at runtime.
     *
     * @param CompositionPropertyDecorator[] $compositionProperties
     *
     * @throws SchemaException when a scalar-typed branch coexists with an object-asserting branch.
     */
    private function assertNoObjectScalarTypeConflict(
        PropertyInterface $property,
        array $compositionProperties,
    ): void {
        $hasAssertingObjectBranch = array_filter(
            $compositionProperties,
            static fn(CompositionPropertyDecorator $compositionProperty): bool =>
                $compositionProperty->getNestedSchema() !== null && $compositionProperty->getType() !== null,
        ) !== [];

        if (!$hasAssertingObjectBranch) {
            return;
        }

        $hasConflictingScalarBranch = array_filter(
            $compositionProperties,
            static fn(CompositionPropertyDecorator $compositionProperty): bool =>
                $compositionProperty->getNestedSchema() === null
                && $compositionProperty->getType() !== null
                && !$compositionProperty->isAlwaysTrueBranch()
                && !self::branchPermitsObjectValues($compositionProperty),
        ) !== [];

        if ($hasConflictingScalarBranch) {
            $this->reportConflictingAllOfTypes($property);
        }
    }

    /**
     * Whether $branch's own declared `type` lists "object" among the types it accepts.
     *
     * A branch reaching assertNoObjectScalarTypeConflict()'s scalar filter has no nested schema,
     * which for a single-typed branch does mean it is scalar - but a MULTI-type declaration such
     * as `["object", "null"]` has none either: PropertyFactory::createMultiTypeProperty() sets the
     * nested schema on the object SUB-property it builds, and that sub-property is reachable only
     * through a PropertyTransferDecorator, never from the branch. Reading the declared type is
     * therefore the only way to tell a genuinely scalar branch from one that accepts objects too.
     * Without it, `allOf: [<object branch>, {"type": ["object", "null"]}]` - satisfiable by any
     * object, and the canonical "referenced type, but nullable" shape - is rejected as
     * unsatisfiable.
     *
     * Deliberately NOT decided via ObjectShapeResolver: that answers "does this branch ASSERT
     * object-ness", which a multi-type branch deliberately does not (it classifies as Blocking
     * there, precisely so a sibling is not routed through the object path on its account). The
     * question here is the weaker "can an object satisfy this branch at all", and conflating the
     * two is what produces the false rejection above.
     *
     * Both schemas are consulted because they carry the declaration for different branch shapes:
     * getBranchSchema() holds an inline `type`, while getJsonSchema() proxies to the resolved
     * target of a `$ref` branch, which is where that branch's `type` actually lives.
     */
    private static function branchPermitsObjectValues(CompositionPropertyDecorator $branch): bool
    {
        foreach ([$branch->getBranchSchema(), $branch->getJsonSchema()] as $branchSchema) {
            if (in_array('object', (array) ($branchSchema->getJson()['type'] ?? []), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws SchemaException
     */
    private function reportConflictingAllOfTypes(PropertyInterface $property): void
    {
        $jsonSchema = $property->getJsonSchema();
        if (CompositionBranchPosition::isInsideNonAllOfBranch($jsonSchema->getPointer())) {
            $this->generatorConfiguration->getLogger()->warning(
                "Property '{property}' at '{pointer}' in file {file} has conflicting types in allOf branches",
                [
                    'property' => $property->getName(),
                    'pointer' => $jsonSchema->getPointer(),
                    'file' => $jsonSchema->getFile(),
                ],
            );

            return;
        }

        throw new SchemaException(
            sprintf(
                "Property '%s' is defined with conflicting types in allOf composition branches"
                    . ' (file %s): allOf requires all constraints to hold simultaneously,'
                    . ' making this schema unsatisfiable',
                $property->getName(),
                $property->getJsonSchema()->getFile(),
            ),
            $property->getJsonSchema(),
        );
    }

    /**
     * Reachable only when NO branch has a nested schema — assertNoAllOfConflict() only ever
     * delegates here for that case, the object-vs-scalar case being covered separately by
     * assertNoObjectScalarTypeConflict(). Throws when the intersection of all typed branches'
     * scalar types is empty and at least one branch does not allow null - i.e. no value can
     * satisfy every branch's type constraint simultaneously.
     *
     * @param CompositionPropertyDecorator[] $compositionProperties
     *
     * @throws SchemaException
     */
    private function assertScalarTypeIntersectionIsNonEmpty(
        PropertyInterface $property,
        array $compositionProperties,
    ): void {
        $constrainingBranches = DeclaredTypeNames::constrainingBranches($compositionProperties);

        if (empty($constrainingBranches)) {
            // No typed branches — no type constraint, so nothing can conflict.
            return;
        }

        [$nonNullNames, $allBranchesAllowNull] = DeclaredTypeNames::intersectAllOfBranches($constrainingBranches);

        if (empty($nonNullNames) && !$allBranchesAllowNull) {
            $this->reportConflictingAllOfTypes($property);
        }
    }
}
