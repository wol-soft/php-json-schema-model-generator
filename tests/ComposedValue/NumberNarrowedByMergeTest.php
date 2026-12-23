<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\RecordingLogger;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;

/**
 * A `number` property merged with an `integer` declaration of the same property (an allOf branch of the object, the
 * sibling of a `$ref`, a matching pattern property) is narrowed to an int property. It gets the type check of the int,
 * casts an integral float to the int, and an integer default stays the int the schema declares (NumberRetyper). The
 * range keywords and the enum / const of the number judge a number by its value, so they apply to the int as they
 * are.
 */
#[ApplicableDrafts]
class NumberNarrowedByMergeTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * ranged: the minimum and multipleOf of the number keep applying to the int, so 3 and 7 are rejected.
     *
     * defaulted: the default 6, cast to the float 6.0 for the number, is the int 6 of the int property. Keeping the
     * float made the getter of the int property throw a TypeError whenever the property was absent.
     *
     * integerWithNumberBranch: an integer merged with a number keeps its int and gets the multipleOf of the number.
     *
     * enumerated / constant: the enum and const compare the int 1 (5) with the literal by its value.
     * floatDefaulted: the integral float default 5.0 of the number is the int 5 of the int property.
     */
    public function testNumberNarrowedToIntByAnAllOfBranchIsRetyped(): void
    {
        $className = $this->generateClassFromFile(
            'RootPropertyNarrowedByAllOfBranch.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $this->assertSame(['int', 'null'], $this->getReturnTypeNames($className, 'getRanged'));
        $this->assertSame(8, (new $className(['ranged' => 8]))->getRanged());
        $this->assertSame(10, (new $className(['ranged' => 8]))->setRanged(10)->getRanged());

        $this->assertSame(6, (new $className([]))->getDefaulted());

        $this->assertSame(8, (new $className(['integerWithNumberBranch' => 8]))->getIntegerWithNumberBranch());
        $this->assertSame(1, (new $className(['enumerated' => 1]))->getEnumerated());
        $this->assertSame(5, (new $className(['constant' => 5]))->getConstant());
        $this->assertSame(5, (new $className([]))->getFloatDefaulted());

        $rejectedInputs = [
            [['ranged' => 3], "Value for 'ranged' must not be smaller than 5"],
            // Implicit null lets the optional property accept null as well.
            [['enumerated' => 2], "Value for 'enumerated' must be one of [1,2.5,null], got 2"],
            [['ranged' => 7], "Value for 'ranged' must be a multiple of 2"],
            // even, so the multipleOf of the allOf branch holds and the minimum of the property decides
            [['integerWithNumberBranch' => 4], "Value for 'integerWithNumberBranch' must not be smaller than 5"],
        ];

        foreach ($rejectedInputs as [$input, $expectedMessage]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                $input,
                ValidationException::class,
                $expectedMessage,
            );
        }

        try {
            (new $className(['ranged' => 8]))->setRanged(3);
            $this->fail('Expected a ValidationException for the setter');
        } catch (ValidationException $exception) {
            $this->assertSame("Value for 'ranged' must not be smaller than 5", $exception->getMessage());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['ranged' => 8.5],
            ValidationException::class,
            <<<'ERROR'
            Invalid value for '%class%' declined by composition constraint
              Requires to match all composition elements but matched 0 elements
              - Composition element #1: Failed
                * Invalid type for 'ranged': requires 'int', got 'double'
            ERROR,
        );
    }

    /**
     * In the drafts which apply the siblings of a `$ref`, an `integer` sibling narrows the referenced number: the range
     * keywords of the definition apply to the int.
     *
     * defaulted: the sibling and the definition both declare the default 5, which the number renders as 5.0. The
     * defaults are compared by their JSON value, so they don't conflict, and the int property keeps the int 5.
     * Comparing the rendered defaults was rejected: '5' and '5.0' failed the generation with "Conflicting default
     * values" although both declarations state the same value.
     *
     * enumerated / constant: the enum and const of the definition compare the int 1 with the literal by its value.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testNumberNarrowedToIntByAReferenceSiblingIsRetyped(): void
    {
        $className = $this->generateClassFromFile(
            'ReferenceSiblingNarrowsNumber.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertSame(['int', 'null'], $this->getReturnTypeNames($className, 'getRanged'));
        $this->assertSame(8, (new $className(['ranged' => 8]))->getRanged());
        $this->assertSame(5, (new $className([]))->getDefaulted());

        // A default declared only by the definition is restored to the int as well. Reading the default from the
        // schema of the property was rejected: next to a `$ref` it holds the siblings only, so the default stayed the
        // float the number cast it to and was reported as no integer.
        $this->assertSame(5, (new $className([]))->getDefinitionDefaulted());
        $this->assertSame(7, (new $className([]))->getDefinitionFloatDefaulted());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['ranged' => 4],
            ValidationException::class,
            "Value for 'ranged' must not be smaller than 5",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['ranged' => 7],
            ValidationException::class,
            "Value for 'ranged' must be a multiple of 2",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['ranged' => 8.5],
            ValidationException::class,
            "Invalid type for 'ranged': requires 'int', got 'double'",
        );

        $this->assertSame(1, (new $className(['enumerated' => 1]))->getEnumerated());
        $this->assertSame(5, (new $className(['constant' => 5]))->getConstant());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['enumerated' => 2],
            ValidationException::class,
            "Value for 'enumerated' must be one of [1,2.5,null], got 2",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['constant' => 6],
            ValidationException::class,
            "Value for 'constant' must be 5, got 6",
        );
    }

    /**
     * A pattern property matching a declared property applies to it like an allOf branch, so its `integer` narrows the
     * number like the merges above. The property gets the type check of the int: a pattern property has no schema of
     * the property to rebuild the type-specific keywords from, so leaving the type check to that rebuild was rejected,
     * the property accepted every value itself.
     *
     * The enum value 2.5 can never be accepted by the int property. It is reported as the values are validated once the
     * pattern property narrowed the type: validating them before was rejected, against the number 2.5 looked valid.
     */
    public function testNumberNarrowedToIntByAPatternPropertyIsRetyped(): void
    {
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFile(
            'PatternPropertyNarrowsNumber.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setLogger($recordingLogger),
        );

        $this->assertTrue(
            $this->hasLogEntry(
                $recordingLogger->getEntries(),
                'warning',
                "Enum value {value} of property '{property}' in file {file} violates {violation} and can never be"
                    . ' accepted',
                ['value' => '2.5', 'property' => 'enumerated', 'violation' => "'type' 'integer'"],
            ),
            'Expected the enum value 2.5 of the narrowed property to be reported',
        );

        $this->assertSame(['int', 'null'], $this->getReturnTypeNames($className, 'getRanged'));
        $this->assertSame(8, (new $className(['ranged' => 8]))->getRanged());
        $this->assertSame(1, (new $className(['enumerated' => 1]))->getEnumerated());
        $this->assertSame(6, (new $className([]))->getDefaulted());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['ranged' => 4],
            ValidationException::class,
            "Value for 'ranged' must not be smaller than 5",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['ranged' => 7],
            ValidationException::class,
            "Value for 'ranged' must be a multiple of 2",
        );
        $this->assertSame(8, (new $className(['ranged' => 8.0]))->getRanged());
        // the pattern property validates the object before the property validates itself
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['ranged' => 7.5],
            ValidationException::class,
            <<<'ERROR'
            Provided JSON for '%class%' contains invalid pattern properties
              - invalid property 'ranged' matching pattern '^(ranged|enumerated|defaulted)$'
                * Invalid type for 'pattern property': requires 'int', got 'double'
            ERROR,
        );
    }

    /**
     * A nullable number narrowed by a nullable integer stays nullable. The merge replaces the type check of the number
     * by the check of the narrowed type, which has to accept null explicitly where no implicit null lets it pass (a
     * required property): an int-only check rejected the null both declarations allow.
     */
    public function testRequiredNullableNumberNarrowedToIntAcceptsNull(): void
    {
        $className = $this->generateClassFromFile(
            'RequiredNullableNumberNarrowedToInt.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertSame(['int', 'null'], $this->getReturnTypeNames($className, 'getNarrowedByPattern'));
        $this->assertSame(['int', 'null'], $this->getReturnTypeNames($className, 'getNarrowedByAllOf'));
        // The annotations follow the narrowed type, not the number the type list declares
        $this->assertSame('int|null', $this->getReturnTypeAnnotation($className, 'getNarrowedByPattern'));
        $this->assertSame('int|null', $this->getReturnTypeAnnotation($className, 'getNarrowedByAllOf'));

        $object = new $className(['narrowedByPattern' => null, 'narrowedByAllOf' => null]);
        $this->assertNull($object->getNarrowedByPattern());
        $this->assertNull($object->getNarrowedByAllOf());

        $object = new $className(['narrowedByPattern' => 8.0, 'narrowedByAllOf' => 8.0]);
        $this->assertSame(8, $object->getNarrowedByPattern());
        $this->assertSame(8, $object->getNarrowedByAllOf());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['narrowedByPattern' => 7.5, 'narrowedByAllOf' => 8],
            ValidationException::class,
            <<<'ERROR'
            Provided JSON for '%class%' contains invalid pattern properties
              - invalid property 'narrowedByPattern' matching pattern '^narrowedByPattern$'
                * Invalid type for 'pattern property': requires ['int', 'null'], got 'double'
            ERROR,
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['narrowedByPattern' => 8, 'narrowedByAllOf' => 7.5],
            ValidationException::class,
            <<<'ERROR'
            Invalid value for '%class%' declined by composition constraint
              Requires to match all composition elements but matched 0 elements
              - Composition element #1: Failed
                * Invalid type for 'narrowedByAllOf': requires ['int', 'null'], got 'double'
            ERROR,
        );
    }

    /**
     * The narrowed type accepts null only if both declarations allow it. The type of an optional property may be
     * nullable without a declared null: a composition marks it, as the getter returns null for an absent property.
     * Taking null over from the type was rejected for that reason, the properties accepted a null no declaration
     * allows.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testOptionalNumberNarrowedToIntRejectsANullNotAllowedByBothDeclarations(): void
    {
        $className = $this->generateClassFromFile(
            'NumberNarrowedToIntRejectingNull.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
            implicitNull: false,
        );

        $object = new $className([
            'withACompositionNextToTheReference' => 3.0,
            'withACompositionMatchingAPattern' => 3.0,
            'object' => ['withNullNextToTheReference' => 3.0, 'withACompositionNextToTheReference' => 3.0],
        ]);
        $this->assertSame(3, $object->getWithACompositionNextToTheReference());
        $this->assertSame(3, $object->getWithACompositionMatchingAPattern());
        $this->assertSame(3, $object->getObject()->getWithNullNextToTheReference());
        $this->assertSame(3, $object->getObject()->getWithACompositionNextToTheReference());
        // The annotation follows the narrowed type, not the number the referenced type list declares
        $this->assertSame(
            'int|null',
            $this->getReturnTypeAnnotation($object->getObject(), 'getWithNullNextToTheReference'),
        );

        $emptyObject = new $className(['object' => []]);
        $this->assertNull($emptyObject->getWithACompositionNextToTheReference());
        $this->assertNull($emptyObject->getWithACompositionMatchingAPattern());
        $this->assertNull($emptyObject->getObject()->getWithNullNextToTheReference());
        $this->assertNull($emptyObject->getObject()->getWithACompositionNextToTheReference());

        foreach (['withACompositionNextToTheReference', 'withACompositionMatchingAPattern'] as $propertyName) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => null],
                InvalidTypeException::class,
                "Invalid type for '$propertyName': requires 'int', got 'NULL'",
            );
        }

        foreach (['withNullNextToTheReference', 'withACompositionNextToTheReference'] as $propertyName) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['object' => [$propertyName => null]],
                NestedObjectException::class,
                <<<ERROR
                Invalid nested object for property 'object':
                  - Invalid type for '$propertyName': requires 'int', got 'NULL'
                ERROR,
            );
        }
    }
}
