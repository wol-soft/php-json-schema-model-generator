<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Exception\RenderException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPUnit\Framework\Attributes\DataProvider;

#[ApplicableDrafts]
class DefaultValueTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('defaultValueForTypedPropertyDataProvider')]
    public function testDefaultValueForTypedProperty(string $valueType, mixed $defaultValue, mixed $compareValue): void
    {
        $className = $this->generateClassFromFileTemplate(
            'DefaultValueTypedProperty.json',
            [$valueType, $defaultValue],
            null,
            false,
        );

        $object = new $className([]);

        $this->assertSame($object->getProperty(), $compareValue);
    }

    public function testTypedPropertyTypeHintsWithImplicitNullEnabledAcceptNull(): void
    {
        $className = $this->generateClassFromFileTemplate(
            'DefaultValueTypedProperty.json',
            ['"integer"', 0],
            (new GeneratorConfiguration())->setImmutable(false),
            false,
        );

        $object = new $className([]);

        $this->assertSame('int|null', $this->getPropertyTypeAnnotation($object, 'property'));

        $this->assertSame('int|null', $this->getReturnTypeAnnotation($object, 'getProperty'));
        $returnType = $this->getReturnType($object, 'getProperty');
        $this->assertSame('int', $returnType->getName());
        // as implicit null is enabled the default value may be overwritten by a null value
        $this->assertTrue($returnType->allowsNull());

        $this->assertSame('int|null', $this->getParameterTypeAnnotation($object, 'setProperty'));
        $parameterType = $this->getParameterType($object, 'setProperty');
        $this->assertSame('int', $parameterType->getName());
        // as implicit null is enabled the default value may be overwritten by a null value
        $this->assertTrue($parameterType->allowsNull());
    }

    public function testTypedPropertyTypeHintsWithImplicitNullDisabledDeclinesNull(): void
    {
        $className = $this->generateClassFromFileTemplate(
            'DefaultValueTypedProperty.json',
            ['"integer"', 0],
            (new GeneratorConfiguration())->setImmutable(false),
            false,
            false,
        );

        $object = new $className([]);

        $this->assertSame('int', $this->getPropertyTypeAnnotation($object, 'property'));

        $this->assertSame('int', $this->getReturnTypeAnnotation($object, 'getProperty'));
        $returnType = $this->getReturnType($object, 'getProperty');
        $this->assertSame('int', $returnType->getName());
        $this->assertFalse($returnType->allowsNull());

        $this->assertSame('int', $this->getParameterTypeAnnotation($object, 'setProperty'));
        $parameterType = $this->getParameterType($object, 'setProperty');
        $this->assertSame('int', $parameterType->getName());
        $this->assertFalse($parameterType->allowsNull());
    }

    public static function defaultValueForTypedPropertyDataProvider(): array
    {
        return [
            'int negative value' => ['"integer"', -10, -10],
            'int zero' => ['"integer"', 0, 0],
            'int positive value' => ['"integer"', 10, 10],
            // JSON Schema compares numbers by their value: an integral float is the integer of the same value
            'int integral float value' => ['"integer"', '5.0', 5],
            // -2^63, the lowest int, is the lowest integral float with an int counterpart
            'int lowest integral float value' => ['"integer"', '-9223372036854775808.0', PHP_INT_MIN],
            'float negative value' => ['"number"', -10.5, -10.5],
            'float negative int value' => ['"number"', -10, -10.],
            'float zero' => ['"number"', 0., 0.],
            'float positive value' => ['"number"', 10.5, 10.5],
            'float positive int value' => ['"number"', 10, 10.],
            'string empty' => ['"string"', '""', ''],
            'string numeric' => ['"string"', '"123"', '123'],
            'string' => ['"string"', '"Hello"', 'Hello'],
            'bool' => ['"boolean"', 'true', true],
            'array empty' => ['"array"', '[]', []],
            'array no index' => ['"array"', '["a", "b"]', ['a', 'b']],
            'multi type string' => ['["string", "number"]', '"Hey"', 'Hey'],
            // casted to float due to number type
            'multi type int' => ['["string", "number"]', -11, -11.],
            'multi type float' => ['["string", "number"]', 10.5, 10.5],
        ];
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('invalidDefaultValueForTypedPropertyDataProvider')]
    public function testInvalidDefaultValueForTypedPropertyThrowsAnException(
        string $valueType,
        mixed $defaultValue,
        string $renderedDefault,
        string $typeName,
    ): void {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . preg_quote("Invalid default value $renderedDefault for property 'property' in file ", '/')
                . '\S+\.json' . preg_quote(": it violates 'type' $typeName", '/')
                . ' at line \d+, column \d+$/',
        );

        $this->generateClassFromFileTemplate(
            'DefaultValueTypedProperty.json',
            [$valueType, $defaultValue],
            null,
            false,
        );
    }

    /**
     * The type, the default, the default as the message renders it and the type as the message names it.
     */
    public static function invalidDefaultValueForTypedPropertyDataProvider(): array
    {
        return [
            'int property float default' => ['"integer"', 10.5, '10.5', "'integer'"],
            // Integral floats beyond the int range have no int counterpart. Casting them was rejected: PHP wraps them
            // around, so 2^63 became the default PHP_INT_MIN.
            'int property integral float default 2^63' => [
                '"integer"',
                '9223372036854775808.0',
                '9.223372036854776e+18',
                "'integer'",
            ],
            'int property integral float default below -2^63' => [
                '"integer"',
                '-9223372036854777856.0',
                '-9.223372036854778e+18',
                "'integer'",
            ],
            'int property numeric string default' => ['"integer"', '"123"', '"123"', "'integer'"],
            'int property string default' => ['"integer"', '"Hello"', '"Hello"', "'integer'"],
            'int property bool default' => ['"integer"', 'false', 'false', "'integer'"],
            'int property array default' => ['"integer"', '[]', '[]', "'integer'"],
            'float property numeric string default' => ['"number"', '"123"', '"123"', "'number'"],
            'float property string default' => ['"number"', '"Hello"', '"Hello"', "'number'"],
            'float property bool default' => ['"number"', 'false', 'false', "'number'"],
            'float property array default' => ['"number"', '[]', '[]', "'number'"],
            'string property int default' => ['"string"', 10, '10', "'string'"],
            'string property float default' => ['"string"', 123.5, '123.5', "'string'"],
            'string property bool default' => ['"string"', 'false', 'false', "'string'"],
            'string property array default' => ['"string"', '[]', '[]', "'string'"],
            'bool property int default' => ['"boolean"', 10, '10', "'boolean'"],
            'bool property float default' => ['"boolean"', 123.5, '123.5', "'boolean'"],
            'bool property string default' => ['"boolean"', '"Hello"', '"Hello"', "'boolean'"],
            'bool property array default' => ['"boolean"', '[]', '[]', "'boolean'"],
            'array property int default' => ['"array"', 10, '10', "'array'"],
            'array property float default' => ['"array"', 123.5, '123.5', "'array'"],
            'array property string default' => ['"array"', '"Hello"', '"Hello"', "'array'"],
            'array property bool default' => ['"array"', 'true', 'true', "'array'"],
            // A JSON object and a JSON array both decode to a PHP array, so a JSON-object-
            // shaped default is invalid for "type": "array" regardless of its keys.
            'array property numeric-index object default' => [
                '"array"',
                '{"3": "b", "4": "c"}',
                '{"3":"b","4":"c"}',
                "'array'",
            ],
            'array property associative object default' => [
                '"array"',
                '{"a": 2, "b": 3}',
                '{"a":2,"b":3}',
                "'array'",
            ],
            'multi type property bool default' => ['["string", "number"]', 'true', 'true', "['string', 'number']"],
            'multi type property array default' => ['["string", "number"]', '[]', '[]', "['string', 'number']"],
        ];
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('defaultValueForUntypedPropertyDataProvider')]
    public function testDefaultValueForUntypedTypedProperty(mixed $defaultValue, mixed $compareValue): void
    {
        $className = $this->generateClassFromFileTemplate(
            'DefaultValueUntypedProperty.json',
            [$defaultValue],
            null,
            false,
        );

        $object = new $className([]);

        $this->assertSame($object->getProperty(), $compareValue);
    }

    public static function defaultValueForUntypedPropertyDataProvider(): array
    {
        return [
            'int' => [9, 9],
            'float' => [9.5, 9.5],
            'bool' => ['true', true],
            'string' => ['"Hey"', 'Hey'],
            'array' => ['[]', []],
        ];
    }

    /**
     * Without implicit null an optional property which isn't provided is left out of the serialization, unless it has
     * a default, whatever the default is. A default which renders as falsy PHP code (the int 0 renders as '0') was
     * taken for no default, so it was left out.
     */
    public function testOptionalPropertyWithDefaultIsSerializedWhenNotProvided(): void
    {
        $className = $this->generateClassFromFile(
            'SerializedDefaults.json',
            (new GeneratorConfiguration())->setSerialization(true),
            implicitNull: false,
        );

        // Every stated default is serialized, the null default as well although the class doesn't assign it. Only
        // the property without a default is skipped.
        $this->assertSame(
            ['zero' => 0, 'one' => 1, 'disabled' => false, 'empty' => '', 'nullDefault' => null],
            (new $className([]))->toArray(),
        );
    }

    #[DataProvider('implicitNullDataProvider')]
    public function testUntypedPropertyTypeAnnotationsAreMixed(bool $implicitNull): void
    {
        $className = $this->generateClassFromFileTemplate(
            'DefaultValueUntypedProperty.json',
            [10],
            (new GeneratorConfiguration())->setImmutable(false),
            false,
            $implicitNull,
        );

        $object = new $className([]);

        $this->assertSame('mixed', $this->getPropertyTypeAnnotation($object, 'property'));

        $this->assertSame('mixed', $this->getReturnTypeAnnotation($object, 'getProperty'));
        $this->assertSame('mixed', $this->getReturnType($object, 'getProperty')->getName());

        $this->assertSame('mixed', $this->getParameterTypeAnnotation($object, 'setProperty'));
        $this->assertSame('mixed', $this->getParameterType($object, 'setProperty')->getName());
    }
}
