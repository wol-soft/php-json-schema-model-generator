<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Fixtures;

use PHPModelGenerator\Format\FormatValidatorInterface;
use RuntimeException;

/**
 * Breaks the contract of a format validator (answer with a bool) to make a value's validation end with an exception
 * which is not a ValidationException.
 */
class ThrowingFormatValidator implements FormatValidatorInterface
{
    public static function validate(string $input): bool
    {
        throw new RuntimeException("Format validator failed for: $input");
    }
}
