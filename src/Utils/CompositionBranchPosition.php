<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

/**
 * Where a schema sits relative to the compositions of the nearest property or definition, read from its JSON pointer.
 * A schema which can't be satisfied only fails the property when every composition on the way to it requires it to
 * hold (allOf); below a branch of an anyOf, oneOf, not, if, then or else it only makes that branch dead (or the not
 * always hold), and a value failing it can still be valid.
 *
 * The pointer is walked from the start and the keyword slots are consumed pairwise, like BranchNameResolver does, so a
 * property named like a composition keyword (`/properties/anyOf/allOf/0`) is not mistaken for the keyword. Any other
 * keyword leads to another value (a property, an item, a definition, ...), which starts over.
 */
class CompositionBranchPosition
{
    private const array COMPOSITION_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else'];

    // the keywords followed by a user chosen key, which is consumed together with the keyword
    private const array KEYED_KEYWORDS = [
        'properties',
        'definitions',
        '$defs',
        'patternProperties',
        'dependencies',
        'dependentSchemas',
    ];

    /**
     * Whether the schema at $pointer is a branch of an anyOf, oneOf, not, if, then or else, directly or through allOf
     * branches, below the nearest property or definition. An allOf branch alone doesn't count: whatever can't satisfy
     * an allOf branch can't satisfy the allOf either.
     */
    public static function isInsideNonAllOfBranch(string $pointer): bool
    {
        return self::analyse($pointer)[1];
    }

    /**
     * Whether the schema at $pointer is a branch of any composition (allOf included) below the nearest property or
     * definition
     */
    public static function isInsideBranch(string $pointer): bool
    {
        return self::analyse($pointer)[0];
    }

    /**
     * @return array{0: bool, 1: bool} [inside a branch, inside a branch of a composition other than allOf]
     */
    private static function analyse(string $pointer): array
    {
        $segments = array_values(array_filter(explode('/', $pointer), 'strlen'));
        $segmentCount = count($segments);
        $insideBranch = false;
        $insideNonAllOfBranch = false;

        for ($index = 0; $index < $segmentCount; $index++) {
            $segment = $segments[$index];

            if (in_array($segment, self::COMPOSITION_KEYWORDS, true)) {
                $insideBranch = true;
                $insideNonAllOfBranch = $insideNonAllOfBranch || $segment !== 'allOf';

                if ($index + 1 < $segmentCount && is_numeric($segments[$index + 1])) {
                    $index++;
                }

                continue;
            }

            $insideBranch = false;
            $insideNonAllOfBranch = false;

            if (in_array($segment, self::KEYED_KEYWORDS, true)) {
                $index++;
            }
        }

        return [$insideBranch, $insideNonAllOfBranch];
    }
}
