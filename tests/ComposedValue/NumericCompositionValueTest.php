<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;

/**
 * A number is stored in the PHP form the final type of the storing property decides (int: a whole float becomes an
 * int, float: an int becomes a float, int | float: as provided), while the schemas which only validate the value (the
 * branches of a composition, then / else, not) judge it by its value: an `integer` schema accepts a whole float, the
 * range keywords check an int and a float alike, and no branch casts. Casting in the branches was rejected: a
 * composition stores the value of the branch which matched, so an `integer` branch of an `int | float` property
 * stored 5 for the input 5.0 behind `[integer, number]`, but 5.0 behind `[number, integer]`.
 */
#[ApplicableDrafts]
class NumericCompositionValueTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * - rangedIntegerBranch, multipleOfIntegerBranch: the range keywords of an `integer` branch check a whole float
     *   (5.0 exceeds the maximum 3, 3.0 is no multiple of 2), the ones of a `number` branch an int (5 is below 10).
     * - nestedIntegerBranch: the integer branch of a nested anyOf doesn't cast either.
     * - multiTypeBranch: the integer variant of a type list branch doesn't cast.
     * - integerOrFraction: 1.0 matches the integer branch only, so oneOf accepts it (it matched no branch while the
     *   integer branch checked for a PHP int).
     * - typeListThenInteger: the `then` schema of a type list holding int and float doesn't cast.
     * - numberNarrowedToInteger, integerWithNumberBranch, integerItems: an int property holds a whole float as the
     *   int, also behind a number branch, which doesn't turn the int into a float.
     */
    public function testNumbersAreStoredInTheFormOfTheStoringPropertyAndValidatedByValue(): void
    {
        $className = $this->generateClassFromFile(
            'NumbersInCompositions.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $intOrFloatGetters = [
            'getRangedIntegerBranch',
            'getMultipleOfIntegerBranch',
            'getNestedIntegerBranch',
            'getMultiTypeBranch',
            'getIntegerOrFraction',
            'getTypeListThenInteger',
        ];

        foreach ($intOrFloatGetters as $getter) {
            $this->assertEqualsCanonicalizing(['int', 'float', 'null'], $this->getReturnTypeNames($className, $getter));
        }

        foreach (['getNumberNarrowedToInteger', 'getIntegerWithNumberBranch'] as $getter) {
            $this->assertEqualsCanonicalizing(['int', 'null'], $this->getReturnTypeNames($className, $getter));
        }

        // property => [[input, stored value], ...]
        $acceptedValues = [
            'rangedIntegerBranch' => [[2, 2], [2.0, 2.0], [12, 12], [12.0, 12.0]],
            'multipleOfIntegerBranch' => [[4, 4], [4.0, 4.0], [101, 101]],
            'nestedIntegerBranch' => [[5, 5], [5.0, 5.0], [5.5, 5.5]],
            'multiTypeBranch' => [[5, 5], [5.0, 5.0]],
            'integerOrFraction' => [[1, 1], [1.0, 1.0], [1.5, 1.5]],
            'typeListThenInteger' => [[5, 5], [5.0, 5.0], [-1.5, -1.5]],
            'numberNarrowedToInteger' => [[5, 5], [5.0, 5]],
            'integerWithNumberBranch' => [[2, 2], [2.0, 2]],
            'integerItems' => [[[1.0, 2], [1, 2]]],
        ];

        foreach ($acceptedValues as $propertyName => $cases) {
            foreach ($cases as [$input, $storedValue]) {
                $this->assertSame(
                    $storedValue,
                    (new $className([$propertyName => $input]))->{'get' . ucfirst($propertyName)}(),
                    sprintf('Stored value of %s for the input %s', $propertyName, var_export($input, true)),
                );
            }
        }

        $invalidInputs = [
            [
                ['rangedIntegerBranch' => 5.0],
                <<<ERROR
                Invalid value for 'rangedIntegerBranch' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Value for 'rangedIntegerBranch' must not be larger than 3
                  - Composition element #2: Failed
                    * Value for 'rangedIntegerBranch' must not be smaller than 10
                ERROR,
            ],
            [
                ['rangedIntegerBranch' => 5],
                <<<ERROR
                Invalid value for 'rangedIntegerBranch' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Value for 'rangedIntegerBranch' must not be larger than 3
                  - Composition element #2: Failed
                    * Value for 'rangedIntegerBranch' must not be smaller than 10
                ERROR,
            ],
            [
                ['multipleOfIntegerBranch' => 3.0],
                <<<ERROR
                Invalid value for 'multipleOfIntegerBranch' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Value for 'multipleOfIntegerBranch' must be a multiple of 2
                  - Composition element #2: Failed
                    * Value for 'multipleOfIntegerBranch' must not be smaller than 100
                ERROR,
            ],
            [
                ['typeListThenInteger' => 5.5],
                <<<ERROR
                Invalid value for 'typeListThenInteger' declined by conditional composition constraint
                  - Condition: Valid
                  - Conditional branch failed:
                    * Invalid type for 'typeListThenInteger': requires 'int', got 'double'
                ERROR,
            ],
            [
                ['numberNarrowedToInteger' => 5.5],
                "Invalid type for 'numberNarrowedToInteger': requires 'int', got 'double'",
            ],
            [
                ['integerWithNumberBranch' => 0],
                <<<ERROR
                Invalid value for 'integerWithNumberBranch' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Value for 'integerWithNumberBranch' must not be smaller than 1
                ERROR,
            ],
        ];

        foreach ($invalidInputs as [$input, $expectedMessage]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                $input,
                ValidationException::class,
                $expectedMessage,
            );
        }
    }

    /**
     * A type list of `integer` and `number` gets the range keywords of both types. As the keywords check a number by
     * its value, the property keeps one validator per keyword: two would report every violation twice when the errors
     * are collected.
     */
    public function testTypeListReportsEveryRangeViolationOnce(): void
    {
        $className = $this->generateClassFromFile(
            'TypeListRange.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        $this->assertSame(4, (new $className(['property' => 4]))->getProperty());
        $this->assertSame(4.0, (new $className(['property' => 4.0]))->getProperty());

        foreach ([1, 1.0] as $input) {
            try {
                new $className(['property' => $input]);
                $this->fail('Expected an ErrorRegistryException for the input ' . var_export($input, true));
            } catch (ErrorRegistryException $exception) {
                $this->assertSame(
                    [
                        "Value for 'property' must not be smaller than 2",
                        "Value for 'property' must be a multiple of 2",
                    ],
                    array_map(
                        static fn(ValidationException $error): string => $error->getMessage(),
                        $exception->getErrors(),
                    ),
                );
            }
        }
    }
}
