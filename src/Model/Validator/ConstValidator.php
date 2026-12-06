<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Generic\InvalidConstException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Utils\RenderHelper;

class ConstValidator extends PropertyValidator
{
    /**
     * @param mixed $const         the const as the schema states it, named by the exception
     * @param mixed $comparedConst the value the check compares strictly against: $const with a number converted to the
     *                             type of the value (see NumericLiteral::comparedLiterals())
     */
    public function __construct(
        PropertyInterface $property,
        private readonly mixed $const,
        mixed $comparedConst,
        private readonly bool $implicitNullAllowed,
    ) {
        $check = match (true) {
            $property->isRequired()
                => '$value !== ' . RenderHelper::varExportArray($comparedConst),
            $implicitNullAllowed
                => '!in_array($value, ' . RenderHelper::varExportArray([$comparedConst, null]) . ', true)',
            default
                => 'array_key_exists(' . var_export($property->getName(), true) . ', $modelData) && $value !== '
                    . RenderHelper::varExportArray($comparedConst),
        };

        parent::__construct($property, $check, InvalidConstException::class, [$const]);
    }

    /**
     * The const as the schema states it, to build the validator again for a property whose type check changed
     */
    public function getConst(): mixed
    {
        return $this->const;
    }

    public function isImplicitNullAllowed(): bool
    {
        return $this->implicitNullAllowed;
    }
}
