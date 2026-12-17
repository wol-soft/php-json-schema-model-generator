<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Generic\EnumException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Utils\JsonValueCheck;

class EnumValidator extends PropertyValidator
{
    /**
     * @param array $allowedValues  the values as the schema states them, listed by the exception
     * @param bool $implicitNullAdded whether the generator appended null to $allowedValues for an optional property
     *                                with implicit null
     */
    public function __construct(
        PropertyInterface $property,
        private readonly array $allowedValues,
        private readonly bool $implicitNullAdded = false,
    ) {
        parent::__construct(
            $property,
            JsonValueCheck::notOneOf($allowedValues),
            EnumException::class,
            [$allowedValues],
        );
    }

    public function getCheck(): string
    {
        return JsonValueCheck::skippingFailedInstantiation($this->property, parent::getCheck());
    }

    public function getProvidedValueCode(): string
    {
        return JsonValueCheck::providedValue($this->allowedValues, $this->property);
    }

    /**
     * The values the schema lists, without the null the generator appended for implicit null
     */
    public function getSchemaValues(): array
    {
        return $this->implicitNullAdded ? array_slice($this->allowedValues, 0, -1) : $this->allowedValues;
    }
}
