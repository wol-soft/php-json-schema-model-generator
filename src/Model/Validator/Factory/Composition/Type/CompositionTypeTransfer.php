<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Composition\Type;

use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Utils\TypeCheck;
use PHPModelGenerator\Utils\TypeIntersection;

/**
 * Derives the type of a property from the branches of its allOf, anyOf or oneOf (or of its then / else) once they are
 * resolved: the intersection of the branch types for allOf, their union for anyOf / oneOf, each narrowed to the type
 * the property declares itself.
 */
class CompositionTypeTransfer
{
    /**
     * After all composition branches resolve, derive the parent property's type from the
     * branch types and apply it. Skips when any branch has a nested schema (object merging
     * is handled elsewhere).
     *
     * Conflicting branch types are not detected here: BranchTypeConflictChecker owns
     * every generation-time type conflict of a composition and runs before this method, whether
     * the type transfer proceeds or is skipped. Asserting the allOf conflict from here as well was
     * rejected: the question "are these branches in conflict" would be answered from two places,
     * and a post processor recomputing the type (EnumPostProcessor) has nothing to assert, as the
     * schema was checked when it was processed.
     *
     * allOf: intersect all typed branch types — only values satisfying every branch simultaneously
     * are valid, so the PHP type is the intersection. Branches with no declared type impose no
     * constraint and are excluded from the intersection. An empty intersection (contradictory
     * branch types) was already rejected by BranchTypeConflictChecker.
     *
     * anyOf / oneOf: union of all typed branch types — at least one branch must pass, so the PHP
     * type is the union. An untyped branch accepts every value, making the composition satisfied
     * by any input; the property's type hint is removed (remains mixed) in that case. A branch
     * that resolves to an object (nested schema) alongside a scalar-typed sibling branch is not a
     * conflict here: unlike allOf, anyOf/oneOf allow a value to satisfy either shape, so no check
     * is needed.
     *
     * Also used outside the composition factories (e.g. EnumPostProcessor) after a post processor has
     * mutated branch types and needs the parent's native type recomputed from the updated branches.
     *
     * @param bool $isAllOf true for allOf, false for anyOf/oneOf.
     * @param CompositionPropertyDecorator[] $compositionProperties
     */
    public function transfer(
        PropertyInterface $property,
        array $compositionProperties,
        bool $isAllOf,
    ): void {
        foreach ($compositionProperties as $compositionProperty) {
            if ($compositionProperty->getNestedSchema() !== null) {
                return;
            }
        }

        // allOf: a true branch contributes no constraint, so it is excluded from the type computation.
        // anyOf / oneOf: a true branch accepts every value the property accepts itself, so it contributes the declared
        // type to the union, like an untyped branch which inherits the declared type (`{}` under a declared number is a
        // number branch). Without a declared type it accepts every value and the property stays untyped. Leaving a
        // declared property untouched by a true branch was rejected: a number kept its int-to-float cast, so next to
        // an integer branch `[integer, true]` behaved unlike `[integer, {}]` (oneOf accepted, as 5.0, the int 5
        // matching both branches).
        $activeBranches = array_values(array_filter(
            $compositionProperties,
            static fn(CompositionPropertyDecorator $compositionProperty): bool =>
                !$compositionProperty->isAlwaysTrueBranch(),
        ));
        $alwaysTrueTypeNames = [];

        if (!$isAllOf && count($activeBranches) < count($compositionProperties)) {
            $alwaysTrueTypeNames = DeclaredTypeNames::ofProperty($property);

            if ($alwaysTrueTypeNames === null) {
                return;
            }
        }

        $hasBranchWithRequiredProperty = array_filter(
            $activeBranches,
            static fn(CompositionPropertyDecorator $branch): bool => $branch->isRequired(),
        ) !== [];

        $hasBranchWithOptionalProperty = $isAllOf
            ? !$hasBranchWithRequiredProperty
            : array_filter(
                $activeBranches,
                static fn(CompositionPropertyDecorator $branch): bool => !$branch->isRequired(),
            ) !== [];

        if ($isAllOf) {
            self::transferAllOfType($property, $compositionProperties, $hasBranchWithOptionalProperty);
            return;
        }

        self::transferAnyOfOneOfType(
            $property,
            $activeBranches,
            $hasBranchWithOptionalProperty,
            $alwaysTrueTypeNames,
        );
    }

