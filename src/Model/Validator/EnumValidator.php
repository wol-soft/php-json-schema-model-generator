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
     * @param array $comparedValues the values the check compares against (see JsonValueCheck): $allowedValues with
     *                              their numbers converted to the type of the value (see
     *                              NumericLiteral::comparedLiterals())
     * @param bool $implicitNullAdded whether the generator appended null to $allowedValues for an optional property
     *                                with implicit null
     */
    public function __construct(
        PropertyInterface $property,
        private readonly array $allowedValues,
        array $comparedValues,
        private readonly bool $implicitNullAdded = false,
    ) {
        parent::__construct(
            $property,
            JsonValueCheck::notOneOf($comparedValues),
            EnumException::class,
            [$allowedValues],
            JsonValueCheck::providedValue($allowedValues),
        );
    }

    /**
     * The allowed values as the schema states them, to build the validator again for a property whose type check
     * changed
     */
    public function getAllowedValues(): array
    {
        return $this->allowedValues;
    }

    /**
     * The values the schema lists, without the null the generator appended for implicit null
     */
    public function getSchemaValues(): array
    {
        return $this->implicitNullAdded ? array_slice($this->allowedValues, 0, -1) : $this->allowedValues;
    }

    public function isImplicitNullAdded(): bool
    {
        return $this->implicitNullAdded;
    }
}
