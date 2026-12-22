<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Model\Validator;

use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\MultiTypeCheckValidator;
use PHPUnit\Framework\TestCase;

class MultiTypeCheckValidatorTest extends TestCase
{
    /**
     * The copy accepting other types (a retyped number) is the same check of the same keyword: it keeps the JSON
     * pointer and the schema the keyword was read from (e.g. the definition of a `$ref` with sibling keywords), which
     * the schema of the property holding it may not contain.
     */
    public function testCopyWithOtherTypesKeepsTheOriginOfTheKeyword(): void
    {
        $property = new Property('property', new PropertyType('float'), new JsonSchema('', []));
        $keywordSchema = new JsonSchema('definition.json', ['type' => ['number', 'string']]);

        $validator = (new MultiTypeCheckValidator(['float', 'string'], $property, false))
            ->withJsonPointer('/$defs/definition/type');
        $validator->setKeywordSchema($keywordSchema);

        $copy = $validator->withTypes(['int', 'string']);

        $this->assertSame(['int', 'string'], $copy->getTypes());
        $this->assertSame('/$defs/definition/type', $copy->getJsonPointer());
        $this->assertSame($keywordSchema, $copy->getKeywordSchema());
    }
}
