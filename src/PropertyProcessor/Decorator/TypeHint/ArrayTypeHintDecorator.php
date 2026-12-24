<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Decorator\TypeHint;

use PHPModelGenerator\Model\Property\PropertyInterface;

class ArrayTypeHintDecorator implements TypeHintDecoratorInterface
{
    private int $recursiveArrayCheck = 0;

    public function __construct(protected PropertyInterface $nestedProperty)
    {}

    /**
     * The items replace the array members of a union (e.g. "array|string" becomes "int[]|string"), the other members
     * are kept. An array member is "array" or the items a preceding decorator announced ("string[]"): a later item
     * declaration overrides them. Replacing the whole input once a preceding decorator refined the array member was
     * rejected: it dropped the other members, e.g. the class of an object which the property holds next to the items
     * ("Merged|Contact[]" became "MergedItem[]"). An input without an array member (an array property without a type)
     * is replaced by the items.
     *
     * @inheritdoc
     */
    public function decorate(string $input, bool $outputType = false): string
    {
        // TODO: provide better type hints. Currently provides e.g. "string|array[]" instead of
        // "string|string[]" for a recursive string array
        if (++$this->recursiveArrayCheck > 1) {
            return $this->nestedProperty->getTypeHint($outputType, [self::class]);
        }

        $itemTypeHints = implode(
            '|',
            array_map(
                static fn(string $typeHint): string => "{$typeHint}[]",
                explode('|', $this->nestedProperty->getTypeHint($outputType)),
            )
        );

        $inputTypeHints = explode('|', $input);
        $isArrayMember = static fn(string $typeHint): bool => $typeHint === 'array' || str_ends_with($typeHint, '[]');

        $result = array_filter($inputTypeHints, $isArrayMember)
            ? implode(
                '|',
                array_unique(
                    array_map(
                        static fn(string $typeHint): string => $isArrayMember($typeHint) ? $itemTypeHints : $typeHint,
                        $inputTypeHints,
                    ),
                ),
            )
            : $itemTypeHints;

        $this->recursiveArrayCheck--;

        return $result;
    }
}
