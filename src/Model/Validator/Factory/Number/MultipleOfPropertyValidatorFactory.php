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
    public function __construct(private readonly string $typeCheck, private readonly bool $isInteger)
    {}

    protected function isValueValid(mixed $value): bool
    {
        return is_numeric($value);
    }

    protected function getValidator(PropertyInterface $property, mixed $value): PropertyValidatorInterface
    {
        $integerDivisor = NumericLiteral::toInteger($value);
        $exportedDivisor = var_export($value, true);

        // type-unsafe comparison to be compatible with int and float multipleOf values
        if ($value == 0) {
            $check = "{$this->typeCheck}(\$value) && \$value != 0";
        } elseif ($this->isInteger && $integerDivisor !== null) {
            // The modulo operator truncates its operands to int, so it only works for an integral
            // divisor: a fractional one (`{"type": "integer", "multipleOf": 0.5}`, valid JSON Schema)
            // would be truncated to 0 and throw a DivisionByZeroError at runtime. Such a divisor
            // takes the quotient check below, like a number.
            $check = "{$this->typeCheck}(\$value) && \$value % $integerDivisor != 0";
        } elseif (is_float($value) ? is_finite($value) && floor($value) === $value : is_int($value)) {
            // An integral divisor is represented exactly, and fmod() computes the remainder exactly, so the check is
            // exact for every value. The quotient check below was rejected for it: beyond 2^53 every float quotient is
            // integral, so 1e20 was a multiple of 3.
            $check = "{$this->typeCheck}(\$value) && fmod(\$value, $exportedDivisor) != 0";
        } else {
            // A fractional divisor: the quotient has to be integral, up to the rounding error of the division (a few
            // units in the last place, relative to the quotient). fmod() was rejected for it: a divisor without an
            // exact float representation leaves a remainder close to the divisor instead of 0 (fmod(3, 0.1) is about
            // 0.0999), so 3 was no multiple of 0.1. Beyond a quotient of 2^53 the rounding error of the divisor
            // exceeds the divisor itself, so whether the value is a multiple of the decimal divisor can't be told
            // from the floats, and the value is accepted.
            $check = "{$this->typeCheck}(\$value) && (static fn(float \$quotient): bool =>"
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
