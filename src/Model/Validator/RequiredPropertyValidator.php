<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Object\RequiredValueException;
use PHPModelGenerator\Model\Property\PropertyInterface;

class RequiredPropertyValidator extends PropertyValidator
{
    public function __construct(PropertyInterface $property)
    {
        parent::__construct($property, '', RequiredValueException::class);
    }

    public function getCheck(): string
    {
        return '!array_key_exists(' . var_export($this->property->getName(), true) . ', $modelData)';
    }
}
