<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Arrays\UniqueItemsException;
use PHPModelGenerator\Model\Property\PropertyInterface;

/**
 * Validates the `uniqueItems` keyword. The validator depends on no other property, so it is resolved right away.
 *
 * Leaving it unresolved, like a template validator which waits for a nested property, was rejected: everything waiting
 * for the property waits forever. The types and keywords of a type list were never applied, and the keywords next to a
 * reference replaced the definition without being applied themselves, so the property accepted every value.
 */
class UniqueItemsValidator extends PropertyTemplateValidator
{
    public function __construct(PropertyInterface $property)
    {
        $this->isResolved = true;

        parent::__construct(
            $property,
            DIRECTORY_SEPARATOR . 'Validator' . DIRECTORY_SEPARATOR . 'ArrayUnique.phptpl',
            [],
            UniqueItemsException::class,
        );
    }
}
