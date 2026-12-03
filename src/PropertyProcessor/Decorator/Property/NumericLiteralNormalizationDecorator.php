<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Decorator\Property;

use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Utils\NumericLiteral;

/**
 * Replaces a number which equals an integral `enum` / `const` literal of the other numeric PHP type with the literal
 * (5.0 with 5 for `const: 5`, 1 with 1.0 for `enum: [1.0]`) before the strict comparison of the enum / const check
 * runs. Used where the type of the value isn't fixed by the property (see NumericLiteral::registerNormalization()).
 *
 * The value is replaced with the literal instead of being left as provided, as the type hint of the property is
 * derived from the literals: `{"const": 5}` generates an `int` getter, which can't return 5.0.
 */
class NumericLiteralNormalizationDecorator implements PropertyDecoratorInterface
{
    /**
     * @param array<int|float> $literals the integral numeric literals within the int range, as the schema states them
     */
    public function __construct(private readonly array $literals)
    {}

    /**
     * @inheritdoc
     */
    public function decorate(string $input, PropertyInterface $property, bool $nestedProperty): string
    {
        // A value is replaced only when it is the same number as the literal: equal (`==`) and with the same integer
        // value. Comparing with `==` alone was rejected: beyond 2^53 a float and an int compare equal although they are
        // different numbers (the float 2^53 equals the int 2^53 + 1), so the float was stored as a different int.
        $arms = array_map(
            static fn(int | float $literal): string => sprintf(
                '$value == %1$s && (int) $value === %2$s => %1$s',
                var_export($literal, true),
                var_export(NumericLiteral::toInteger($literal), true),
            ),
            $this->literals,
        );

        // The input is evaluated once and bound to the parameter of an immediately invoked function. Repeating the
        // input in the type check and in every arm was rejected: an input which builds a nested object built it once
        // per occurrence, and reported an invalid one as often. Parenthesized as a whole, as a further decorator wraps
        // this expression.
        return sprintf(
            '((static fn(mixed $value): mixed => (is_int($value) || is_float($value))'
                . ' ? match (true) { %s, default => $value } : $value)(%s))',
            implode(', ', $arms),
            $input,
        );
    }
}
