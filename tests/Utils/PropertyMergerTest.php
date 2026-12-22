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
     * A number narrowed to int has to be retyped through NumberRetyper, which needs the schema processor. Every merge
     * which can narrow passes it, so a merge without it is a programming error. Falling back to keeping the type check
     * and the default of the number was rejected: the int property accepted a fractional float and rejected its own
     * float default.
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
            "The number property 'property' is narrowed to int without a schema processor to retype it",
        );

        (new PropertyMerger())->narrowToIntersection($existing, $incoming, 'conflict');
    }
}
