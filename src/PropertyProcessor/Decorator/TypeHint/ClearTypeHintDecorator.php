<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Decorator\TypeHint;

class ClearTypeHintDecorator implements TypeHintDecoratorInterface
{
    /**
     * @inheritdoc
     */
    public function decorate(string $input, bool $outputType = false): string
    {
        return '';
    }
}
