<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Decorator\TypeHint;

use PHPModelGenerator\Model\Property\PropertyInterface;

/**
 * Adds the names of the type of a property to the hint, read when the hint is rendered: the types a `true` composition
 * branch of the property accepts, which are the types of the property itself, after a narrowing or a retyping. A
 * property without a type accepts every value, which mixed names.
 *
 * Adding nothing for a property without a type was rejected: the annotation only named the types of the other
 * branches (`string` for `{"anyOf": [true, {"type": "string"}]}`, which accepts 5), while an empty-schema branch in
 * the same place already named mixed.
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
        return (new TypeHintDecorator($this->property->getType($outputType)?->getNames() ?? ['mixed']))
            ->decorate($input, $outputType);
    }
}
