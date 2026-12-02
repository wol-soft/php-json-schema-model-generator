<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Decorator\Property;

use PHPModelGenerator\Model\Property\PropertyInterface;

/**
 * Replaces a number which equals an integral `enum` / `const` literal of the other numeric PHP type with the literal
 * (5.0 with 5 for `const: 5`, 1 with 1.0 for `enum: [1.0]`) before the strict comparison of the enum / const check
 * runs. Used where the type of the value isn't fixed by the property (see NumericLiteral::prepareLiterals()).
 *
 * The value is replaced with the literal instead of being left as provided, as the type hint of the property is
 * derived from the literals: `{"const": 5}` generates an `int` getter, which can't return 5.0.
 */
class NumericLiteralNormalizationDecorator implements PropertyDecoratorInterface
{
    /**
     * @param array<int|float> $literals the integral numeric literals, as the schema states them
     */
    public function __construct(private readonly array $literals)
    {}

    /**
     * @return array<int|float>
     */
    public function getLiterals(): array
    {
        return $this->literals;
    }

    /**
     * @inheritdoc
     */
    public function decorate(string $input, PropertyInterface $property, bool $nestedProperty): string
    {
        $arms = array_map(
            static fn(int | float $literal): string => sprintf(
                '(%s) == %s => %s',
                $input,
                var_export($literal, true),
                var_export($literal, true),
            ),
            $this->literals,
        );

        // Parenthesized as a whole: a further decorator wraps this expression, and an unparenthesized nested
        // ternary is a parse error.
        return sprintf(
            '((is_int(%1$s) || is_float(%1$s)) ? match (true) { %2$s, default => (%1$s) } : (%1$s))',
            $input,
            implode(', ', $arms),
        );
    }
}
