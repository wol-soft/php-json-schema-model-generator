<?php

declare(strict_types=1);

namespace PHPModelGenerator\Draft\Modifier;

use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\NumericCastDecorator;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;

/**
 * Registered for every type, as the numeric type of a property is also derived from its `enum` / `const` and narrowed
 * by its compositions: the decorator casts by the type the property has when it is rendered (see
 * NumericCastDecorator). The variants of a type list get no cast, the property holding the list casts by the union.
 * Adds the cast once, like TypeCheckModifier adds the type check once: the modifiers of a property may run more than
 * once (the merge of a `$ref` with its siblings applies them again), and a second cast would be rendered nested into
 * the first one.
 */
class NumericCastModifier implements ModifierInterface
{
    public function modify(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        foreach ($property->getDecorators() as $decorator) {
            if ($decorator instanceof NumericCastDecorator) {
                return;
            }
        }

        $property->addDecorator(new NumericCastDecorator());
    }
}
