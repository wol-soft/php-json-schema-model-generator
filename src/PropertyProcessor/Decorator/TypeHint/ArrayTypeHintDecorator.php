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
            // Leave the counter as it was before the nested call: the outer call resets it. Returning without the reset
            // was rejected: the counter stayed raised, every later rendering (the setter after the getter) took this
            // shortcut and announced fewer levels than the first one.
            $this->recursiveArrayCheck--;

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
