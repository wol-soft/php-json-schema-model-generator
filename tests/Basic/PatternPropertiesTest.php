<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\Object\InvalidAdditionalPropertiesException;
use PHPModelGenerator\Exception\Object\InvalidPatternPropertiesException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PatternPropertiesAccessorPostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\RecordingLogger;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

#[ApplicableDrafts]
class PatternPropertiesTest extends AbstractPHPModelGeneratorTestCase
{
    public function testInvalidPatternThrowsAnException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches("/Invalid pattern 'ab\[c' for pattern property in file .*\.json/");

        $this->generateClassFromFileTemplate('PatternProperty.json', ['ab[c']);
    }

    #[DataProvider('invalidTypedPatternPropertyDataProvider')]
    public function testTypedPatternPropertyWithInvalidInputThrowsAnException(
        GeneratorConfiguration $configuration,
        $propertyValue,
    ): void {
        $expectedMessage = "Invalid type for 'pattern property': requires 'string', got '" .
            (is_object($propertyValue) ? $propertyValue::class : gettype($propertyValue)) . "'";

        $className = $this->generateClassFromFile('TypedPatternProperty.json', $configuration);

        try {
            new $className(['S_invalid' => $propertyValue]);
            $this->fail('Expected exception for invalid typed pattern property');
        } catch (ErrorRegistryException | InvalidPatternPropertiesException $exception) {
            $this->assertStringContainsString($expectedMessage, $exception->getMessage());

            // collectErrors(true) wraps the pattern properties exception in an ErrorRegistryException.
            $innerException = $exception instanceof ErrorRegistryException
                ? $exception->getErrors()[0]
                : $exception;

            $this->assertInstanceOf(InvalidPatternPropertiesException::class, $innerException);
            $this->assertSame('/patternProperties/^S_', $innerException->getJsonPointer()->pointer);
        }
    }

    public static function invalidTypedPatternPropertyDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'int' => [1],
                'float' => [0.92],
                'bool' => [true],
                'array' => [[]],
                'object' => [new stdClass()],
            ],
        );
    }

    #[DataProvider('validTypedPatternPropertyDataProvider')]
    public function testTypedPatternPropertyWithValidInputIsValid(string $propertyValue): void
    {
        $className = $this->generateClassFromFile('TypedPatternProperty.json');
        $object = new $className(['S_valid' => $propertyValue]);

        $this->assertSame(['S_valid' => $propertyValue], $object->meta()->rawInput());
    }

    public static function validTypedPatternPropertyDataProvider(): array
    {
        return [
            'empty string' => [''],
            'spaces' => ['    '],
            'only non numeric chars' => ['abc'],
            'mixed string' => ['1234a'],
        ];
    }

    public function testForbiddenPatternPropertyIsAcceptedWhenNoMatchingKeyIsProvided(): void
    {
        $className = $this->generateClassFromFile('ForbiddenPatternProperty.json');
        $object = new $className(['other' => 'value']);

        $this->assertSame(['other' => 'value'], $object->meta()->rawInput());
    }

    #[DataProvider('validationMethodDataProvider')]
    public function testForbiddenPatternPropertyThrowsAnException(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('ForbiddenPatternProperty.json', $configuration);

        try {
            new $className(['S~/invalid' => 'value']);
            $this->fail('Expected exception for forbidden pattern property');
        } catch (ErrorRegistryException | InvalidPatternPropertiesException $exception) {
            $this->assertStringContainsString(
                "invalid property 'S~/invalid' matching pattern '^S~/'",
                $exception->getMessage(),
            );

            // collectErrors(true) wraps the pattern properties exception in an ErrorRegistryException.
            $innerException = $exception instanceof ErrorRegistryException
                ? $exception->getErrors()[0]
                : $exception;

            $this->assertInstanceOf(InvalidPatternPropertiesException::class, $innerException);
            // Pattern '^S~/' contains '~' and '/' which encode to '~0' and '~1' respectively.
            $this->assertSame('/patternProperties/^S~0~1', $innerException->getJsonPointer()->pointer);

            $deniedPropertyException = $innerException->getNestedExceptions()['S~/invalid'][0];
            $this->assertSame('/patternProperties/^S~0~1', $deniedPropertyException->getJsonPointer()->pointer);
        }
    }

    /**
     * The filter of a matching pattern property can't be added to a property which declares a filter itself (the
     * filters of a property have no defined order). Covered by the general rule for a property which is filtered more
     * than once, which replaced the check for two transforming filters only.
     */
    public function testMultipleTransformingFiltersForPatternPropertiesAndObjectPropertyThrowsAnException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'alpha' is filtered more than once \\('dateTime', 'dateTime'\\) in file .+:"
                . ' filters of the same property have no defined order at line \\d+, column \\d+$/',
        );

        $this->generateClassFromFile('MultipleTransformingFilters.json');
    }

    /**
     * https://github.com/wol-soft/php-json-schema-model-generator/issues/65
     */
    public function testPatternEscaping(): void
    {
        $className = $this->generateClassFromFileTemplate('PatternProperty.json', ['a/(b|c)']);
        $object = new $className(['a/b' => 'Hello']);

        $this->assertSame(['a/b' => 'Hello'], $object->meta()->rawInput());
    }

    public function testNumericPatternProperties(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PatternPropertiesAccessorPostProcessor(),);
        };

        $className = $this->generateClassFromFileTemplate(
            'PatternProperty.json',
            ['^[0-9]+$'],
            (new GeneratorConfiguration())->setSerialization(true),
        );

        $object = new $className([10 => 'Hello', '12' => 'World']);

        $this->assertSame(['10' => 'Hello', '12' => 'World'], $object->toArray());
        $this->assertSame(['10' => 'Hello', '12' => 'World'], $object->patternProperties()->get('^[0-9]+$'));
    }

    public function testDeclaredPropertyTypeIsNarrowedByPatternConstraint(): void
    {
        $className = $this->generateClassFromFile('DeclaredPropertyNarrowedByPattern.json');

        $this->assertSame(['int'], $this->getReturnTypeNames($className, 'getAlpha'));

        $object = new $className(['alpha' => 42]);
        $this->assertSame(42, $object->getAlpha());
    }

    /**
     * A matching pattern property narrows the type of, adds its default to and transfers its filter to the matching
     * property only, not to another property referencing the same definition. The first reference to a definition is
     * the property every later reference delegates to (p_number first, text first), so changing it in place leaked the
     * narrowed type, the default and the filter into the other property.
     */
    public function testPatternPropertyChangesOnlyTheMatchingPropertyOfASharedDefinition(): void
    {
        $className = $this->generateClassFromFile(
            'ReferencedDefinitionSharedWithPatternMatchingProperty.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertSame(['int', 'null'], $this->getReturnTypeNames($className, 'getPNumber'));
        $this->assertSame(['float', 'null'], $this->getReturnTypeNames($className, 'getNumber'));

        $object = new $className(['number' => 1.5, 'text' => ' text ', 'p_text' => ' text ']);
        $this->assertSame(5, $object->getPNumber());
        $this->assertSame(1.5, $object->getNumber());
        $this->assertSame(' text ', $object->getText());
        $this->assertSame('text', $object->getPText());

        $object = new $className();
        $this->assertNull($object->getNumber());
        $this->assertNull($object->getText());
        $this->assertSame('pattern', $object->getPText());
    }

    /**
     * From Draft 2019-09 on the patterns of a referenced definition apply to the properties declared next to the
     * reference: they narrow the type and transfer the filter like the patterns of the schema itself. The schema holds
     * the reference only, so its JSON must not be searched for the pattern (the generation failed with a TypeError).
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testPatternOfAReferencedDefinitionAppliesToThePropertiesNextToTheReference(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('PatternOfAReferencedDefinition.json', $configuration);

        $this->assertSame(['string', 'null'], $this->getReturnTypeNames($className, 'getTagMain'));
        $this->assertSame(['int', 'null'], $this->getReturnTypeNames($className, 'getCountAll'));

        $object = new $className(['tag_main' => ' a ', 'count_all' => 2, 'nested' => ['tag_main' => ' b ']]);
        $this->assertSame('a', $object->getTagMain());
        $this->assertSame(2, $object->getCountAll());
        $this->assertSame('b', $object->getNested()->getTagMain());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tag_main' => 'abcd'],
            $this->getExpectedExceptionClass($configuration, InvalidPatternPropertiesException::class),
            <<<'MSG'
            Provided JSON for '%class%' contains invalid pattern properties
              - invalid property 'tag_main' matching pattern '^tag_'
                * Value for 'pattern property' must not be longer than 3
            MSG,
        );
    }

    /**
     * The second pattern filtering the property must see the filter the first one transferred to the copy of the
     * property shared with the other reference to the definition, not the shared property without a filter.
     */
    public function testSharedDefinitionFilteredByTwoMatchingPatternsThrowsAnException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'p_text' is filtered more than once \\('trim', 'trim'\\) in file .+:"
                . ' filters of the same property have no defined order at line \\d+, column \\d+$/',
        );

        $this->generateClassFromFile('ReferencedDefinitionFilteredByTwoPatterns.json');
    }

    public function testDeclaredPropertyConflictingWithPatternThrowsSchemaException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'alpha' has type 'string' but the matching patternProperties pattern '\\^a' requires type"
                . " 'integer': these constraints are contradictory, making this schema unsatisfiable"
                . ' at line \\d+, column \\d+$/',
        );

        $this->generateClassFromFile('DeclaredPropertyConflictsWithPattern.json');
    }

    /**
     * The type of a property holding an object is the name of the generated class. A pattern which allows objects is no
     * contradiction: the property keeps its class, and the pattern is validated in addition.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testObjectPropertyMatchingAPatternWhichAllowsObjectsKeepsItsClass(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('ObjectPropertyMatchingObjectPattern.json', $configuration);

        $object = new $className(['address' => ['city' => 'Berlin'], 'nullable_address' => ['city' => 'Bonn']]);
        $this->assertSame('Berlin', $object->getAddress()->getCity());
        $this->assertSame('Bonn', $object->getNullableAddress()->getCity());
        $this->assertSame(
            [$object->getAddress()::class, 'null'],
            $this->getReturnTypeNames($className, 'getAddress'),
        );

        // rejected by the class of the property
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['address' => ['city' => 1]],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'address':
              - Invalid type for 'city': requires 'string', got 'integer'
            MSG,
        );

        // rejected by the pattern
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['address' => []],
            $this->getExpectedExceptionClass($configuration, InvalidPatternPropertiesException::class),
            <<<'MSG'
            Provided JSON for '%class%' contains invalid pattern properties
              - invalid property 'address' matching pattern '^address$'
                * Provided object for '%class%' must not contain less than 1 properties
            MSG,
        );
    }

    public function testObjectPropertyConflictingWithPatternThrowsSchemaException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'address' has type '\\w+' but the matching patternProperties pattern '\\^a' requires type"
                . " 'string': these constraints are contradictory, making this schema unsatisfiable"
                . ' at line \\d+, column \\d+$/',
        );

        $this->generateClassFromFile('ObjectPropertyConflictsWithPattern.json');
    }

    public function testDeclaredPropertyMatchingPatternExactlyIsUnchanged(): void
    {
        $className = $this->generateClassFromFile('DeclaredPropertyMatchesPatternExactly.json');

        $this->assertSame(['int'], $this->getReturnTypeNames($className, 'getAlpha'));

        $object = new $className(['alpha' => 20]);
        $this->assertSame(20, $object->getAlpha());
    }

    public function testDeclaredPropertyNotMatchingPatternIsUnaffected(): void
    {
        $className = $this->generateClassFromFile('DeclaredPropertyNotMatchingPattern.json');

        $this->assertSame(['string'], $this->getReturnTypeNames($className, 'getBeta'));
    }

    public function testPatternWithNoTypeDoesNotAffectDeclaredPropertyType(): void
    {
        $className = $this->generateClassFromFile('PatternWithNoType.json');

        $this->assertSame(['string'], $this->getReturnTypeNames($className, 'getAlpha'));
    }

    public function testCompositionPropertyTypeIsNarrowedByPatternConstraint(): void
    {
        $className = $this->generateClassFromFile('CompositionPropertyNarrowedByPattern.json');

        // anyOf-transferred properties are always non-required, so the return type includes null.
        $this->assertEqualsCanonicalizing(['int', 'null'], $this->getReturnTypeNames($className, 'getAlpha'));

        $object = new $className(['alpha' => 42]);
        $this->assertSame(42, $object->getAlpha());
    }

    /**
     * A pattern property narrowing a declared type list replaces the type check of the property by the check of the
     * narrowed type. Only removing the type check of the declared list was rejected: the property itself accepted
     * every type then, so the enum value 5 of alpha, which the string property can never accept, wasn't reported. The
     * rebuilt check of beta keeps the null both declarations allow.
     */
    public function testDeclaredTypeListNarrowedByPatternIsTypeCheckedAsTheNarrowedType(): void
    {
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFile(
            'DeclaredTypeListNarrowedByPattern.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setLogger($recordingLogger),
        );

        $this->assertTrue(
            $this->hasLogEntry(
                $recordingLogger->getEntries(),
                'warning',
                "Enum value {value} of property '{property}' in file {file} violates {violation} and can never be"
                    . ' accepted',
                ['value' => '5', 'property' => 'alpha', 'violation' => "'type' 'string'"],
            ),
            'Expected the enum value 5 of the narrowed property to be reported',
        );

        $this->assertSame(['string', 'null'], $this->getReturnTypeNames($className, 'getAlpha'));
        $this->assertSame(['string', 'null'], $this->getReturnTypeNames($className, 'getBeta'));

        $object = new $className(['alpha' => 'a', 'beta' => null]);
        $this->assertSame('a', $object->getAlpha());
        $this->assertNull($object->getBeta());
        $this->assertSame('b', (new $className(['beta' => 'b']))->getBeta());
    }

    public function testCompositionPropertyConflictingWithPatternThrowsSchemaException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'alpha' has type \\['integer', 'string'\\] but the matching patternProperties pattern"
                . " '\\^a' requires type 'boolean': these constraints are contradictory, making this schema"
                . ' unsatisfiable at line \\d+, column \\d+$/',
        );

        $this->generateClassFromFile('CompositionPropertyConflictsWithPattern.json');
    }

    public function testPatternWithNonTransformingFilterStillAppliesIntersection(): void
    {
        $className = $this->generateClassFromFile('PatternWithNonTransformingFilterNarrows.json');

        // A non-transforming filter (trim) does not change the PHP type, so the intersection
        // check must still run. Both the declared and pattern type are string, so the type is
        // unchanged — but crucially no false conflict is raised and the schema generates cleanly.
        $this->assertSame(['string'], $this->getReturnTypeNames($className, 'getAlpha'));
    }

    public function testPatternWithTransformingFilterSkipsIntersectionCheck(): void
    {
        $className = $this->generateClassFromFile('PatternWithTransformingFilterSkipsIntersection.json');

        // A transforming filter (dateTime) changes the PHP type of the pattern property.
        // The intersection check is skipped; transferPatternPropertiesFilterToProperty runs and
        // updates the declared property type to DateTime (the filter's output type).
        $this->assertEqualsCanonicalizing(['DateTime', 'null'], $this->getReturnTypeNames($className, 'getAlpha'));
    }

    public function testObjectTypedPatternPropertiesAreValidated(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PatternPropertiesAccessorPostProcessor());
        };

        $className = $this->generateClassFromFile('PatternPropertiesObjectType.json');

        $object = new $className([
            'person_alice' => ['name' => 'Alice', 'age' => 30],
            'person_bob' => ['name' => 'Bob'],
        ]);

        $instances = $object->patternProperties()->get('^person_');
        $this->assertCount(2, $instances);

        $alice = $instances['person_alice'];
        $this->assertSame('Alice', $alice->getName());
        $this->assertSame(30, $alice->getAge());
        $this->assertClassHasJsonPointer($alice, '/patternProperties/^person_');
        $this->assertPropertyHasJsonPointer($alice, 'name', '/patternProperties/^person_/properties/name');

        $bob = $instances['person_bob'];
        $this->assertSame('Bob', $bob->getName());
        $this->assertNull($bob->getAge());
    }

    /**
     * `additionalProperties: {schema}` combined with a sibling `patternProperties` must route
     * a pattern-matching key through the pattern's own subschema and only fall through to
     * `additionalProperties` for a key the pattern does not match. Regression guard for
     * `AdditionalProperties.phptpl`'s pattern-exclusion loop, which referenced an undefined
     * `$property` instead of the enclosing `foreach`'s `$propertyKey` — every key, matching or
     * not, hit `preg_match($pattern, null)`, which throws a `TypeError` under PHP 8's strict
     * internal-function typing. The `catch (\Exception $exception)` around the per-key
     * validation body does not catch `TypeError` (it extends `Error`, not `Exception`), so the
     * bug was an uncaught fatal crash on construction for any input, not just a wrong-validator
     * result — this is why the fixture has no `properties` block at all: even a key matching
     * neither `properties` nor the pattern must be reachable to exercise the fallthrough.
     */
    public function testAdditionalPropertiesSchemaValidatesKeysThePatternDoesNotMatch(): void
    {
        $className = $this->generateClassFromFile('AdditionalPropertiesSchemaWithSiblingPattern.json');

        // Pattern-matching key validated against the pattern's own string schema.
        new $className(['x_foo' => 'hello']);

        // Non-matching key validated against additionalProperties' integer schema.
        new $className(['other' => 5]);

        try {
            new $className(['x_foo' => 123]);
            $this->fail('Expected InvalidPatternPropertiesException for a non-string pattern match');
        } catch (InvalidPatternPropertiesException $exception) {
            $this->assertStringContainsString(
                "Invalid type for 'pattern property': requires 'string', got 'integer'",
                $exception->getMessage(),
            );
        }

        try {
            new $className(['other' => 'not-an-int']);
            $this->fail('Expected InvalidAdditionalPropertiesException for a non-integer fallthrough key');
        } catch (InvalidAdditionalPropertiesException $exception) {
            $this->assertStringContainsString(
                "Invalid type for 'additional property': requires 'int', got 'string'",
                $exception->getMessage(),
            );
        }
    }
}
