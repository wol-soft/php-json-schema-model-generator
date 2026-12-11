<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Number;

use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Validator\Factory\SimplePropertyValidatorFactory;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;

abstract class AbstractRangeValidatorFactory extends SimplePropertyValidatorFactory
{
    /**
     * @param string|null $typeCheck the PHP function guarding the check (e.g. `is_int`), null to check every number,
     *                               an int and a float alike
     */
    public function __construct(private readonly ?string $typeCheck = null)
    {}

    abstract protected function getOperator(): string;

    abstract protected function getExceptionClass(): string;

    protected function isValueValid(mixed $value): bool
    {
        return is_numeric($value);
    }

    protected function getValidator(PropertyInterface $property, mixed $value): PropertyValidatorInterface
    {
        return new PropertyValidator(
            $property,
            NumberGuard::render($this->typeCheck) . " && \$value {$this->getOperator()} $value",
            $this->getExceptionClass(),
            [$value],
        );
    }
}
