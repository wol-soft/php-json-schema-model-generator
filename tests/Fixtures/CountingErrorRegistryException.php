<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Fixtures;

use PHPModelGenerator\Exception\ErrorRegistryException;

class CountingErrorRegistryException extends ErrorRegistryException
{
    public static int $instances = 0;

    public function __construct()
    {
        parent::__construct();

        self::$instances++;
    }
}
