<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\PostProcessor;

use BackedEnum;
use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\Generic\EnumException;
use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Exception\Object\RequiredValueException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\BuilderClassPostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\EnumPostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\RecordingLogger;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\DraftRunContext;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionEnum;
use TypeError;
use UnitEnum;

#[ApplicableDrafts]
class EnumPostProcessorTest extends AbstractPHPModelGeneratorTestCase
{
    public function testStringOnlyEnum(): void
    {
        $this->addPostProcessor();

        $className = $this->generateClassFromFileTemplate(
            'EnumProperty.json',
            ['["hans", "dieter"]'],
            (new GeneratorConfiguration())
                ->setImmutable(false)
                ->setCollectErrors(false)
                ->setSerialization(true),
            false,
        );

        $this->assertGeneratedEnums(1);

        $object = new $className(['property' => 'hans', 'stringProperty' => 'abc']);
        $this->assertSame('hans', $object->getProperty()->value);
        $this->assertSame('abc', $object->getStringProperty());
        $this->assertSame(['property' => 'hans', 'stringProperty' => 'abc'], $object->toArray());

        $object->setProperty('dieter');
        $this->assertSame('dieter', $object->getProperty()->value);

        $object->setProperty(null);
        $this->assertNull($object->getProperty());

        $returnType = $this->getReturnType($object, 'getProperty');
        $this->assertTrue($returnType->allowsNull());
        $enum = $returnType->getName();
        $this->assertTrue(enum_exists($enum));

        $reflectionEnum = new ReflectionEnum($enum);
        $enumName = $reflectionEnum->getShortName();

        $this->assertEqualsCanonicalizing(
            [$enumName, 'null'],
            explode('|', $this->getReturnTypeAnnotation($object, 'getProperty')),
        );

        $this->assertSame('string', $reflectionEnum->getBackingType()->getName());

        $this->assertEqualsCanonicalizing(
            ['Hans', 'Dieter'],
            array_map(fn(BackedEnum $value): string => $value->name, $enum::cases()),
        );
        $this->assertEqualsCanonicalizing(
            ['hans', 'dieter'],
            array_map(fn(BackedEnum $value): string => $value->value, $enum::cases()),
        );

        $object->setProperty($enum::Dieter);
        $this->assertSame('dieter', $object->getProperty()->value);

        $this->assertEqualsCanonicalizing(
            [$enum, 'string', 'null'],
            $this->getParameterTypeNames($object, 'setProperty'),
        );
        $this->assertEqualsCanonicalizing(
            [$enumName, 'string', 'null'],
            explode('|', $this->getParameterTypeAnnotation($object, 'setProperty')),
        );

        $this->expectException(EnumException::class);
        $this->expectExceptionMessage('Value for \'property\' must be one of ["hans","dieter",null], got "Meier"');
        $object->setProperty('Meier');
    }

    public function testInvalidStringOnlyEnumValueThrowsAnException(): void
    {
        $this->addPostProcessor();
        $className = $this->generateClassFromFileTemplate('EnumProperty.json', ['["Hans", "Dieter"]'], null, false);

        $this->expectException(EnumException::class);
        $this->expectExceptionMessage('Value for \'property\' must be one of ["Hans","Dieter",null], got "Meier"');

        new $className(['property' => 'Meier']);
    }

    public function testInvalidEnumThrowsAnException(): void
    {
        $this->addPostProcessor();

        $className = $this->generateClassFromFileTemplate('EnumProperty.json', ['["Hans", "Dieter"]'], null, false);

        $this->expectException(InvalidTypeException::class);
        $this->expectExceptionMessageMatches(
            "/Invalid type for 'property': requires 'EnumPostProcessorTest_.*Property', " .
                "got 'PHPModelGenerator\\\\Tests\\\\PostProcessor\\\\IntEnum'/",
        );

        new $className(['property' => IntEnum::A]);
    }

    public function testMappedStringOnlyEnum(): void
    {
        $this->addPostProcessor();

        $className = $this->generateClassFromFileTemplate(
            'EnumPropertyMapped.json',
            ['["Hans", "Dieter"]', '{"Ceo": "Hans", "Cto": "Dieter"}'],
            (new GeneratorConfiguration())
                ->setImmutable(false)
                ->setCollectErrors(false)
                ->setSerialization(true),
            false,
        );

        $object = new $className(['property' => 'Hans']);
        $this->assertSame('Hans', $object->getProperty()->value);
        $this->assertSame('Ceo', $object->getProperty()->name);
        $this->assertSame(['property' => 'Hans'], $object->toArray());

        $object->setProperty('Dieter');
        $this->assertSame('Dieter', $object->getProperty()->value);
        $this->assertSame('Cto', $object->getProperty()->name);

        $object->setProperty(null);
        $this->assertNull($object->getProperty());

        $returnType = $this->getReturnType($object, 'getProperty');
        $this->assertTrue($returnType->allowsNull());
        $enum = $returnType->getName();

        $this->assertSame('string', (new ReflectionEnum($enum))->getBackingType()->getName());

        $this->assertEqualsCanonicalizing(
            ['Ceo', 'Cto'],
            array_map(fn(BackedEnum $value): string => $value->name, $enum::cases()),
        );
        $this->assertEqualsCanonicalizing(
            ['Hans', 'Dieter'],
            array_map(fn(BackedEnum $value): string => $value->value, $enum::cases()),
        );

        $object->setProperty($enum::Ceo);
        $this->assertSame('Hans', $object->getProperty()->value);
    }

