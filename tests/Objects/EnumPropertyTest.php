<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Exception\Generic\EnumException;
use PHPModelGenerator\Exception\RenderException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

#[ApplicableDrafts]
class EnumPropertyTest extends AbstractPHPModelGeneratorTestCase
{
    protected const ENUM_STRING = ['red', 'green'];

    /**
     * @param string $propertyValue
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testNotProvidedOptionalEnumItemIsValid(): void
    {
        $className = $this->generateEnumClass('string', static::ENUM_STRING);

        $object = new $className([]);
        $this->assertNull($object->getProperty());
    }

    /**
     * @param string $propertyValue
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('validEnumEntriesDataProvider')]
    public function testEnumItemIsValid(?string $propertyValue): void
    {
        $className = $this->generateEnumClass('string', static::ENUM_STRING);

        $object = new $className(['property' => $propertyValue]);
        $this->assertSame($propertyValue, $object->getProperty());
    }

    public static function validEnumEntriesDataProvider(): array
    {
        return [
            'red' => ['red'],
            'green' => ['green'],
            'null' => [null],
        ];
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testNullWithoutImplicitNullThrowsAnException(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Value for \'property\' must be one of ["red","green"], got null');

        $className = $this->generateClassFromFile('TypedEnumProperty.json', null, false, false);

        new $className(['property' => null]);
    }

    /**
     * @param $propertyValue
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('invalidEnumEntriesDataProvider')]
    public function testInvalidItemThrowsAnException(string $propertyValue): void
    {
        $className = $this->generateEnumClass('string', static::ENUM_STRING);

        try {
            new $className(['property' => $propertyValue]);
            $this->fail('Expected EnumException');
        } catch (EnumException $exception) {
            $this->assertSame(
                sprintf(
                    "Value for 'property' must be one of %s, got %s",
                    json_encode([...static::ENUM_STRING, null]),
                    json_encode($propertyValue),
                ),
                $exception->getMessage(),
            );
            $this->assertSame('/properties/property/enum', $exception->getJsonPointer()->pointer);
        }
    }

    public static function invalidEnumEntriesDataProvider(): array
    {
        return [
            'yellow' => ['yellow'],
            'empty string' => [''],
            'number string' => ['123']
        ];
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('invalidItemTypeDataProvider')]
    public function testInvalidItemTypeThrowsAnException(mixed $propertyValue): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(
            "Invalid type for 'property': requires 'string', got '" .
                (is_object($propertyValue) ? $propertyValue::class : gettype($propertyValue)) . "'",
        );

        $className = $this->generateEnumClass('string', static::ENUM_STRING);

        new $className(['property' => $propertyValue]);
    }

    public static function invalidItemTypeDataProvider(): array
    {
        return [
            'int' => [0],
            'float' => [0.92],
            'bool' => [true],
            'array' => [[]],
            'object' => [new stdClass()]
        ];
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testNotProvidedValueForRequiredEnumThrowsAnException(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Missing required value for 'property'");

        $className = $this->generateEnumClass('string', static::ENUM_STRING, true);

        new $className([]);
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testNullProvidedForRequiredEnumThrowsAnException(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Invalid type for 'property': requires 'string', got 'NULL'");

        $className = $this->generateEnumClass('string', static::ENUM_STRING, true);

        new $className(['property' => null]);
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('implicitNullDataProvider')]
    public function testNotProvidedEnumItemIsValidInOptionalUntypedEnum(bool $implicitNull): void
    {
        $className = $this->generateClassFromFile(
            'UntypedEnumProperty.json',
            (new GeneratorConfiguration())->setImmutable(false),
            false,
            $implicitNull,
        );

        $object = new $className([]);
        $this->assertNull($object->getProperty());

        $this->assertSame('string|int|null', $this->getPropertyTypeAnnotation($object, 'property'));

        $this->assertSame('string|int|null', $this->getReturnTypeAnnotation($object, 'getProperty'));
        $this->assertEqualsCanonicalizing(
            ['string', 'int', 'null'],
            $this->getReturnTypeNames($object, 'getProperty'),
        );

        $this->assertSame(
            $implicitNull ? 'string|int|null' : 'string|int',
            $this->getParameterTypeAnnotation($object, 'setProperty'),
        );
        $this->assertEqualsCanonicalizing(
            $implicitNull ? ['string', 'int', 'null'] : ['string', 'int'],
            $this->getParameterTypeNames($object, 'setProperty'),
        );
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('validEnumEntriesUntypedEnumDataProvider')]
    public function testEnumItemIsValidInUntypedEnum(string|int|null $propertyValue): void
    {
        $className = $this->generateClassFromFile('UntypedEnumProperty.json');

        $object = new $className(['property' => $propertyValue]);
        $this->assertSame($propertyValue, $object->getProperty());
    }

    public static function validEnumEntriesUntypedEnumDataProvider(): array
    {
        return [
            "string 'red'" => ['red'],
            'null' => [null],
            'int 0' => [0],
            'int 10' => [10],
        ];
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testSuccessCreateObjectWithOptionalFieldsContainingZero(): void
    {
        $className = $this->generateClassFromFile('TypedEnumPropertyWithZeroValue.json', null, false, true);
        $object = new $className(['property' => 10]);

        $this->assertSame(10, $object->getProperty());
        $this->assertNull($object->getPropertyWithZero());

        $returnType = $this->getReturnType($object, 'getPropertyWithZero');
        $this->assertSame('int', $returnType->getName());
        $this->assertTrue($returnType->allowsNull());
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testNullInUntypedEnumWithoutImplicitNullThrowsAnException(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Value for \'property\' must be one of ["red",0,10], got null');

        $className = $this->generateClassFromFile('UntypedEnumProperty.json', null, false, false);

        new $className(['property' => null]);
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('invalidEnumEntriesUntypedEnumDataProvider')]
    public function testInvalidItemInUntypedEnumThrowsAnException(mixed $propertyValue): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(
            sprintf(
                "Value for 'property' must be one of [\"red\",0,10,null], got %s",
                json_encode($propertyValue),
            ),
        );

        $className = $this->generateClassFromFile('UntypedEnumProperty.json');

        new $className(['property' => $propertyValue]);
    }

    public static function invalidEnumEntriesUntypedEnumDataProvider(): array
    {
        return [
            "string 'yellow'" => ['yellow'],
            'int 8' => [8],
            'float' => [0.92],
            'bool' => [true],
            'array' => [[]],
            'object' => [new stdClass()],
        ];
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('implicitNullDataProvider')]
    public function testNotProvidedEnumItemInRequiredUntypedEnumThrowsAnException(bool $implicitNull): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Missing required value for 'property'");

        $className = $this->generateClassFromFile('RequiredUntypedEnumProperty.json', null, false, $implicitNull);

        new $className([]);
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('implicitNullDataProvider')]
    public function testProvidedEnumItemForRequiredUntypedEnumIsValid(bool $implicitNull): void
    {
        $className = $this->generateClassFromFile(
            'RequiredUntypedEnumProperty.json',
            (new GeneratorConfiguration())->setImmutable(false),
            false,
            $implicitNull,
        );

        $object = new $className(['property' => 'red']);
        $this->assertSame('red', $object->getProperty());

        $this->assertSame('string|int', $this->getPropertyTypeAnnotation($object, 'property'));

        $this->assertSame('string|int', $this->getReturnTypeAnnotation($object, 'getProperty'));
        $this->assertEqualsCanonicalizing(
            ['string', 'int'],
            $this->getReturnTypeNames($object, 'getProperty'),
        );

        $this->assertSame('string|int', $this->getParameterTypeAnnotation($object, 'setProperty'));
        $this->assertEqualsCanonicalizing(
            ['string', 'int'],
            $this->getParameterTypeNames($object, 'setProperty'),
        );
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('implicitNullDataProvider')]
    public function testTypesAreInheritedFromEnumValuesForUntypedProperties(bool $implicitNull): void
    {
        $className = $this->generateClassFromFile(
            'UntypedEnumPropertyTypeInheritance.json',
            (new GeneratorConfiguration())->setImmutable(false),
            false,
            $implicitNull,
        );

        $object = new $className(['property' => 'red']);
        $this->assertSame('red', $object->getProperty());

        // property may be null if the optional property is not provided
        $this->assertSame('string|null', $this->getPropertyTypeAnnotation($object, 'property'));

        $this->assertSame('string|null', $this->getReturnTypeAnnotation($object, 'getProperty'));
        $returnType = $this->getReturnType($object, 'getProperty');
        $this->assertSame('string', $returnType->getName());
        $this->assertTrue($returnType->allowsNull());

        $this->assertSame(
            $implicitNull ? 'string|null' : 'string',
            $this->getParameterTypeAnnotation($object, 'setProperty'),
        );
        $parameterType = $this->getParameterType($object, 'setProperty');
        $this->assertSame('string', $parameterType->getName());
        $this->assertSame($implicitNull, $parameterType->allowsNull());
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('implicitNullDataProvider')]
    public function testNullProvidedEnumItemInRequiredUntypedEnumThrowsAnException(bool $implicitNull): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Value for \'property\' must be one of ["red",10], got null');

        $className = $this->generateClassFromFile('RequiredUntypedEnumProperty.json', null, false, $implicitNull);

        new $className(['property' => null]);
    }

    /**
     * Every object value of an enum is kept: the values are deduplicated by their JSON value. Deduplicating them with
     * array_unique() was rejected: it compares the values as strings, every array becomes "Array", so only the first
     * object value was kept and the class rejected the others.
     */
    public function testEnumWithSeveralObjectValuesAcceptsEachValue(): void
    {
        $className = $this->generateClassFromFile(
            'SeveralObjectValues.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertSame(['a' => 1], (new $className(['property' => ['a' => 1]]))->getProperty());
        $this->assertSame(['b' => 2], (new $className(['property' => ['b' => 2]]))->getProperty());
    }

    public function testEmptyEnumThrowsSchemaException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Empty enum property 'property' in file .+\\.json at line \\d+, column \\d+$/",
        );
        $this->generateEnumClass('string', []);
    }

    public function testInvalidDefaultValueThrowsAnException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Invalid default value 11 for property 'property' in file .+\\.json: it violates 'enum' \\[10,\"11\"\\]"
                . ' at line \\d+, column \\d+$/',
        );

        $this->generateClassFromFile('EnumPropertyInvalidDefaultValue.json');
    }

    protected function generateEnumClass(string $type, array $enumValues, $required = false): string
    {
        $enumValues = array_map(static fn($item): string => var_export($item, true), $enumValues);

        return $this->generateClassFromFileTemplate(
            'EnumProperty.json',
            [
                $type,
                str_replace("'", '"', sprintf('[%s]', join(',', $enumValues))),
                $required ? ',"required": ["property"]' : '',
            ],
            null,
            false,
        );
    }
}
