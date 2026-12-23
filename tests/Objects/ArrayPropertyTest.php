<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use Closure;
use DateTime;
use PHPModelGenerator\Exception\Arrays\ContainsException;
use PHPModelGenerator\Exception\Arrays\InvalidItemException;
use PHPModelGenerator\Exception\Arrays\MaxContainsException;
use PHPModelGenerator\Exception\Arrays\MaxItemsException;
use PHPModelGenerator\Exception\Arrays\MinContainsException;
use PHPModelGenerator\Exception\Arrays\MinItemsException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\Generic\EnumException;
use PHPModelGenerator\Exception\Generic\InvalidConstException;
use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Format\FormatValidatorFromRegEx;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\RecordingLogger;
use stdClass;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

#[ApplicableDrafts]
class ArrayPropertyTest extends AbstractPHPModelGeneratorTestCase
{
    #[DataProvider('validArrayPropertyValueProvider')]
    public function testProvidedArrayPropertyIsValidForUntypedArray(
        GeneratorConfiguration $configuration,
        ?array $propertyValue,
    ): void {
        $className = $this->generateClassFromFile('ArrayProperty.json', $configuration);

        $object = new $className(['property' => $propertyValue]);
        $this->assertSame($propertyValue, $object->getProperty());
    }

    public static function validArrayPropertyValueProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'Numeric Array' => [['a', 'b', 'b']],
                'Empty array' => [[]],
                'Null' => [null],
            ],
        );
    }

    #[DataProvider('implicitNullDataProvider')]
    public function testUntypedOptionalArrayType(bool $implicitNull): void
    {
        $className = $this->generateClassFromFile(
            'ArrayProperty.json',
            (new GeneratorConfiguration())->setImmutable(false),
            false,
            $implicitNull,
        );

        $this->assertSame(
            $implicitNull ? 'array|null' : 'array',
            $this->getParameterTypeAnnotation($className, 'setProperty'),
        );
        $this->assertSame('array|null', $this->getReturnTypeAnnotation($className, 'getProperty'));
        $this->assertSame('array|null', $this->getPropertyTypeAnnotation($className, 'property'));

        $returnType = $this->getReturnType($className, 'getProperty');
        $this->assertTrue($returnType->allowsNull());
        $this->assertSame('array', $returnType->getName());

        $setterType = $this->getParameterType($className, 'setProperty');
        $this->assertSame($implicitNull, $setterType->allowsNull());
        $this->assertSame('array', $setterType->getName());
    }

    #[DataProvider('implicitNullDataProvider')]
    public function testNotProvidedValueDefaultsToEmptyArrayWithDefaultArraysToEmptyArrayEnabled(
        bool $implicitNull,
    ): void {
        $className = $this->generateClassFromFile(
            'ArrayProperty.json',
            (new GeneratorConfiguration())->setImmutable(false)->setDefaultArraysToEmptyArray(true),
            false,
            $implicitNull,
        );

        $object = new $className();

        $this->assertSame([], $object->getProperty());

        $this->assertSame(
            $implicitNull ? 'array|null' : 'array',
            $this->getParameterTypeAnnotation($className, 'setProperty'),
        );
        $this->assertSame('array', $this->getReturnTypeAnnotation($className, 'getProperty'));
        $this->assertSame('array', $this->getPropertyTypeAnnotation($className, 'property'));

        $returnType = $this->getReturnType($className, 'getProperty');
        $this->assertFalse($returnType->allowsNull());
        $this->assertSame('array', $returnType->getName());

        $setterType = $this->getParameterType($className, 'setProperty');
        $this->assertSame($implicitNull, $setterType->allowsNull());
        $this->assertSame('array', $setterType->getName());
    }

    /**
     * The empty array is a default the generator assigns, not one the schema states:
     * - A stated null default replaces the empty array default, but isn't assigned: the not provided value is still
     *   turned into an empty array, so the getter typed `array` never returns null (nullDefault).
     * - The empty array is not validated against the schema: an optional array with a minItems the empty array violates
     *   still generates, and a missing or null value becomes the empty array without being rejected by the minItems
     *   (itemAmount). A provided empty array is still validated.
     * - A stated default replaces the empty array for a missing value and is validated like any provided value, while a
     *   provided null still becomes the empty array the generator assigns, which isn't validated
     *   (itemAmountWithDefault).
     * - As a null is never validated, a null const or enum value is accepted at generation time with and without
     *   implicit null (nullConst, nullEnum). Evaluating null as the empty array it becomes was rejected: it reported a
     *   null const as violating the const null, although the generated class accepts null. The getter of the null
     *   const stays typed `array`, as it returns the empty array; typing it by the const was rejected, the getter typed
     *   null failed on the empty array.
     */
    #[DataProvider('implicitNullDataProvider')]
    public function testStatedDefaultsAndItemAmountsWithDefaultArraysToEmptyArrayEnabled(bool $implicitNull): void
    {
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFile(
            'DefaultArraysToEmptyArrayDefaults.json',
            (new GeneratorConfiguration())
                ->setCollectErrors(false)
                ->setImmutable(false)
                ->setDefaultArraysToEmptyArray(true)
                ->setLogger($recordingLogger),
            false,
            $implicitNull,
        );

        $this->assertSame(
            [],
            array_filter(
                $recordingLogger->getEntries(),
                static fn(array $entry): bool => $entry['level'] === 'warning',
            ),
        );

        $notProvided = new $className();
        $this->assertSame([], $notProvided->getNullDefault());
        $this->assertSame([], $notProvided->getItemAmount());
        $this->assertSame([1, 2], $notProvided->getItemAmountWithDefault());
        $this->assertSame([], $notProvided->getNullConst());
        $this->assertSame([], $notProvided->getNullEnum());

        $providedNull = new $className([
            'itemAmount' => null,
            'itemAmountWithDefault' => null,
            'nullConst' => null,
            'nullEnum' => null,
        ]);
        $this->assertSame([], $providedNull->getItemAmount());
        $this->assertSame([], $providedNull->getItemAmountWithDefault());
        $this->assertSame([], $providedNull->getNullConst());
        $this->assertSame([], $providedNull->getNullEnum());

        $this->assertSame([1], (new $className(['nullEnum' => [1]]))->getNullEnum());
        $this->assertSame(['array'], $this->getReturnTypeNames($className, 'getNullConst'));

        $object = new $className(['itemAmount' => [1, 2], 'itemAmountWithDefault' => [1, 2, 3]]);
        $this->assertSame([1, 2], $object->getItemAmount());
        $this->assertSame([1, 2, 3], $object->getItemAmountWithDefault());

        // the setter accepts null with implicit null enabled only: like in the constructor it becomes the empty array
        if ($implicitNull) {
            $object->setItemAmount(null);
            $object->setItemAmountWithDefault(null);
            $this->assertSame([], $object->getItemAmount());
            $this->assertSame([], $object->getItemAmountWithDefault());
        }

        // a provided empty array is still validated
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['itemAmount' => []],
            MinItemsException::class,
            "Array 'itemAmount' must not contain less than 2 items",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['nullConst' => []],
            InvalidConstException::class,
            "Value for 'nullConst' must be null, got []",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['nullEnum' => [2]],
            EnumException::class,
            "Value for 'nullEnum' must be one of [null,[1]], got [2]",
        );
    }

    /**
     * Known gap: a multi-type property holding an array converts a provided null to the empty array like a single-type
     * array, but unlike the single-type array it still validates the empty array, so its null const rejects the
     * converted null at runtime. The generation-time check reports exactly that. Pinned until the multi-type property
     * skips the validation of the converted null like the single-type array does.
     */
    public function testMultiTypeArrayWithNullConstRejectsTheNullConvertedToTheEmptyArray(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'property' in file .*\\.json can never be valid: its const null violates 'const' null"
                . ' at line \\d+, column \\d+$/',
        );

        $this->generateClassFromFile(
            'MultiTypeNullConstDefaultArraysToEmptyArray.json',
            (new GeneratorConfiguration())->setDefaultArraysToEmptyArray(true),
        );
    }

    #[DataProvider('defaultArraysToEmptyArrayDataProvider')]
    public function testValidValueWithDefaultArraysToEmptyArrayEnabled(?array $input, array $expectedOutput): void
    {
        $className = $this->generateClassFromFile(
            'ArrayProperty.json',
            (new GeneratorConfiguration())->setImmutable(false)->setDefaultArraysToEmptyArray(true),
        );

        $object = new $className(['property' => $input]);

        $this->assertSame($expectedOutput, $object->getProperty());
    }

    public static function defaultArraysToEmptyArrayDataProvider(): array
    {
        return [
            'null' => [null, []],
            'empty array' => [[], []],
            'filled array' => [[1, 2], [1, 2]],
        ];
    }

    #[DataProvider('implicitNullDataProvider')]
    public function testUntypedRequiredArrayType(bool $implicitNull): void
    {
        $className = $this->generateClassFromFile(
            'RequiredUntypedArrayProperty.json',
            (new GeneratorConfiguration())->setImmutable(false),
            false,
            $implicitNull,
        );

        $this->assertSame('array', $this->getParameterTypeAnnotation($className, 'setProperty'));
        $this->assertSame('array', $this->getReturnTypeAnnotation($className, 'getProperty'));
        $this->assertSame('array', $this->getPropertyTypeAnnotation($className, 'property'));

        $returnType = $this->getReturnType($className, 'getProperty');
        $this->assertFalse($returnType->allowsNull());
        $this->assertSame('array', $returnType->getName());

        $setterType = $this->getParameterType($className, 'setProperty');
        $this->assertFalse($setterType->allowsNull());
        $this->assertSame('array', $setterType->getName());
    }

    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('optionalArrayPropertyDataProvider')]
    public function testNotProvidedOptionalArrayPropertyIsValid(
        GeneratorConfiguration $configuration,
        string $file,
    ): void {
        $className = $this->generateClassFromFile($file, $configuration);

        $object = new $className([]);
        $this->assertNull($object->getProperty());
    }

    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('optionalArrayPropertyDataProvider')]
    public function testNullProvidedOptionalArrayPropertyIsValid(
        GeneratorConfiguration $configuration,
        string $file,
    ): void {
        $className = $this->generateClassFromFile($file, $configuration);

        $object = new $className(['property' => null]);
        $this->assertNull($object->getProperty());
    }

    public static function optionalArrayPropertyDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'simple array' => ['ArrayProperty.json'],
                'tuple array' => ['./../TupleArrayPropertyTest/TupleArray.json'],
            ],
        );
    }

    #[DataProvider('invalidPropertyTypeDataProvider')]
    public function testInvalidPropertyTypeThrowsAnException(
        GeneratorConfiguration $configuration,
        mixed $propertyValue,
    ): void {
        $providedType = match (true) {
            is_object($propertyValue) => $propertyValue::class,
            is_array($propertyValue) && !array_is_list($propertyValue) => 'object',
            default => gettype($propertyValue),
        };

        $this->expectValidationError(
            $configuration,
            "Invalid type for 'property': requires 'array', got '{$providedType}'",
        );

        $className = $this->generateClassFromFile('ArrayProperty.json', $configuration);

        new $className(['property' => $propertyValue]);
    }

    public static function invalidPropertyTypeDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'int' => [1],
                'float' => [0.92],
                'bool' => [true],
                'string' => ['array'],
                'object' => [new stdClass()],
                // A JSON object and a JSON array both decode to a PHP array via
                // json_decode($x, true); array_is_list() is what distinguishes a real JSON
                // array from a JSON object represented as a PHP map, even when the map is
                // constructed directly in PHP rather than reached through JSON decoding.
                'associative array' => [['a' => 1, 'b' => 2, 'c' => 1]],
                'mixed array' => [['a', 'b' => 1]],
            ],
        );
    }

    #[DataProvider('validUniqueArrayPropertyValueProvider')]
    public function testUniqueArrayIsValidWithUniqueConstraint(
        GeneratorConfiguration $configuration,
        ?array $propertyValue,
    ): void {
        $className = $this->generateClassFromFile('ArrayPropertyUnique.json', $configuration);

        $object = new $className(['property' => $propertyValue]);
        $this->assertSame($propertyValue, $object->getProperty());
    }

    public static function validUniqueArrayPropertyValueProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'Array containing strings' => [['a', 'b', 'c']],
                'Array containing numbers' => [[1, 1.5, 2]],
                'Array containing mixed values' => [[1, 'a', '1', 9, null]],
                'Array containing values which are only loosely equal' => [[0, false, null, '', '0']],
                'Array containing an integer and a boolean' => [[1, true]],
                'Array containing objects with different values' => [[['a' => 1, 'b' => 2], ['a' => 1, 'b' => 3]]],
                'Array containing objects with different keys' => [[['a' => 1], ['b' => 1]]],
                'Array containing lists with a different order' => [[[1, 2], [2, 1]]],
                'Array containing a nested number and a nested string' => [[['a' => 1], ['a' => '1']]],
                'Array containing a single item' => [[['a' => 1]]],
                'Empty array' => [[]],
                'null' => [null],
            ],
        );
    }

    #[DataProvider('invalidUniqueArrayPropertyValueProvider')]
    public function testNotUniqueArrayThrowsAnExceptionWithUniqueConstraint(
        GeneratorConfiguration $configuration,
        array $propertyValue,
    ): void {
        $this->expectValidationError($configuration, "Items of array 'property' are not unique");

        $className = $this->generateClassFromFile('ArrayPropertyUnique.json', $configuration);

        new $className(['property' => $propertyValue]);
    }

    public static function invalidUniqueArrayPropertyValueProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'Array containing strings' => [['a', 'b', 'a']],
                'Array containing numbers (int violation)' => [[1, 1.5, 1]],
                'Array containing numbers (float violation)' => [[1, 1.5, 1.5, 2]],
                'Array containing mixed values' => [[1, 'a', '1', 9, '1', null]],
                'Array containing objects with the same keys in the same order' => [[['a' => 1], ['a' => 1]]],
                'Array containing objects with the same keys in a different order' => [
                    [['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1]],
                ],
                'Array containing nested objects with the same keys in a different order' => [
                    [['x' => ['a' => 1, 'b' => 2]], ['x' => ['b' => 2, 'a' => 1]]],
                ],
                'Array containing an integer and a float with the same value' => [[1, 1.0]],
                'Array containing a float and an integer with the same value' => [[2.0, 'a', 2]],
                'Array containing nested numbers of different types' => [[['a' => 1], ['a' => 1.0]]],
                'Array containing lists with nested numbers of different types' => [[[1, 2], [1.0, 2.0]]],
                'Array containing duplicates which are not neighbours after sorting' => [
                    [['b' => 1, 'a' => 2], 'x', ['a' => 2, 'b' => 1]],
                ],
            ],
        );
    }

    /**
     * Items which are transformed into model instances are compared by the data they were created from, a comparison
     * of the instances would treat equal objects as different ones.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testUniqueConstraintComparesObjectItemsByTheirData(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('ArrayPropertyUniqueObjectItems.json', $configuration);

        // different objects are valid
        $object = new $className(['property' => [['a' => 1, 'b' => 2], ['a' => 2, 'b' => 1]]]);
        $this->assertCount(2, $object->getProperty());

        // the same data with a different key order is a duplicate
        $this->expectValidationError($configuration, "Items of array 'property' are not unique");

        new $className(['property' => [['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1]]]);
    }

    #[DataProvider('arrayInItemAmountValidationRangePassesDataProvider')]
    public function testArrayInItemAmountValidationRangePasses(
        GeneratorConfiguration $configuration,
        ?array $propertyValue,
    ): void {
        $className = $this->generateClassFromFile('ArrayPropertyItemAmount.json', $configuration);

        $object = new $className(['property' => $propertyValue]);
        $this->assertSame($propertyValue, $object->getProperty());
    }

    public static function arrayInItemAmountValidationRangePassesDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'Lower limit' => [[1, 2]],
                'Upper limit' => [[1, 2, 3]],
                'null' => [null],
            ],
        );
    }

    #[DataProvider('invalidItemAmountDataProvider')]
    public function testArrayWithInvalidItemAmountThrowsAnException(
        GeneratorConfiguration $configuration,
        array $propertyValue,
        string $exceptionMessage,
    ): void {
        $className = $this->generateClassFromFile('ArrayPropertyItemAmount.json', $configuration);

        try {
            new $className(['property' => $propertyValue]);
            $this->fail('Expected exception for invalid array item amount');
        } catch (ErrorRegistryException | ValidationException $exception) {
            $this->assertStringContainsString($exceptionMessage, $exception->getMessage());

            // collectErrors(true) wraps the item-amount exception in an ErrorRegistryException.
            $innerException = $exception instanceof ErrorRegistryException
                ? $exception->getErrors()[0]
                : $exception;

            if ($innerException instanceof MinItemsException) {
                $this->assertSame('/properties/property/minItems', $innerException->getJsonPointer()->pointer);
            } else {
                $this->assertInstanceOf(MaxItemsException::class, $innerException);
                $this->assertSame('/properties/property/maxItems', $innerException->getJsonPointer()->pointer);
            }
        }
    }

    public static function invalidItemAmountDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'Empty array' => [[], "Array 'property' must not contain less than 2 items"],
                'Too few array items' => [[1], "Array 'property' must not contain less than 2 items"],
                'Too many array items' => [[1, 2, 3 , 4], "Array 'property' must not contain more than 3 items"]
            ],
        );
    }

    #[DataProvider('validTypedArrayDataProvider')]
    public function testTypedArrayIsValid(
        GeneratorConfiguration $configuration,
        string $type,
        ?array $propertyValue,
        ?array $expectedValue = null,
    ): void {
        $className = $this->generateClassFromFileTemplate('ArrayPropertyTyped.json', [$type], $configuration, false);

        $object = new $className(['property' => $propertyValue]);
        $this->assertSame($expectedValue ?? $propertyValue, $object->getProperty());
    }

    public static function validTypedArrayDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'null' => ['"string"', null],
                'Empty array' => ['"string"', []],
                'String array' => ['"string"', ['a', 'b']],
                'Nullable string array' => ['["string", "null"]', ['a', 'b', null]],
                'Int array' => ['"integer"', [1, 2, 3]],
                // Number array will cast int to float
                'Number array' => ['"number"', [1, 1.1, 4.5, 6], [1.0, 1.1, 4.5, 6.0]],
                'Boolean array' => ['"boolean"', [true, false, true]],
                'Null array' => ['"null"', [null, null]],
                'Nested array' => ['"array","items":{"type":"integer"}', [[1, 2], [], [3]]],
                'Nullable nested array' => ['["array", "null"],"items":{"type":"integer"}', [[1, 2], [], [3], null]],
                // Number array will cast int to float
                'Multi type array' => ['["string", "number"]', ['a', 1, 'b'], ['a', 1.0, 'b']],
            ],
        );
    }

    #[DataProvider('typedArrayTypeDataProvider')]
    public function testTypedOptionalArrayType(bool $implicitNull, string $type, string $expectedAnnotation): void
    {
        $className = $this->generateClassFromFileTemplate(
            'ArrayPropertyTyped.json',
            [$type],
            (new GeneratorConfiguration())->setImmutable(false),
            false,
            $implicitNull,
        );

        $this->assertSame(
            $implicitNull ? $expectedAnnotation . '|null' : $expectedAnnotation,
            $this->getParameterTypeAnnotation($className, 'setProperty'),
        );

        // an optional property may contain null at the beginning independently of $implicitNull
        $expectedAnnotation .= '|null';
        $this->assertSame($expectedAnnotation, $this->getReturnTypeAnnotation($className, 'getProperty'));
        $this->assertSame($expectedAnnotation, $this->getPropertyTypeAnnotation($className, 'property'));

        $returnType = $this->getReturnType($className, 'getProperty');
        $this->assertTrue($returnType->allowsNull());
        $this->assertSame('array', $returnType->getName());

        $setterType = $this->getParameterType($className, 'setProperty');
        $this->assertSame($implicitNull, $setterType->allowsNull());
        $this->assertSame('array', $setterType->getName());
    }

    #[DataProvider('typedArrayTypeDataProvider')]
    public function testTypedRequiredArrayType(bool $implicitNull, string $type, string $expectedAnnotation): void
    {
        $className = $this->generateClassFromFileTemplate(
            'RequiredTypedArrayProperty.json',
            [$type],
            (new GeneratorConfiguration())->setImmutable(false),
            false,
            $implicitNull,
        );

        $this->assertSame($expectedAnnotation, $this->getParameterTypeAnnotation($className, 'setProperty'));
        $this->assertSame($expectedAnnotation, $this->getReturnTypeAnnotation($className, 'getProperty'));
        $this->assertSame($expectedAnnotation, $this->getPropertyTypeAnnotation($className, 'property'));

        $returnType = $this->getReturnType($className, 'getProperty');
        $this->assertFalse($returnType->allowsNull());
        $this->assertSame('array', $returnType->getName());

        $setterType = $this->getParameterType($className, 'setProperty');
        $this->assertFalse($setterType->allowsNull());
        $this->assertSame('array', $setterType->getName());
    }

    public static function typedArrayTypeDataProvider(): array
    {
        return self::combineDataProvider(
            self::implicitNullDataProvider(),
            [
                'single type' => ['"string"', 'string[]'],
                'multi type' => ['["string", "integer"]', 'string[]|int[]'],
                'nested typed array' => ['"array","items":{"type":"integer"}', 'int[][]'],
                'nested untyped array' => ['"array"', 'array[]'],
            ],
        );
    }
    #[DataProvider('invalidTypedArrayDataProvider')]
    public function testInvalidTypedArrayThrowsAnException(
        GeneratorConfiguration $configuration,
        string $type,
        array $propertyValue,
        string $message,
        ?Closure $extraAssertions = null,
    ): void {
        $className = $this->generateClassFromFileTemplate('ArrayPropertyTyped.json', [$type], $configuration, false);

        try {
            new $className(['property' => $propertyValue]);
            $this->fail('Expected exception for invalid typed array item');
        } catch (ErrorRegistryException | InvalidItemException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());

            // collectErrors(true) wraps the array item exception in an ErrorRegistryException.
            $innerException = $exception instanceof ErrorRegistryException
                ? $exception->getErrors()[0]
                : $exception;

            if ($extraAssertions) {
                $extraAssertions($innerException);
            }
        }
    }

    public static function invalidTypedArrayDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'String array containing int' => [
                    '"string"',
                    ['a', 'b', 1],
                    <<<ERROR
                    Invalid items in array 'property':
                      - invalid item #2
                        * Invalid type for 'property': requires 'string', got 'integer'
                    ERROR,
                ],
                'String array containing null' => [
                    '"string"',
                    ['a', 'b', null],
                    <<<ERROR
                    Invalid items in array 'property':
                      - invalid item #2
                        * Invalid type for 'property': requires 'string', got 'NULL'
                    ERROR,
                ],
                'Int array containing string' => [
                    '"integer"',
                    [1, 2, 3, '4'],
                    <<<ERROR
                    Invalid items in array 'property':
                      - invalid item #3
                        * Invalid type for 'property': requires 'int', got 'string'
                    ERROR,
                ],
                'Int array containing float' => [
                    '"integer"',
                    [1, 2, 3, 2.5],
                    <<<ERROR
                    Invalid items in array 'property':
                      - invalid item #3
                        * Invalid type for 'property': requires 'int', got 'double'
                    ERROR,
                ],
                'Number array containing array' => [
                    '"number"',
                    [1, 1.1, 4.5, 6, []],
                    <<<ERROR
                    Invalid items in array 'property':
                      - invalid item #4
                        * Invalid type for 'property': requires 'float', got 'array'
                    ERROR,
                ],
                'Boolean array containing int' => [
                    '"boolean"',
                    [true, false, true, 3],
                    <<<ERROR
                    Invalid items in array 'property':
                      - invalid item #3
                        * Invalid type for 'property': requires 'bool', got 'integer'
                    ERROR,
                ],
                'Null array containing string' => [
                    '"null"',
                    [null, null, 'null'],
                    <<<ERROR
                    Invalid items in array 'property':
                      - invalid item #2
                        * Invalid type for 'property': requires 'null', got 'string'
                    ERROR,
                ],
                'Multiple violations' => [
                    '"boolean"',
                    [true, false, true, 3, true, 'true'],
                    <<<ERROR
                    Invalid items in array 'property':
                      - invalid item #3
                        * Invalid type for 'property': requires 'bool', got 'integer'
                      - invalid item #5
                        * Invalid type for 'property': requires 'bool', got 'string'
                    ERROR,
                ],
                'Nested array containing null' => [
                    '"array","items":{"type":"integer"}',
                    [[1, 2], [], null],
                    <<<ERROR
                    Invalid items in array 'property':
                      - invalid item #2
                        * Invalid type for 'property': requires 'array', got 'NULL'
                    ERROR,
                ],
                'Nested array containing int' => [
                    '"array","items":{"type":"integer"}',
                    [[1, 2], [], 3],
                    <<<ERROR
                    Invalid items in array 'property':
                      - invalid item #2
                        * Invalid type for 'property': requires 'array', got 'integer'
                    ERROR,
                ],
                'Nested array inner array containing string' => [
                    '"array","items":{"type":"integer"}',
                    [[1, '2'], [], [3]],
                    <<<ERROR
                    Invalid items in array 'property':
                      - invalid item #0
                        * Invalid items in array 'property':
                          - invalid item #1
                            * Invalid type for 'property': requires 'int', got 'string'
                    ERROR,
                    function (InvalidItemException $exception): void {
                        // getPropertyName()/getInstancePointer() must resolve to the array's real
                        // name and position at every nesting level, not a synthetic "item of array
                        // X" placeholder.
                        Assert::assertSame('property', $exception->getPropertyName());
                        Assert::assertSame('/property', $exception->getInstancePointer()->pointer);

                        $nestedException = $exception->getInvalidItems()[0][0];
                        Assert::assertInstanceOf(InvalidItemException::class, $nestedException);
                        Assert::assertSame('property', $nestedException->getPropertyName());
                        Assert::assertSame('/property/0', $nestedException->getInstancePointer()->pointer);

                        $leafException = $nestedException->getInvalidItems()[1][0];
                        Assert::assertSame('property', $leafException->getPropertyName());
                        Assert::assertSame('/property/0/1', $leafException->getInstancePointer()->pointer);
                    },
                ],
                'Multi type array containing invalid values' => [
                    '["string", "integer"]',
                    ['a', 1, true, 'true', [], -6],
                    <<<ERROR
                    Invalid items in array 'property':
                      - invalid item #2
                        * Invalid type for 'property': requires ['string', 'int'], got 'boolean'
                      - invalid item #4
                        * Invalid type for 'property': requires ['string', 'int'], got 'array'
                    ERROR,
                ],
            ],
        );
    }


    #[DataProvider('validArrayContainsDataProvider')]
    public function testValidValuesForArrayContains(GeneratorConfiguration $configuration, array $propertyValue): void
    {
        $className = $this->generateClassFromFile('ArrayPropertyContains.json', $configuration);

        $object = new $className(['property' => $propertyValue]);
        $this->assertSame($propertyValue, $object->getProperty());
    }

    public static function validArrayContainsDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'empty string' => [[3, '', true]],
                'lowercase string' => [[3, 'abc', true]],
                'uppercase string' => [[3, 'AB', true]],
                'mixed string' => [[3, 'AvBd', true]],
                'mixed string with other strings' => [[' ', '123', 'AvBd', 'm-M']],
            ],
        );
    }

    /**
     * Every validation exception carries the pointer to the schema keyword which rejected the value: the contains
     * keyword and the keywords which limit the amount of contained items are no exception.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testContainsExceptionsCarryThePointerOfTheKeyword(): void
    {
        $className = $this->generateClassFromFile(
            'ArrayPropertyContainsPointers.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $rejections = [
            'contains' => [
                ['plain' => [1]],
                ContainsException::class,
                "No item in array 'plain' matches the 'contains' constraint",
                '/properties/plain/contains',
            ],
            'minContains' => [
                ['counted' => ['a']],
                MinContainsException::class,
                "Array 'counted' must not contain less than 2 items matching the contains constraint, 1 matching items"
                    . ' provided',
                '/properties/counted/minContains',
            ],
            'maxContains' => [
                ['counted' => ['a', 'b', 'c', 'd']],
                MaxContainsException::class,
                "Array 'counted' must not contain more than 3 items matching the contains constraint, 4 matching items"
                    . ' provided',
                '/properties/counted/maxContains',
            ],
            // contains: false has no subschema to match, it is checked by a validator of its own
            'contains: false' => [
                ['never' => [1]],
                ContainsException::class,
                "No item in array 'never' matches the 'contains' constraint",
                '/properties/never/contains',
            ],
        ];

        foreach ($rejections as [$input, $exceptionClass, $expectedMessage, $expectedPointer]) {
            $exception = $this->catchException(static fn() => new $className($input));

            $this->assertInstanceOf($exceptionClass, $exception);
            $this->assertSame($expectedMessage, $exception->getMessage());
            $this->assertSame($expectedPointer, $exception->getJsonPointer()->pointer);
        }
    }

    /**
     * A `contains: false` next to a `$ref` to a definition which declares `contains: false` itself: two keywords fail,
     * each is reported once. A validator of the definition is skipped if the property already holds it for the same
     * keyword of the same schema, which is decided by the pointer of the keyword: without a pointer the validator of
     * the definition was taken over twice and the array was rejected with three errors.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testContainsFalseOfAReferenceAndOfItsSiblingAreReportedOnceEach(): void
    {
        $className = $this->generateClassFromFile(
            'ContainsFalseReferenceWithSibling.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        $exception = $this->catchException(static fn() => new $className(['referenceAndSibling' => [1]]));

        $this->assertInstanceOf(ErrorRegistryException::class, $exception);
        $this->assertSame(
            ['/$defs/never/contains', '/properties/referenceAndSibling/contains'],
            array_map(
                static fn(ValidationException $error): string => $error->getJsonPointer()->pointer,
                $exception->getErrors(),
            ),
        );
        $this->assertSame(
            <<<'ERROR'
            No item in array 'referenceAndSibling' matches the 'contains' constraint
            No item in array 'referenceAndSibling' matches the 'contains' constraint
            ERROR,
            $exception->getMessage(),
        );
    }

    #[DataProvider('invalidArrayContainsDataProvider')]
    public function testInvalidValuesForArrayContainsTrowsAnException(
        GeneratorConfiguration $configuration,
        array $propertyValue,
    ): void {
        $this->expectValidationError(
            $configuration,
            "No item in array 'property' matches the 'contains' constraint",
        );

        $className = $this->generateClassFromFile('ArrayPropertyContains.json', $configuration);

        new $className(['property' => $propertyValue]);
    }

    public static function invalidArrayContainsDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'Empty array' => [[]],
                'numeric array' => [[1, 2.3]],
                'boolean array' => [[true, false]],
                'nested array' => [[['', 'Hallo'], [0, 2]]],
                'string array with invalid pattern' => [[' ', '09', 'h-H']],
            ],
        );
    }


    #[DataProvider('validObjectArrayDataProvider')]
    public function testValidObjectArray(
        string $file,
        GeneratorConfiguration $configuration,
        array $propertyValue,
    ): void {
        $className = $this->generateClassFromFile($file, $configuration);

        $object = new $className(['property' => $propertyValue]);

        $this->assertCount(count($propertyValue), $object->getProperty());

        foreach ($object->getProperty() as $key => $person) {
            if ($person === null) {
                $this->assertNull($propertyValue[$key]);
                continue;
            }

            $this->assertSame($propertyValue[$key], $person->meta()->rawInput());

            $this->assertSame($propertyValue[$key]['name'], $person->getName());
            $this->assertSame($propertyValue[$key]['age'] ?? null, $person->getAge());

            if ($file === 'ArrayPropertyNestedObject.json') {
                $this->assertClassHasJsonPointer($person, '/properties/property/items');
                $this->assertPropertyHasJsonPointer($person, 'name', '/properties/property/items/properties/name');
            }
        }
    }

    public static function validObjectArrayDataProvider(): array
    {
        return self::combineDataProvider(
            [
                'nested object' => ['ArrayPropertyNestedObject.json'],
                'referenced object' => ['ArrayPropertyReferencedObject.json'],
                'combined object' => ['ArrayPropertyCombinedObject.json'],
            ],
            self::combineDataProvider(
                self::validationMethodDataProvider(),
                [
                    'empty array' => [[]],
                    'minimal object' => [[['name' => 'Hannes']]],
                    'full object' => [[['name' => 'Hannes', 'age' => 42]]],
                    'additional properties object' => [[['name' => 'Hannes', 'age' => 42, 'alive' => true]]],
                    'multiple objects' => [
                        [
                            ['name' => 'Hannes'],
                            ['name' => 'Hannes', 'age' => 42],
                            ['name' => 'Hannes', 'age' => 42, 'alive' => true],
                        ]
                    ],
                ],
            )
        );
    }

    #[DataProvider('invalidObjectArrayDataProvider')]
    #[DataProvider('invalidCombinedObjectArrayDataProvider')]
    public function testInvalidObjectArrayThrowsAnException(
        string $file,
        GeneratorConfiguration $configuration,
        array $propertyValue,
        string $message,
        ?Closure $extraAssertions = null,
    ): void {
        $className = $this->generateClassFromFile($file, $configuration);

        try {
            new $className(['property' => $propertyValue]);
            $this->fail('Expected exception for invalid object array item');
        } catch (ErrorRegistryException | InvalidItemException $exception) {
            $this->assertComposedArrayItemExceptionMessage($message, $exception->getMessage());

            // collectErrors(true) wraps the array item exception in an ErrorRegistryException.
            $innerException = $exception instanceof ErrorRegistryException
                ? $exception->getErrors()[0]
                : $exception;

            $this->assertInstanceOf(InvalidItemException::class, $innerException);
            $this->assertSame('/properties/property/items', $innerException->getJsonPointer()->pointer);

            if ($extraAssertions) {
                $extraAssertions($innerException);
            }
        }
    }

    /**
     * Asserts the complete exception message for an invalid array item. `$expectedMessage` may
     * contain the `%class%` placeholder standing in for a combined (allOf) object item's nested
     * class name - such an item is routed through the object path and validated via a generated
     * class named `<TestClassName>_<uniqid>_PropertyItem<uniqid>`. Both uniqid segments change on
     * every run, so only their shape - not their value - is asserted. A message without the
     * placeholder names no generated class and is asserted verbatim.
     */
    private function assertComposedArrayItemExceptionMessage(string $expectedMessage, string $actualMessage): void
    {
        if (!str_contains($expectedMessage, '%class%')) {
            $this->assertSame($expectedMessage, $actualMessage);

            return;
        }

        $uniqid = '[0-9A-Za-z]{13}';
        $classNamePattern = preg_quote($this->getStaticClassName(), '~') . "_{$uniqid}_PropertyItem{$uniqid}";

        $pattern = str_replace(preg_quote('%class%', '~'), $classNamePattern, preg_quote($expectedMessage, '~'));

        $this->assertMatchesRegularExpression("~^$pattern\$~", $actualMessage);
    }

    /**
     * Direct-exception mode reports only the first violation it hits for a given item; error-
     * collection mode keeps validating within the item too, so once a required property is
     * entirely absent it also reports the type mismatch against the implicit null. A scenario
     * whose only failure is "missing required" therefore needs a distinct expected message per
     * mode - one is supplied wherever the two modes diverge; scenarios whose failure is a single
     * type mismatch produce the same message under both modes and need only one.
     */
    public static function invalidObjectArrayDataProvider(): array
    {
        $files = [
            'nested object' => ['ArrayPropertyNestedObject.json'],
            'referenced object' => ['ArrayPropertyReferencedObject.json'],
        ];

        $scenarios = [
            'null' => [
                [null],
                <<<ERROR
                Invalid items in array 'property':
                  - invalid item #0
                    * Invalid type for 'property': requires 'object', got 'NULL'
                ERROR,
            ],
            'invalid type bool' => [
                [['name' => 'Hannes'], true],
                <<<ERROR
                Invalid items in array 'property':
                  - invalid item #1
                    * Invalid type for 'property': requires 'object', got 'boolean'
                ERROR,
            ],
            'missing property name' => [
                [['name' => 'Hannes'], ['age' => 42]],
                <<<ERROR
                Invalid items in array 'property':
                  - invalid item #1
                    * Missing required value for 'name'
                ERROR,
                <<<ERROR
                Invalid items in array 'property':
                  - invalid item #1
                    * Missing required value for 'name'
                    * Invalid type for 'name': requires 'string', got 'NULL'
                ERROR,
            ],
            'invalid type name' => [
                [['name' => 'Hannes'], ['name' => false, 'age' => 42]],
                <<<ERROR
                Invalid items in array 'property':
                  - invalid item #1
                    * Invalid type for 'name': requires 'string', got 'boolean'
                ERROR,
            ],
            'multiple violations' => [
                [['name' => false, 'age' => 42], ['name' => 'Frida', 'age' => 'yes'], 5, []],
                <<<ERROR
                Invalid items in array 'property':
                  - invalid item #0
                    * Invalid type for 'name': requires 'string', got 'boolean'
                  - invalid item #1
                    * Invalid type for 'age': requires 'int', got 'string'
                  - invalid item #2
                    * Invalid type for 'property': requires 'object', got 'integer'
                  - invalid item #3
                    * Missing required value for 'name'
                ERROR,
                <<<ERROR
                Invalid items in array 'property':
                  - invalid item #0
                    * Invalid type for 'name': requires 'string', got 'boolean'
                  - invalid item #1
                    * Invalid type for 'age': requires 'int', got 'string'
                  - invalid item #2
                    * Invalid type for 'property': requires 'object', got 'integer'
                  - invalid item #3
                    * Missing required value for 'name'
                    * Invalid type for 'name': requires 'string', got 'NULL'
                ERROR,
            ],
        ];

        $cases = [];
        foreach ($files as $fileLabel => [$file]) {
            foreach (self::validationMethodDataProvider() as $configLabel => [$configuration]) {
                foreach ($scenarios as $scenarioLabel => $scenario) {
                    [$propertyValue, $directExceptionMessage] = $scenario;
                    $errorCollectionMessage = $scenario[2] ?? $directExceptionMessage;

                    $message = $configuration->collectErrors() ? $errorCollectionMessage : $directExceptionMessage;

                    $cases["$fileLabel - $configLabel - $scenarioLabel"] =
                        [$file, $configuration, $propertyValue, $message];
                }
            }
        }

        return $cases;
    }

    public static function invalidCombinedObjectArrayDataProvider(): array
    {
        return self::combineDataProvider(
            [
                'combined object' => ['ArrayPropertyCombinedObject.json'],
            ],
            self::combineDataProvider(
                ['Error Collection' => [new GeneratorConfiguration()]],
                [
                    'invalid type bool' => [
                        [['name' => 'Hannes'], true],
                        <<<ERROR
                        Invalid items in array 'property':
                          - invalid item #1
                            * Invalid type for 'property': requires 'object', got 'boolean'
                        ERROR,
                        function (InvalidItemException $exception): void {
                            // All allOf branches of this schema assert 'object', so the composition
                            // is routed through the object path: a non-object item value fails the
                            // outer object type check directly instead of running any composition
                            // branch. The array item's real value must still survive that rejection.
                            //
                            // Item #0 validates successfully, so the array reports its
                            // instantiated merged object there; item #1 (true) never validates, so
                            // it must survive as the raw input rather than being corrupted to null.
                            Assert::assertSame(true, $exception->getProvidedValue()[1]);
                            Assert::assertSame('/property', $exception->getInstancePointer()->pointer);

                            $typeException = $exception->getInvalidItems()[1][0];
                            Assert::assertInstanceOf(InvalidTypeException::class, $typeException);
                            Assert::assertSame(true, $typeException->getProvidedValue());
                            Assert::assertSame(
                                '/property/1',
                                $typeException->getInstancePointer()->pointer,
                            );
                        },
                    ],
                    'missing property name' => [
                        [['name' => 'Hannes'], ['age' => 42]],
                        <<<ERROR
                        Invalid items in array 'property':
                          - invalid item #1
                            * Invalid value for '%class%' declined by composition constraint
                              Requires to match all composition elements but matched 1 element
                              - Composition element #1: Failed
                                * Missing required value for 'name'
                                * Invalid type for 'name': requires 'string', got 'NULL'
                              - Composition element #2: Valid
                        ERROR,
                    ],
                    'invalid type name' => [
                        [['name' => 'Hannes'], ['name' => false, 'age' => 42]],
                        <<<ERROR
                        Invalid items in array 'property':
                          - invalid item #1
                            * Invalid value for '%class%' declined by composition constraint
                              Requires to match all composition elements but matched 1 element
                              - Composition element #1: Failed
                                * Invalid type for 'name': requires 'string', got 'boolean'
                              - Composition element #2: Valid
                        ERROR,
                    ],
                    'multiple violations' => [
                        [['name' => false, 'age' => 42], ['name' => 'F', 'age' => 'yes'], 5, []],
                        <<<ERROR
                        Invalid items in array 'property':
                          - invalid item #0
                            * Invalid value for '%class%' declined by composition constraint
                              Requires to match all composition elements but matched 1 element
                              - Composition element #1: Failed
                                * Invalid type for 'name': requires 'string', got 'boolean'
                              - Composition element #2: Valid
                          - invalid item #1
                            * Invalid value for '%class%' declined by composition constraint
                              Requires to match all composition elements but matched 0 elements
                              - Composition element #1: Failed
                                * Value for 'name' must not be shorter than 2
                              - Composition element #2: Failed
                                * Invalid type for 'age': requires 'int', got 'string'
                          - invalid item #2
                            * Invalid type for 'property': requires 'object', got 'integer'
                          - invalid item #3
                            * Invalid value for '%class%' declined by composition constraint
                              Requires to match all composition elements but matched 1 element
                              - Composition element #1: Failed
                                * Missing required value for 'name'
                                * Invalid type for 'name': requires 'string', got 'NULL'
                              - Composition element #2: Valid
                        ERROR,
                    ],
                ],
            )
        );
    }

    #[DataProvider('validRecursiveArrayDataProvider')]
    public function testValidRecursiveArray(array $input): void
    {
        $className = $this->generateClassFromFile('RecursiveArray.json');

        $object = new $className(['property' => $input]);

        $this->assertSame($input, $object->getProperty());
    }

    public static function validRecursiveArrayDataProvider(): array
    {
        return [
            'only string' => [['Hello']],
            'only nested array' => [[['Hello']]],
            'string and nested array' => [[['Hello'], 'World']],
            'two level nested array' => [[[['Hello'], 'World'], '!']],
        ];
    }

    #[DataProvider('invalidRecursiveArrayDataProvider')]
    public function testInvalidRecursiveArrayThrowsAnException(string $expectedException, array $input): void
    {
        $this->expectException($expectedException);

        $className = $this->generateClassFromFile('RecursiveArray.json');

        new $className(['property' => $input]);
    }

    public static function invalidRecursiveArrayDataProvider(): array
    {
        return [
            'empty array' => [MinItemsException::class, []],
            'empty nested array' => [InvalidItemException::class, [[]]],
            'string with empty nested array' => [InvalidItemException::class, ['Hello', []]],
            'invalid type' => [InvalidItemException::class, [2]],
            'invalid nested type' => [InvalidItemException::class, ['Hello', [2]]],
        ];
    }

    /**
     * An invalid maxItems value in the schema (non-integer or negative) must throw
     * SchemaException at generation time.
     * Covers SimplePropertyValidatorFactory::hasValidValue throwing SchemaException.
     */
    #[DataProvider('invalidMaxItemsValueDataProvider')]
    public function testInvalidMaxItemsValueThrowsSchemaException(mixed $maxItems): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches('/Invalid maxItems .* for property/');

        $this->generateClass(
            json_encode([
                'type' => 'object',
                'properties' => [
                    'list' => ['type' => 'array', 'maxItems' => $maxItems],
                ],
            ]),
        );
    }

    public static function invalidMaxItemsValueDataProvider(): array
    {
        return [
            'float'        => [1.5],
            'negative int' => [-1],
            'string value' => ['ten'],
            'boolean'      => [true],
        ];
    }

    /**
     * A transforming filter (here `dateTime`) declared on a schema-form `items` subschema
     * persists the transformed value (the getter reports `DateTime` instances, not the raw
     * strings) and accepts an already-transformed value passed directly — the item's own
     * TypeCheckValidator is widened by TransformingFilterOutputTypePostProcessor, which recurses
     * into ArrayItemValidator::getNestedProperty() to reach it. A mixed list of raw and
     * already-transformed values is accepted since each index is validated independently.
     *
     * Serialization applies the filter's outputFormat to every transformed item, turning each
     * DateTime back into the raw representation the filter accepts — mirrors the object-property
     * equivalent (UnevaluatedPropertiesAccessorPostProcessorTest's transforming-filter companion
     * test). Without a dedicated per-item serializer, DateTime has no public properties for the
     * generic fallback to pick up and each item would silently serialize to an empty array
     * instead.
     */
    public function testTransformingFilterOnArrayItemsPersistsAndAcceptsAlreadyTransformedValues(): void
    {
        $className = $this->generateClassFromFile(
            'ArrayPropertyWithTransformingFilter.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $accepted = new $className(['tags' => ['2020-10-10', '2020-12-12']]);
        $this->assertEquals(
            [new DateTime('2020-10-10'), new DateTime('2020-12-12')],
            $accepted->getTags(),
        );
        // The raw input view stays untransformed — only the property's own storage is affected.
        $this->assertSame(['2020-10-10', '2020-12-12'], $accepted->meta()->rawInput()['tags']);

        $this->assertSame(['tags' => ['20201010', '20201212']], $accepted->toArray());
        $decoded = json_decode($accepted->toJSON(), true);
        $this->assertSame(['tags' => ['20201010', '20201212']], $decoded);

        $alreadyTransformed = new $className(['tags' => [new DateTime('2020-10-10')]]);
        $this->assertEquals([new DateTime('2020-10-10')], $alreadyTransformed->getTags());
        $this->assertEquals([new DateTime('2020-10-10')], $alreadyTransformed->meta()->rawInput()['tags']);

        $mixed = new $className(['tags' => ['2020-10-10', new DateTime('2020-12-12')]]);
        $this->assertEquals(
            [new DateTime('2020-10-10'), new DateTime('2020-12-12')],
            $mixed->getTags(),
        );

        // The setter must exercise the same validator chain as construction: a raw date string
        // is transformed and persisted, and an already-transformed value is accepted directly.
        $accepted->setTags(['2020-01-01']);
        $this->assertEquals([new DateTime('2020-01-01')], $accepted->getTags());

        $accepted->setTags([new DateTime('2020-02-02')]);
        $this->assertEquals([new DateTime('2020-02-02')], $accepted->getTags());
    }

    /**
     * `prefixItems` carries the tuple only from Draft 2020-12 on, where `items` degrades to the
     * schema for the entries behind that tuple. On every earlier draft `prefixItems` is simply an
     * unknown keyword, which the spec requires to be ignored — `items` keeps its full meaning and
     * must still validate every entry.
     *
     * Pinning this because the two spellings share one factory: the pass registered under `items`
     * stands down when `prefixItems` is present so it does not double-validate the tuple entries.
     * That hand-off is only correct where the draft actually registers `prefixItems`; applying it
     * everywhere turns an ignorable keyword into a silent switch that disables `items` entirely.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testUnknownPrefixItemsKeywordDoesNotDisableItemsValidation(): void
    {
        $className = $this->generateClassFromFile('UnknownPrefixItemsAlongsideItems.json');

        $this->expectException(InvalidItemException::class);
        $this->expectExceptionMessage("Invalid items in array 'tags'");

        new $className(['tags' => [1, 2]]);
    }

    /**
     * Values `prefixItems` must not have: the 2020-12 meta-schema types it as a non-empty array of schemas. Each row
     * is the JSON as written and the value as the exception renders it.
     *
     * @return array<string, array{string, string}>
     */
    public static function malformedPrefixItemsDataProvider(): array
    {
        return [
            // a single schema where a list of schemas is required; read as the schema form of `items` before
            'a single schema' => ['{"type": "string"}', "array (  'type' => 'string',)"],
            'boolean false' => ['false', 'false'],
            'boolean true' => ['true', 'true'],
            'integer' => ['42', '42'],
            'string' => ['"tuple"', "'tuple'"],
        ];
    }

    /**
     * A `prefixItems` which is not a list of schemas is invalid input on every draft which knows the keyword. It was
     * silently read as the schema form of `items` instead, which validated every entry against it and dropped the
     * sibling `items` the author wrote, and next to `unevaluatedItems: false` it generated a class rejecting every
     * non-empty array. The fixture carries both siblings, so every shape is rejected with the same message whichever
     * of them used to hide it.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('malformedPrefixItemsDataProvider')]
    public function testMalformedPrefixItemsThrowsSchemaException(string $jsonValue, string $renderedValue): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . preg_quote("Invalid prefixItems $renderedValue for property 'tags' in file ", '/')
                . '\S+ at line \d+, column \d+$/',
        );

        $this->generateClassFromFileTemplate('PrefixItemsValue.json', [$jsonValue], null, false);
    }

    /**
     * Before Draft 2020-12 `prefixItems` is an unknown keyword which must be ignored whatever its value, so the same
     * shapes which are rejected on 2020-12 neither throw here nor change the meaning of `items`.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('malformedPrefixItemsDataProvider')]
    public function testMalformedPrefixItemsIsIgnoredBeforeDraft202012(string $jsonValue): void
    {
        $className = $this->generateClassFromFileTemplate('PrefixItemsValue.json', [$jsonValue], null, false);

        $instance = new $className(['tags' => [1, 2]]);
        $this->assertSame(['tags' => [1, 2]], $instance->meta()->rawInput());

        $this->expectException(InvalidItemException::class);
        $this->expectExceptionMessage("Invalid items in array 'tags'");

        new $className(['tags' => ['a']]);
    }

    /**
     * `json_decode(..., true)` renders `[]` and `{}` as the same empty array. Neither spelling is a tuple (a
     * non-empty list is required, and an object is not a list), so the value is read as a tuple without entries:
     * nothing is validated by position and `items` governs every entry. Treating it as the schema form of `items`
     * instead made the sibling `items` disappear.
     *
     * @return array<string, array{string}>
     */
    public static function emptyPrefixItemsDataProvider(): array
    {
        return [
            'empty list' => ['[]'],
            'empty object' => ['{}'],
        ];
    }

    /**
     * A scalar is neither a boolean, a schema nor a list of schemas. It crashed the generator with a TypeError from
     * inside the schema navigation instead of reporting the invalid schema.
     *
     * @return array<string, array{string, string}>
     */
    public static function scalarItemsDataProvider(): array
    {
        return [
            'integer' => ['42', '42'],
            'string' => ['"schema"', "'schema'"],
        ];
    }

    #[DataProvider('scalarItemsDataProvider')]
    public function testScalarItemsThrowsSchemaException(string $jsonValue, string $renderedValue): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . preg_quote("Invalid items $renderedValue for property 'tags' in file ", '/')
                . '\S+ at line \d+, column \d+$/',
        );

        $this->generateClassFromFileTemplate('ItemsValue.json', [$jsonValue], null, false);
    }

    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('emptyPrefixItemsDataProvider')]
    public function testEmptyPrefixItemsLeavesEveryEntryToItems(string $jsonValue): void
    {
        $className = $this->generateClassFromFileTemplate('PrefixItemsValue.json', [$jsonValue], null, false);

        $instance = new $className(['tags' => [1, 2]]);
        $this->assertSame(['tags' => [1, 2]], $instance->meta()->rawInput());

        $this->expectException(InvalidItemException::class);
        $this->expectExceptionMessage("Invalid items in array 'tags'");

        new $className(['tags' => ['a']]);
    }

    /**
     * The filter of the items of a nested array lives one level deeper than the array property itself. The filter
     * runs, its output is persisted and the serialization applies the serializer of the filter to each transformed
     * item: without it the generic serialization turns each DateTime into an empty array.
     */
    public function testFilteredItemsOfNestedArraysAreSerialized(): void
    {
        $className = $this->generateClassFromFile(
            'NestedArrayItemsWithTransformingFilter.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $object = new $className(['tags' => [['2020-10-10']]]);
        $this->assertEquals([[new DateTime('2020-10-10')]], $object->getTags());
        $this->assertSame(['tags' => [['20201010']]], $object->toArray());
    }

    /**
     * An iteration by reference allocates a reference for each item, which stays in the array of the model. It is
     * required only if the code for an item may write the item.
     */
    #[DataProvider('collectErrorsDataProvider')]
    public function testItemsAreIteratedByReferenceOnlyIfAnItemMayChange(bool $collectErrors): void
    {
        $className = $this->generateClassFromFile(
            'ItemsWhichKeepOrChangeTheirValue.json',
            (new GeneratorConfiguration())
                ->setCollectErrors($collectErrors)
                ->addFormat('evenLength', new FormatValidatorFromRegEx('/^(..)+$/')),
        );

        $object = new $className([
            'words' => ['ab', 'abcd'],
            'sizes' => ['s', 'm'],
            'counts' => [1, 2.0],
            'names' => [' a ', 'b'],
            'owners' => [['name' => 'Hans']],
            'matrix' => [[1, 2.0], [3.0]],
            'marked' => ['a', 'mark'],
            'trimmed' => [' ab ', 'a'],
        ]);

        // items which are only checked
        $this->assertSame(['ab', 'abcd'], $object->getWords());
        $this->assertSame(['s', 'm'], $object->getSizes());
        $this->assertSame(['a', 'mark'], $object->getMarked());

        // items which are cast, filtered or instantiated
        $this->assertSame([1, 2], $object->getCounts());
        $this->assertSame(['a', 'b'], $object->getNames());
        $this->assertSame('Hans', $object->getOwners()[0]->getName());
        $this->assertSame([[1, 2], [3]], $object->getMatrix());
        $this->assertSame(['ab', 'a'], $object->getTrimmed());

        $code = file_get_contents((new ReflectionClass($className))->getFileName());
        // words, sizes and marked
        $this->assertSame(3, substr_count($code, 'foreach ($items as $index => $value) {'));
        // counts, names, owners, both levels of matrix and trimmed
        $this->assertSame(6, substr_count($code, 'foreach ($items as $index => &$value) {'));
    }

    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    public function testUnevaluatedItemsAreReadByReferenceOnlyIfAnItemMayChange(): void
    {
        $className = $this->generateClassFromFile('UnevaluatedItemsWhichKeepOrChangeTheirValue.json');

        $word = 'b';
        $number = 2;
        $object = new $className(['words' => [0, 'a', &$word], 'numbers' => [0, &$number]]);

        $this->assertSame([0, 'a', 'b'], $object->getWords());
        $this->assertSame([0, 2.0], $object->getNumbers());
        $this->assertSame(2, $number);

        $code = file_get_contents((new ReflectionClass($className))->getFileName());
        $this->assertSame(1, substr_count($code, '$value = $items[$index];'));
        $this->assertSame(1, substr_count($code, '$value = &$items[$index];'));
    }

    public static function collectErrorsDataProvider(): array
    {
        return [
            'Direct Exception' => [false],
            'Error Collection' => [true],
        ];
    }

    /**
     * The numbers and the objects of an array are converted without a call of a closure for each item. A nested object
     * which is invalid throws its own exception, the exception is not caught only to throw it again.
     */
    public function testItemsAreConvertedInPlace(): void
    {
        $className = $this->generateClassFromFile(
            'ItemsConvertedInPlace.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className(['prices' => [1, 2.5], 'owners' => [['age' => 42], []]]);
        $this->assertSame([1.0, 2.5], $object->getPrices());
        $this->assertSame(42, $object->getOwners()[0]->getAge());
        $this->assertNull($object->getOwners()[1]->getAge());

        // the only closures copy the items of both arrays, once for each array
        $code = str_replace(
            '$items = array_map(static fn(mixed $item): mixed => $item, $items);',
            '',
            file_get_contents((new ReflectionClass($className))->getFileName()),
            $copies,
        );
        $this->assertSame(2, $copies);
        $this->assertStringNotContainsString('fn(', $code);

        try {
            new $className(['owners' => [['age' => 42], ['age' => 'old']]]);
            $this->fail('No exception thrown for the invalid owner');
        } catch (InvalidItemException $exception) {
            $this->assertSame(
                <<<'MSG'
                Invalid items in array 'owners':
                  - invalid item #1
                    * Invalid type for 'age': requires 'int', got 'string'
                MSG,
                $exception->getMessage(),
            );
        }
    }
}
