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
     * The items replace the array member of a union (e.g. "array|string" becomes "int[]|string"), the other members
     * are kept. An input without an array member is replaced by the items: an array property without a type or a
     * hint which a preceding decorator already refined (a later item declaration overrides it).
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
        $result = in_array('array', $inputTypeHints, true)
            ? implode(
                '|',
                array_map(
                    static fn(string $typeHint): string => $typeHint === 'array' ? $itemTypeHints : $typeHint,
                    $inputTypeHints,
                ),
            )
            : $itemTypeHints;

        $this->recursiveArrayCheck--;

        return $result;
    }
}
