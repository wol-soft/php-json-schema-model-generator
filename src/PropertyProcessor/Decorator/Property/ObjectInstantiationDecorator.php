<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Decorator\Property;

use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\Utils\RenderFactory;
use PHPModelGenerator\Utils\RenderHelper;

class ObjectInstantiationDecorator implements PropertyDecoratorInterface
{
    public function __construct(protected string $className, protected GeneratorConfiguration $generatorConfiguration)
    {
    }

    /**
     * Whether the property holds the model of a nested class instead of the provided data: the property itself
     * instantiates the model, or a variant whose decorators the property took over does (the object variant of a
     * multi-type property holds the model without owning the nested schema).
     */
    public static function isAppliedTo(PropertyInterface $property): bool
    {
        foreach ($property->getDecorators() as $decorator) {
            if (
                $decorator instanceof self
                || ($decorator instanceof PropertyTransferDecorator && self::isAppliedTo($decorator->getProperty()))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @inheritdoc
     */
    public function decorate(string $input, PropertyInterface $property, bool $nestedProperty): string
    {
        // Only what an exception of the nested object is converted to requires to catch it: an exception with the
        // context of the nested property, or errors in the registry of this object.
        if (!$nestedProperty && !$this->generatorConfiguration->collectErrors()) {
            return RenderHelper::applyToValue(
                "is_array(\$value) && (!array_is_list(\$value) || \$value === [])"
                    . " ? new {$this->className}(\$value) : \$value",
                $input,
            );
        }

        return RenderFactory::create(
            join(DIRECTORY_SEPARATOR, [__DIR__, '..', '..', '..', 'Templates']) . DIRECTORY_SEPARATOR,
        )->renderTemplate(
            DIRECTORY_SEPARATOR . 'Decorator' . DIRECTORY_SEPARATOR . 'ObjectInstantiationDecorator.phptpl',
            [
                'input' => $input,
                'className' => $this->className,
                'nestedProperty' => $nestedProperty,
                'viewHelper' => new RenderHelper($this->generatorConfiguration),
                'generatorConfiguration' => $this->generatorConfiguration,
                'nestedValidator' => new PropertyValidator(
                    $property,
                    '',
                    NestedObjectException::class,
                    ['&$instantiationException'],
                ),
            ],
        );
    }
}
