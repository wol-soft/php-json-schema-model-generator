<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

/**
 * Where a schema sits relative to the compositions above it, read from its JSON pointer. A schema which can't be
 * satisfied only fails the generation when every composition on the way to it requires it to hold (allOf). Below a
 * branch of an anyOf, oneOf, not, if, then or else it only makes that branch dead (or the not always hold), and a
 * value failing it can still be valid - also when it is a property of an object, or the items of an array, inside the
 * branch: the other branches still accept the value.
 *
 * The pointer is walked from the start and the keyword slots are consumed pairwise, like BranchNameResolver does, so a
 * property named like a composition keyword (`/properties/anyOf/allOf/0`) is not mistaken for the keyword. A definition
 * starts over: it is checked on its own, wherever it is referenced.
 */
class CompositionBranchPosition
{
    private const array COMPOSITION_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else'];

    // the keywords followed by a user chosen key, which is consumed together with the keyword
    private const array KEYED_KEYWORDS = ['properties', 'patternProperties', 'dependencies', 'dependentSchemas'];

    // the keywords holding definitions, which start over
    private const array DEFINITION_KEYWORDS = ['definitions', '$defs'];

    /**
     * Whether the schema at $pointer is a branch of any composition (allOf included), directly or through the branches
     * of further compositions, below the nearest property, item or definition
     */
    public static function isCompositionBranch(string $pointer): bool
    {
        return self::analyse($pointer)['compositionBranch'];
    }

    /**
     * Whether the schema at $pointer is a branch of an anyOf, oneOf, not, if, then or else, directly or through the
     * branches of further compositions, below the nearest property, item or definition. An allOf branch alone doesn't
     * count: whatever can't satisfy an allOf branch can't satisfy the allOf either.
     */
    public static function isDirectNonAllOfBranch(string $pointer): bool
    {
        return self::analyse($pointer)['directNonAllOfBranch'];
    }

    /**
     * The pointer of the innermost branch of an anyOf, oneOf, not, if, then or else the schema at $pointer sits in
     * (itself, or a branch above it, through compositions, properties and items, below the nearest definition), null
     * when the schema has to hold for its property or definition to be valid
     */
    public static function getEnclosingNonAllOfBranch(string $pointer): ?string
    {
        return self::analyse($pointer)['enclosingNonAllOfBranch'];
    }

    public static function isInsideNonAllOfBranch(string $pointer): bool
    {
        return self::getEnclosingNonAllOfBranch($pointer) !== null;
    }

    /**
     * @return array{compositionBranch: bool, directNonAllOfBranch: bool, enclosingNonAllOfBranch: ?string}
     */
    private static function analyse(string $pointer): array
    {
        // Only the leading empty segment is dropped: an empty segment elsewhere is a property with an empty name.
        $segments = $pointer === '' ? [] : array_slice(explode('/', $pointer), 1);
        $segmentCount = count($segments);
        $compositionBranch = false;
        $directNonAllOfBranch = false;
        $enclosingNonAllOfBranch = null;

        for ($index = 0; $index < $segmentCount; $index++) {
            $segment = $segments[$index];

            if (in_array($segment, self::COMPOSITION_KEYWORDS, true)) {
                if ($index + 1 < $segmentCount && is_numeric($segments[$index + 1])) {
                    $index++;
                }

                $compositionBranch = true;

                if ($segment !== 'allOf') {
                    $directNonAllOfBranch = true;
                    $enclosingNonAllOfBranch = '/' . implode('/', array_slice($segments, 0, $index + 1));
                }

                continue;
            }

            $compositionBranch = false;
            $directNonAllOfBranch = false;

            if (in_array($segment, self::DEFINITION_KEYWORDS, true)) {
                $enclosingNonAllOfBranch = null;
                $index++;
            } elseif (in_array($segment, self::KEYED_KEYWORDS, true)) {
                $index++;
            }
        }

        return [
            'compositionBranch' => $compositionBranch,
            'directNonAllOfBranch' => $directNonAllOfBranch,
            'enclosingNonAllOfBranch' => $enclosingNonAllOfBranch,
        ];
    }
}
