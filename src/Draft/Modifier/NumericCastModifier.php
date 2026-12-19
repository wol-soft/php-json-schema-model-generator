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
 * The cast is added without looking for one the property already holds: should the modifiers of a property ever run
 * twice, the second cast would be rendered around the first one and cast the already cast value again.
 */
class NumericCastModifier implements ModifierInterface
{
    public function modify(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        $property->addDecorator(new NumericCastDecorator());
    }
}
