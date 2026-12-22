<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use DateTime;
use PHPModelGenerator\Exception\Arrays\AdditionalTupleItemsException;
use PHPModelGenerator\Exception\Arrays\InvalidAdditionalTupleItemsException;
use PHPModelGenerator\Exception\Arrays\InvalidItemException;
use PHPModelGenerator\Exception\Arrays\InvalidTupleException;
use PHPModelGenerator\Exception\Arrays\UnevaluatedItemsException;
use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Exception\RenderException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\RecordingLogger;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Throwable;

#[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
class TupleArrayPropertyTest extends AbstractPHPModelGeneratorTestCase
{
    #[DataProvider('validIncompleteTupleArrayDataProvider')]
    #[DataProvider('validTupleArrayDataProvider')]
    #[DataProvider('validTupleArrayWithAdditionalPropertiesDataProvider')]
    public function testValidValuesForTupleArray(GeneratorConfiguration $configuration, array $propertyValue): void
    {
        $className = $this->generateClassFromFile('TupleArray.json', $configuration);

        $object = new $className(['property' => $propertyValue]);

        if (count($propertyValue) > 0) {
            $this->assertSame($propertyValue[0], $object->getProperty()[0]);
        } else {
            $this->assertSame([], $object->getProperty());
        }

        if (count($propertyValue) > 1) {
            $this->assertSame($propertyValue[1], $object->getProperty()[1]);
        }

        if (count($propertyValue) > 2) {
            $this->assertSame($propertyValue[2]['name'], $object->getProperty()[2]->getName());
            $this->assertSame($propertyValue[2]['age'] ?? null, $object->getProperty()[2]->getAge());
            $this->assertSame($propertyValue[2], $object->getProperty()[2]->meta()->rawInput());
            $this->assertClassHasJsonPointer($object->getProperty()[2], '/properties/property/items/2');
            $this->assertPropertyHasJsonPointer(
                $object->getProperty()[2],
                'name',
                '/properties/property/items/2/properties/name',
            );
        }
    }

    public static function validIncompleteTupleArrayDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'empty array' => [[]],
                'only one value' => [[4]],
                'multiple values' => [[100, 'Avenue']],
            ],
        );
    }

    public static function validTupleArrayDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'minimal object' => [[3, 'Street', ['name' => 'Hans']]],
                'full object' => [[400, 'Avenue', ['name' => 'Hans', 'age' => 42]]],
                'extended object' => [[5, 'Boulevard', ['name' => 'Hans', 'age' => 42, 'alive' => true]]],
            ],
        );
    }

    public static function validTupleArrayWithAdditionalPropertiesDataProvider(): array
    {
        $tuples = [];

        foreach (self::validTupleArrayDataProvider() as $key => $tuple) {
            $tuple[1][] = 'additionalProperty';
            $tuples[$key . ' - with additional property'] = $tuple;
        };

        return $tuples;
    }

    #[DataProvider('validTupleArrayWithAdditionalPropertiesDataProvider')]
    public function testValidValuesForTupleArrayWithDisabledAdditionalItemsThrowsAnException(
        GeneratorConfiguration $configuration,
        array $propertyValue,
    ): void {
        $className = $this->generateClassFromFile('TupleArrayNoAdditionalItems.json', $configuration);

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['property' => $propertyValue],
            $this->getExpectedExceptionClass($configuration, AdditionalTupleItemsException::class),
            "Tuple array 'property' contains not allowed additional items: expected 3 items, got 4",
        );
    }

    /**
     * With implicit null the validators run for a property which isn't provided: the amount of the items must only be
     * checked for an array.
     */
    #[DataProvider('implicitNullDataProvider')]
    public function testDisabledAdditionalItemsAcceptAMissingProperty(bool $implicitNull): void
    {
        $className = $this->generateClassFromFile(
            'TupleArrayNoAdditionalItems.json',
            implicitNull: $implicitNull,
        );

        $this->assertNull((new $className([]))->getProperty());
    }

    #[DataProvider('invalidTupleArrayDataProvider')]
    public function testInvalidValuesForTupleArrayThrowsAnException(
        GeneratorConfiguration $configuration,
        array $propertyValue,
        string $message,
        ?string $collectedMessage = null,
    ): void {
        $className = $this->generateClassFromFile('TupleArray.json', $configuration);

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['property' => $propertyValue],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            $configuration->collectErrors() ? $collectedMessage ?? $message : $message,
        );
    }

    /**
     * The invalid tuples are keyed by the index of the element in the array, like the invalid items of an array. The
     * same index is used in the message and in the instance pointer.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testInvalidTuplesAreKeyedByTheIndexOfTheElement(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('TupleArray.json', $configuration);

        $exception = $this->catchException(
            static fn() => new $className(['property' => [['name' => 'Hans', 'age' => 42], 'Street', 400]]),
        );

        $tupleException = $configuration->collectErrors() ? $exception->getErrors()[0] : $exception;

        $this->assertInstanceOf(InvalidTupleException::class, $tupleException);
        $this->assertSame([0, 2], array_keys($tupleException->getInvalidTuples()));
        $this->assertSame(
            '/property/0',
            $tupleException->getInvalidTuples()[0][0]->getInstancePointer()->pointer,
        );
        $this->assertSame(
            '/property/2',
            $tupleException->getInvalidTuples()[2][0]->getInstancePointer()->pointer,
        );
    }

    public static function invalidTupleArrayDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'not all elements invalid type' => [
                    [400, ''],
                    <<<ERROR
                    Invalid tuple item in array 'property':
                      - invalid tuple #1
                        * Value for 'tuple item #1 of array property' must be one of ["Street","Avenue","Boulevard"], got ""
                    ERROR,
                ],
                'invalid type' => [
                    ['400', 'Avenue', ['name' => 'Hans', 'age' => 42]],
                    <<<ERROR
                    Invalid tuple item in array 'property':
                      - invalid tuple #0
                        * Invalid type for 'tuple item #0 of array property': requires 'int', got 'string'
                    ERROR,
                ],
                'Too small number' => [
                    [2, 'Boulevard', ['name' => 'Hans', 'age' => 42]],
                    <<<ERROR
                    Invalid tuple item in array 'property':
                      - invalid tuple #0
                        * Value for 'tuple item #0 of array property' must not be smaller than 3
                    ERROR

                ],
                'invalid enum value' => [
                    [400, 'Way', ['name' => 'Hans', 'age' => 42]],
                    <<<ERROR
                    Invalid tuple item in array 'property':
                      - invalid tuple #1
                        * Value for 'tuple item #1 of array property' must be one of ["Street","Avenue","Boulevard"], got "Way"
                    ERROR

                ],
                'Missing required field in nested object' => [
                    [400, 'Street', ['age' => 42]],
                    <<<ERROR
                    Invalid tuple item in array 'property':
                      - invalid tuple #2
                        * Missing required value for 'name'
                    ERROR,
                    // the missing value is validated as null as well when errors are collected
                    <<<ERROR
                    Invalid tuple item in array 'property':
                      - invalid tuple #2
                        * Missing required value for 'name'
                        * Invalid type for 'name': requires 'string', got 'NULL'
                    ERROR,
                ],
                'Invalid type in nested object' => [
                    [400, 'Street', ['name' => 'Hans', 'age' => true]],
                    <<<ERROR
                    Invalid tuple item in array 'property':
                      - invalid tuple #2
                        * Invalid type for 'age': requires 'int', got 'boolean'
                    ERROR,
                ],
                'Invalid order' => [
                    [['name' => 'Hans', 'age' => 42], 'Street', 400],
                    <<<ERROR
                    Invalid tuple item in array 'property':
                      - invalid tuple #0
                        * Invalid type for 'tuple item #0 of array property': requires 'int', got 'object'
                      - invalid tuple #2
                        * Invalid type for 'tuple item #2 of array property': requires 'object', got 'integer'
                    ERROR,
                ],
                'null values' => [
                    [null, null, ['name' => 'Hans', 'age' => 42]],
                    <<<ERROR
                    Invalid tuple item in array 'property':
                      - invalid tuple #0
                        * Invalid type for 'tuple item #0 of array property': requires 'int', got 'NULL'
                      - invalid tuple #1
                        * Invalid type for 'tuple item #1 of array property': requires 'string', got 'NULL'
                    ERROR,
                    // the enum of the second item is validated for null as well when errors are collected
                    <<<ERROR
                    Invalid tuple item in array 'property':
                      - invalid tuple #0
                        * Invalid type for 'tuple item #0 of array property': requires 'int', got 'NULL'
                      - invalid tuple #1
                        * Invalid type for 'tuple item #1 of array property': requires 'string', got 'NULL'
                        * Value for 'tuple item #1 of array property' must be one of ["Street","Avenue","Boulevard"], got null
                    ERROR,
                ],
            ],
        );
    }

    #[DataProvider('validAdditionalItemsDataProvider')]
    public function testValidAdditionalItems(GeneratorConfiguration $configuration, array $propertyValue): void
    {
        $className = $this->generateClassFromFile('TupleArrayAdditionalItems.json', $configuration);

        $object = new $className(['property' => $propertyValue]);

        foreach ($propertyValue as $index => $value) {
            $this->assertSame($value, $object->getProperty()[$index]);
        }
    }

    public static function validAdditionalItemsDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'No additional items' => [[3, 'Avenue']],
                'One additional item' => [[3, 'Avenue', 'aBc']],
                'multiple additional items' => [[3, 'Avenue', 'null', 'ABSD', 'JDd']],
            ],
        );
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('invalidAdditionalItemsDataProvider')]
    public function testInvalidAdditionalItems(
        GeneratorConfiguration $configuration,
        array $propertyValue,
        string $message,
    ): void {
        $className = $this->generateClassFromFile('TupleArrayAdditionalItems.json', $configuration);

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['property' => $propertyValue],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            $message,
        );
    }

    public static function invalidAdditionalItemsDataProvider(): array
    {
        $exception = <<<ERROR
        Tuple array 'property' contains invalid additional items
          - invalid additional item '2'
            * %s
        ERROR;

        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'invalid type for additional item (null)' => [
                    [3, 'Avenue', null],
                    sprintf($exception, "Invalid type for 'additional item': requires 'string', got 'NULL'")
                ],
                'invalid type for additional item (int)' => [
                    [3, 'Avenue', 0],
                    sprintf($exception, "Invalid type for 'additional item': requires 'string', got 'integer'")
                ],
                'invalid type for additional item (float)' => [
                    [3, 'Avenue', 0.2],
                    sprintf($exception, "Invalid type for 'additional item': requires 'string', got 'double'")
                ],
                'invalid type for additional item (bool)' => [
                    [3, 'Avenue', false],
                    sprintf($exception, "Invalid type for 'additional item': requires 'string', got 'boolean'")
                ],
                'invalid type for additional item (object)' => [
                    [3, 'Avenue', new stdClass()],
                    sprintf($exception, "Invalid type for 'additional item': requires 'string', got 'stdClass'")
                ],
                'invalid type for additional item (array)' => [
                    [3, 'Avenue', [1, 2]],
                    sprintf($exception, "Invalid type for 'additional item': requires 'string', got 'array'")
                ],
                'Multiple violations' => [
                    [3, 'Avenue', 0, 'asx', null, 'ADC', false],
                    <<<ERROR
                    Tuple array 'property' contains invalid additional items
                      - invalid additional item '2'
                        * Invalid type for 'additional item': requires 'string', got 'integer'
                      - invalid additional item '4'
                        * Invalid type for 'additional item': requires 'string', got 'NULL'
                      - invalid additional item '6'
                        * Invalid type for 'additional item': requires 'string', got 'boolean'
                    ERROR,
                ],
            ],
        );
    }

    #[DataProvider('validObjectAdditionalItemsDataProvider')]
    public function testValidObjectAdditionalItems(GeneratorConfiguration $configuration, array $propertyValue): void
    {
        $className = $this->generateClassFromFile('TupleArrayObjectsAsAdditionalItems.json', $configuration);

        $object = new $className(['property' => $propertyValue]);

        foreach ($propertyValue as $index => $value) {
            $this->assertSame($value, $object->getProperty()[$index]);
        }
    }

    public static function validObjectAdditionalItemsDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'No additional items' => [[3, 'Avenue']],
                'Additional item minimum object' => [[3, 'Avenue', ['name' => 'Hans']]],
                'Additional item full object' => [[3, 'Avenue', ['name' => 'Hans', 'age' => 42]]],
                'Additional item full object with additional properties' => [
                    [3, 'Avenue', ['name' => 'Hans', 'age' => 42, 'alive' => true]]
                ],
                'multiple additional items' => [
                    [
                        3,
                        'Avenue',
                        ['name' => 'Dieter'],
                        ['name' => 'Hans', 'age' => 42],
                        ['name' => 'Frida', 'age' => 51, 'alive' => true]
                    ]
                ],
            ],
        );
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('invalidObjectAdditionalItemsDataProvider')]
    public function testInvalidObjectAdditionalItems(
        GeneratorConfiguration $configuration,
        array $propertyValue,
        string $message,
        ?string $collectedMessage = null,
    ): void {
        $className = $this->generateClassFromFile('TupleArrayObjectsAsAdditionalItems.json', $configuration);

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['property' => $propertyValue],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            $configuration->collectErrors() ? $collectedMessage ?? $message : $message,
        );
    }

    public static function invalidObjectAdditionalItemsDataProvider(): array
    {
        $exception = <<<ERROR
        Tuple array 'property' contains invalid additional items
          - invalid additional item '2'
            * %s
        ERROR;

        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'invalid type for additional item (null)' => [
                    [3, 'Avenue', null],
                    sprintf($exception, "Invalid type for 'additional item': requires 'object', got 'NULL'")
                ],
                'invalid type for additional item (int)' => [
                    [3, 'Avenue', 12],
                    sprintf($exception, "Invalid type for 'additional item': requires 'object', got 'integer'")
                ],
                'Missing required name' => [
                    [3, 'Avenue', ['age' => 42], ['name' => 'Hans']],
                    sprintf($exception, "Missing required value for 'name'"),
                    // the missing value is validated as null as well when errors are collected
                    <<<ERROR
                    Tuple array 'property' contains invalid additional items
                      - invalid additional item '2'
                        * Missing required value for 'name'
                        * Invalid type for 'name': requires 'string', got 'NULL'
                    ERROR,
                ],
                "Invalid type for 'name'" => [
                    [3, 'Avenue', ['name' => 42], ['name' => 'Hans']],
                    sprintf($exception, "Invalid type for 'name': requires 'string', got 'integer'")
                ],
                "Invalid type for 'age'" => [
                    [3, 'Avenue', ['name' => 'Frida', 'age' => true], ['name' => 'Hans']],
                    sprintf($exception, "Invalid type for 'age': requires 'int', got 'boolean'")
                ],
                'Multiple violations' => [
                    [
                        3,
                        'Avenue',
                        ['name' => 10],
                        ['name' => 'Rieke', 'age' => 12],
                        ['name' => 'Jens', 'age' => false]
                    ],
                    <<<ERROR
                    Tuple array 'property' contains invalid additional items
                      - invalid additional item '2'
                        * Invalid type for 'name': requires 'string', got 'integer'
                      - invalid additional item '4'
                        * Invalid type for 'age': requires 'int', got 'boolean'
                    ERROR,
                ],
            ],
        );
    }

    public function testRecursiveTuple(): void
    {
        $className = $this->generateClassFromFile('RecursiveTupleArray.json');

        $validTuples = [
            ['abc', 'def'],
            // one level nested
            ['abc', ['abc', 'def']],
            // two levels nested
            ['abc', ['abc', ['abc', 'def']]],
        ];

        foreach ($validTuples as $input) {
            $this->assertSame($input, (new $className(['property' => $input]))->getProperty());
        }

        $invalidTuples = [
            'invalid first tuple' => [
                [1, 'def'],
                <<<ERROR
                Invalid tuple item in array 'property':
                  - invalid tuple #0
                    * Invalid type for 'tuple item #0 of array property': requires 'string', got 'integer'
                ERROR,
            ],
            'invalid second tuple' => [
                ['abc', 1],
                <<<ERROR
                Invalid tuple item in array 'property':
                  - invalid tuple #1
                    * Invalid value for 'tuple item #1 of array property' declined by composition constraint
                      Requires to match one composition element but matched 0 elements
                      - Composition element #1: Failed
                        * Invalid type for 'tuple item #1 of array property': requires 'array', got 'integer'
                      - Composition element #2: Failed
                        * Invalid type for 'tuple item #1 of array property': requires 'string', got 'integer'
                ERROR,
            ],
            'one level nested - invalid first tuple' => [
                [1, ['abc', 'def']],
                <<<ERROR
                Invalid tuple item in array 'property':
                  - invalid tuple #0
                    * Invalid type for 'tuple item #0 of array property': requires 'string', got 'integer'
                ERROR,
            ],
            'one level nested - invalid nested first tuple' => [
                ['abc', [1, 'def']],
                <<<ERROR
                Invalid tuple item in array 'property':
                  - invalid tuple #1
                    * Invalid value for 'tuple item #1 of array property' declined by composition constraint
                      Requires to match one composition element but matched 0 elements
                      - Composition element #1: Failed
                        * Invalid tuple item in array 'tuple item #1 of array property':
                          - invalid tuple #0
                            * Invalid type for 'tuple item #0 of array tuple item #1 of array property': requires 'string', got 'integer'
                      - Composition element #2: Failed
                        * Invalid type for 'tuple item #1 of array property': requires 'string', got 'array'
                ERROR,
            ],
            'one level nested - invalid nested second tuple' => [
                ['abc', ['abc', 1]],
                <<<ERROR
                Invalid tuple item in array 'property':
                  - invalid tuple #1
                    * Invalid value for 'tuple item #1 of array property' declined by composition constraint
                      Requires to match one composition element but matched 0 elements
                      - Composition element #1: Failed
                        * Invalid tuple item in array 'tuple item #1 of array property':
                          - invalid tuple #1
                            * Invalid value for 'tuple item #1 of array tuple item #1 of array property' declined by composition constraint
                              Requires to match one composition element but matched 0 elements
                              - Composition element #1: Failed
                                * Invalid type for 'tuple item #1 of array tuple item #1 of array property': requires 'array', got 'integer'
                              - Composition element #2: Failed
                                * Invalid type for 'tuple item #1 of array tuple item #1 of array property': requires 'string', got 'integer'
                      - Composition element #2: Failed
                        * Invalid type for 'tuple item #1 of array property': requires 'string', got 'array'
                ERROR,
            ],
        ];

        foreach ($invalidTuples as [$input, $message]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['property' => $input],
                InvalidTupleException::class,
                $message,
            );
        }
    }

    /**
     * A tuple item which references the array owning the tuple: the validation of the tuple calls itself for the
     * nested array. The generator must terminate and every level of the nesting is validated, also by the setter.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testTupleArrayWhichReferencesItselfIsValidatedOnEveryLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'RecursiveTupleArrayDirectReference.json',
            $configuration->setImmutable(false),
        );

        foreach (
            [
                [],
                ['a'],
                ['a', []],
                ['a', ['b', ['c']]],
                ['a', ['b', ['c', ['d', ['e', ['f']]]]]],
            ] as $tree
        ) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
            $this->assertSame(['tree' => $tree], $object->meta()->rawInput());
        }

        // the wrong type at index 0 of the outer array
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => [1, ['b']]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #0
                * Invalid type for 'tuple item #0 of array tree': requires 'string', got 'integer'
            MSG,
        );

        // the nested array is no array
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', 'b']],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #1
                * Invalid type for 'tuple item #1 of array tree': requires 'array', got 'string'
            MSG,
        );

        // an invalid value three levels deep: the error is nested into the errors of each level above
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b', [1]]]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #1
                * Invalid tuple item in array 'tuple item #1 of array tree':
                  - invalid tuple #1
                    * Invalid tuple item in array 'tuple item #1 of array tuple item #1 of array tree':
                      - invalid tuple #0
                        * Invalid type for 'tuple item #0 of array tuple item #1 of array tree': requires 'string', got 'integer'
            MSG,
        );

        // invalid values on several levels are all reported
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => [1, [2, [3]]]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #0
                * Invalid type for 'tuple item #0 of array tree': requires 'string', got 'integer'
              - invalid tuple #1
                * Invalid tuple item in array 'tuple item #1 of array tree':
                  - invalid tuple #0
                    * Invalid type for 'tuple item #0 of array tuple item #1 of array tree': requires 'string', got 'integer'
                  - invalid tuple #1
                    * Invalid tuple item in array 'tuple item #1 of array tuple item #1 of array tree':
                      - invalid tuple #0
                        * Invalid type for 'tuple item #0 of array tuple item #1 of array tree': requires 'string', got 'integer'
            MSG,
        );

        // The setter
        $object = new $className(['tree' => ['a', ['b']]]);

        $object->setTree(['c', ['d', ['e']]]);
        $this->assertSame(['c', ['d', ['e']]], $object->getTree());

        $exception = $this->catchException(static fn() => $object->setTree(['c', ['d', [1]]]));

        $this->assertInstanceOf(
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            $exception,
        );
        $this->assertSame(
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #1
                * Invalid tuple item in array 'tuple item #1 of array tree':
                  - invalid tuple #1
                    * Invalid tuple item in array 'tuple item #1 of array tuple item #1 of array tree':
                      - invalid tuple #0
                        * Invalid type for 'tuple item #0 of array tuple item #1 of array tree': requires 'string', got 'integer'
            MSG,
            $exception->getMessage(),
        );
        $this->assertSame(['c', ['d', ['e']]], $object->getTree());
    }

    /**
     * The tuple references the array at the first and at the last index (a binary tree: left, value, right).
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testTupleArrayWhichReferencesItselfAtMultipleIndices(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('RecursiveTupleArrayAtFirstAndLastIndex.json', $configuration);

        foreach (
            [
                [],
                [[], 'a', []],
                [[[], 'b', []], 'a', [[], 'c', [[], 'd', []]]],
            ] as $tree
        ) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['x', 'a', []]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #0
                * Invalid type for 'tuple item #0 of array tree': requires 'array', got 'string'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => [[[], 1, []], 'a', []]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #0
                * Invalid tuple item in array 'tuple item #0 of array tree':
                  - invalid tuple #1
                    * Invalid type for 'tuple item #1 of array tuple item #0 of array tree': requires 'string', got 'integer'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => [[], 'a', [[], 'c', 5]]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #2
                * Invalid tuple item in array 'tuple item #2 of array tree':
                  - invalid tuple #2
                    * Invalid type for 'tuple item #2 of array tuple item #2 of array tree': requires 'array', got 'integer'
            MSG,
        );
    }

    /**
     * Two definitions reference each other: the cycle runs over two tuples.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testMutuallyRecursiveTupleArrays(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('MutuallyRecursiveTupleArrays.json', $configuration);

        foreach ([[], ['a'], ['a', [1]], ['a', [1, ['b', [2, ['c']]]]]] as $chain) {
            $object = new $className(['chain' => $chain]);
            $this->assertSame($chain, $object->getChain());
        }

        // the first level of the chain requires a string at index 0
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['chain' => [1, [1]]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'chain':
              - invalid tuple #0
                * Invalid type for 'tuple item #0 of array chain': requires 'string', got 'integer'
            MSG,
        );

        // the second level of the chain requires an integer at index 0
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['chain' => ['a', ['x']]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'chain':
              - invalid tuple #1
                * Invalid tuple item in array 'tuple item #1 of array chain':
                  - invalid tuple #0
                    * Invalid type for 'tuple item #0 of array tuple item #1 of array chain': requires 'int', got 'string'
            MSG,
        );

        // the third level requires a string again, the fourth level an integer
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['chain' => ['a', [1, ['b', ['x']]]]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'chain':
              - invalid tuple #1
                * Invalid tuple item in array 'tuple item #1 of array chain':
                  - invalid tuple #1
                    * Invalid tuple item in array 'tuple item #1 of array tuple item #1 of array chain':
                      - invalid tuple #1
                        * Invalid tuple item in array 'tuple item #1 of array tuple item #1 of array tuple item #1 of array chain':
                          - invalid tuple #0
                            * Invalid type for 'tuple item #0 of array tuple item #1 of array chain': requires 'int', got 'string'
            MSG,
        );
    }

    /**
     * The recursive tuple forbids additional items: the limit applies on every level.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testTupleArrayWhichReferencesItselfWithDisabledAdditionalItems(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('RecursiveTupleArrayNoAdditionalItems.json', $configuration);

        foreach ([[], ['a'], ['a', ['b', ['c']]]] as $tree) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b'], 'extra']],
            $this->getExpectedExceptionClass($configuration, AdditionalTupleItemsException::class),
            "Tuple array 'tree' contains not allowed additional items: expected 2 items, got 3",
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b', ['c'], 'extra']]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #1
                * Tuple array 'tuple item #1 of array tree' contains not allowed additional items: expected 2 items, got 3
            MSG,
        );
    }

    /**
     * The recursive tuple validates additional items by a schema (which doesn't reference the array): the schema applies
     * on every level.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testTupleArrayWhichReferencesItselfWithAdditionalItemsSchema(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('RecursiveTupleArrayAdditionalItemsSchema.json', $configuration);

        foreach ([[], ['a'], ['a', ['b', ['c'], 1, 2], 3]] as $tree) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b'], 'x']],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            <<<'MSG'
            Tuple array 'tree' contains invalid additional items
              - invalid additional item '2'
                * Invalid type for 'additional item': requires 'int', got 'string'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b', ['c'], 'x']]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #1
                * Tuple array 'tuple item #1 of array tree' contains invalid additional items
                  - invalid additional item '2'
                    * Invalid type for 'additional item': requires 'int', got 'string'
            MSG,
        );
    }

    /**
     * The recursion runs over the branches of compositions at tuple indices (allOf at index 1, anyOf at index 2).
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testTupleArrayWhichReferencesItselfThroughCompositionBranches(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('RecursiveTupleArrayThroughComposition.json', $configuration);

        foreach (
            [
                [],
                ['a'],
                ['a', ['b']],
                ['a', ['b'], 5],
                ['a', ['b', ['c'], 1], ['d', ['e'], ['f']]],
            ] as $tree
        ) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b', [1]], 5]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #1
                * Invalid value for 'tuple item #1 of array tree' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid tuple item in array 'tuple item #1 of array tree':
                      - invalid tuple #1
                        * Invalid value for 'tuple item #1 of array tuple item #1 of array tree' declined by composition constraint
                          Requires to match all composition elements but matched 0 elements
                          - Composition element #1: Failed
                            * Invalid tuple item in array 'tuple item #1 of array tuple item #1 of array tree':
                              - invalid tuple #0
                                * Invalid type for 'tuple item #0 of array tuple item #1 of array tree': requires 'string', got 'integer'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b'], ['c', [2]]]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #2
                * Invalid value for 'tuple item #2 of array tree' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Invalid tuple item in array 'tuple item #2 of array tree':
                      - invalid tuple #1
                        * Invalid value for 'tuple item #1 of array tuple item #2 of array tree' declined by composition constraint
                          Requires to match all composition elements but matched 0 elements
                          - Composition element #1: Failed
                            * Invalid tuple item in array 'tuple item #1 of array tuple item #2 of array tree':
                              - invalid tuple #0
                                * Invalid type for 'tuple item #0 of array tuple item #2 of array tree': requires 'string', got 'integer'
                  - Composition element #2: Failed
                    * Invalid type for 'tuple item #2 of array tree': requires 'int', got 'array'
            MSG,
        );
    }

    /**
     * The items not covered by the tuple are unevaluated and rejected on every level of the recursion.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testTupleArrayWhichReferencesItselfWithDisabledUnevaluatedItems(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('RecursiveTupleArrayUnevaluatedItems.json', $configuration);

        foreach ([[], ['a'], ['a', ['b', ['c']]]] as $tree) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b'], 'extra']],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tree' contains not allowed unevaluated items [#2]",
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b', ['c'], 'extra']]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #1
                * Provided JSON for 'tuple item #1 of array tree' contains not allowed unevaluated items [#2]
            MSG,
        );
    }

    /**
     * Properties which reference the same tuple array definition validate with the same tuple. The error of each
     * property names the property which was validated, not the property which happened to be generated first, the
     * same applies to the errors of the items.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testPropertiesReferencingTheSameTupleArrayDefinitionReportTheirOwnName(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('SharedTupleArrayDefinition.json', $configuration);

        $object = new $className(['first' => ['a', 1], 'second' => ['b', 2]]);
        $this->assertSame(['a', 1], $object->getFirst());
        $this->assertSame(['b', 2], $object->getSecond());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['first' => [1, 1]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'first':
              - invalid tuple #0
                * Invalid type for 'tuple item #0 of array first': requires 'string', got 'integer'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['second' => [1, 1]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'second':
              - invalid tuple #0
                * Invalid type for 'tuple item #0 of array second': requires 'string', got 'integer'
            MSG,
        );
    }

    /**
     * The errors of a tuple which is nested directly in a tuple are reported once, at the position of the nested
     * tuple. The validation of the nested tuple must not share its list of invalid tuples with the outer tuple: errors
     * of the nested tuple would otherwise show up a second time as errors of an index of the outer tuple.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testErrorsOfATupleNestedInATupleAreReportedOnceAtTheirOwnLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('NestedTupleArray.json', $configuration);
        $expectedException = $this->getExpectedExceptionClass($configuration, InvalidTupleException::class);

        $object = new $className(['pair' => [['a', 1], 'b']]);
        $this->assertSame([['a', 1], 'b'], $object->getPair());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['pair' => [['a', 'x'], 'b']],
            $expectedException,
            <<<'MSG'
            Invalid tuple item in array 'pair':
              - invalid tuple #0
                * Invalid tuple item in array 'tuple item #0 of array pair':
                  - invalid tuple #1
                    * Invalid type for 'tuple item #1 of array tuple item #0 of array pair': requires 'int', got 'string'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['pair' => [[1, 'x'], 5]],
            $expectedException,
            <<<'MSG'
            Invalid tuple item in array 'pair':
              - invalid tuple #0
                * Invalid tuple item in array 'tuple item #0 of array pair':
                  - invalid tuple #0
                    * Invalid type for 'tuple item #0 of array tuple item #0 of array pair': requires 'string', got 'integer'
                  - invalid tuple #1
                    * Invalid type for 'tuple item #1 of array tuple item #0 of array pair': requires 'int', got 'string'
              - invalid tuple #1
                * Invalid type for 'tuple item #1 of array pair': requires 'string', got 'integer'
            MSG,
        );
    }

    /**
     * An array which is shorter than its tuple ends the validation of the tuple early. Collecting the errors of the
     * indices must not leave the model with the registry of the last validated index: errors collected before (by a
     * property processed earlier) would be lost, errors of the tuple itself would be reported twice.
     */
    public function testErrorsAroundAShorterThanTupleArrayAreNeitherLostNorDuplicatedWhenCollectingErrors(): void
    {
        $className = $this->generateClassFromFile(
            'ShortTupleArrayWithSiblingProperty.json',
            new GeneratorConfiguration(),
        );

        foreach ([[], ['a'], ['a', 'b']] as $pair) {
            $object = new $className(['number' => 1, 'pair' => $pair]);
            $this->assertSame($pair, $object->getPair());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['number' => 'x', 'pair' => ['a']],
            ErrorRegistryException::class,
            "Invalid type for 'number': requires 'int', got 'string'",
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['number' => 1, 'pair' => [2]],
            ErrorRegistryException::class,
            <<<'MSG'
            Invalid tuple item in array 'pair':
              - invalid tuple #0
                * Invalid type for 'tuple item #0 of array pair': requires 'string', got 'integer'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['number' => 'x', 'pair' => [2]],
            ErrorRegistryException::class,
            <<<'MSG'
            Invalid type for 'number': requires 'int', got 'string'
            Invalid tuple item in array 'pair':
              - invalid tuple #0
                * Invalid type for 'tuple item #0 of array pair': requires 'string', got 'integer'
            MSG,
        );
    }

    /**
     * A transforming filter (here `dateTime`) declared on one tuple index persists the
     * transformed value and accepts an already-transformed value passed directly for that
     * index — TransformingFilterOutputTypePostProcessor recurses into
     * ArrayTupleValidator::getTupleProperties() to widen the affected index's TypeCheckValidator
     * without touching the other, unfiltered index.
     *
     * Serialization applies the filter's outputFormat only to the tuple index that declares it
     * (index 0); the plain second index passes through unchanged — proving the per-index
     * serializer doesn't over-apply the filter to indices that never had one.
     */
    public function testTransformingFilterOnTupleIndexPersistsAndAcceptsAlreadyTransformedValue(): void
    {
        $className = $this->generateClassFromFile(
            'TupleArrayWithTransformingFilter.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $accepted = new $className(['tags' => ['2020-10-10', 'plain']]);
        $this->assertEquals([new DateTime('2020-10-10'), 'plain'], $accepted->getTags());
        // The raw input view stays untransformed — only the property's own storage is affected.
        $this->assertSame(['2020-10-10', 'plain'], $accepted->meta()->rawInput()['tags']);

        $this->assertSame(['tags' => ['20201010', 'plain']], $accepted->toArray());
        $decoded = json_decode($accepted->toJSON(), true);
        $this->assertSame(['tags' => ['20201010', 'plain']], $decoded);

        $alreadyTransformed = new $className(['tags' => [new DateTime('2020-10-10'), 'plain']]);
        $this->assertEquals([new DateTime('2020-10-10'), 'plain'], $alreadyTransformed->getTags());
        $this->assertEquals(
            [new DateTime('2020-10-10'), 'plain'],
            $alreadyTransformed->meta()->rawInput()['tags'],
        );

        // The setter must exercise the same validator chain as construction.
        $accepted->setTags(['2020-01-01', 'plain']);
        $this->assertEquals([new DateTime('2020-01-01'), 'plain'], $accepted->getTags());

        $accepted->setTags([new DateTime('2020-02-02'), 'plain']);
        $this->assertEquals([new DateTime('2020-02-02'), 'plain'], $accepted->getTags());
    }

    /**
     * A boolean schema is a valid entry of a tuple-form `items` list: `true` accepts every value at the index (also
     * null), `false` rejects every value at the index. An array which is shorter than the index has no value there.
     * The exception of a `false` index points into the schema at the index, the setter validates the boolean schemas
     * as well.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testBooleanSchemasInTupleItemsAtEveryPosition(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('BooleanSchemasInTuple.json', $configuration->setImmutable(false));
        $expectedException = $this->getExpectedExceptionClass($configuration, InvalidTupleException::class);

        foreach (
            [
                'firstTrue' => [[null, 'a', 1], [['x' => 1], 'a', 1], [1.5, 'a'], [true], []],
                'middleTrue' => [['a', null, 1], ['a', [1, 2], 1], ['a', 'b'], ['a']],
                'lastTrue' => [['a', 1, null], ['a', 1, ['x' => 1]], ['a', 1, 1.5], ['a', 1]],
                'firstFalse' => [[], [], []],
                'middleFalse' => [['a'], ['a'], ['a']],
                'lastFalse' => [['a', 1], ['a'], []],
            ] as $property => $validValues
        ) {
            foreach ($validValues as $validValue) {
                $object = new $className([$property => $validValue]);
                $this->assertSame($validValue, $object->{'get' . ucfirst($property)}());
            }
        }

        // the indices next to a `true` index keep being validated
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['firstTrue' => [true, 1, 1]],
            $expectedException,
            <<<'MSG'
            Invalid tuple item in array 'firstTrue':
              - invalid tuple #1
                * Invalid type for 'tuple item #1 of array firstTrue': requires 'string', got 'integer'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['middleTrue' => ['a', true, 'x']],
            $expectedException,
            <<<'MSG'
            Invalid tuple item in array 'middleTrue':
              - invalid tuple #2
                * Invalid type for 'tuple item #2 of array middleTrue': requires 'int', got 'string'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['lastTrue' => [1, 1, 'whatever']],
            $expectedException,
            <<<'MSG'
            Invalid tuple item in array 'lastTrue':
              - invalid tuple #0
                * Invalid type for 'tuple item #0 of array lastTrue': requires 'string', got 'integer'
            MSG,
        );

        // every value at a `false` index is rejected, also null
        foreach (['x', 1, null, ['x' => 1], false] as $deniedValue) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['firstFalse' => [$deniedValue]],
                $expectedException,
                <<<'MSG'
                Invalid tuple item in array 'firstFalse':
                  - invalid tuple #0
                    * Value for 'tuple item #0 of array firstFalse' is not allowed
                MSG,
            );
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['middleFalse' => ['a', null, 1]],
            $expectedException,
            <<<'MSG'
            Invalid tuple item in array 'middleFalse':
              - invalid tuple #1
                * Value for 'tuple item #1 of array middleFalse' is not allowed
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['lastFalse' => ['a', 1, 'x']],
            $expectedException,
            <<<'MSG'
            Invalid tuple item in array 'lastFalse':
              - invalid tuple #2
                * Value for 'tuple item #2 of array lastFalse' is not allowed
            MSG,
        );

        // the violations of all indices are reported
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['firstFalse' => ['x', 5]],
            $expectedException,
            <<<'MSG'
            Invalid tuple item in array 'firstFalse':
              - invalid tuple #0
                * Value for 'tuple item #0 of array firstFalse' is not allowed
              - invalid tuple #1
                * Invalid type for 'tuple item #1 of array firstFalse': requires 'string', got 'integer'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['lastFalse' => [1, 'a', 'x']],
            $expectedException,
            <<<'MSG'
            Invalid tuple item in array 'lastFalse':
              - invalid tuple #0
                * Invalid type for 'tuple item #0 of array lastFalse': requires 'string', got 'integer'
              - invalid tuple #1
                * Invalid type for 'tuple item #1 of array lastFalse': requires 'int', got 'string'
              - invalid tuple #2
                * Value for 'tuple item #2 of array lastFalse' is not allowed
            MSG,
        );

        // The pointers of the direct exception (a collected error is wrapped into the error registry)
        if (!$configuration->collectErrors()) {
            $exception = $this->catchException(static fn() => new $className(['middleFalse' => ['a', 1, 2]]));

            $this->assertInstanceOf(InvalidTupleException::class, $exception);
            $this->assertSame('/properties/middleFalse/items', $exception->getJsonPointer()->pointer);
            $this->assertSame(['tuple item #1 of array middleFalse'], array_map(
                static fn(Throwable $tupleException): string => $tupleException->getPropertyName(),
                $exception->getInvalidTuples()[1],
            ));
            $this->assertSame(
                '/properties/middleFalse/items/1',
                $exception->getInvalidTuples()[1][0]->getJsonPointer()->pointer,
            );
        }

        // The setter
        $object = new $className(['middleTrue' => ['a', 1, 2], 'middleFalse' => ['a']]);

        $object->setMiddleTrue(['b', null, 3]);
        $this->assertSame(['b', null, 3], $object->getMiddleTrue());

        $object->setMiddleFalse(['b']);
        $this->assertSame(['b'], $object->getMiddleFalse());

        $exception = $this->catchException(static fn() => $object->setMiddleFalse(['b', 1]));

        $this->assertInstanceOf($expectedException, $exception);
        $this->assertSame(
            <<<'MSG'
            Invalid tuple item in array 'middleFalse':
              - invalid tuple #1
                * Value for 'tuple item #1 of array middleFalse' is not allowed
            MSG,
            $exception->getMessage(),
        );
        $this->assertSame(['b'], $object->getMiddleFalse());

        $exception = $this->catchException(static fn() => $object->setMiddleTrue(['b', true, 'x']));

        $this->assertInstanceOf($expectedException, $exception);
        $this->assertSame(
            <<<'MSG'
            Invalid tuple item in array 'middleTrue':
              - invalid tuple #2
                * Invalid type for 'tuple item #2 of array middleTrue': requires 'int', got 'string'
            MSG,
            $exception->getMessage(),
        );
        $this->assertSame(['b', null, 3], $object->getMiddleTrue());
    }

    /**
     * The index of a boolean schema belongs to the tuple: the items it covers are evaluated, whether the value is
     * accepted or not.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testBooleanSchemasInTupleItemsAreEvaluatedItems(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('BooleanSchemaTupleWithUnevaluatedItems.json', $configuration);

        $object = new $className(['anything' => [['x' => 1], 'a'], 'nothing' => []]);
        $this->assertSame([['x' => 1], 'a'], $object->getAnything());
        $this->assertSame([], $object->getNothing());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['anything' => [1, 'a', 'extra']],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'anything' contains not allowed unevaluated items [#2]",
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['nothing' => [1]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'nothing':
              - invalid tuple #0
                * Value for 'tuple item #0 of array nothing' is not allowed
            MSG,
        );
    }

    #[DataProvider('validationMethodDataProvider')]
    public function testBooleanSchemasInTupleItemsOfACompositionBranch(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('BooleanSchemaTupleInComposition.json', $configuration);

        foreach ([[], 'text'] as $validValue) {
            $object = new $className(['branch' => $validValue]);
            $this->assertSame($validValue, $object->getBranch());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['branch' => [1]],
            $this->getExpectedExceptionClass($configuration, AnyOfException::class),
            <<<'MSG'
            Invalid value for 'branch' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Invalid tuple item in array 'branch':
                  - invalid tuple #0
                    * Value for 'tuple item #0 of array branch' is not allowed
              - Composition element #2: Failed
                * Invalid type for 'branch': requires 'string', got 'array'
            MSG,
        );
    }

    /**
     * The index of a boolean schema doesn't take part in the serialization of the tuple, the filter of the other index
     * serializes the value as usual.
     */
    public function testBooleanSchemaInTupleItemsWithTransformingFilterOnTheNextIndex(): void
    {
        $className = $this->generateClassFromFile(
            'BooleanSchemaTupleWithFilter.json',
            (new GeneratorConfiguration())->setSerialization(true),
        );

        $object = new $className(['tags' => [['x' => 1], '2020-10-10']]);

        $this->assertEquals([['x' => 1], new DateTime('2020-10-10')], $object->getTags());
        $this->assertSame(['tags' => [['x' => 1], '20201010']], $object->toArray());
    }

    /**
     * With implicit null the validators run for a property which isn't provided or provided as null: the additional
     * items must only be validated for an array, like the other validators of the tuple.
     */
    #[DataProvider('validationMethodWithImplicitNullDataProvider')]
    public function testSchemaAdditionalItemsOfAnOptionalPropertyAreOnlyValidatedForAnArray(
        GeneratorConfiguration $configuration,
        bool $implicitNull,
    ): void {
        $className = $this->generateClassFromFile(
            'TupleArraySchemaAdditionalItems.json',
            $configuration,
            implicitNull: $implicitNull,
        );

        $this->assertNull((new $className([]))->getProperty());

        if ($implicitNull) {
            $this->assertNull((new $className(['property' => null]))->getProperty());
        } else {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['property' => null],
                $this->getExpectedExceptionClass($configuration, InvalidTypeException::class),
                "Invalid type for 'property': requires 'array', got 'NULL'",
            );
        }

        $object = new $className(['property' => [1, 'a', 'b']]);
        $this->assertSame([1, 'a', 'b'], $object->getProperty());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['property' => [1, 'a', 2]],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            <<<'MSG'
            Tuple array 'property' contains invalid additional items
              - invalid additional item '2'
                * Invalid type for 'additional item': requires 'string', got 'integer'
            MSG,
        );
    }

    /**
     * An untyped property accepts every value: the additional items apply to an array only. The check of the
     * additional items must not fail for null and for other types than an array.
     */
    #[DataProvider('validationMethodWithImplicitNullDataProvider')]
    public function testSchemaAdditionalItemsOfAnUntypedPropertyAreOnlyValidatedForAnArray(
        GeneratorConfiguration $configuration,
        bool $implicitNull,
    ): void {
        $className = $this->generateClassFromFile(
            'UntypedSchemaAdditionalItems.json',
            $configuration,
            implicitNull: $implicitNull,
        );

        $inputs = [[], ['slot' => null], ['slot' => 'abc'], ['slot' => 12], ['slot' => ['a']], ['slot' => ['a', 1, 2]]];

        foreach ($inputs as $input) {
            $object = new $className($input);
            $this->assertSame($input['slot'] ?? null, $object->getSlot());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['slot' => ['a', 1, 'b']],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            <<<'MSG'
            Tuple array 'slot' contains invalid additional items
              - invalid additional item '2'
                * Invalid type for 'additional item': requires 'int', got 'string'
            MSG,
        );
    }

    public static function validationMethodWithImplicitNullDataProvider(): array
    {
        return self::combineDataProvider(self::validationMethodDataProvider(), self::implicitNullDataProvider());
    }

    /**
     * The additional items of an array are all items behind the tuple. The pattern properties of the object which
     * declares the array describe the keys of the object and have nothing to do with the indices of the array.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testSchemaAdditionalItemsAreNotFilteredByThePatternPropertiesOfTheObject(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'TupleArraySchemaAdditionalItemsWithPatternProperties.json',
            $configuration,
        );

        $input = ['property' => ['a', 1, 2], 'x_other' => 'text'];
        $this->assertSame($input, (new $className($input))->meta()->rawInput());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['property' => ['a', 1, 'bad'], 'x_other' => 'text'],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            <<<'MSG'
            Tuple array 'property' contains invalid additional items
              - invalid additional item '2'
                * Invalid type for 'additional item': requires 'int', got 'string'
            MSG,
        );
    }

    /**
     * An array with tuple items at a tuple index of another tuple array must not reset the errors the outer tuple
     * collected so far: the set up of the inner tuple validator assigned a variable which the outer tuple validator
     * captured by reference, so an invalid tuple item before the inner array was accepted.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testTupleArrayAtATupleIndexKeepsTheErrorsOfTheOuterTuple(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('TupleAtATupleIndex.json', $configuration);

        $object = new $className(['pair' => [3, [1]]]);
        $this->assertSame([3, [1]], $object->getPair());

        // Index 0 has to be an integer
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['pair' => ['not an integer', [1]]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'pair':
              - invalid tuple #0
                * Invalid type for 'tuple item #0 of array pair': requires 'int', got 'string'
            MSG,
        );
    }

    /**
     * Draft 2020-12 has no tuple form: its meta-schema requires `items` to be a schema. Generating the meaning of
     * Draft 2019-09 was rejected (a schema the meta-schema of 2020-12 calls invalid would generate silently),
     * ignoring the tuple as well (a tuple would silently validate nothing). An `additionalItems` next to the tuple
     * doesn't change that, the tuple is rejected before the keyword is looked at.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('tupleFormInDraft2020DataProvider')]
    public function testTupleFormIsRejectedInDraft2020(string $file): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^The tuple form of 'items' of property 'property' in file .*\.json doesn't exist in Draft 2020-12: use "
                . "'prefixItems' for the tuple or declare Draft 2019-09 or earlier in '\\\$schema' at line \d+, "
                . 'column \d+$/',
        );

        $this->generateClassFromFile($file);
    }

    public static function tupleFormInDraft2020DataProvider(): array
    {
        return [
            'tuple' => ['TupleArray.json'],
            'tuple with additionalItems' => ['TupleArraySchemaAdditionalItems.json'],
        ];
    }

    /**
     * `additionalItems` doesn't exist in Draft 2020-12, the spec ignores an unknown keyword. Rejecting the keyword
     * was rejected: the meta-schema of 2020-12 allows unknown keywords, the schema is valid. Ignoring it silently was
     * rejected as well: a schema migrated from Draft 2019-09 which closes its `prefixItems` tuple with
     * `additionalItems: false` would leave the tuple open without notice. The keyword is ignored with a warning.
     *
     * Ignored means it validates nothing (next to a tuple, next to an items schema, alone) and evaluates nothing: an
     * item behind the tuple stays unevaluated for unevaluatedItems also with `additionalItems: true`. The `prefixItems`
     * and `items` next to it keep validating.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    public function testAdditionalItemsIsIgnoredWithAWarningInDraft2020(): void
    {
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFile(
            'IgnoredAdditionalItems.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setLogger($recordingLogger),
        );

        $warningContexts = array_column(
            array_filter(
                $recordingLogger->getEntries(),
                static fn(array $entry): bool => $entry['level'] === 'warning' && $entry['message'] ===
                    "Property '{property}' at '{pointer}' in file {file} declares 'additionalItems', which doesn't "
                    . "exist in Draft 2020-12 and is ignored: use 'items' for the items behind a 'prefixItems' tuple "
                    . "or declare Draft 2019-09 or earlier in '\$schema'",
            ),
            'context',
        );

        $this->assertSame(
            ['besidePrefixItems', 'besideItemsSchema', 'withoutItems', 'besideUnevaluatedItemsFalse'],
            array_column($warningContexts, 'property'),
        );
        $this->assertSame(
            [
                '/properties/besidePrefixItems',
                '/properties/besideItemsSchema',
                '/properties/withoutItems',
                '/properties/besideUnevaluatedItemsFalse',
            ],
            array_column($warningContexts, 'pointer'),
        );

        foreach ($warningContexts as $warningContext) {
            $this->assertSchemaFileOfThisTest($warningContext['file']);
        }

        $object = new $className([
            'besidePrefixItems' => [1, 'a', 'b'],
            'besideItemsSchema' => ['a', 'b'],
            'withoutItems' => [1, 2],
            'besideUnevaluatedItemsFalse' => [1],
        ]);

        $this->assertSame([1, 'a', 'b'], $object->getBesidePrefixItems());
        $this->assertSame(['a', 'b'], $object->getBesideItemsSchema());
        $this->assertSame([1, 2], $object->getWithoutItems());
        $this->assertSame([1], $object->getBesideUnevaluatedItemsFalse());

        // The tuple and the items schema next to the ignored keyword keep validating
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['besidePrefixItems' => ['a']],
            InvalidTupleException::class,
            <<<'MSG'
            Invalid tuple item in array 'besidePrefixItems':
              - invalid tuple #0
                * Invalid type for 'tuple item #0 of array besidePrefixItems': requires 'int', got 'string'
            MSG,
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['besideItemsSchema' => ['a', 1]],
            InvalidItemException::class,
            <<<'MSG'
            Invalid items in array 'besideItemsSchema':
              - invalid item #1
                * Invalid type for 'besideItemsSchema': requires 'string', got 'integer'
            MSG,
        );

        $this->expectException(UnevaluatedItemsException::class);
        $this->expectExceptionMessage(
            "Provided JSON for 'besideUnevaluatedItemsFalse' contains not allowed unevaluated items [#1]",
        );

        new $className(['besideUnevaluatedItemsFalse' => [1, 'a']]);
    }

    /**
     * An empty items schema (`{}`) decodes to the same empty PHP array as an empty tuple (`[]`): it must not be
     * rejected as the tuple form, it accepts every item.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    public function testEmptyItemsSchemaIsNoTupleInDraft2020(): void
    {
        $className = $this->generateClassFromFile('EmptyItemsSchema.json');

        $this->assertSame([1, 'a', null], (new $className(['property' => [1, 'a', null]]))->getProperty());
    }
}
