<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Number;

use PHPModelGenerator\Exception\Number\MultipleOfException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Validator\Factory\SimplePropertyValidatorFactory;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;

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
        // type-unsafe comparison to be compatible with int and float multipleOf values
        if ($value == 0) {
            $check = "{$this->typeCheck}(\$value) && \$value != 0";
        } elseif ($this->isInteger && is_int($value)) {
            // The modulo operator truncates its operands to int, so it only works for an integer
            // divisor: a fractional one (`{"type": "integer", "multipleOf": 0.5}`, valid JSON Schema)
            // would be truncated to 0 and throw a DivisionByZeroError at runtime. Such a divisor
            // takes the float check below, like a number.
            $check = "{$this->typeCheck}(\$value) && \$value % $value != 0";
        } else {
            // The quotient has to be integral, up to the rounding error of the division (a few units in the last
            // place, relative to the quotient). fmod() was rejected: a divisor without an exact float representation
            // leaves a remainder close to the divisor instead of 0 (fmod(3, 0.1) is about 0.0999), so 3 was no
            // multiple of 0.1.
            $check = "{$this->typeCheck}(\$value) && (static fn(float \$quotient): bool =>"
                . " abs(\$quotient - round(\$quotient)) > 4 * PHP_FLOAT_EPSILON * abs(\$quotient))(\$value / $value)";
        }

        return new PropertyValidator(
            $property,
            $check,
            MultipleOfException::class,
            [$value],
        );
    }
}
