<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use ReflectionProperty;

/**
 * JSON Schema compares numbers by their value: 1 and 1.0 are the same number, so a value equal to an `enum` or
 * `const` literal of the other numeric PHP type (int / float) matches the literal. The generated checks compare
 * strictly, so the value and the literals are brought to the same type before:
 *
 * - A property whose type check admits a single numeric type (a `number`, which casts an int to float, or an
 *   `integer`) compares against its literals converted to that type at generation time.
 * - Any other property (untyped, `int | float`) replaces a value equal to a literal of the other numeric type with
 *   that literal before the validation, in the constructor and in the setter; the raw model data keeps the input.
 *
 * Comparing loosely (`==`) instead was rejected: it accepts values the generated type hint doesn't (e.g. 5.0 for the
 * `int` hint of `{"const": 5}`), so the getter would throw a TypeError. Replacing the value with the literal also for
 * a `number` or `integer` property was rejected: a `number` would store the int literal behind its `float` hint.
 */
#[ApplicableDrafts]
class NumericLiteralEqualityTest extends AbstractPHPModelGeneratorTestCase
{
    public function testValueEqualToANumericLiteralOfTheOtherNumericTypeMatchesTheLiteral(): void
    {
        $className = $this->generateClassFromFile(
            'NumericEnumAndConst.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        // property => [[input, expected stored value], ...]
        $acceptedValues = [
            'numberEnum' => [[1, 1.0], [2.5, 2.5]],
            'integerEnum' => [[1, 1], [2, 2]],
            'untypedEnum' => [[1.0, 1], [1, 1], [2.5, 2.5]],
            'untypedMixedEnum' => [[1, 1.0], [1.0, 1.0], ['a', 'a']],
            // number with an integer and a number branch: an int | float property without a cast
            'intOrFloatEnum' => [[1, 1.0], [1.0, 1.0], [2.5, 2.5]],
            // number narrowed to int by the allOf
            'narrowedEnum' => [[1, 1]],
            // number narrowed to int by an allOf branch of the object declaring the property again
            'narrowedByAllOfBranch' => [[1, 1]],
            'constNarrowedByAllOfBranch' => [[5, 5]],
            'multiTypeEnum' => [[1, 1.0], [1.0, 1.0], ['a', 'a']],
            'numberConst' => [[5, 5.0], [5.0, 5.0]],
            'integerConst' => [[5, 5]],
            'untypedConst' => [[5.0, 5], [5, 5]],
            'intOrFloatConst' => [[1, 1.0], [1.0, 1.0]],
        ];

        foreach ($acceptedValues as $propertyName => $cases) {
            foreach ($cases as [$input, $expectedValue]) {
                $object = new $className([$propertyName => $input]);

                $this->assertSame(
                    $expectedValue,
                    $object->{'get' . ucfirst($propertyName)}(),
                    sprintf('Unexpected value of %s for the input %s', $propertyName, var_export($input, true)),
                );
                $this->assertSame(
                    [$propertyName => $input],
                    (new ReflectionProperty($object, '_rawModelDataInput'))->getValue($object),
                    "The raw model data of $propertyName keeps the input",
                );
            }
        }

        // A branch compares its own literals: 1 matches the 1.0 of the enum branch.
        $this->assertNotNull(new $className(['branchEnum' => 1]));

        // The setter replaces the value like the constructor. The setters of the number and integer properties need
        // nothing beyond their parameter type, which PHP converts the value to.
        $object = new $className([]);
        $this->assertSame(1, $object->setUntypedEnum(1.0)->getUntypedEnum());
        $this->assertSame(1.0, $object->setIntOrFloatEnum(1)->getIntOrFloatEnum());
        $this->assertSame(1.0, $object->setIntOrFloatConst(1)->getIntOrFloatConst());

        // An integer default of an enum listing the float is valid and cast like the input.
        $this->assertSame(1.0, $object->getEnumWithDefault());

        // A const of a number is typed by the number, not by the int literal.
        $this->assertEqualsCanonicalizing(['float', 'null'], $this->getReturnTypeNames($className, 'getNumberConst'));
        $this->assertEqualsCanonicalizing(['int', 'null'], $this->getReturnTypeNames($className, 'getIntegerConst'));
        $this->assertEqualsCanonicalizing(['int', 'null'], $this->getReturnTypeNames($className, 'getUntypedConst'));

        // property => [input, expected message]
        $rejectedValues = [
            'numberEnum' => [2, "Value for 'numberEnum' must be one of [1,2.5,null], got 2"],
            'untypedEnum' => [2.0, "Value for 'untypedEnum' must be one of [1,2.5,null], got 2"],
            'intOrFloatEnum' => [2, "Value for 'intOrFloatEnum' must be one of [1,2.5,null], got 2"],
            'narrowedByAllOfBranch' => [2, "Value for 'narrowedByAllOfBranch' must be one of [1,2.5,null], got 2"],
            'numberConst' => [6, "Value for 'numberConst' must be 5, got 6"],
            'untypedConst' => [6.0, "Value for 'untypedConst' must be 5, got 6"],
        ];

        foreach ($rejectedValues as $propertyName => [$input, $expectedMessage]) {
            try {
                new $className([$propertyName => $input]);
                $this->fail("Expected a ValidationException for $propertyName");
            } catch (ValidationException $exception) {
                $this->assertSame($expectedMessage, $exception->getMessage());
            }
        }
    }

    /**
     * A number merged with a sibling `integer` declaration of a `$ref` (in the drafts which apply the siblings of a
     * `$ref`) is narrowed to an int property after its enum and const were built for the float the number held. They
     * are built again for the int, so they compare the int 1 with the int literal. Keeping them built for the float
     * was rejected: they compared the int with the float (1.0, 5.0) and rejected every value.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testEnumAndConstOfANumberNarrowedToIntByAReferenceSiblingCompareTheInt(): void
    {
        $className = $this->generateClassFromFile(
            'NumericLiteralNarrowedByReferenceSibling.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertSame(1, (new $className(['narrowedByReferenceSibling' => 1]))->getNarrowedByReferenceSibling());
        $this->assertSame(
            5,
            (new $className(['constNarrowedByReferenceSibling' => 5]))->getConstNarrowedByReferenceSibling(),
        );

        // property => [input, expected message]
        $rejectedValues = [
            'narrowedByReferenceSibling' => [
                2,
                "Value for 'narrowedByReferenceSibling' must be one of [1,2.5,null], got 2",
            ],
            'constNarrowedByReferenceSibling' => [6, "Value for 'constNarrowedByReferenceSibling' must be 5, got 6"],
        ];

        foreach ($rejectedValues as $propertyName => [$input, $expectedMessage]) {
            try {
                new $className([$propertyName => $input]);
                $this->fail("Expected a ValidationException for $propertyName");
            } catch (ValidationException $exception) {
                $this->assertSame($expectedMessage, $exception->getMessage());
            }
        }
    }
}