    #[DataProvider('unmappedEnumThrowsAnExceptionDataProvider')]
    public function testUnmappedEnumThrowsAnException(string $enumValues): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches('/^Unmapped enum property in file .+\.json at line 1, column 43$/');

        $this->addPostProcessor();

        $this->generateClassFromFileTemplate('EnumProperty.json', [$enumValues], null, false);
    }

    public static function unmappedEnumThrowsAnExceptionDataProvider(): array
    {
        return [
            'int enum'                         => ['[0, 1, 2]'],
            'mixed enum with string values'    => ['["dieter", 1, "hans"]'],
            'mixed enum without string values' => ['[0, 1, false, true]'],
        ];
    }

    public function testUnmappedEnumIsSkippedWithEnabledSkipOption(): void
    {
        $this->modifyModelGenerator = function (ModelGenerator $generator): void {
            [$enumDir, $enumNamespace] = $this->draftAwareEnumConfig();
            $generator->addPostProcessor(new EnumPostProcessor($enumDir, $enumNamespace, true));
        };

        $className = $this->generateClassFromFileTemplate('EnumProperty.json', ['[0, 1, 2]'], null, false);

        $this->assertGeneratedEnums(0);

        $object = new $className(['property' => 1]);
        $this->assertSame(1, $object->getProperty());
    }

    #[DataProvider('invalidEnumMapThrowsAnExceptionDataProvider')]
    public function testInvalidEnumMapThrowsAnException(string $enumValues, string $enumMap): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches('/^invalid enum map property in file .+\.json at line 1, column 43$/');

        $this->addPostProcessor();

        $this->generateClassFromFileTemplate('EnumPropertyMapped.json', [$enumValues, $enumMap], null, false);
    }

    public static function invalidEnumMapThrowsAnExceptionDataProvider(): array
    {
        return [
            // the map is no object with the case names as keys
            'invalid map (int)'                  => ['[0, 1, 2]',       '100'],
            'invalid map (array)'                => ['[0, 1, 2]',       '[0, 1, 2]'],
            // a value of the enum has no entry
            'missing mapped elements (int)'      => ['[0, 1, 2]',       '{"a": 0, "b": 1}'],
            'missing mapped elements (string)'   => ['["a", "b", "c"]', '{"x": "a", "y": "b"}'],
            'missing mapped elements (mixed)'    => ['["a", 1, true]',  '{"Yes": true, "Alpha": "a"}'],
            // an entry maps a value which is no value of the enum
            'too many mapped elements (int)'     => ['[0, 1]',          '{"a": 0, "b": 1, "c": 2}'],
            'too many mapped elements (string)'  => ['["a", "b"]',      '{"x": "a", "y": "b", "z": "c"}'],
            'wrong elements mapped (int)'        => ['[0, 1]',          '{"a": 0, "c": 2}'],
            'wrong elements mapped (string)'     => ['["a", "b"]',      '{"x": "a", "y": "c"}'],
            // the string '1' equals the enum value 1 in a loose comparison only
            'loosely equal value mapped (mixed)' => ['["a", 1]',        '{"One": "1", "Alpha": "a"}'],
            // every value is mapped, but one of them by two entries
            'value mapped twice (int)'           => ['[0, 1]',          '{"a": 0, "b": 0, "c": 1}'],
        ];
    }

    /**
     * The enum-map is valid if it maps every value of the enum exactly once, whatever the order of its entries.
     *
     * @param array<string, mixed> $expectedCases The name of each case and the value it maps
     */
    #[DataProvider('validEnumMapInAnyOrderDataProvider')]
    public function testValidEnumMapIsAcceptedInAnyOrder(
        string $enumValues,
        string $enumMap,
        array $expectedCases,
    ): void {
        $this->addPostProcessor();

        $className = $this->generateClassFromFileTemplate(
            'EnumPropertyMapped.json',
            [$enumValues, $enumMap],
            (new GeneratorConfiguration())->setCollectErrors(false),
            false,
        );

        foreach ($expectedCases as $caseName => $value) {
            $enumCase = (new $className(['property' => $value]))->getProperty();

            $this->assertSame($caseName, $enumCase->name);
            $this->assertSame($value, $enumCase->value());
        }
    }

    public static function validEnumMapInAnyOrderDataProvider(): array
    {
        return [
            // the entries of the map in the order of the enum values
            'mixed values in the order of the enum' => [
                '["a", 1, true]',
                '{"Alpha": "a", "One": 1, "Yes": true}',
                ['Alpha' => 'a', 'One' => 1, 'Yes' => true],
            ],
            // the reverse order: a check which depends on the order of the entries rejects it
            'mixed values in reverse order' => [
                '["a", 1, true]',
                '{"Yes": true, "One": 1, "Alpha": "a"}',
                ['Yes' => true, 'One' => 1, 'Alpha' => 'a'],
            ],
            // values which are equal in a loose comparison are mapped to cases of their own
            'loosely equal values in another order' => [
                '[1, "1", true, 0]',
                '{"Yes": true, "Text": "1", "Zero": 0, "One": 1}',
                ['Yes' => true, 'Text' => '1', 'Zero' => 0, 'One' => 1],
            ],
        ];
    }

    /**
     * The integer 1 can't be a value of the string property: it is left out of the enum, its entry in the enum-map is
     * never used. The map is valid, as it maps every value of the enum once. A check which compares the number of
     * entries with the number of remaining values rejects it.
     */
    public function testEnumMapEntryOfAValueLeftOutForItsTypeIsAccepted(): void
    {
        $this->addPostProcessor();

        $className = $this->generateClassFromFile(
            'EnumPropertyMappedWithType.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setGenerationTimeValueValidation(false),
        );

        $enumCase = (new $className(['property' => 'a']))->getProperty();
        $this->assertSame('Alpha', $enumCase->name);
        $this->assertSame(['Alpha'], array_map(fn(UnitEnum $case): string => $case->name, $enumCase::cases()));

        $this->expectException(InvalidTypeException::class);
        $this->expectExceptionMessageMatches(
            "/^Invalid type for 'property': requires \['EnumPostProcessorTest_\w+Property', 'string'\], "
                . "got 'integer'$/",
        );

        new $className(['property' => 1]);
    }

    public function testIntOnlyEnum(): void
    {
        $this->addPostProcessor();

        $className = $this->generateClassFromFileTemplate(
            'EnumPropertyMapped.json',
            ['[10, 100]', '{"a": 10, "b": 100}'],
            (new GeneratorConfiguration())
                ->setImmutable(false)
                ->setCollectErrors(false)
                ->setSerialization(true),
            false,
        );

        $object = new $className(['property' => 10]);
        $this->assertSame(10, $object->getProperty()->value);
        $this->assertSame(['property' => 10], $object->toArray());

        $object->setProperty(100);
        $this->assertSame(100, $object->getProperty()->value);

        $object->setProperty(null);
        $this->assertNull($object->getProperty());

        $returnType = $this->getReturnType($object, 'getProperty');
        $this->assertTrue($returnType->allowsNull());
        $enum = $returnType->getName();

        $this->assertTrue(enum_exists($enum));
        $reflectionEnum = new ReflectionEnum($enum);
        $enumName = $reflectionEnum->getShortName();

        $this->assertEqualsCanonicalizing(
            [$enumName, 'null'],
            explode('|', $this->getReturnTypeAnnotation($object, 'getProperty')),
        );

        $this->assertSame('int', $reflectionEnum->getBackingType()->getName());

        $this->assertEqualsCanonicalizing(
            ['A', 'B'],
            array_map(fn(BackedEnum $value): string => $value->name, $enum::cases()),
        );
        $this->assertEqualsCanonicalizing(
            [10, 100],
            array_map(fn(BackedEnum $value): int => $value->value, $enum::cases()),
        );

        $object->setProperty($enum::A);
        $this->assertSame(10, $object->getProperty()->value);

        $this->assertEqualsCanonicalizing(
            [$enum, 'int', 'null'],
            $this->getParameterTypeNames($object, 'setProperty'),
        );
        $this->assertEqualsCanonicalizing(
            [$enumName, 'int', 'null'],
            explode('|', $this->getParameterTypeAnnotation($object, 'setProperty')),
        );

        $this->expectException(EnumException::class);
        $this->expectExceptionMessage("Value for 'property' must be one of [10,100,null], got 1");
        $object->setProperty(1);
    }

    /**
     * The numbers of an enum and its default are mapped to the cases by their value, like JSON Schema compares them:
     * - 1.0 is the JSON number 1, which an integer property accepts, so it is the case backed by the int 1
     *   (integerWithIntegralFloat). Leaving it out of the enum as a value which can't be an integer was rejected: the
     *   generated class rejected the input 1 as no valid backing value, and nothing reported the dropped value. The
     *   default 1.0 is the case of the value 1 too.
     * - The default 2 is the enum value 2.0 of a number enum (numberWithIntegerDefault). Looking the case of the
     *   default up by the value as written in the schema was rejected: the int 2 isn't strictly the float 2.0 of the
     *   enum map, and the generation crashed.
     * - A null default isn't mapped to a case (stringWithNullDefault): the class doesn't assign it, so a property which
     *   isn't provided stays null like a property without a default. Mapping it was rejected: null names no case, and
     *   the generation crashed.
     * - An enum listing an int and a float of the same value (equalNumbers) keeps both as cases and is reported with a
     *   warning, as JSON Schema counts them as one value. A provided number is the case of the identical value.
     * - A number without an identical enum value is the case of the enum value of the same number, in the constructor
     *   and in the setter: 1.0 of an int | float property for the enum value 1 (mixedNumbers,
     *   intOrNumberWithIntegerValues), the float 1.0 a number property casts the input 1 to (numberWithIntegerValue,
     *   numberWithIntegerValues). An enum of ints stays backed by int also for a property which holds floats. Matching
     *   the numbers by value in the from() of the enum was rejected: the from() of an int-backed enum rejects a float.
     * - A default applied by a matching pattern property is mapped to its case like a default of the property itself
     *   (stringWithPatternPropertyDefault). Looking the default up in the schema of the property was rejected: the
     *   property declares none, so the default was reported as violating the enum.
     */
    public function testEnumNumbersAndDefaultsAreMappedToTheCasesByTheirValue(): void
    {
        $this->addPostProcessor();

        $recordingLogger = new RecordingLogger();
        $className = $this->generateClassFromFile(
            'EnumNumbersAndDefaults.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false)->setLogger($recordingLogger),
        );

        $defaultObject = new $className();

        // integerWithIntegralFloat
        $this->assertSame('One', $defaultObject->getIntegerWithIntegralFloat()->name);
        foreach ([[1, 1], [1.0, 1], [2, 2]] as [$providedValue, $caseValue]) {
            $this->assertSame(
                $caseValue,
                (new $className(['integerWithIntegralFloat' => $providedValue]))->getIntegerWithIntegralFloat()->value,
            );
        }
        $this->assertSame(
            ['One' => 1, 'Two' => 2],
            $this->getEnumCases($this->getReturnType($className, 'getIntegerWithIntegralFloat')->getName()),
        );

        // numberWithIntegerDefault
        $this->assertSame('High', $defaultObject->getNumberWithIntegerDefault()->name);
        $this->assertSame(
            'Low',
            (new $className(['numberWithIntegerDefault' => 1.5]))->getNumberWithIntegerDefault()->name,
        );
        $this->assertSame(
            'High',
            (new $className(['numberWithIntegerDefault' => 2]))->getNumberWithIntegerDefault()->name,
        );

        // stringWithNullDefault
        $this->assertNull($defaultObject->getStringWithNullDefault());
        $this->assertSame(
            'second',
            (new $className(['stringWithNullDefault' => 'second']))->getStringWithNullDefault()->value,
        );

        // stringWithPatternPropertyDefault
        $this->assertSame('Second', $defaultObject->getStringWithPatternPropertyDefault()->name);
        $patternPropertyObject = new $className(['stringWithPatternPropertyDefault' => 'first']);
        $this->assertSame('First', $patternPropertyObject->getStringWithPatternPropertyDefault()->name);

        // equalNumbers: the property holds ints and floats, so a number is the case of the identical value
        $this->assertSame('One', (new $className(['equalNumbers' => 1]))->getEqualNumbers()->name);
        $this->assertSame('OneFloat', (new $className(['equalNumbers' => 1.0]))->getEqualNumbers()->name);
        $this->assertSame(
            ['One' => 1, 'OneFloat' => 1.0, 'Two' => 2],
            $this->getEnumCases($this->getReturnType($className, 'getEqualNumbers')->getName()),
        );
        $this->assertTrue($this->hasLogEntry(
            $recordingLogger->getEntries(),
            'warning',
            "Enum values {integer} and {float} of property '{property}' in file {file} are the same number in JSON"
                . ' Schema: both are kept',
            ['integer' => '1', 'float' => '1.0', 'property' => 'equalNumbers'],
        ));
        $this->assertCount(
            1,
            array_filter(
                $recordingLogger->getEntries(),
                static fn(array $entry): bool => $entry['level'] === 'warning',
            ),
        );

        // mixedNumbers and numberWithIntegerValue: a number without an identical case value is the case of the equal
        // number of the other PHP type
        foreach (['mixedNumbers', 'numberWithIntegerValue'] as $property) {
            foreach ([1, 1.0] as $providedValue) {
                $this->assertSame(
                    'One',
                    (new $className([$property => $providedValue]))->{'get' . ucfirst($property)}()->name,
                );
            }

            $this->assertSame(
                'TwoAndAHalf',
                (new $className([$property => 2.5]))->{'get' . ucfirst($property)}()->name,
            );
        }

        // numberWithIntegerValues and intOrNumberWithIntegerValues: an enum of ints is backed by int, so a property
        // which holds a float hands the int of the same value to the enum
        foreach (['numberWithIntegerValues', 'intOrNumberWithIntegerValues'] as $property) {
            foreach ([1, 1.0] as $providedValue) {
                $enumCase = (new $className([$property => $providedValue]))->{'get' . ucfirst($property)}();

                $this->assertSame('One', $enumCase->name);
                $this->assertSame(1, $enumCase->value);
            }
        }

        // a setter hands the enum value of the same number to the enum like the constructor
        $updatedObject = new $className();
        $updatedObject->setMixedNumbers(1.0);
        $updatedObject->setNumberWithIntegerValues(1);
        $updatedObject->setIntOrNumberWithIntegerValues(1.0);
        $updatedObject->setEqualNumbers(2.0);

        $this->assertSame('One', $updatedObject->getMixedNumbers()->name);
        $this->assertSame(1, $updatedObject->getNumberWithIntegerValues()->value);
        $this->assertSame(1, $updatedObject->getIntOrNumberWithIntegerValues()->value);
        $this->assertSame('Two', $updatedObject->getEqualNumbers()->name);
    }

    /**
     * @param class-string<UnitEnum> $enum
     *
     * @return array<string, mixed> the values of the cases of $enum by their names: the backing value of a backed enum,
     *                              the value() of an enum of mixed values, which can't be backed
     */
    private function getEnumCases(string $enum): array
    {
        return array_combine(
            array_map(static fn(UnitEnum $case): string => $case->name, $enum::cases()),
            array_map(
                static fn(UnitEnum $case): mixed => $case instanceof BackedEnum ? $case->value : $case->value(),
                $enum::cases(),
            ),
        );
    }

    public function testMixedEnum(): void
    {
        $this->addPostProcessor();

        // All scalar types: string, int, bool, float
        $className = $this->generateClassFromFileTemplate(
            'EnumPropertyMapped.json',
            ['["Hans", 100, true, 60.5]', '{"a": "Hans", "b": 100, "c": true, "d": 60.5}'],
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false)->setSerialization(true),
            false,
        );

        $object = new $className(['property' => 'Hans']);
        $this->assertSame('Hans', $object->getProperty()->value());
        $this->assertSame(['property' => 'Hans'], $object->toArray());

        $object->setProperty(100);
        $this->assertSame(100, $object->getProperty()->value());
        $this->assertSame(['property' => 100], $object->toArray());

        $object->setProperty(null);
        $this->assertNull($object->getProperty());
        $this->assertSame(['property' => null], $object->toArray());

        $returnType = $this->getReturnType($object, 'getProperty');
        $this->assertTrue($returnType->allowsNull());
        $enum = $returnType->getName();

        $this->assertTrue(enum_exists($enum));
        $reflectionEnum = new ReflectionEnum($enum);
        $enumName = $reflectionEnum->getShortName();

        $this->assertEqualsCanonicalizing(
            [$enumName, 'null'],
            explode('|', $this->getReturnTypeAnnotation($object, 'getProperty')),
        );

        $this->assertNull($reflectionEnum->getBackingType());

        $this->assertEqualsCanonicalizing(
            ['A', 'B', 'C', 'D'],
            array_map(fn(UnitEnum $value): string => $value->name, $enum::cases()),
        );

        $object->setProperty($enum::C);
        $this->assertTrue($object->getProperty()->value());

        $object->setProperty(60.5);
        $this->assertSame(60.5, $object->getProperty()->value());

        $this->assertEqualsCanonicalizing(
            [$enum, 'string', 'int', 'bool', 'float', 'null'],
            $this->getParameterTypeNames($object, 'setProperty'),
        );

        $this->assertSame($enum::A, $enum::from('Hans'));
        $this->assertSame($enum::A, $enum::tryFrom('Hans'));
        $this->assertNull($enum::tryFrom('Dieter'));

        $this->expectException(EnumException::class);
        $this->expectExceptionMessage('Value for \'property\' must be one of ["Hans",100,true,60.5,null], got 1');
        $object->setProperty(1);
    }

    public function testEnumPropertyWithTransformingFilterThrowsAnException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Can't apply enum filter to an already transformed value on property property in file .+\.json "
                . 'at line 1, column 43$/',
        );

        $this->addPostProcessor();
        $this->generateClassFromFile('EnumPropertyWithTransformingFilter.json');
    }

    #[DataProvider('identicalEnumsDataProvider')]
    public function testIdenticalEnumsAreMappedToOneEnum(string $file, array $enums): void
    {
        $this->addPostProcessor();

        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFileTemplate(
            $file,
            $enums,
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false)->setLogger($recordingLogger),
            false,
        );

        $this->assertGeneratedEnums(1);

        // The first property's enum is rendered; the second, identical, one is redirected to it.
        $entries = $recordingLogger->getEntries();

        $renderedEntries = array_values(array_filter(
            $entries,
            static fn(array $entry): bool => $entry['level'] === 'info' && $entry['message'] === 'Rendered enum {enum}',
        ));
        $this->assertCount(1, $renderedEntries);
        $this->assertNotEmpty($renderedEntries[0]['context']['enum'] ?? null);

        $duplicateEntries = array_values(array_filter(
            $entries,
            static fn(array $entry): bool => $entry['level'] === 'notice'
                && $entry['message']
                    === 'Duplicated signature {signature} for enum {enum}. Redirecting to {redirectEnum}',
        ));
        $this->assertCount(1, $duplicateEntries);
        $this->assertSame(['signature', 'enum', 'redirectEnum'], array_keys($duplicateEntries[0]['context']));
        $this->assertNotEmpty($duplicateEntries[0]['context']['signature']);
        $this->assertNotEmpty($duplicateEntries[0]['context']['enum']);
        $this->assertNotEmpty($duplicateEntries[0]['context']['redirectEnum']);

        $object = new $className(['property1' => 'Hans', 'property2' => 'Dieter']);
        $this->assertSame('Hans', $object->getProperty1()->value);
        $this->assertSame('Dieter', $object->getProperty2()->value);

        $this->assertSame($object->getProperty1()::class, $object->getProperty2()::class);
    }

    /**
     * The properties referencing the definition are no copies of each other: the enum of the definition is generated
     * once and the properties share it without a notice about a duplicated signature.
     */
    public function testEnumDefinitionReferencedByDifferentlyNamedPropertiesIsMappedToOneEnum(): void
    {
        $this->addPostProcessor();

        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFile(
            'EnumDefinitionReferencedTwice.json',
            (new GeneratorConfiguration())->setLogger($recordingLogger),
        );

        $this->assertGeneratedEnums(1);

        $duplicateEntries = array_filter(
            $recordingLogger->getEntries(),
            static fn(array $entry): bool => str_starts_with($entry['message'], 'Duplicated signature'),
        );
        $this->assertSame([], $duplicateEntries);

        $object = new $className(['first' => 'active', 'second' => 'inactive']);

        $this->assertSame('active', $object->getFirst()->value);
        $this->assertSame('inactive', $object->getSecond()->value);
        $this->assertSame($object->getFirst()::class, $object->getSecond()::class);
    }

    public static function identicalEnumsDataProvider(): array
    {
        return [
            'simple enum' => [
                'MultipleEnumProperties.json',
                ['["Hans", "Dieter"]', '["Dieter", "Hans"]'],
            ],
            'mapped enum' => [
                'MultipleEnumPropertiesMapped.json',
                [
                    '"names of attendees"', '["Hans", "Dieter"]', '{"a": "Hans", "b": "Dieter"}',
                    '"names of attendees"', '["Dieter", "Hans"]', '{"b": "Dieter", "a": "Hans"}',
                ],
            ],
        ];
    }

    #[DataProvider('differentEnumsDataProvider')]
    public function testDifferentEnumsAreNotMappedToOneEnum(string $file, array $enums): void
    {
        $this->addPostProcessor();

        $className = $this->generateClassFromFileTemplate(
            $file,
            $enums,
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
            false,
        );

        $this->assertGeneratedEnums(2);
        $object = new $className(['property1' => 'Hans', 'property2' => 'Dieter']);

        $this->assertSame('Hans', $object->getProperty1()->value);
        $this->assertSame('Dieter', $object->getProperty2()->value);

        $this->assertNotSame($object->getProperty1()::class, $object->getProperty2()::class);
    }

    public static function differentEnumsDataProvider(): array
    {
        return [
            'different values' => [
                'MultipleEnumProperties.json',
                ['["Hans", "Dieter"]', '["Dieter", "Anna"]'],
            ],
            'different $id' => [
                'MultipleEnumPropertiesMapped.json',
                [
                    '"owners"', '["Hans", "Dieter"]', '{"a": "Hans", "b": "Dieter"}',
                    '"attendees"', '["Hans", "Dieter"]', '{"a": "Hans", "b": "Dieter"}',
                ],
            ],
            'different values mapped enum' => [
                'MultipleEnumPropertiesMapped.json',
                [
                    '"visitors"', '["Hans", "Anna"]', '{"a": "Hans", "b": "Anna"}',
                    '"visitors"', '["Hans", "Dieter"]', '{"a": "Hans", "b": "Dieter"}',
                ],
            ],
            'different mapping' => [
                'MultipleEnumPropertiesMapped.json',
                [
                    '"members"', '["Hans", "Dieter"]', '{"a": "Hans", "b": "Dieter"}',
                    '"members"', '["Hans", "Dieter"]', '{"a": "Dieter", "b": "Hans"}',
                ],
            ],
        ];
    }

    public function testDefaultValue(): void
    {
        $this->addPostProcessor();

        $className = $this->generateClassFromFile('EnumPropertyDefaultValue.json');

        $object = new $className();
        $this->assertSame('first_value', $object->getProperty()->value);
        $this->assertSame('FirstValue', $object->getProperty()->name);

        $object = new $className(['property' => '2_value']);
        $this->assertSame('2_value', $object->getProperty()->value);
        $this->assertSame('_2Value', $object->getProperty()->name);
    }

    /**
     * A default which is no value of the enum has no case to be rendered with. It is rejected by the generation-time
     * value validation, and by the post processor itself with the value validation disabled, with the same message.
     * Resolving the case after the enum is rendered was rejected: the failed generation left the enum file behind.
     */
    #[DataProvider('generationTimeValueValidationDataProvider')]
    public function testDefaultValueWhichIsNoValueOfTheEnumThrowsAnException(bool $generationTimeValueValidation): void
    {
        $this->addPostProcessor();

        try {
            $this->generateClassFromFile(
                'EnumPropertyDefaultValueNotInEnum.json',
                (new GeneratorConfiguration())->setGenerationTimeValueValidation($generationTimeValueValidation),
            );
            $this->fail('The default which is no value of the enum was not rejected');
        } catch (SchemaException $exception) {
            $this->assertMatchesRegularExpression(
                '/^' . preg_quote('Invalid default value "third_value" for property \'property\' in file ', '/')
                    . '\S+\.json'
                    . preg_quote(': it violates \'enum\' ["first_value","2_value"]', '/')
                    . ' at line \d+, column \d+$/',
                $exception->getMessage(),
            );
        }

        // The default is resolved before the enum is rendered, so no enum file is left behind.
        $this->assertGeneratedEnums(0);
    }

    public static function generationTimeValueValidationDataProvider(): array
    {
        return [
            'value validation enabled' => [true],
            'value validation disabled' => [false],
        ];
    }

    public function testNotProvidedRequiredEnumThrowsAnException(): void
    {
        $this->addPostProcessor();

        $className = $this->generateClassFromFile('EnumPropertyRequired.json');

        $this->expectException(RequiredValueException::class);
        $this->expectExceptionMessage("Missing required value for 'property'");

        new $className();
    }

    public function testRequiredEnum(): void
    {
        $this->addPostProcessor();

        $className = $this->generateClassFromFile(
            'EnumPropertyRequired.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $object = new $className(['property' => 'Dieter']);
        $this->assertSame('Dieter', $object->getProperty()->value);

        $returnType = $this->getReturnType($object, 'getProperty');
        $this->assertFalse($returnType->allowsNull());
        $enum = $returnType->getName();

        $reflectionEnum = new ReflectionEnum($enum);
        $enumName = $reflectionEnum->getShortName();

        $this->assertSame($enumName, $this->getReturnTypeAnnotation($object, 'getProperty'));

        $object->setProperty($enum::Hans);
        $this->assertSame('Hans', $object->getProperty()->value);

        $this->assertEqualsCanonicalizing(
            [$enum, 'string'],
            $this->getParameterTypeNames($object, 'setProperty'),
        );
        $this->assertEqualsCanonicalizing(
            [$enumName, 'string'],
            explode('|', $this->getParameterTypeAnnotation($object, 'setProperty')),
        );

        $this->expectException(TypeError::class);

        $object->setProperty(null);
    }

    public function testEmptyNormalizedCaseNameThrowsAnException(): void
    {
        $this->addPostProcessor();

        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Name '__ -- __' results in an empty name in file .+\.json at line 1, column 43$/",
        );

        $this->generateClassFromFileTemplate('EnumProperty.json', ['["__ -- __"]'], null, false);
    }

    #[DataProvider('normalizedNamesDataProvider')]
    public function testNameNormalization(string $name, string $expectedNormalizedName): void
    {
        $this->addPostProcessor();

        $className = $this->generateClassFromFileTemplate('EnumProperty.json', [sprintf('["%s"]', $name)], null, false);

        $object = new $className();

        $returnType = $this->getReturnType($object, 'getProperty');
        $enum = $returnType->getName();

        $this->assertSame(
            [$expectedNormalizedName],
            array_map(fn(BackedEnum $value): string => $value->name, $enum::cases()),
        );
    }

    public function testEnumForBuilderClass(): void
    {
        $this->modifyModelGenerator = function (ModelGenerator $generator): void {
            [$enumDir, $enumNamespace] = $this->draftAwareEnumConfig();
            $generator
                ->addPostProcessor(new BuilderClassPostProcessor())
                ->addPostProcessor(new EnumPostProcessor($enumDir, $enumNamespace));
        };

        $className = $this->generateClassFromFileTemplate('EnumProperty.json', ['["hans", "dieter"]'], escape: false);
        $builderClassName = $className . 'Builder';

        $this->assertGeneratedEnums(1);

        $builder = new $builderClassName();
        $builder->setProperty('dieter');

        $object = $builder->validate();
        $this->assertInstanceOf($className, $object);
        $this->assertSame('dieter', $object->getProperty()->value);

        $returnType = $this->getReturnType($object, 'getProperty');
        $enum = $returnType->getName();
        $this->assertTrue(enum_exists($enum));

        $reflectionEnum = new ReflectionEnum($enum);
        $enumName = $reflectionEnum->getShortName();

        $this->assertEqualsCanonicalizing(
            [$enum, 'string', 'null'],
            $this->getReturnTypeNames($builder, 'getProperty'),
        );
        $this->assertEqualsCanonicalizing(
            [$enumName, 'string', 'null'],
            explode('|', $this->getReturnTypeAnnotation($builder, 'getProperty')),
        );

        $this->assertEqualsCanonicalizing(
            [$enum, 'string', 'null'],
            $this->getParameterTypeNames($builder, 'setProperty'),
        );
        $this->assertEqualsCanonicalizing(
            [$enumName, 'string', 'null'],
            explode('|', $this->getParameterTypeAnnotation($builder, 'setProperty')),
        );

        $builder->setProperty($enum::Hans);
        $object = $builder->validate();
        $this->assertInstanceOf($className, $object);
        $this->assertSame('hans', $object->getProperty()->value);

        $builder->setProperty('Meier');
        $this->expectException(EnumException::class);
        $this->expectExceptionMessage('Value for \'property\' must be one of ["hans","dieter",null], got "Meier"');
        $builder->validate();
    }

    public static function normalizedNamesDataProvider(): array
    {
        return [
            'includes spaces' => ['not available', 'NotAvailable'],
            'includes non alphanumeric characters' => ['not-available', 'NotAvailable'],
            'numeric' => ['100', '_100'],
            'camel case' => ['notAvailable', 'NotAvailable'],
            'acronym followed by a word' => ['SHSArtist', 'ShsArtist'],
            'trailing acronym' => ['userID', 'UserId'],
            'acronym with digit' => ['HTTP2Server', 'Http2Server'],
            'snake case with acronym' => ['not_AVAILABLE_yet', 'NotAvailableYet'],
        ];
    }

    /**
     * When two anyOf branches both point to the same $ref definition carrying an enum, the
     * branches share a single underlying Property via the SchemaDefinition cache. The first
     * branch has the EnumFilter applied; when the post-processor reaches the second branch,
     * hasEnumFilterAlreadyApplied() returns true and skips re-conversion. Exactly one enum
     * class must be generated and the property must accept valid enum values.
     */
    public function testEnumFilterNotAppliedTwiceWhenTwoBranchesShareSameRef(): void
    {
        $this->addPostProcessor();

        $className = $this->generateClassFromFile('EnumRefSharedByTwoBranches.json');

        $this->assertGeneratedEnums(1);

        // Both branches share the same $ref and therefore the same enum definition.
        // Generation must succeed and valid enum values must be accepted.
        $object = new $className(['state' => 'active']);
        $this->assertNotNull($object->getState());
    }

    /**
     * Enum branches of a composition on a property which declares `type: string` are converted to
     * enum classes, and the type of the property is derived from the branches again afterwards.
     * The property returns an enum object, so the type hint has to name the enum classes next to
     * the string. Narrowing the branch types to the declared string would drop the classes and
     * leave a getter which returns an enum under a `?string` type hint (a TypeError on read).
     */
    public function testEnumBranchesUnderDeclaredStringTypeKeepTheEnumClassesInTheTypeHint(): void
    {
        $this->addPostProcessor();

        $className = $this->generateClassFromFile(
            'EnumAnyOfBranchesUnderDeclaredStringType.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        $this->assertGeneratedEnums(2);

        $returnTypeNames = $this->getReturnTypeNames($className, 'getState');
        $this->assertCount(4, $returnTypeNames);
        $this->assertContains('string', $returnTypeNames);
        $this->assertContains('null', $returnTypeNames);
        $this->assertCount(2, preg_grep('/State(_1)?$/', $returnTypeNames));

        foreach (['active', 'inactive', 'pending'] as $state) {
            $this->assertNotNull((new $className(['state' => $state]))->getState());
        }
    }

    /**
     * A definition which references itself through the items of an array leads back to a property which is converted
     * already. The conversion has to end there, with and without an enum inside the recursion, and an enum inside the
     * recursion is converted once for every level.
     */
    public function testEnumInRecursiveDefinitionsIsMappedOnEveryLevel(): void
    {
        $this->addPostProcessor();

        $className = $this->generateClassFromFile(
            'EnumInRecursiveDefinitions.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $this->assertGeneratedEnums(1);

        // a recursive array without an enum isn't changed
        $this->assertSame([[], [[]]], (new $className(['listWithoutEnum' => [[], [[]]]]))->getListWithoutEnum());

        // the value itself and the items of each level are mapped to the same enum
        $object = new $className(['tree' => 'oak', 'forest' => ['birch', ['oak', ['birch']]]]);
        $oak = $object->getTree();
        $this->assertInstanceOf(UnitEnum::class, $oak);
        $this->assertSame('oak', $oak->value);
        $birch = $oak::from('birch');
        $this->assertSame([$birch, [$oak, [$birch]]], $object->getForest());

        // the setter accepts the raw values and the enum on each level
        $object->setTree([$birch, ['oak']]);
        $this->assertSame([$birch, [$oak]], $object->getTree());

        // the property the recursion leads back to has the type hint of the same composition without a recursion
        $this->assertEqualsCanonicalizing(
            ['array', 'string', $oak::class, 'null'],
            $this->getReturnTypeNames($object, 'getTree'),
        );

        // a value which is no value of the enum is rejected on each level
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => 'elm'],
            AnyOfException::class,
            <<<'MSG'
            Invalid value for 'tree' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Invalid type for 'tree': requires 'array', got 'string'
              - Composition element #2: Failed
                * Value for 'tree' must be one of ["oak","birch",null], got "elm"
            MSG,
        );

        $enumName = (new ReflectionEnum($oak))->getShortName();
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['oak', 'elm']],
            AnyOfException::class,
            <<<MSG
            Invalid value for 'tree' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Invalid items in array 'tree':
                  - invalid item #1
                    * Invalid value for 'tree' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Invalid type for 'tree': requires 'array', got 'string'
                      - Composition element #2: Failed
                        * Value for 'tree' must be one of ["oak","birch"], got "elm"
              - Composition element #2: Failed
                * Invalid type for 'tree': requires ['$enumName', 'string'], got 'array'
            MSG,
        );
    }

    private function draftAwareEnumConfig(): array
    {
        $draft = DraftRunContext::getDraftForDataName(static::class, $this->name(), (string) $this->dataName());
        $suffix = $draft !== null ? '_' . preg_replace('/[^a-zA-Z0-9]/', '', $draft->label()) : '';

        return [
            TEST_BASE_DIR . DIRECTORY_SEPARATOR . 'Enum' . $suffix,
            'Enum' . $suffix,
        ];
    }

    private function addPostProcessor(): void
    {
        $this->modifyModelGenerator = function (ModelGenerator $generator): void {
            [$enumDir, $enumNamespace] = $this->draftAwareEnumConfig();
            $generator->addPostProcessor(new EnumPostProcessor($enumDir, $enumNamespace));
        };
    }

    private function assertGeneratedEnums(int $expectedGeneratedEnums): void
    {
        [$dir] = $this->draftAwareEnumConfig();
        $files = array_diff(scandir($dir), ['.', '..']);

        $this->assertCount($expectedGeneratedEnums, $files);
    }
}
