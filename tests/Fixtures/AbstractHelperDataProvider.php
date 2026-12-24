<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Fixtures;

/**
 * A data provider whose data is supplied by the classes extending it.
 */
abstract class AbstractHelperDataProvider
{
    abstract protected static function helper(): array;

    public static function values(): array
    {
        return static::helper();
    }
}
