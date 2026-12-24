<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Object\InvalidInstanceOfException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Utils\ClassReference;

class InstanceOfValidator extends PropertyValidator
{
    public function __construct(PropertyInterface $property)
    {
        parent::__construct(
            $property,
            sprintf(
                'is_object($value) && !($value instanceof \Exception) && !($value instanceof %s)',
                $property->getType()->getNames()[0],
            ),
            InvalidInstanceOfException::class,
            [ClassReference::getShortName($property->getType()->getNames()[0])],
        );
    }
}
