<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Number;

use PHPModelGenerator\Exception\Number\MultipleOfException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Validator\Factory\SimplePropertyValidatorFactory;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\Utils\NumericLiteral;

class MultipleOfPropertyValidatorFactory extends SimplePropertyValidatorFactory
{
    /**
     * @param string|null $typeCheck the PHP function guarding the check (e.g. `is_int`), null to check every number,
     *                               an int and a float alike
     * @param bool $isInteger        whether the guarded values are ints, which an integral divisor checks with the
     *                               exact int modulo. Ignored without a $typeCheck: an int is checked with the modulo,
     *                               a float with fmod()
     */
    public function __construct(private readonly ?string $typeCheck = null, private readonly bool $isInteger = false)
    {}

    protected function isValueValid(mixed $value): bool
    {
        return is_numeric($value);
    }

    protected function getValidator(PropertyInterface $property, mixed $value): PropertyValidatorInterface
    {
        $integerDivisor = NumericLiteral::toInteger($value);
        $exportedDivisor = var_export($value, true);
        $guard = NumberGuard::render($this->typeCheck);

        // type-unsafe comparison to be compatible with int and float multipleOf values
        if ($value == 0) {
            $check = "$guard && \$value != 0";
        } elseif ($integerDivisor !== null && ($this->typeCheck === null || $this->isInteger)) {
            // The modulo operator truncates its operands to int, so it only works for an integral
            // divisor: a fractional one (`{"type": "integer", "multipleOf": 0.5}`, valid JSON Schema)
            // would be truncated to 0 and throw a DivisionByZeroError at runtime. Such a divisor
            // takes the quotient check below, like a number. The modulo is exact for every int, fmod()
            // was rejected for an int: it converts the int to a float, which loses the precision of an
            // int beyond 2^53. A float takes fmod(), which is exact for an integral divisor; the modulo
            // was rejected for a float, a float beyond the int range can't be converted to an int.
            $check = $this->typeCheck === null
                ? "(is_int(\$value) ? \$value % $integerDivisor != 0"
                    . " : is_float(\$value) && fmod(\$value, $exportedDivisor) != 0)"
                : "$guard && \$value % $integerDivisor != 0";
        } elseif (is_float($value) ? is_finite($value) && floor($value) === $value : is_int($value)) {
            // An integral divisor is represented exactly, and fmod() computes the remainder exactly, so the check is
            // exact for every value. The quotient check below was rejected for it: beyond 2^53 every float quotient is
            // integral, so 1e20 was a multiple of 3.
            $check = "$guard && fmod(\$value, $exportedDivisor) != 0";
        } else {
            // A fractional divisor: the quotient has to be integral, up to the rounding error of the division (a few
            // units in the last place, relative to the quotient). fmod() was rejected for it: a divisor without an
            // exact float representation leaves a remainder close to the divisor instead of 0 (fmod(3, 0.1) is about
            // 0.0999), so 3 was no multiple of 0.1. Beyond a quotient of 2^53 the rounding error of the divisor
            // exceeds the divisor itself, so whether the value is a multiple of the decimal divisor can't be told
            // from the floats, and the value is accepted.
            $check = "$guard && (static fn(float \$quotient): bool =>"
                . " abs(\$quotient - round(\$quotient)) > 4 * PHP_FLOAT_EPSILON * abs(\$quotient))"
                . "(\$value / $exportedDivisor)";
        }

        return new PropertyValidator(
            $property,
            $check,
            MultipleOfException::class,
            [$value],
        );
    }
}
