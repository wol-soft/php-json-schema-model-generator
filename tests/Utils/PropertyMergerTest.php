<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Utils;

use LogicException;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Utils\PropertyMerger;
use PHPUnit\Framework\TestCase;

class PropertyMergerTest extends TestCase
{
    /**
     * A number narrowed to int has to be retyped through NumberRetyper, which needs the schema processor and the
     * schema. Every merge which can narrow passes them, so a merge without them is a programming error. Falling back
     * to only removing the int-to-float cast was rejected: the range keywords of the number are guarded by is_float
     * and silently stopped applying to the int.
     */
    public function testNumberNarrowedToIntWithoutSchemaProcessorIsAProgrammingError(): void
    {
        $existing = new Property(
            'property',
            new PropertyType('float'),
            new JsonSchema('test.json', ['type' => 'number'], '/properties/property'),
        );
        $incoming = new Property(
            'property',
            new PropertyType('int'),
            new JsonSchema('test.json', ['type' => 'integer'], '/allOf/0/properties/property'),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            "The number property 'property' is narrowed to int without a schema processor and a schema to retype it",
        );

        (new PropertyMerger())->narrowToIntersection($existing, $incoming, 'conflict');
    }
}
