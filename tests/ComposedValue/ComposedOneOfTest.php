<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use PHPModelGenerator\Exception\ComposedValue\OneOfException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

#[ApplicableDrafts]
class ComposedOneOfTest extends AbstractPHPModelGeneratorTestCase
{
    public function testNullProvidedForEmptyOptionalOneOfIsValid(): void
    {
        $className = $this->generateClassFromFile('EmptyOneOf.json');

        $object = new $className(['property' => null]);
        $this->assertNull($object->getProperty());
        $this->assertSame(['property' => null], $object->meta()->rawInput());
    }

    #[DataProvider('validEmptyOneOfDataProvider')]
    public function testValueProvidedForEmptyOptionalOneOfIsInvalid(string|int|array $propertyValue): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(
            <<<ERROR
            Invalid value for 'property' declined by composition constraint
              Requires to match one composition element but matched 0 elements
            ERROR,
        );

        $className = $this->generateClassFromFile('EmptyOneOf.json');

        new $className(['property' => $propertyValue]);
    }

    public static function validEmptyOneOfDataProvider(): array
    {
        return [
            'empty array' => [[]],
            'string' => ['Hello'],
            'int' => [9],
            'array' => [['name' => 'Hannes', 'age' => 42]],
        ];
    }

    #[DataProvider('implicitNullDataProvider')]
    public function testCompositionTypes(bool $implicitNull): void
    {
        $className = $this->generateClassFromFile(
            'ObjectLevelCompositionTypeCheck.json',
            (new GeneratorConfiguration())->setImmutable(false),
            false,
            $implicitNull,
        );

        // Both properties are exclusive to one branch and the other branch allows additional
        // properties → types are widened to mixed so raw input values can be stored without TypeError.
        $this->assertSame('mixed', $this->getPropertyTypeAnnotation($className, 'age'));
        $this->assertSame('mixed', $this->getPropertyTypeAnnotation($className, 'name'));

        $this->assertSame('mixed', $this->getParameterTypeAnnotation($className, 'setAge'));
        $this->assertSame('mixed', $this->getParameterType($className, 'setAge')->getName());

        $this->assertSame('mixed', $this->getParameterTypeAnnotation($className, 'setName'));
        $this->assertSame('mixed', $this->getParameterType($className, 'setName')->getName());

        $this->assertSame('mixed', $this->getReturnTypeAnnotation($className, 'getAge'));
        $this->assertSame('mixed', $this->getReturnType($className, 'getAge')->getName());

        $this->assertSame('mixed', $this->getReturnTypeAnnotation($className, 'getName'));
        $this->assertSame('mixed', $this->getReturnType($className, 'getName')->getName());
    }

    #[DataProvider('propertyLevelOneOfSchemaFileDataProvider')]
    public function testNotProvidedPropertyLevelOneOfIsValid(string $schema): void
    {
        $className = $this->generateClassFromFile($schema);

        $object = new $className([]);
        $this->assertNull($object->getProperty());
    }

    public static function propertyLevelOneOfSchemaFileDataProvider(): array
    {
        return [
            'Scalar types' => ['OneOfType.json'],
            'Property level composition' => ['ExtendedPropertyDefinition.json'],
            'Object with scalar type' => ['ReferencedObjectSchema.json'],
            'Multiple objects' => ['ReferencedObjectSchema2.json'],
            'Empty one of' => ['EmptyOneOf.json'],
        ];
    }

    #[DataProvider('objectLevelOneOfSchemaFileDataProvider')]
    public function testNotProvidedObjectLevelOneOfThrowsAnException(string $schema, string $expectedPattern): void
    {
        $this->expectException(ValidationException::class);
        // Direct-exception mode lists every composition element in schema order, each rendered
        // as either "Valid" or "Failed" with its underlying reason.
        $this->expectExceptionMessageMatches($expectedPattern);

        $className = $this->generateClassFromFile($schema);

        new $className([]);
    }

    public static function objectLevelOneOfSchemaFileDataProvider(): array
    {
        return [
            'ObjectLevelComposition.json' => [
                'ObjectLevelComposition.json',
                <<<'ERROR'
                /^Invalid value for '(.*?)' declined by composition constraint
                  Requires to match one composition element but matched 2 elements
                  - Composition element #1: Valid
                  - Composition element #2: Valid$/
                ERROR,
            ],
            'ObjectLevelCompositionRequired.json' => [
                'ObjectLevelCompositionRequired.json',
                <<<'ERROR'
                /^Invalid value for '(.*?)' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    \* Missing required value for 'stringProperty'
                  - Composition element #2: Failed
                    \* Missing required value for 'integerProperty'$/
                ERROR,
            ],
        ];
    }

    #[DataProvider('validPropertyTypeDataProvider')]
    #[DataProvider('nullDataProvider')]
    public function testValidProvidedOneOfTypePropertyIsValid(mixed $propertyValue): void
    {
        $className = $this->generateClassFromFile('OneOfType.json');

        $object = new $className(['property' => $propertyValue]);
        $this->assertSame($propertyValue, $object->getProperty());
    }

    #[DataProvider('annotationDataProvider')]
    public function testOneOfTypePropertyHasTypeAnnotation(string $schema, string $annotationPattern): void
    {
        $className = $this->generateClassFromFile($schema);

        $object = new $className([]);
        $this->assertMatchesRegularExpression(
            $annotationPattern,
            $this->getPropertyTypeAnnotation($object, 'property'),
        );
        $this->assertMatchesRegularExpression(
            $annotationPattern,
            $this->getReturnTypeAnnotation($object, 'getProperty'),
        );
    }

    public static function annotationDataProvider(): array
    {
        return [
            'Multiple scalar types' => ['OneOfType.json', '/string\|int\|bool/'],
            'Object with scalar type' => ['ReferencedObjectSchema.json', '/Composed[\w]*\|string/'],
            'Multiple objects' => ['ReferencedObjectSchema2.json', '/Composed[\w]*\|Composed[\w]*/']
        ];
    }

    #[DataProvider('invalidPropertyTypeDataProvider')]
    public function testInvalidProvidedOneOfTypePropertyThrowsAnException(mixed $propertyValue): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Invalid value for 'property' declined by composition constraint");

        $className = $this->generateClassFromFile('OneOfType.json');

        new $className(['property' => $propertyValue]);
    }

    public static function validPropertyTypeDataProvider(): array
    {
        return [
            'empty string' => [''],
            'numeric string' => ['100'],
            'word string' => ['Hello'],
            'negative int' => [-10],
            'zero int' => [0],
            'positive int' => [10],
            'bool' => [true],
        ];
    }

    public static function invalidPropertyTypeDataProvider(): array
    {
        return [
            'float' => [0.92],
            'array' => [[]],
            'object' => [new stdClass()],
        ];
    }


    #[DataProvider('validPropertyTypeDataProvider')]
    public function testValidProvidedRequiredOneOfTypePropertyIsValid(string|int|bool $propertyValue): void
    {
        $className = $this->generateClassFromFile('OneOfTypeRequired.json');

        $object = new $className(['property' => $propertyValue]);
        $this->assertSame($propertyValue, $object->getProperty());
    }

    #[DataProvider('invalidPropertyTypeDataProvider')]
    #[DataProvider('nullDataProvider')]
    public function testInvalidProvidedRequiredOneOfTypePropertyThrowsAnException(mixed $propertyValue): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Invalid value for 'property' declined by composition constraint");

        $className = $this->generateClassFromFile('OneOfTypeRequired.json');

        new $className(['property' => $propertyValue]);
    }

    public static function nullDataProvider(): array
    {
        return ['null' => [null]];
    }

    #[DataProvider('validExtendedPropertyDataProvider')]
    public function testExtendedPropertyDefinitionWithValidValues(int|float|null $propertyValue): void
    {
        $className = $this->generateClassFromFile('ExtendedPropertyDefinition.json');

        $object = new $className(['property' => $propertyValue]);
        // cast expected to float as an int is casted to an float internally for a number property
        $this->assertSame(is_int($propertyValue) ? (float) $propertyValue : $propertyValue, $object->getProperty());
    }

    public static function validExtendedPropertyDataProvider(): array
    {
        return [
            'int 12' => [12],
            'float 12.' => [12.],
            'int 15' => [15],
            'null' => [null],
        ];
    }

    #[DataProvider('invalidExtendedPropertyDataProvider')]
    public function testExtendedPropertyDefinitionWithInvalidValuesThrowsAnException(
        mixed $propertyValue,
        string $exceptionMessage,
        string $expectedPointer,
    ): void {
        $className = $this->generateClassFromFile(
            'ExtendedPropertyDefinition.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        try {
            new $className(['property' => $propertyValue]);
            $this->fail('Expected exception for invalid value');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($exceptionMessage, $exception->getMessage());
            $this->assertSame($expectedPointer, $exception->getJsonPointer()->pointer);
        }
    }

    public static function invalidExtendedPropertyDataProvider(): array
    {
        return [
            'int 10' => [
                10,
                "Invalid value for 'property' declined by composition constraint",
                '/properties/property/oneOf',
            ],
            'int 13' => [
                13,
                "Invalid value for 'property' declined by composition constraint",
                '/properties/property/oneOf',
            ],
            'int 20' => [
                20,
                "Invalid value for 'property' declined by composition constraint",
                '/properties/property/oneOf',
            ],
            'float 10.' => [
                10.,
                "Invalid value for 'property' declined by composition constraint",
                '/properties/property/oneOf',
            ],
            'float 9.9' => [9.9, "Value for 'property' must not be smaller than 10", '/properties/property/minimum'],
            'int 8' => [8, "Value for 'property' must not be smaller than 10", '/properties/property/minimum'],
            'bool' => [true, "Invalid type for 'property'", '/properties/property/type'],
            'array' => [[], "Invalid type for 'property'", '/properties/property/type'],
            'object' => [new stdClass(), "Invalid type for 'property'", '/properties/property/type'],
            'string' => ['', "Invalid type for 'property'", '/properties/property/type'],
        ];
    }

    #[DataProvider('composedPropertyWithReferencedSchemaDataProvider')]
    public function testMatchingComposedPropertyWithReferencedSchemaIsValid(?string $propertyValue): void
    {
        $className = $this->generateClassFromFile('ReferencedObjectSchema.json');

        $object = new $className(['property' => $propertyValue]);
        $this->assertSame($propertyValue, $object->getProperty());
    }

    public static function composedPropertyWithReferencedSchemaDataProvider(): array
    {
        return [
            'null' => [null],
            'string matching required length' => ['Hanne'],
        ];
    }

    #[DataProvider('referencedPersonDataProvider')]
    public function testMatchingObjectPropertyWithReferencedPersonSchemaIsValid(string $schema): void
    {
        $className = $this->generateClassFromFile($schema);

        $object = new $className(['property' => ['name' => 'Ha', 'age' => 42]]);

        $this->assertTrue(is_object($object->getProperty()));
        $this->assertSame('Ha', $object->getProperty()->getName());
        $this->assertSame(42, $object->getProperty()->getAge());
    }

    public static function referencedPersonDataProvider(): array
    {
        return [
            'ReferencedObjectSchema.json' => ['ReferencedObjectSchema.json'],
   //         'ReferencedObjectSchema2.json' => ['ReferencedObjectSchema2.json'],
        ];
    }

    public function testMatchingObjectPropertyWithReferencedPetSchemaIsValid(): void
    {
        $className = $this->generateClassFromFile('ReferencedObjectSchema2.json');

        $object = new $className(['property' => ['race' => 'Horse']]);

        $this->assertTrue(is_object($object->getProperty()));
        $this->assertSame('Horse', $object->getProperty()->getRace());
    }

    #[DataProvider('invalidObjectPropertyWithReferencedPersonSchemaDataProvider')]
    public function testNotMatchingObjectPropertyWithReferencedPersonSchemaThrowsAnException(
        string $schema,
        mixed $propertyValue,
    ): void {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Invalid value for 'property' declined by composition constraint");

        $className = $this->generateClassFromFile($schema);

        new $className(['property' => $propertyValue]);
    }

    public static function invalidObjectPropertyWithReferencedPersonSchemaDataProvider(): array
    {
        return self::combineDataProvider(
            self::referencedPersonDataProvider(),
            [
                'int' => [0],
                'float' => [0.92],
                'bool' => [true],
                'object' => [new stdClass()],
                'empty string' => [''],
                'Too short string' => ['Hann'],
                'empty array' => [[]],
                'Missing property' => [['name' => 'Hannes']],
                'Too many properties' => [['name' => 'Hannes', 'age' => 42, 'alive' => true]],
                'Matching object with invalid type' => [['name' => 'Hannes', 'age' => '42']],
                'Matching object with invalid data' => [['name' => 'H', 'age' => 42]],
            ],
        );
    }

    #[DataProvider('invalidObjectPropertyWithReferencedPetSchemaDataProvider')]
    public function testNotMatchingObjectPropertyWithReferencedPetSchemaThrowsAnException(mixed $propertyValue): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Invalid value for 'property' declined by composition constraint");

        $className = $this->generateClassFromFile('ReferencedObjectSchema2.json');

        new $className(['property' => $propertyValue]);
    }

    public static function invalidObjectPropertyWithReferencedPetSchemaDataProvider(): array
    {
        return [
            'int' => [0],
            'float' => [0.92],
            'bool' => [true],
            'object' => [new stdClass()],
            'string' => ['Horse'],
            'empty array' => [[]],
            'Too many properties' => [['race' => 'Horse', 'alive' => true]],
            'Matching object with invalid type' => [['race' => 123]],
            'Matching object with invalid data' => [['race' => 'H']],
        ];
    }

    #[DataProvider('validComposedObjectDataProvider')]
    public function testMatchingPropertyForComposedOneOfObjectIsValid(
        array $input,
        mixed $stringPropertyValue,
        mixed $intPropertyValue,
    ): void {
        $className = $this->generateClassFromFile('ObjectLevelComposition.json');

        $object = new $className($input);
        $this->assertSame($stringPropertyValue, $object->getStringProperty());
        $this->assertSame($intPropertyValue, $object->getIntegerProperty());
    }

    public static function validComposedObjectDataProvider(): array
    {
        // Raw input values are preserved in both properties regardless of which branch matched.
        // The non-matching branch's property retains the raw input value (no null-truncation).
        return [
            'negative int' => [['integerProperty' => -10, 'stringProperty' => -10], -10, -10],
            'zero int' => [['integerProperty' => 0, 'stringProperty' => 0], 0, 0],
            'positive int' => [['integerProperty' => 10, 'stringProperty' => 10], 10, 10],
            'empty string' => [['integerProperty' => '', 'stringProperty' => ''], '', ''],
            'numeric string' => [['integerProperty' => '100', 'stringProperty' => '100'], '100', '100'],
            'filled string' => [['integerProperty' => 'Hello', 'stringProperty' => 'Hello'], 'Hello', 'Hello'],
            'additional property' => [['integerProperty' => 'A', 'stringProperty' => 'A', 'test' => 1234], 'A', 'A'],
        ];
    }

    /**
     *               Must throw an exception as the given input data is valid against both options
     */
    #[DataProvider('invalidComposedObjectDataProvider')]
    #[DataProvider('validComposedObjectWithRequiredPropertiesDataProvider')]
    public function testNotMatchingPropertyForComposedOneOfObjectThrowsAnException(
        array $input,
        mixed $_stringValue = null,
        mixed $_intValue = null,
    ): void {
        $this->expectException(ValidationException::class);

        $className = $this->generateClassFromFile('ObjectLevelComposition.json');

        new $className($input);
    }

    public static function invalidComposedObjectDataProvider(): array
    {
        return [
            // valid against both options
            'no properties' => [[]],
            'only additional property' => [['test' => 1234]],
            'both invalid types null' => [['integerProperty' => null, 'stringProperty' => null]],
            // valid against no option
            'both invalid types' => [['integerProperty' => '10', 'stringProperty' => 10]],
            'both invalid types float' => [['integerProperty' => 0.4, 'stringProperty' => 0.4]],
            'both invalid types bool' => [['integerProperty' => true, 'stringProperty' => false]],
            'both invalid types object' => [['integerProperty' => new stdClass(), 'stringProperty' => new stdClass()]],
            'both invalid types array' => [['integerProperty' => [], 'stringProperty' => []]],
        ];
    }


    #[DataProvider('validComposedObjectDataProvider')]
    #[DataProvider('validComposedObjectWithRequiredPropertiesDataProvider')]
    public function testMatchingPropertyForComposedOneOfObjectWithRequiredPropertiesIsValid(
        array $input,
        mixed $stringPropertyValue,
        mixed $intPropertyValue,
    ): void {
        $className = $this->generateClassFromFile('ObjectLevelCompositionRequired.json');

        $object = new $className($input);
        $this->assertSame($stringPropertyValue, $object->getStringProperty());
        $this->assertSame($intPropertyValue, $object->getIntegerProperty());
    }

    #[DataProvider('invalidComposedObjectDataProvider')]
    public function testNotMatchingPropertyForComposedOneOfObjectWithRequiredPropertiesThrowsAnException(
        array $input,
        mixed $_stringValue = null,
        mixed $_intValue = null,
    ): void {
        $this->expectException(ValidationException::class);

        $className = $this->generateClassFromFile('ObjectLevelCompositionRequired.json');

        new $className($input);
    }

    public static function validComposedObjectWithRequiredPropertiesDataProvider(): array
    {
        return [
            'only int property' => [['integerProperty' => 4], null, 4],
            'only string property' => [['stringProperty' => 'B'], 'B', null],
            'only int property with additional property' => [['integerProperty' => 4, 'test' => 1234], null, 4],
            'only string property with additional property' => [['stringProperty' => 'B', 'test' => 1234], 'B', null],
        ];
    }

    #[DataProvider('validationInSetterDataProvider')]
    public function testValidationInSetterMethods(
        GeneratorConfiguration $generatorConfiguration,
        string $exceptionMessageBothValid,
        string $exceptionMessageBothInvalid,
    ): void {
        $className = $this->generateClassFromFile(
            'ObjectLevelCompositionRequired.json',
            $generatorConfiguration->setImmutable(false),
        );

        // stringProperty=99 (int) passes construction: branch1 fails (not string), branch2 succeeds.
        // Raw value 99 is preserved in stringProperty since no null-truncation occurs.
        $object = new $className(['integerProperty' => 2, 'stringProperty' => 99]);

        // test a valid change: integerProperty=4, stringProperty stays at 99 (raw value preserved)
        $object->setIntegerProperty(4);
        $this->assertSame(4, $object->getIntegerProperty());
        $this->assertSame(99, $object->getStringProperty());

        // set the string to null is a valid step as the composition stays valid
        $object->setStringProperty(null);
        $this->assertSame(4, $object->getIntegerProperty());
        $this->assertNull($object->getStringProperty());

        // test an invalid change (both properties valid)
        try {
            $object->setStringProperty('Hello');
            $this->fail('Exception not thrown');
        } catch (ErrorRegistryException | OneOfException $exception) {
            $this->assertStringContainsString($exceptionMessageBothValid, $exception->getMessage());
        }

        // test an invalid change (both properties invalid)
        try {
            $object->setIntegerProperty(null);
            $this->fail('Exception not thrown');
        } catch (ErrorRegistryException | OneOfException $exception) {
            $this->assertStringContainsString($exceptionMessageBothInvalid, $exception->getMessage());
        }

        // make sure the internal state of the object hasn't changed after invalid accesses
        $this->assertSame(4, $object->getIntegerProperty());
        $this->assertNull($object->getStringProperty());

        // test valid changes again to make sure the internal validation state is correct after invalid accesses
        $object->setIntegerProperty(6);
        $this->assertSame(6, $object->getIntegerProperty());
        $this->assertNull($object->getStringProperty());

        $object->setStringProperty(null);
        $this->assertSame(6, $object->getIntegerProperty());
        $this->assertNull($object->getStringProperty());
    }

    public static function validationInSetterDataProvider(): array
    {
        return [
            'Exception Collection' => [
                (new GeneratorConfiguration())->setCollectErrors(true),
                <<<ERROR
                declined by composition constraint
                  Requires to match one composition element but matched 2 elements
                  - Composition element #1: Valid
                  - Composition element #2: Valid
                ERROR,
                <<<ERROR
                declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid type for 'stringProperty': requires 'string', got 'NULL'
                  - Composition element #2: Failed
                    * Invalid type for 'integerProperty': requires 'int', got 'NULL'
                ERROR,
            ],
            'Direct Exception' => [
                (new GeneratorConfiguration())->setCollectErrors(false),
                <<<ERROR
                declined by composition constraint
                  Requires to match one composition element but matched 2 elements
                ERROR,
                <<<ERROR
                declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                ERROR,
            ],
        ];
    }

    public function testTypesForComposedPropertyWithNullBranch(): void
    {
        $className = $this->generateClassFromFile(
            'OneOfNullBranch.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        $object = new $className([]);

        $this->assertSame('int[]|null', $this->getPropertyTypeAnnotation($object, 'property'));

        $this->assertSame('int[]|null', $this->getReturnTypeAnnotation($object, 'getProperty'));
        $returnType = $this->getReturnType($object, 'getProperty');
        $this->assertSame('array', $returnType->getName());
        // as implicit null is enabled the default value may be overwritten by a null value
        $this->assertTrue($returnType->allowsNull());

        $this->assertSame('int[]|null', $this->getParameterTypeAnnotation($object, 'setProperty'));
        $parameterType = $this->getParameterType($object, 'setProperty');
        $this->assertSame('array', $parameterType->getName());
        // as implicit null is enabled the default value may be overwritten by a null value
        $this->assertTrue($parameterType->allowsNull());
    }

    /**
     * A property declared by one branch only is validated by that branch: `contains`, `uniqueItems` and
     * `unevaluatedItems: false` of the branch must not reject the data of another branch. Values which belong to the
     * branch are still validated.
     *
     * evaluated: the branch converts the unevaluated items, knowing the items its `contains` evaluates; the copy of the
     * property on the schema takes over the value the branch produced.
     *
     * The items matched by `contains` count as evaluated from Draft 2020-12 on.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testArrayConstraintsOfOneBranchDontApplyToDataOfAnotherBranch(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('ArrayConstraintsOfOneBranch.json', $configuration);

        $object = new $className(['kind' => 'b', 'containing' => [1], 'closed' => [1], 'unique' => [1, 1]]);
        $this->assertSame([1], $object->getContaining());
        $this->assertSame([1], $object->getClosed());
        $this->assertSame([1, 1], $object->getUnique());

        $object = new $className([
            'kind' => 'a',
            'containing' => [1, 'x'],
            'closed' => ['x'],
            'unique' => [1, 2],
            'evaluated' => ['x', 1],
        ]);
        $this->assertSame([1, 2], $object->getUnique());
        $this->assertSame([1, 'x'], $object->getContaining());
        $this->assertSame(['x'], $object->getClosed());
        $this->assertSame(['x', 1], $object->getEvaluated());

        $rejections = [
            [['containing' => [1]], "No item in array 'containing' matches the 'contains' constraint"],
            [['closed' => ['x', 1]], "Provided JSON for 'closed' contains not allowed unevaluated items [#1]"],
            [['unique' => [1, 1]], "Items of array 'unique' are not unique"],
        ];

        foreach ($rejections as [$input, $message]) {
            $exception = $this->catchException(static fn(): mixed => new $className(['kind' => 'a'] + $input));

            $this->assertSame(
                <<<MSG
                Invalid value for '$className' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * $message
                  - Composition element #2: Failed
                    * Value for 'kind' must be "b", got "a"
                MSG,
                $exception?->getMessage(),
            );
        }
    }

    /**
     * Two branches declare different items for an array with `uniqueItems`, or for an array of such arrays: the data of
     * each branch is valid. The class takes over the property, the branch validates its items: validating them on the
     * class as well would reject the data of the second branch with the items of the first branch.
     */
    public function testUniqueItemsWithDifferentItemsPerBranch(): void
    {
        $className = $this->generateClassFromFile(
            'UniqueItemsWithDifferentItemsPerBranch.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        foreach (
            [
                ['kind' => 'a', 'tags' => ['x', 'y']],
                ['kind' => 'b', 'tags' => [1, 2]],
            ] as $value
        ) {
            $flat = (new $className(['flat' => $value]))->getFlat();
            $this->assertSame($value, $flat->meta()->rawInput());
            $this->assertSame($value['tags'], $flat->getTags());
        }

        foreach (
            [
                ['kind' => 'a', 'rows' => [['x', 'y'], ['x']]],
                ['kind' => 'b', 'rows' => [[1, 2], [1]]],
            ] as $value
        ) {
            $nested = (new $className(['nested' => $value]))->getNested();
            $this->assertSame($value, $nested->meta()->rawInput());
            $this->assertSame($value['rows'], $nested->getRows());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['flat' => ['kind' => 'a', 'tags' => ['x', 'x']]],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'flat':
              - Invalid value for '%class%' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Items of array 'tags' are not unique
                  - Composition element #2: Failed
                    * Value for 'kind' must be "b", got "a"
            MSG,
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['nested' => ['kind' => 'a', 'rows' => [['x', 'x']]]],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'nested':
              - Invalid value for '%class%' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid items in array 'rows':
                      - invalid item #0
                        * Items of array 'rows' are not unique
                  - Composition element #2: Failed
                    * Value for 'kind' must be "b", got "a"
            MSG,
        );
    }

    /**
     * The class takes over the properties of a branch with `uniqueItems` in a type list or in a further reference to an
     * already used definition, like any other property with `uniqueItems` (see
     * testUniqueItemsWithDifferentItemsPerBranch()).
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testAccessorsOfABranchWithUniqueItemsInATypeListOrAReference(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('AccessorsOfBranchesWithUniqueItems.json', $configuration);

        $object = new $className(['kind' => 'b', 'shared' => [1, 2], 'listOrName' => 'abc']);
        $this->assertSame([1, 2], $object->getShared());
        $this->assertSame('abc', $object->getListOrName());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['kind' => 'b', 'shared' => [1, 2], 'listOrName' => [1, 1]],
            $this->getExpectedExceptionClass($configuration, OneOfException::class),
            <<<'MSG'
            Invalid value for '%class%' declined by composition constraint
              Requires to match one composition element but matched 0 elements
              - Composition element #1: Failed
                * Value for 'kind' must be "a", got "b"
              - Composition element #2: Failed
                * Items of array 'listOrName' are not unique
            MSG,
        );
    }

    /**
     * An unevaluatedItems with a schema of one branch converts the items in that branch only: the second branch
     * doesn't declare the property, so any value is accepted. The data of the declaring branch is still validated.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    public function testUnevaluatedItemsSchemaOfOneBranchDoesntApplyToDataOfAnotherBranch(): void
    {
        $className = $this->generateClassFromFile(
            'ArrayConstraintsOfOneBranch.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertSame(['x', true], (new $className(['kind' => 'b', 'evaluated' => ['x', true]]))->getEvaluated());

        $exception = $this->catchException(
            static fn(): mixed => new $className(['kind' => 'a', 'evaluated' => ['x', true]]),
        );

        $this->assertSame(
            <<<MSG
            Invalid value for '$className' declined by composition constraint
              Requires to match one composition element but matched 0 elements
              - Composition element #1: Failed
                * Invalid unevaluated items in array 'evaluated':
                  - invalid unevaluated item #1
                    * Invalid type for 'unevaluated item': requires 'int', got 'boolean'
              - Composition element #2: Failed
                * Value for 'kind' must be "b", got "a"
            MSG,
            $exception?->getMessage(),
        );
    }
}
