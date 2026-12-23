<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PHPModelGenerator\Model\Validator\ContentValidator;
use PHPModelGenerator\Model\Validator\FormatValidator;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\Model\Validator\UniqueItemsValidator;

/**
 * Tells the validators which only evaluate a condition on the validated value from the validators which may write it
 * (filters, compositions, nested arrays, ...).
 */
final class PlainCondition
{
    /**
     * Whether the validator never writes the validated value. A validator which isn't known counts as writing it.
     */
    public static function isUsedBy(PropertyValidatorInterface $validator): bool
    {
        return $validator instanceof PropertyValidator
            || $validator instanceof ContentValidator
            || $validator instanceof FormatValidator
            || $validator instanceof UniqueItemsValidator;
    }
}
