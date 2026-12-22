<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Decorator\TypeHint;

use PHPModelGenerator\Model\Property\PropertyInterface;

/**
 * Adds the names of the type of a property to the hint, read when the hint is rendered: the types a `true` composition
 * branch of the property accepts, which are the types of the property itself, after a narrowing or a retyping.
 */
class TypeNamesTypeHintDecorator implements TypeHintDecoratorInterface
{
    public function __construct(private PropertyInterface $property)
    {}

    /**
     * @inheritdoc
     */
    public function decorate(string $input, bool $outputType = false): string
    {
        return (new TypeHintDecorator($this->property->getType($outputType)?->getNames() ?? []))
            ->decorate($input, $outputType);
    }
}
