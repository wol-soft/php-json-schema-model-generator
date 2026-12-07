<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Composition\Type;

use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Utils\TypeConverter;
use PHPModelGenerator\Utils\TypeIntersection;

/**
 * The type names a composition works with: the types declared on the property owning the composition and on its
 * branches (in the generator-internal names, 'int' for `integer`, 'float' for `number`, ...), and the intersection of
 * the allOf branch types. Shared by the type conflict check (BranchTypeConflictChecker), the type transfer
 * (CompositionTypeTransfer), the type inheritance (BranchTypeInheritance) and the number retyping (NumberRetyper).
 *
 * Pure functions of the properties, so a static utility like TypeIntersection rather than a service.
 */
final class DeclaredTypeNames
{
    /**
     * The generator-internal type names of the `type` keyword of the property schema, or null when
     * the property declares no type.
     *
     * The internal 'base' dispatch type replaces the `type` of every schema which becomes a
     * generated class (the schema root and every nested object schema), erasing what the author
     * declared. Such a schema always describes an object, so it is read as 'object'. Skipping the
     * check for these schemas was rejected: the schema root is exactly where a contradicting branch
     * used to surface as an unrelated "No nested schema for composed property" failure.
     *
     * @return string[]|null
     */
    public static function ofProperty(PropertyInterface $property): ?array
    {
        return self::normalize($property->getJsonSchema()->getJson()['type'] ?? null);
    }

    /**
     * The generator-internal type names a branch declares in its own `type` keyword, or null for a
     * branch without one (including an always-true branch). The type is read from the JSON like
     * BranchTypeConflictChecker::branchPermitsObjectValues() does, because PropertyInterface::getType() of an untyped
     * branch carries the type BranchTypeInheritance passed down from the property, which would make it
     * indistinguishable from a branch declaring that type itself.
     *
     * Only the resolved schema is consulted: it is the branch schema itself for an inline branch
     * and the target for a `$ref` branch. Reading the branch schema first was rejected: keywords
     * next to a `$ref` are ignored by the drafts which suppress a reference's siblings, so a
     * `{"$ref": ..., "type": "string"}` branch would be read as a string branch although it is the
     * referenced object.
     *
     * @return string[]|null
     */
    public static function ofBranch(CompositionPropertyDecorator $branch): ?array
    {
        return self::normalize($branch->getJsonSchema()->getJson()['type'] ?? null);
    }

    /**
     * @param string|string[]|null $jsonType the value of a `type` keyword
     *
     * @return string[]|null
     */
    public static function normalize(string | array | null $jsonType): ?array
    {
        if ($jsonType === null) {
            return null;
        }

        return array_values(array_unique(array_map(
            static fn(string $typeName): string => $typeName === 'base'
                ? 'object'
                : TypeConverter::jsonSchemaToPHP($typeName),
            (array) $jsonType,
        )));
    }

    /**
     * @param CompositionPropertyDecorator[] $compositionProperties
     *
     * @return CompositionPropertyDecorator[] The branches that declare a type keyword and
     *                                        therefore constrain the allOf type intersection.
     */
    public static function constrainingBranches(array $compositionProperties): array
    {
        return array_values(array_filter(
            $compositionProperties,
            static fn(CompositionPropertyDecorator $branch): bool => $branch->getType() !== null,
        ));
    }

    /**
     * Intersects the non-null type names across all $constrainingBranches and reports whether
     * every one of them also allows null. Shared by BranchTypeConflictChecker (which
     * only needs to know whether the intersection came out empty) and CompositionTypeTransfer
     * (which needs the intersected names themselves to build the property's PropertyType), so the
     * intersection math itself has a single implementation.
     *
     * @param CompositionPropertyDecorator[] $constrainingBranches Branches with getType() !== null.
     *
     * @return array{0: string[], 1: bool} [nonNullNames, allBranchesAllowNull]
     */
    public static function intersectAllOfBranches(array $constrainingBranches): array
    {
        // Intersection of non-null type names across all typed branches.
        // TypeIntersection::compute handles int ⊂ float (integer is a subtype of number in JSON Schema).
        $nonNullSets = array_map(
            static fn(CompositionPropertyDecorator $branch): array => array_values(array_filter(
                $branch->getType()->getNames(),
                static fn(string $typeName): bool => $typeName !== 'null',
            )),
            $constrainingBranches,
        );
        $nonNullNames = array_shift($nonNullSets);
        foreach ($nonNullSets as $typeSet) {
            $nonNullNames = TypeIntersection::compute($nonNullNames, $typeSet);
        }

        // Null is valid in allOf only when ALL typed branches allow it.
        $allBranchesAllowNull = count(array_filter(
            $constrainingBranches,
            static fn(CompositionPropertyDecorator $branch): bool =>
                in_array('null', $branch->getType()->getNames(), true)
                || $branch->getType()->isNullable() === true,
        )) === count($constrainingBranches);

        return [$nonNullNames, $allBranchesAllowNull];
    }
}
