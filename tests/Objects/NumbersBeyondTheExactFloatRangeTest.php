<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Exception\ComposedValue\NotException;
use PHPModelGenerator\Exception\Generic\EnumException;
use PHPModelGenerator\Exception\Generic\InvalidConstException;
use PHPModelGenerator\Exception\Number\ExclusiveMinimumException;
use PHPModelGenerator\Exception\Number\MaximumException;
use PHPModelGenerator\Exception\Number\MultipleOfException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;

/**
 * A float holds every integer exactly only up to 2^53, a PHP int only up to PHP_INT_MAX. JSON Schema judges a number
 * by its mathematical value. The value of a number property is cast to float before it is validated, so beyond 2^53
 * the keywords judge the rounded value, and the integer type check requires the value to fit into an int.
 *
 * Known gaps: the tests turn green by themselves as soon as the numbers are judged by their value.
 */
#[ApplicableDrafts]
class NumbersBeyondTheExactFloatRangeTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * The const / enum literals of a number property are converted to float like the value, 9007199254740993
     * becomes 9007199254740992.0, and the generator rejects the schema as never valid.
     */
    public function testConstAndEnumOfANumberBeyondTheExactFloatRangeAreGenerated(): void
    {
        try {
            $className = $this->generateClassFromFile('ConstAndEnum.json');
        } catch (SchemaException $exception) {
            // Only the known rejection ends the test incomplete, any other SchemaException is a new defect
            if (!str_contains($exception->getMessage(), 'can never be valid')) {
                throw $exception;
            }

            $this->markTestIncomplete(
                'Known gap: a number const / enum beyond 2^53 is rejected as never valid at generation time.',
            );
        }

        new $className([
            'constValue' => 9007199254740993,
            'enumValue' => 9007199254740993,
            'constItems' => [9007199254740993],
        ]);

        // The provided neighbour is rendered as provided or as the float of the number property: which one depends on
        // where the fix casts the value
        $constException = $this->catchException(static fn() => new $className(['constValue' => 9007199254740992]));
        $this->assertInstanceOf(InvalidConstException::class, $constException);
        $this->assertMatchesRegularExpression(
            "/^Value for 'constValue' must be 9007199254740993, got 9007199254740992(\.0)?$/",
            $constException->getMessage(),
        );

        $enumException = $this->catchException(static fn() => new $className(['enumValue' => 9007199254740992]));
        $this->assertInstanceOf(EnumException::class, $enumException);
        $this->assertMatchesRegularExpression(
            "/^Value for 'enumValue' must be one of \[9007199254740993\], got 9007199254740992(\.0)?$/",
            $enumException->getMessage(),
        );
    }

    /**
     * Beyond 2^53 the rounded float passes values the keyword excludes (maximum, multipleOf) and fails values the
     * keyword accepts (enum, exclusiveMinimum). A whole float beyond the int range is an integer, the integer type
     * check of a not rejects it although the not doesn't store the value.
     */
    public function testNumbersBeyondTheExactFloatRangeAreValidatedByTheirValue(): void
    {
        $className = $this->generateClassFromFile('Keywords.json');
        $knownGaps = [];

        foreach (['mixedEnum', 'exclusiveMinimum'] as $property) {
            try {
                new $className([$property => 9007199254740993]);
            } catch (EnumException | ExclusiveMinimumException) {
                $knownGaps[] = "'$property' rejects 9007199254740993";
            }
        }

        // property => [invalid value, exception class, message]
        $invalidValues = [
            'maximum' => [
                9007199254740993,
                MaximumException::class,
                "Value for 'maximum' must not be larger than 9007199254740992",
            ],
            'multipleOf' => [
                9007199254740993,
                MultipleOfException::class,
                "Value for 'multipleOf' must be a multiple of 2",
            ],
            'notInteger' => [
                1e19,
                NotException::class,
                <<<'MSG'
                Invalid value for 'notInteger' declined by composition constraint
                  Requires to match none composition element but matched 1 element
                  - Composition element #1: Valid
                MSG,
            ],
        ];

        foreach ($invalidValues as $property => [$value, $exceptionClass, $message]) {
            try {
                new $className([$property => $value]);
                $knownGaps[] = "'$property' accepts " . var_export($value, true);
            } catch (ValidationException $exception) {
                $this->assertInstanceOf($exceptionClass, $exception);
                $this->assertSame($message, $exception->getMessage());
            }
        }

        if ($knownGaps !== []) {
            $this->markTestIncomplete('Known gap: ' . implode(', ', $knownGaps));
        }
    }
}
