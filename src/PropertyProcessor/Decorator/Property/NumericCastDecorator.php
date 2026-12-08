<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Decorator\Property;

use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\PropertyInterface;

/**
 * Stores a number in the PHP type of the property, before the property is validated. The type is read when the code
 * is rendered, after every narrowing (compositions, merges, the siblings of a `$ref`) changed it:
 *
 * - `int`: an integral float (an integer from Draft 6 on) becomes the int. A float beyond the int range (and an
 *   infinite or not-a-number float) stays a float and fails the type check: casting it would change the value.
 * - `float`: an int becomes the float.
 * - `int | float`, or no numeric type: the number is held as provided.
 *
 * A schema which only validates the value (a composition branch, `if`, `then`, `else`, `not`) never casts: the
 * validators judge a number by its value (see TypeCheck and the range keywords), and a composition stores the value of
 * the branch which matched. Casting in the branches was rejected: an `int | float` property stored 5 for the input 5.0
 * behind `[integer, number]` branches, but 5.0 behind `[number, integer]`. Deciding the cast when the property is built
 * was rejected: the type modifiers of `integer` and `number` added their casts before a composition or a merge changed
 * the type, so every place which changed the type had to remove or add casts again.
 *
 * The upper bound of an int is 2^63, the first float beyond PHP_INT_MAX; comparing against PHP_INT_MAX was rejected,
 * the constant is converted to the float 2^63 for the comparison and 2^63 would pass and overflow. The cast is an
 * immediately invoked closure: the decorators of a property are nested into each other (the input is the expression of
 * the previous decorator), a bare ternary would be nested unparenthesized into the ternary of another decorator (a
 * fatal error) and evaluate its input expression several times.
 */
class NumericCastDecorator implements PropertyDecoratorInterface
{
    /**
     * @inheritdoc
     */
    public function decorate(string $input, PropertyInterface $property, bool $nestedProperty): string
    {
        if ($property instanceof CompositionPropertyDecorator) {
            return $input;
        }

        $typeNames = $property->getType()?->getNames() ?? [];
        $holdsInt = in_array('int', $typeNames, true);
        $holdsFloat = in_array('float', $typeNames, true);

        if ($holdsInt === $holdsFloat) {
            return $input;
        }

        return $holdsInt
            ? '(static fn(mixed $value): mixed => is_float($value) && floor($value) === $value'
                . ' && $value >= -9.2233720368547758E+18 && $value < 9.2233720368547758E+18'
                . " ? (int) \$value : \$value)($input)"
            : "(static fn(mixed \$value): mixed => is_int(\$value) ? (float) \$value : \$value)($input)";
    }
}
