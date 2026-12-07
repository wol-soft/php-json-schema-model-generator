<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use DateTime;
use PHPModelGenerator\Exception\Arrays\InvalidTupleException;
use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Exception\RenderException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use stdClass;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPUnit\Framework\Attributes\DataProvider;

#[ApplicableDrafts]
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
        $this->expectValidationError(
            $configuration,
            "Tuple array 'property' contains not allowed additional items: expected 3 items, got 4",
        );

        $className = $this->generateClassFromFile('TupleArrayNoAdditionalItems.json', $configuration);

        new $className(['property' => $propertyValue]);
    }

    #[DataProvider('invalidTupleArrayDataProvider')]
    public function testInvalidValuesForTupleArrayThrowsAnException(
        GeneratorConfiguration $configuration,
        array $propertyValue,
        string $message,
    ): void {
        $this->expectValidationError($configuration, $message);

        $className = $this->generateClassFromFile('TupleArray.json', $configuration);

        new $className(['property' => $propertyValue]);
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
        $this->expectValidationError($configuration, $message);

        $className = $this->generateClassFromFile('TupleArrayAdditionalItems.json', $configuration);

        new $className(['property' => $propertyValue]);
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
    ): void {
        $this->expectValidationError($configuration, $message);

        $className = $this->generateClassFromFile('TupleArrayObjectsAsAdditionalItems.json', $configuration);

        new $className(['property' => $propertyValue]);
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
                    sprintf($exception, "Missing required value for 'name'")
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

    #[DataProvider('validRecursiveTupleDataProvider')]
    public function testValidRecursiveTuple(array $input): void
    {
        $className = $this->generateClassFromFile('RecursiveTupleArray.json');

        $object = new $className(['property' => $input]);

        $this->assertSame($input, $object->getProperty());
    }

    public static function validRecursiveTupleDataProvider(): array
    {
        return [
            'string' => [['abc', 'def']],
            'one level nested' => [['abc', ['abc', 'def']]],
            'two level nested' => [['abc', ['abc', ['abc', 'def']]]],
        ];
    }

    #[DataProvider('invalidRecursiveTupleDataProvider')]
    public function testInvalidRecursiveTuple(array $input): void
    {
        $this->expectException(InvalidTupleException::class);

        $className = $this->generateClassFromFile('RecursiveTupleArray.json');

        new $className(['property' => $input]);
    }

    public static function invalidRecursiveTupleDataProvider(): array
    {
        return [
            'invalid first tuple' => [[1, 'def']],
            'invalid second tuple' => [['abc', 1]],
            'one level nested - invalid first tuple' => [[1, ['abc', 'def']]],
            'one level nested - invalid nested first tuple' => [['abc', [1, 'def']]],
            'one level nested - invalid nested second tuple' => [['abc', ['abc', 1]]],
        ];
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
     * A boolean schema is a valid entry of a tuple-form `items` list: `true` accepts every value at its index,
     * `false` rejects every value at its index while the entries at the other indices are still validated.
     */
    public function testBooleanSchemasInTupleItemsAcceptOrRejectEveryValueAtTheirIndex(): void
    {
        $className = $this->generateClassFromFile('TupleWithBooleanSchema.json');

        // `true` at index 0: any value is accepted, the entry at index 1 is still validated
        foreach ([42, 'text', null, ['nested' => true], 1.5] as $acceptedValue) {
            $object = new $className(['tags' => [$acceptedValue, 'tag']]);
            $this->assertSame([$acceptedValue, 'tag'], $object->getTags());
        }

        $this->assertSame([], (new $className(['tags' => []]))->getTags());

        try {
            new $className(['tags' => [42, 13]]);
            $this->fail('Expected the string entry behind the `true` entry to be validated');
        } catch (InvalidTupleException $exception) {
            $this->assertSame(
                <<<ERROR
                Invalid tuple item in array 'tags':
                  - invalid tuple #1
                    * Invalid type for 'tuple item #1 of array tags': requires 'string', got 'integer'
                ERROR,
                $exception->getMessage(),
            );
        }

        // `false` at index 1: the array may hold at most the entry at index 0
        $object = new $className(['blocked' => ['only']]);
        $this->assertSame(['only'], $object->getBlocked());

        $this->assertSame([], (new $className(['blocked' => []]))->getBlocked());

        foreach ([42, 'text', null] as $rejectedValue) {
            try {
                new $className(['blocked' => ['first', $rejectedValue]]);
                $this->fail('Expected a value at the `false` entry to be rejected');
            } catch (InvalidTupleException $exception) {
                $this->assertSame(
                    <<<ERROR
                    Invalid tuple item in array 'blocked':
                      - invalid tuple #1
                        * Value for 'tuple item #1 of array blocked' is not allowed
                    ERROR,
                    $exception->getMessage(),
                );
            }
        }

        // the entry at index 0 of `blocked` is still validated
        try {
            new $className(['blocked' => [42]]);
            $this->fail('Expected the string entry in front of the `false` entry to be validated');
        } catch (InvalidTupleException $exception) {
            $this->assertSame(
                <<<ERROR
                Invalid tuple item in array 'blocked':
                  - invalid tuple #0
                    * Invalid type for 'tuple item #0 of array blocked': requires 'string', got 'integer'
                ERROR,
                $exception->getMessage(),
            );
        }
    }
}