    /**
     * Narrows the primitive non-null type names derived from the branches to the non-null names the
     * property declares itself, so the declared type takes part in the type hint instead of being
     * replaced by the branch types.
     *
     * Class names are passed through untouched. They are produced from the declared type, not
     * declared by it: the enum post processor rewrites the branches of a `type: string` property to
     * enum classes, and the property then returns such an enum object. Intersecting the class names
     * with the declared `string` would drop them, leaving a `?string` type hint on a getter which
     * returns an enum and throws a TypeError.
     *
     * @param string[] $nonNullNames
     *
     * @return string[]
     */
    private static function narrowToDeclaredType(PropertyInterface $property, array $nonNullNames): array
    {
        $declaredNonNullNames = array_values(array_filter(
            DeclaredTypeNames::ofProperty($property) ?? [],
            static fn(string $typeName): bool => $typeName !== 'null',
        ));

        if ($declaredNonNullNames === []) {
            return $nonNullNames;
        }

        $primitiveNames = array_values(array_filter($nonNullNames, TypeCheck::isPrimitive(...)));
        $classNames = array_values(array_diff($nonNullNames, $primitiveNames));

        return array_merge(TypeIntersection::compute($primitiveNames, $declaredNonNullNames), $classNames);
    }

    /**
     * Derive and apply the parent property's type using allOf intersection semantics.
     *
     * Only typed branches (those that declare a type keyword) constrain the intersection.
     * Untyped branches impose no type restriction and are excluded. Null is valid only when
     * ALL typed branches allow it.
     *
     * Does not throw: an empty non-null intersection is already rejected by
     * BranchTypeConflictChecker, called unconditionally before transfer(), so
     * by the time we get here an empty intersection can only mean "every branch allows null"
     * rather than a genuine conflict.
     *
     * @param CompositionPropertyDecorator[] $compositionProperties
     */
    private static function transferAllOfType(
        PropertyInterface $property,
        array $compositionProperties,
        bool $hasBranchWithOptionalProperty,
    ): void {
        $constrainingBranches = DeclaredTypeNames::constrainingBranches($compositionProperties);

        if (empty($constrainingBranches)) {
            // No typed branches — no type constraint to apply.
            return;
        }

        [$nonNullNames, $allBranchesAllowNull] = DeclaredTypeNames::intersectAllOfBranches($constrainingBranches);

        if (empty($nonNullNames)) {
            // Only null survives the intersection; the null-processor path handles pure-null types.
            return;
        }

        $nonNullNames = self::narrowToDeclaredType($property, $nonNullNames);

        if (!$nonNullNames) {
            // The branches don't overlap the declared type: the allOf can never be satisfied. It is
            // only accepted inside a branch of another composition (see BranchTypeConflictChecker),
            // where the property keeps its declared type.
            return;
        }

        $nullable = (($allBranchesAllowNull && !self::declaredTypeExcludesNull($property))
            || $hasBranchWithOptionalProperty) ? true : null;
        $property->setType(new PropertyType($nonNullNames, $nullable));
    }

    /**
     * Whether the property can never hold null whatever its branches allow: it declares a type
     * without `null` and is required, so its own type check rejects null (implicit null only
     * applies to optional properties) and it is never absent. A branch allowing null is then dead
     * for the null and must not make the type hint nullable. An optional property is nullable
     * anyway, as it is null whenever it is absent, so its null branches are kept.
     */
    private static function declaredTypeExcludesNull(PropertyInterface $property): bool
    {
        $declaredTypeNames = DeclaredTypeNames::ofProperty($property);

        return $declaredTypeNames !== null
            && !in_array('null', $declaredTypeNames, true)
            && $property->isRequired();
    }

