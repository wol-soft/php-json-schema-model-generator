<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Fixtures;

use PHPModelGenerator\Format\FormatValidatorInterface;

/**
 * Records every value it validates, so a test can tell whether the format validator was called at generation time.
 * Rejects the value 'invalid' only.
 */
class CountingFormatValidator implements FormatValidatorInterface
{
    /** @var string[] */
    private static array $validatedValues = [];

    public static function validate(string $input): bool
    {
        self::$validatedValues[] = $input;

        return $input !== 'invalid';
    }

    /**
     * @return string[]
     */
    public static function getValidatedValues(): array
    {
        return self::$validatedValues;
    }

    public static function reset(): void
    {
        self::$validatedValues = [];
    }
}
