<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Decorator\Property;

use PHPModelGenerator\Model\Property\PropertyInterface;

class DefaultArrayToEmptyArrayDecorator implements PropertyDecoratorInterface
{
    public static function isAppliedTo(PropertyInterface $property): bool
    {
        return array_filter(
            $property->getDecorators(),
            static fn(PropertyDecoratorInterface $decorator): bool => $decorator instanceof self,
        ) !== [];
    }

    /**
     * @inheritdoc
     */
    public function decorate(string $input, PropertyInterface $property, bool $nestedProperty): string
    {
        return "is_null($input) ? [] : $input";
    }
}
