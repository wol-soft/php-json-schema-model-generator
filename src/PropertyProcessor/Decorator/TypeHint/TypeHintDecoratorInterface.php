<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Decorator\TypeHint;

interface TypeHintDecoratorInterface
{
    /**
     * Decorate a given string
     *
     * @param string $input The input getting decorated
     */
    public function decorate(string $input, bool $outputType = false): string;
}