    /**
     * Derive and apply the parent property's type using anyOf/oneOf union semantics.
     *
     * Branches are partitioned into three categories:
     * - Typed (getType() !== null): contribute their names to the union.
     * - Explicit null-type ({type:null}): getType() is null but typeHint contains 'null';
     *   contributes nullable=true to the result, unless the declared type of the property
     *   excludes null (see declaredTypeExcludesNull()), which makes the branch dead.
     * - Truly untyped ({}): getType() is null and typeHint does not contain 'null'; the branch
     *   accepts every value, so the composition is always satisfiable and no type hint applies.
     *
     * A truly untyped branch causes early return without setting a type (property remains mixed),
     * matching the behaviour of PropertyMerger::mergeNullableBranch for object-level compositions.
     * An explicit null-type branch ({type:null}) is NOT treated as untyped — it adds nullable=true
     * to the typed union rather than removing the type hint.
     *
     * @param CompositionPropertyDecorator[] $compositionProperties the branches which aren't `true`
     * @param string[] $alwaysTrueTypeNames the declared type of the property if it has a `true` branch, which accepts
     *                                      every value of the declared type
     */
    private static function transferAnyOfOneOfType(
        PropertyInterface $property,
        array $compositionProperties,
        bool $hasBranchWithOptionalProperty,
        array $alwaysTrueTypeNames,
    ): void {
        $hasExplicitNullBranch = in_array('null', $alwaysTrueTypeNames, true);

        foreach ($compositionProperties as $compositionProperty) {
            if ($compositionProperty->getType() !== null) {
                continue;
            }

            if (str_contains($compositionProperty->getTypeHint(), 'null')) {
                // Explicit null-type branch ({type: null}): contributes nullable=true.
                $hasExplicitNullBranch = true;
            } else {
                // Truly untyped branch ({}): any value is valid, so the composition is
                // always satisfiable — no type hint is appropriate for this property.
                return;
            }
        }

        $typedBranches = array_values(array_filter(
            $compositionProperties,
            static fn(CompositionPropertyDecorator $branch): bool => $branch->getType() !== null,
        ));

        $alwaysTrueNonNullNames = array_values(array_filter(
            $alwaysTrueTypeNames,
            static fn(string $typeName): bool => $typeName !== 'null',
        ));

        if (empty($typedBranches) && $alwaysTrueNonNullNames === []) {
            // Only explicit null branches; no scalar type to build a union from.
            return;
        }

        $allNames = array_merge([], ...array_map(
            static fn(CompositionPropertyDecorator $branch): array => $branch->getType()->getNames(),
            $typedBranches,
        ));

        $hasNull = ($hasExplicitNullBranch || in_array('null', $allNames, true))
            && !self::declaredTypeExcludesNull($property);

        // Every branch is narrowed to the declared type on its own before the union is built.
        // Building the union first and narrowing it afterwards was rejected: an integer and a
        // number branch under a declared number would give [int, float] ∩ [float] = [float],
        // dropping the int the integer branch accepts (int is a subtype of float only within a
        // single intersection). Union of the narrowed branches is [int] ∪ [float] = [int, float].
        $nonNullNames = array_values(array_unique(array_merge($alwaysTrueNonNullNames, ...array_map(
            static fn(CompositionPropertyDecorator $branch): array => self::narrowToDeclaredType(
                $property,
                array_values(array_filter(
                    $branch->getType()->getNames(),
                    static fn(string $typeName): bool => $typeName !== 'null',
                )),
            ),
            $typedBranches,
        ))));

        if (!$nonNullNames) {
            return;
        }

        $nullable = ($hasNull || $hasBranchWithOptionalProperty) ? true : null;
        $property->setType(new PropertyType($nonNullNames, $nullable));
    }
}
