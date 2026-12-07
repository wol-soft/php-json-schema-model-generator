<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\RecordingLogger;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;

/**
 * A `number` property merged with an `integer` declaration of the same property (an allOf branch of the object, the
 * sibling of a `$ref`) is narrowed to an int property. It is retyped like a number narrowed by its own composition
 * (NumberRetyper): the int-to-float cast is removed, the type check and the range keywords of the number are rebuilt
 * for the int, and an integer default stays the int the schema declares.
 */
#[ApplicableDrafts]
class NumberNarrowedByMergeTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * ranged: the minimum and multipleOf of the number keep applying to the int. Only removing the cast (and the type
     * check) was rejected: the number keywords are guarded by is_float, so they silently stopped applying and 3 and 7
     * were accepted.
     *
     * defaulted: the default 6, cast to the float 6.0 for the number, is the int 6 of the int property. Keeping the
     * float made the getter of the int property throw a TypeError whenever the property was absent.
     *
     * integerWithNumberBranch: an integer merged with a number keeps its int and gets the multipleOf of the number.
     *
     * enumerated / constant: the enum and const built for the float the number held are built again for the int, so
     * they compare the int 1 (5) with the int literal. floatDefaulted: the integral float default 5.0 of the number is
     * the int 5 of the int property.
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
     * enumerated / constant: the enum and const of the definition were built for the float the number held. They are
     * built again for the int, so they compare the int 1 with the int literal. Keeping them built for the float was
     * rejected: they compared the int with the float (1.0, 5.0) and rejected every value.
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
     * number like the merges above. Only removing the cast was rejected (it was all a pattern property did): the range
     * keywords guarded by is_float stopped applying (3 was accepted), and the enum literals the number cast to float
     * no longer matched the int (1 was rejected as not one of [1, 2.5]).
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
    }
}
