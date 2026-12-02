<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Generic\EnumException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Utils\RenderHelper;

class EnumValidator extends PropertyValidator
{
    /**
     * @param array $allowedValues  the values as the schema states them, listed by the exception
     * @param array $comparedValues the values the check compares strictly against: $allowedValues with their numbers
     *                              converted to the type of the value (see NumericLiteral::prepareLiterals())
     */
    public function __construct(
        PropertyInterface $property,
        private readonly array $allowedValues,
        array $comparedValues,
    ) {
        parent::__construct(
            $property,
            '!in_array($value, ' . RenderHelper::varExportArray($comparedValues) . ', true)',
            EnumException::class,
            [$allowedValues],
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
}
