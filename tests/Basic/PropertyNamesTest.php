<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\Object\InvalidPropertyNamesException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPUnit\Framework\Attributes\DataProvider;

#[ApplicableDrafts]
class PropertyNamesTest extends AbstractPHPModelGeneratorTestCase
{
    #[DataProvider('validationMethodDataProvider')]
    public function testEmptyPropertyNamesAcceptsAllProperties(GeneratorConfiguration $generatorConfiguration): void
    {
        $className = $this->generateClassFromFileTemplate('PropertyNames.json', ['{}'], $generatorConfiguration);

        $object = new $className([
            'myProperty1' => 1,
            '1278371' => 2,
            '__strange - NAMES ()' => 3,
            '#' => 4,
        ]);

        $this->assertSame(1, $object->meta()->rawInput()['myProperty1']);
        $this->assertSame(2, $object->meta()->rawInput()['1278371']);
        $this->assertSame(3, $object->meta()->rawInput()['__strange - NAMES ()']);
        $this->assertSame(4, $object->meta()->rawInput()['#']);
    }

    #[DataProvider('validPropertyNamesDataProvider')]
    public function testValidPropertyNames(
        GeneratorConfiguration $generatorConfiguration,
        string $propertyNames,
        array $properties,
    ): void {
        $className = $this->generateClassFromFileTemplate(
            'PropertyNames.json',
            [$propertyNames],
            $generatorConfiguration,
            false,
        );

        $object = new $className($properties);

        foreach ($properties as $propertyName => $value) {
            $this->assertSame($value, $object->meta()->rawInput()[$propertyName]);
        }
    }

