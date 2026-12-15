<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PHPModelGenerator\Draft\Draft;
use PHPModelGenerator\Model\Validator\Factory\Arrays\ContainsValidatorFactory;

/**
 * Reads which array indices the positional keywords of one schema node claim, for one draft.
 *
 * The tuple keyword is `prefixItems` only where the draft registers it, and `items` otherwise.
 * Do NOT read `prefixItems` first unconditionally: before Draft 2020-12 it is an unknown keyword
 * the spec requires to be ignored, so reading it as a tuple credits indices that nothing
 * evaluated and accepts an array `unevaluatedItems` must reject. The tail keyword follows from the
 * tuple keyword: Draft 2020-12 reuses `items` for the entries behind a `prefixItems` tuple, which
 * is the role `additionalItems` fills behind a tuple `items` in earlier drafts.
 *
 * Every place that decides what an array node claims — the sibling `unevaluatedItems` validators,
 * the composition branches, the post processor's down-propagation guard — asks this class, so the
 * same JSON means the same thing at all of them.
 */
final class ArrayItemsCoverage
{
    /**
     * The keyword that constrains the entries a tuple does not cover, per tuple keyword.
     */
    public const array TAIL_KEYWORD = [
        'items' => 'additionalItems',
        'prefixItems' => 'items',
    ];

    private function __construct(
        private readonly string $tupleKeyword,
        private readonly int $tupleLength,
        private readonly bool $claimsEveryIndex,
    ) {}

    /**
     * Asks the draft rather than testing for the key alone: the same factory instances serve every
     * draft, so only the registry knows whether `prefixItems` means anything here.
     */
    public static function registersPrefixItems(Draft $draft): bool
    {
        return $draft->getTypesForKeyword('prefixItems') !== [];
    }

    /**
     * Whether the items `contains` matches count as evaluated in the given draft (Draft 2020-12 on;
     * Draft 2019-09 gives the keyword no annotation). Asks the factory the draft registered for the
     * keyword: the flag is set per draft on ContainsValidatorFactory, the draft doesn't know it
     * otherwise.
     */
    public static function containsEvaluatesItems(Draft $draft): bool
    {
        foreach ($draft->getTypes() as $type) {
            foreach ($type->getModifiers() as $modifier) {
                if ($modifier instanceof ContainsValidatorFactory && $modifier->evaluatesItems()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The keywords of an array schema node that evaluate (claim) array indices by position, in the
     * given draft. `contains` is not part of this list: it claims the indices it matched, which
     * only the instance can tell.
     *
     * `additionalItems` is not part of it either: it claims indices only behind a tuple `items` of
     * the same schema node, which is listed itself, and Draft 2020-12 doesn't know the keyword at
     * all. Listing it made a lone `additionalItems` look like a keyword which claims indices.
     *
     * @return string[]
     */
    public static function positionalKeywords(Draft $draft): array
    {
        return self::registersPrefixItems($draft) ? ['items', 'prefixItems'] : ['items'];
    }

    /**
     * What the node evaluates for the `unevaluatedItems` of the node itself: its positional keywords only.
     *
     * @param array<string, mixed> $json The schema node as written
     */
    public static function ofSiblingKeywords(array $json, Draft $draft): self
    {
        return self::fromJson(array_diff_key($json, ['unevaluatedItems' => true]), $draft);
    }

    /**
     * What the node evaluates for the schema objects which apply it: a reference, a composition.
     *
     * @param array<string, mixed> $json The schema node as written
     */
    public static function fromJson(array $json, Draft $draft): self
    {
        $tupleKeyword = self::registersPrefixItems($draft) && array_key_exists('prefixItems', $json)
            ? 'prefixItems'
            : 'items';
        $tailKeyword = self::TAIL_KEYWORD[$tupleKeyword];
        $tuple = $json[$tupleKeyword] ?? null;
        $evaluatesEveryItem = array_key_exists('unevaluatedItems', $json)
            && $draft->getTypesForKeyword('unevaluatedItems') !== [];

        if (!is_array($tuple) || $tuple === [] || !array_is_list($tuple)) {
            // Without a tuple in front of it `items` is no tail: its schema form claims every index
            $items = $json['items'] ?? null;

            return new self(
                $tupleKeyword,
                0,
                $evaluatesEveryItem
                    || $items === true
                    || (is_array($items) && ($items === [] || !array_is_list($items))),
            );
        }

        return new self(
            $tupleKeyword,
            count($tuple),
            $evaluatesEveryItem || (array_key_exists($tailKeyword, $json) && $json[$tailKeyword] !== false),
        );
    }

    public function getTupleKeyword(): string
    {
        return $this->tupleKeyword;
    }

    public function getTailKeyword(): string
    {
        return self::TAIL_KEYWORD[$this->tupleKeyword];
    }

    /**
     * Number of leading indices the tuple evaluates; 0 when the node carries no tuple. An empty
     * PHP array counts as no tuple: `json_decode(..., true)` maps `[]` and `{}` to the same value,
     * and the empty schema `{}` is the only reading of it with a legal spelling.
     */
    public function getTupleLength(): int
    {
        return $this->tupleLength;
    }

    /**
     * Whether the positional keywords of the node evaluate every index of the array: a tuple with a
     * claimed tail (the tuple the leading indices, the tail keyword every index behind them), or,
     * without a tuple, the schema form of `items` (also `true` and the empty schema). An empty PHP
     * array is the empty schema, see getTupleLength().
     *
     * `unevaluatedItems` evaluates every item the other keywords of the node left over, so every index as
     * well, whatever its value is: `true` and a schema accept these items, and an array which is valid
     * for `false` has none. Crediting `true` only was rejected: the `unevaluatedItems` next to a reference
     * to the node rejected the items which the node evaluates, or accepted them in place of a node denying
     * them. A draft which doesn't know the keyword (Draft 7) evaluates nothing by it.
     *
     * The tail keyword claims the tail only behind a tuple and with a value other than `false`,
     * which rejects the tail instead of evaluating it. A lone `additionalItems` claims nothing, it
     * has no effect without a tuple `items` beside it; a lone `items` is the schema form, not a tail.
     */
    public function claimsEveryIndex(): bool
    {
        return $this->claimsEveryIndex;
    }
}
