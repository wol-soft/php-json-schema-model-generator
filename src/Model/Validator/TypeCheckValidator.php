<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Utils\TypeCheck;

class TypeCheckValidator extends PropertyValidator implements TypeCheckInterface
{
    protected string $type;

    public function __construct(
        string $type,
        PropertyInterface $property,
        private readonly bool $allowImplicitNull,
    ) {
        $this->type = strtolower($type);

        parent::__construct(
            $property,
            TypeCheck::buildNegatedJsonSchemaTypeCheck($this->type),
            InvalidTypeException::class,
            [$type],
        );
    }

    public function getCheck(): string
    {
        return $this->check . ($this->allowImplicitNull
            ? TypeCheck::implicitNullGuard($this->property)
            : '');
    }

    /**
     * @inheritDoc
     */
    public function getTypes(): array
    {
        return [$this->type];
    }
}
