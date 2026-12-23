<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Fixtures;

trait NameSerializerTrait
{
    protected function _serializeName(): string
    {
        return "serialized $this->name";
    }
}
