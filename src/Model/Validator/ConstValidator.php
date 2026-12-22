<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Generic\InvalidConstException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Utils\JsonValueCheck;
use PHPModelGenerator\Utils\RenderHelper;

class ConstValidator extends PropertyValidator
{
    /**
     * @param mixed $const the const as the schema states it, named by the exception
     */
    public function __construct(
        PropertyInterface $property,
        private readonly mixed $const,
        bool $implicitNullAllowed,
    ) {
        $check = match (true) {
            $property->isRequired()
                => JsonValueCheck::notEqualTo($const),
            $implicitNullAllowed
                => JsonValueCheck::notOneOf([$const, null]),
            default
                => 'array_key_exists(' . RenderHelper::exportScalar($property->getName()) . ', $modelData) && '
                    . JsonValueCheck::notEqualTo($const),
        };

        parent::__construct(
            $property,
            $check,
            InvalidConstException::class,
            [$const],
        );
    }

    public function getCheck(): string
    {
        return JsonValueCheck::skippingFailedInstantiation($this->property, parent::getCheck());
    }

    public function getProvidedValueCode(): string
    {
        return JsonValueCheck::providedValue([$this->const], $this->property);
    }

    /**
     * The const as the schema states it
     */
    public function getConst(): mixed
    {
        return $this->const;
    }
}