    public static function validPropertyNamesDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'length limitations' => [
                    '{"minLength": 3, "maxLength": 5}',
                    [
                        '123' => 123,
                        '12345' => 12345,
                        'abc' => 1,
                        'ABCDE' => 2,
                        '__+__' => 3,
                    ]
                ],
                'pattern matching' => [
                    '{"pattern": "^test[0-9]+$"}',
                    [
                        'test1' => 1,
                        'test1298398717931793179317937197931' => 2,
                    ],
                ],
                'const' => [
                    '{"const": "test"}',
                    [
                        'test' => 1,
                    ],
                ],
            ],
        );
    }

    #[DataProvider('invalidPropertyNamesDataProvider')]
    #[DataProvider('invalidCombinedPropertyNamesDataProvider')]
    public function testInvalidPropertyNamesThrowsAnException(
        GeneratorConfiguration $generatorConfiguration,
        string $propertyNames,
        array $properties,
        string $exceptionMessage,
    ): void {
        $className = $this->generateClassFromFileTemplate(
            'PropertyNames.json',
            [$propertyNames],
            $generatorConfiguration,
            false,
        );

        $exception = $this->catchException(static fn() => new $className($properties));

        $this->assertSame("Provided JSON for '$className' $exceptionMessage", $exception?->getMessage());

        // collectErrors(true) wraps the property names exception in an ErrorRegistryException.
        $innerException = $exception instanceof ErrorRegistryException
            ? $exception->getErrors()[0]
            : $exception;

        $this->assertInstanceOf(InvalidPropertyNamesException::class, $innerException);
        $this->assertSame('/propertyNames', $innerException->getJsonPointer()->pointer);
    }

    public function testPropertyNamesTrueAcceptsAllProperties(): void
    {
        $className = $this->generateClassFromFileTemplate('PropertyNames.json', ['true'], escape: false);

        $object = new $className(['myProperty1' => 1, '#' => 2]);

        $this->assertSame(['myProperty1' => 1, '#' => 2], $object->meta()->rawInput());
    }

    #[DataProvider('validationMethodDataProvider')]
    public function testPropertyNamesFalseAcceptsOnlyAnObjectWithoutProperties(
        GeneratorConfiguration $generatorConfiguration,
    ): void {
        $className = $this->generateClassFromFileTemplate(
            'PropertyNames.json',
            ['false'],
            $generatorConfiguration,
            false,
        );

        $object = new $className([]);
        $this->assertSame([], $object->meta()->rawInput());

        $exception = $this->catchException(static fn() => new $className(['myProperty1' => 1]));

        $this->assertSame(
            <<<ERROR
            Provided JSON for '$className' contains properties with invalid names
              - invalid property 'myProperty1'
                * Value for 'property name' is not allowed
            ERROR,
            $exception?->getMessage(),
        );
    }

    public static function invalidPropertyNamesDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'length limitation violation' => [
                    '{"minLength": 3, "maxLength": 5}',
                    [
                        '12' => 123,
                        '123456' => 12345,
                        'abc' => 1,
                    ],
                    <<<ERROR
                    contains properties with invalid names
                      - invalid property '12'
                        * Value for 'property name' must not be shorter than 3
                      - invalid property '123456'
                        * Value for 'property name' must not be longer than 5
                    ERROR,
                ],
                'pattern violation' => [
                    '{"pattern": "^test[0-9]+$"}',
                    [
                        '12test12' => 123,
                        'test' => 12345,
                        'test12' => 1,
                        'test12w12' => 1,
                    ],
                    <<<ERROR
                    contains properties with invalid names
                      - invalid property '12test12'
                        * Value for 'property name' does not match pattern '^test[0-9]+$'
                      - invalid property 'test'
                        * Value for 'property name' does not match pattern '^test[0-9]+$'
                      - invalid property 'test12w12'
                        * Value for 'property name' does not match pattern '^test[0-9]+$'
                    ERROR,
                ],
                'const violation' => [
                    '{"const": "test"}',
                    [
                        'test1' => 1,
                        'test' => 2,
                        'bla' => 3,
                    ],
                    <<<ERROR
                    contains properties with invalid names
                      - invalid property 'test1'
                        * Value for 'property name' must be "test", got "test1"
                      - invalid property 'bla'
                        * Value for 'property name' must be "test", got "bla"
                    ERROR,
                ],
            ],
        );
    }

    public static function invalidCombinedPropertyNamesDataProvider(): array
    {
        return [
            'Direct Exception - combined multiple violations' => [
                (new GeneratorConfiguration())->setCollectErrors(false),
                '{"minLength": 6, "maxLength": 8, "pattern": "^test[0-9]+$"}',
                [
                    'test12345a' => 123,
                    'test123' => 2,
                    'test' => 1,
                ],
                <<<ERROR
                contains properties with invalid names
                  - invalid property 'test12345a'
                    * Value for 'property name' does not match pattern '^test[0-9]+$'
                  - invalid property 'test'
                    * Value for 'property name' does not match pattern '^test[0-9]+$'
                ERROR,
            ],
            'Error Collection - combined multiple violations' => [
                new GeneratorConfiguration(),
                '{"minLength": 6, "maxLength": 8, "pattern": "^test[0-9]+$"}',
                [
                    'test12345a' => 123,
                    'test123' => 2,
                    'test' => 1,
                ],
                <<<ERROR
                contains properties with invalid names
                  - invalid property 'test12345a'
                    * Value for 'property name' does not match pattern '^test[0-9]+$'
                    * Value for 'property name' must not be longer than 8
                  - invalid property 'test'
                    * Value for 'property name' does not match pattern '^test[0-9]+$'
                    * Value for 'property name' must not be shorter than 6
                ERROR,
            ],
        ];
    }

    /**
     * A composition as the schema of the property names is rendered into a method which is called for each name. The
     * closure validating the names must provide everything the method requires.
     */
    #[DataProvider('compositionPropertyNamesDataProvider')]
    public function testPropertyNamesWithACompositionValidateTheNames(
        GeneratorConfiguration $generatorConfiguration,
        string $propertyNames,
        array $validProperties,
        array $invalidProperties,
        string $exceptionMessage,
    ): void {
        $className = $this->generateClassFromFileTemplate(
            'PropertyNames.json',
            [$propertyNames],
            $generatorConfiguration,
            false,
        );

        $object = new $className($validProperties);
        $this->assertSame($validProperties, $object->meta()->rawInput());

        try {
            new $className($invalidProperties);
            $this->fail('Expected exception for invalid property names');
        } catch (ErrorRegistryException | InvalidPropertyNamesException $exception) {
            $this->assertMessageMatchesTemplate($exceptionMessage, $exception->getMessage());
        }
    }

    /**
     * A name is always provided, so the schema of the property names validates every name independent of the
     * handling of null values.
     */
    #[DataProvider('implicitNullDataProvider')]
    public function testPropertyNamesWithConstEnumAndNotValidateEveryNameWhateverTheHandlingOfNull(
        bool $implicitNull,
    ): void {
        $schemas = [
            [
                '{"const": "abc"}',
                <<<'ERROR'
                Provided JSON for '%class%' contains properties with invalid names
                  - invalid property 'xyz'
                    * Value for 'property name' must be "abc", got "xyz"
                ERROR,
            ],
            [
                '{"enum": ["abc"]}',
                <<<'ERROR'
                Provided JSON for '%class%' contains properties with invalid names
                  - invalid property 'xyz'
                    * Value for 'property name' must be one of ["abc"], got "xyz"
                ERROR,
            ],
            [
                '{"not": {"pattern": "^x"}}',
                <<<'ERROR'
                Provided JSON for '%class%' contains properties with invalid names
                  - invalid property 'xyz'
                    * Invalid value for 'property name' declined by composition constraint
                      Requires to match none composition element but matched 1 element
                      - Composition element #1: Valid
                ERROR,
            ],
        ];

        foreach ($schemas as [$propertyNames, $exceptionMessage]) {
            $className = $this->generateClassFromFileTemplate(
                'PropertyNames.json',
                [$propertyNames],
                (new GeneratorConfiguration())->setCollectErrors(false),
                false,
                $implicitNull,
            );

            $this->assertSame(['abc' => 1], (new $className(['abc' => 1]))->meta()->rawInput());

            $this->assertInstantiationFailsWithMessage(
                $className,
                ['abc' => 1, 'xyz' => 2],
                InvalidPropertyNamesException::class,
                $exceptionMessage,
            );
        }
    }

    public static function compositionPropertyNamesDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'anyOf' => [
                    '{"anyOf": [{"maxLength": 3}, {"pattern": "^x"}]}',
                    ['abc' => 1, 'xabcd' => 2],
                    ['abc' => 1, 'abcd' => 2],
                    <<<'ERROR'
                    Provided JSON for '%class%' contains properties with invalid names
                      - invalid property 'abcd'
                        * Invalid value for 'property name' declined by composition constraint
                          Requires to match at least one composition element
                          - Composition element #1: Failed
                            * Value for 'property name' must not be longer than 3
                          - Composition element #2: Failed
                            * Value for 'property name' does not match pattern '^x'
                    ERROR,
                ],
                'not' => [
                    '{"not": {"pattern": "^x"}}',
                    ['abc' => 1, 'y' => 2],
                    ['abc' => 1, 'xabcd' => 2],
                    <<<'ERROR'
                    Provided JSON for '%class%' contains properties with invalid names
                      - invalid property 'xabcd'
                        * Invalid value for 'property name' declined by composition constraint
                          Requires to match none composition element but matched 1 element
                          - Composition element #1: Valid
                    ERROR,
                ],
            ],
        );
    }

    public static function collidingPropertyPairProvider(): array
    {
        return [
            // kebab-case and camelCase normalize to the same attribute
            'foo-bar and fooBar' => ['KebabAndCamelCase.json', 'foo-bar', 'fooBar', 'fooBar', 69],
            // underscore_case and camelCase normalize to the same attribute
            'foo_bar and fooBar' => ['UnderscoreAndCamelCase.json', 'foo_bar', 'fooBar', 'fooBar', 69],
            // dot.notation and camelCase normalize to the same attribute
            'foo.bar and fooBar' => ['DotAndCamelCase.json', 'foo.bar', 'fooBar', 'fooBar', 69],
            // leading underscore is stripped by the normalizer
            '_foo and foo' => ['LeadingUnderscoreAndPlain.json', '_foo', 'foo', 'foo', 63],
            // multiple separators still collapse to the same attribute as a single separator
            'foo--bar and foo_bar' => ['MultipleSeparators.json', 'foo--bar', 'foo_bar', 'fooBar', 71],
            // an acronym prefix and the same name in camelCase normalize to the same attribute
            'SHSArtistId and shsArtistId' => [
                'AcronymAndCamelCase.json',
                'SHSArtistId',
                'shsArtistId',
                'shsArtistId',
                78,
            ],
        ];
    }

    /**
     * The schema fixtures are re-encoded as compact, single-line JSON (with an injected "title"
     * key) by the test harness before generation, so every collision is reported on line 1 - the
     * expected column for each fixture was captured from an actual generation run and is asserted
     * exactly rather than via a generic \d+ pattern.
     */
    #[DataProvider('collidingPropertyPairProvider')]
    public function testCollidingPropertyNamesThrowSchemaException(
        string $schemaFile,
        string $firstRawName,
        string $secondRawName,
        string $expectedAttribute,
        int $expectedColumn,
    ): void {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            sprintf(
                "/^Property names '%s' and '%s' both normalize to attribute '%s' in file .+\.json"
                    . ' at line 1, column %d$/',
                preg_quote($firstRawName, '/'),
                preg_quote($secondRawName, '/'),
                preg_quote($expectedAttribute, '/'),
                $expectedColumn,
            ),
        );

        $this->generateClassFromFile($schemaFile);
    }

    /**
     * 'fooBar' and 'foobar' are different attributes, but their accessors getFooBar() and getFoobar() are the same
     * method for PHP (method names are case-insensitive). Without the check the generated class is a fatal error
     * ("Cannot redeclare") when it gets loaded.
     */
    public function testPropertyNamesWithAccessorsDifferingOnlyInCaseThrowSchemaException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property names 'fooBar' and 'foobar' result in the attributes 'fooBar' and 'foobar' whose accessor"
                . " methods only differ in case in file .+\.json at line 1, column 68$/",
        );

        $this->generateClassFromFile('DifferingOnlyInCase.json');
    }

    public function testAllOfCompositionReusingTheSameRawNameDoesNotTriggerCollisionDetection(): void
    {
        // The same raw property name arriving via an allOf branch is a merge, not a new insertion —
        // it must not be treated as a collision.
        $className = $this->generateClassFromFile('AllOfSameProperty.json');
        $object = new $className(['name' => 'Alice']);

        $this->assertSame('Alice', $object->getName());
    }

    public function testNumericPropertyNamesWithDifferentNormalizedFormsDoNotCollide(): void
    {
        // '1st' and '1st-thing' both start with a digit but normalize to different attributes
        // ('1st' vs '1stThing'), so no collision exception must be thrown.
        $className = $this->generateClassFromFile('NumericNamesNoFalsePositive.json');
        $object = new $className(['1st' => 'first', '1st-thing' => 'thing']);

        $this->assertSame('first', $object->get1st());
        $this->assertSame('thing', $object->get1stThing());
    }

    public function testInvalidConstPropertyNamesThrowsAnException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches('/^Invalid const property name in file .+\.json at line 1, column 34$/');

        $this->generateClassFromFileTemplate('PropertyNames.json', ['{"const": false}'], escape: false);
    }

    #[DataProvider('nonStringPropertyNamesTypeDataProvider')]
    public function testNonStringTypeInPropertyNamesThrowsSchemaException(string $type): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Invalid type '$type' for propertyNames schema in file .+\.json at line 1, column 34$/",
        );

        $this->generateClassFromFileTemplate(
            'PropertyNames.json',
            [sprintf('{"type": "%s"}', $type)],
            escape: false,
        );
    }

    public static function nonStringPropertyNamesTypeDataProvider(): array
    {
        return [
            'integer' => ['integer'],
            'number'  => ['number'],
            'boolean' => ['boolean'],
            'array'   => ['array'],
            'object'  => ['object'],
            'null'    => ['null'],
        ];
    }
}
