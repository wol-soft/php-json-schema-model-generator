<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;
use TypeError;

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
        // The integral float default of an integer is the int, like a const or an enum value of an integer. Keeping
        // the float was rejected: the generated class rejected its own default as no integer.
        $this->assertSame(5, $object->getIntegerWithFloatDefault());
        // The same holds for a number narrowed to int by its allOf or by an allOf branch of the object, while an
        // int | float keeps the float it hands out for the input 5.0 as well.
        $this->assertSame(5, $object->getNarrowedWithFloatDefault());
        $this->assertSame(5, $object->getNarrowedByAllOfBranchWithFloatDefault());
        $this->assertSame(5.0, $object->getIntOrFloatWithFloatDefault());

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
     * The value normalization is applied to the value the property holds, here the instance of the nested object built
     * from an array input. The input is evaluated once: repeating it in every arm of the normalization was rejected,
     * the nested object was built once per arm, and an invalid one was reported once per arm.
     */
    public function testValueNormalizationBuildsTheNestedObjectOnce(): void
    {
        $className = $this->generateClassFromFile(
            'NumericLiteralOfAnObjectProperty.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        $this->assertSame(1, (new $className(['objectOrNumberEnum' => 1.0]))->getObjectOrNumberEnum());

        try {
            new $className(['objectOrNumberEnum' => ['name' => 5]]);
            $this->fail('Expected an ErrorRegistryException for the invalid nested object');
        } catch (ErrorRegistryException $exception) {
            // The enum is checked against the exception the failed instantiation leaves as the value, which is a
            // separate defect of every nested object property with an enum: its message renders the exception.
            $this->assertMatchesRegularExpression(
                '/^' . preg_quote(
                    <<<'MSG'
                    Invalid nested object for property 'objectOrNumberEnum':
                      - Invalid type for 'name': requires 'string', got 'integer'
                    Value for 'objectOrNumberEnum' must be one of [1,{"name":"a"},null], got {"errors":
                    MSG,
                    '/',
                ) . '.*}$/',
                $exception->getMessage(),
            );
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

    private const string REJECTED = 'rejected';
    private const string TYPE_ERROR = 'TypeError';
    private const array ENUM_INPUTS = [1, 1.0, 1.5, 2, 2.0, 2.5, 'a'];
    private const array CONST_INPUTS = [5, 5.0, 5.5, 'a'];

    /**
     * Every combination of a property type (`integer`, `number`, `["integer", "number"]`, a `number` retyped to
     * int | float by an integer and a number anyOf branch, untyped) with the value sets of an enum (only ints, only
     * fractional floats, only floats equal to ints, ints and floats, a float equal to an int and a fractional float, no
     * numbers) and a const (an int, a fractional float, a float equal to an int, a string). The combinations which can
     * never be valid are rejected at generation time (see testNumericTypeCombinationWhichCanNeverBeValidIsRejected).
     *
     * Per property: the getter type, the setter parameter type, then for every input (ENUM_INPUTS or CONST_INPUTS) the
     * value the getter returns after the constructor and after the setter received the input, REJECTED for a
     * ValidationException and TYPE_ERROR for a setter parameter which doesn't accept the input (this file declares
     * strict types). Implicit null is disabled, so the setters are not nullable, except the one of the retyped number,
     * whose composition-typed setter is nullable (a known gap tracked separately).
     *
     * The rules the table follows: a `number` stores a float, an `integer` an int (it rejects 1.0, a known gap), and a
     * property without a single numeric type stores the enum / const value the input equals.
     */
    public function testNumericTypeMatrix(): void
    {
        $className = $this->generateClassFromFile(
            'NumericTypeMatrix.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
            implicitNull: false,
        );

        foreach (self::numericTypeMatrix() as $propertyName => [$getterType, $setterType, $constructed, $set]) {
            $getter = 'get' . ucfirst($propertyName);
            $setter = 'set' . ucfirst($propertyName);
            $inputs = str_contains($propertyName, 'Const') ? self::CONST_INPUTS : self::ENUM_INPUTS;

            $this->assertSame($getterType, (string) (new ReflectionMethod($className, $getter))->getReturnType());
            $this->assertSame(
                $setterType,
                (string) (new ReflectionMethod($className, $setter))->getParameters()[0]->getType(),
            );

            foreach ($inputs as $index => $input) {
                $context = sprintf('%s with the input %s', $propertyName, var_export($input, true));

                try {
                    $constructedValue = (new $className([$propertyName => $input]))->$getter();
                } catch (ValidationException) {
                    $constructedValue = self::REJECTED;
                }

                try {
                    $setValue = (new $className([]))->$setter($input)->$getter();
                } catch (ValidationException) {
                    $setValue = self::REJECTED;
                } catch (TypeError) {
                    $setValue = self::TYPE_ERROR;
                }

                $this->assertSame($constructed[$index], $constructedValue, "Constructor: $context");
                $this->assertSame($set[$index], $setValue, "Setter: $context");
            }
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array, 3: array}>
     */
    private static function numericTypeMatrix(): array
    {
        return [
            'integerOnlyInts' => [
                '?int',
                'int',
                [1, self::REJECTED, self::REJECTED, 2, self::REJECTED, self::REJECTED, self::REJECTED],
                [1, self::TYPE_ERROR, self::TYPE_ERROR, 2, self::TYPE_ERROR, self::TYPE_ERROR, self::TYPE_ERROR],
            ],
            'integerIntegralFloats' => [
                '?int',
                'int',
                [1, self::REJECTED, self::REJECTED, 2, self::REJECTED, self::REJECTED, self::REJECTED],
                [1, self::TYPE_ERROR, self::TYPE_ERROR, 2, self::TYPE_ERROR, self::TYPE_ERROR, self::TYPE_ERROR],
            ],
            'integerIntsAndFloats' => [
                '?int',
                'int',
                [1, self::REJECTED, self::REJECTED, self::REJECTED, self::REJECTED, self::REJECTED, self::REJECTED],
                [
                    1,
                    self::TYPE_ERROR,
                    self::TYPE_ERROR,
                    self::REJECTED,
                    self::TYPE_ERROR,
                    self::TYPE_ERROR,
                    self::TYPE_ERROR,
                ],
            ],
            'integerIntegralFloatAndFloat' => [
                '?int',
                'int',
                [1, self::REJECTED, self::REJECTED, self::REJECTED, self::REJECTED, self::REJECTED, self::REJECTED],
                [
                    1,
                    self::TYPE_ERROR,
                    self::TYPE_ERROR,
                    self::REJECTED,
                    self::TYPE_ERROR,
                    self::TYPE_ERROR,
                    self::TYPE_ERROR,
                ],
            ],
            'integerConstInt' => [
                '?int',
                'int',
                [5, self::REJECTED, self::REJECTED, self::REJECTED],
                [5, self::TYPE_ERROR, self::TYPE_ERROR, self::TYPE_ERROR],
            ],
            'integerConstIntegralFloat' => [
                '?int',
                'int',
                [5, self::REJECTED, self::REJECTED, self::REJECTED],
                [5, self::TYPE_ERROR, self::TYPE_ERROR, self::TYPE_ERROR],
            ],
            'numberOnlyInts' => [
                '?float',
                'float',
                [1.0, 1.0, self::REJECTED, 2.0, 2.0, self::REJECTED, self::REJECTED],
                [1.0, 1.0, self::REJECTED, 2.0, 2.0, self::REJECTED, self::TYPE_ERROR],
            ],
            'numberOnlyFloats' => [
                '?float',
                'float',
                [self::REJECTED, self::REJECTED, 1.5, self::REJECTED, self::REJECTED, 2.5, self::REJECTED],
                [self::REJECTED, self::REJECTED, 1.5, self::REJECTED, self::REJECTED, 2.5, self::TYPE_ERROR],
            ],
            'numberIntegralFloats' => [
                '?float',
                'float',
                [1.0, 1.0, self::REJECTED, 2.0, 2.0, self::REJECTED, self::REJECTED],
                [1.0, 1.0, self::REJECTED, 2.0, 2.0, self::REJECTED, self::TYPE_ERROR],
            ],
            'numberIntsAndFloats' => [
                '?float',
                'float',
                [1.0, 1.0, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::REJECTED],
                [1.0, 1.0, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::TYPE_ERROR],
            ],
            'numberIntegralFloatAndFloat' => [
                '?float',
                'float',
                [1.0, 1.0, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::REJECTED],
                [1.0, 1.0, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::TYPE_ERROR],
            ],
            'numberConstInt' => [
                '?float',
                'float',
                [5.0, 5.0, self::REJECTED, self::REJECTED],
                [5.0, 5.0, self::REJECTED, self::TYPE_ERROR],
            ],
            'numberConstFloat' => [
                '?float',
                'float',
                [self::REJECTED, self::REJECTED, 5.5, self::REJECTED],
                [self::REJECTED, self::REJECTED, 5.5, self::TYPE_ERROR],
            ],
            'numberConstIntegralFloat' => [
                '?float',
                'float',
                [5.0, 5.0, self::REJECTED, self::REJECTED],
                [5.0, 5.0, self::REJECTED, self::TYPE_ERROR],
            ],
            'intOrNumberOnlyInts' => [
                'int|float|null',
                'int|float',
                [1, 1, self::REJECTED, 2, 2, self::REJECTED, self::REJECTED],
                [1, 1, self::REJECTED, 2, 2, self::REJECTED, self::TYPE_ERROR],
            ],
            'intOrNumberOnlyFloats' => [
                'int|float|null',
                'int|float',
                [self::REJECTED, self::REJECTED, 1.5, self::REJECTED, self::REJECTED, 2.5, self::REJECTED],
                [self::REJECTED, self::REJECTED, 1.5, self::REJECTED, self::REJECTED, 2.5, self::TYPE_ERROR],
            ],
            'intOrNumberIntegralFloats' => [
                'int|float|null',
                'int|float',
                [1.0, 1.0, self::REJECTED, 2.0, 2.0, self::REJECTED, self::REJECTED],
                [1.0, 1.0, self::REJECTED, 2.0, 2.0, self::REJECTED, self::TYPE_ERROR],
            ],
            'intOrNumberIntsAndFloats' => [
                'int|float|null',
                'int|float',
                [1, 1, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::REJECTED],
                [1, 1, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::TYPE_ERROR],
            ],
            'intOrNumberIntegralFloatAndFloat' => [
                'int|float|null',
                'int|float',
                [1.0, 1.0, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::REJECTED],
                [1.0, 1.0, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::TYPE_ERROR],
            ],
            'intOrNumberConstInt' => [
                '?int',
                'int',
                [5, 5, self::REJECTED, self::REJECTED],
                [5, self::TYPE_ERROR, self::TYPE_ERROR, self::TYPE_ERROR],
            ],
            'intOrNumberConstFloat' => [
                '?float',
                'float',
                [self::REJECTED, self::REJECTED, 5.5, self::REJECTED],
                [self::REJECTED, self::REJECTED, 5.5, self::TYPE_ERROR],
            ],
            'intOrNumberConstIntegralFloat' => [
                '?float',
                'float',
                [5.0, 5.0, self::REJECTED, self::REJECTED],
                [5.0, 5.0, self::REJECTED, self::TYPE_ERROR],
            ],
            'numberRetypedOnlyInts' => [
                'int|float|null',
                'int|float|null',
                [1, 1, self::REJECTED, 2, 2, self::REJECTED, self::REJECTED],
                [1, 1, self::REJECTED, 2, 2, self::REJECTED, self::TYPE_ERROR],
            ],
            'numberRetypedOnlyFloats' => [
                'int|float|null',
                'int|float|null',
                [self::REJECTED, self::REJECTED, 1.5, self::REJECTED, self::REJECTED, 2.5, self::REJECTED],
                [self::REJECTED, self::REJECTED, 1.5, self::REJECTED, self::REJECTED, 2.5, self::TYPE_ERROR],
            ],
            'numberRetypedIntegralFloats' => [
                'int|float|null',
                'int|float|null',
                [1.0, 1.0, self::REJECTED, 2.0, 2.0, self::REJECTED, self::REJECTED],
                [1.0, 1.0, self::REJECTED, 2.0, 2.0, self::REJECTED, self::TYPE_ERROR],
            ],
            'numberRetypedIntsAndFloats' => [
                'int|float|null',
                'int|float|null',
                [1, 1, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::REJECTED],
                [1, 1, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::TYPE_ERROR],
            ],
            'numberRetypedIntegralFloatAndFloat' => [
                'int|float|null',
                'int|float|null',
                [1.0, 1.0, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::REJECTED],
                [1.0, 1.0, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::TYPE_ERROR],
            ],
            'numberRetypedConstInt' => [
                '?int',
                'int',
                [5, 5, self::REJECTED, self::REJECTED],
                [5, self::TYPE_ERROR, self::TYPE_ERROR, self::TYPE_ERROR],
            ],
            'numberRetypedConstFloat' => [
                '?float',
                'float',
                [self::REJECTED, self::REJECTED, 5.5, self::REJECTED],
                [self::REJECTED, self::REJECTED, 5.5, self::TYPE_ERROR],
            ],
            'numberRetypedConstIntegralFloat' => [
                '?float',
                'float',
                [5.0, 5.0, self::REJECTED, self::REJECTED],
                [5.0, 5.0, self::REJECTED, self::TYPE_ERROR],
            ],
            'untypedNoNumbers' => [
                '?string',
                'string',
                [self::REJECTED, self::REJECTED, self::REJECTED, self::REJECTED, self::REJECTED, self::REJECTED, 'a'],
                [
                    self::TYPE_ERROR,
                    self::TYPE_ERROR,
                    self::TYPE_ERROR,
                    self::TYPE_ERROR,
                    self::TYPE_ERROR,
                    self::TYPE_ERROR,
                    'a',
                ],
            ],
            'untypedOnlyInts' => [
                '?int',
                'int',
                [1, 1, self::REJECTED, 2, 2, self::REJECTED, self::REJECTED],
                [1, self::TYPE_ERROR, self::TYPE_ERROR, 2, self::TYPE_ERROR, self::TYPE_ERROR, self::TYPE_ERROR],
            ],
            'untypedOnlyFloats' => [
                '?float',
                'float',
                [self::REJECTED, self::REJECTED, 1.5, self::REJECTED, self::REJECTED, 2.5, self::REJECTED],
                [self::REJECTED, self::REJECTED, 1.5, self::REJECTED, self::REJECTED, 2.5, self::TYPE_ERROR],
            ],
            'untypedIntegralFloats' => [
                '?float',
                'float',
                [1.0, 1.0, self::REJECTED, 2.0, 2.0, self::REJECTED, self::REJECTED],
                [1.0, 1.0, self::REJECTED, 2.0, 2.0, self::REJECTED, self::TYPE_ERROR],
            ],
            'untypedIntsAndFloats' => [
                'int|float|null',
                'int|float',
                [1, 1, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::REJECTED],
                [1, 1, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::TYPE_ERROR],
            ],
            'untypedIntegralFloatAndFloat' => [
                '?float',
                'float',
                [1.0, 1.0, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::REJECTED],
                [1.0, 1.0, self::REJECTED, self::REJECTED, self::REJECTED, 2.5, self::TYPE_ERROR],
            ],
            'untypedConstInt' => [
                '?int',
                'int',
                [5, 5, self::REJECTED, self::REJECTED],
                [5, self::TYPE_ERROR, self::TYPE_ERROR, self::TYPE_ERROR],
            ],
            'untypedConstFloat' => [
                '?float',
                'float',
                [self::REJECTED, self::REJECTED, 5.5, self::REJECTED],
                [self::REJECTED, self::REJECTED, 5.5, self::TYPE_ERROR],
            ],
            'untypedConstIntegralFloat' => [
                '?float',
                'float',
                [5.0, 5.0, self::REJECTED, self::REJECTED],
                [5.0, 5.0, self::REJECTED, self::TYPE_ERROR],
            ],
            'untypedConstString' => [
                '?string',
                'string',
                [self::REJECTED, self::REJECTED, self::REJECTED, 'a'],
                [self::TYPE_ERROR, self::TYPE_ERROR, self::TYPE_ERROR, 'a'],
            ],
        ];
    }

    public static function numericTypeCombinationWhichCanNeverBeValidDataProvider(): array
    {
        $enumViolation = 'every enum value violates the schema of the property: ';

        return [
            'integer, no numbers' => [
                '{"type": "integer", "enum": ["a", "b"]}',
                $enumViolation . "\"a\" ('type' 'integer'), \"b\" ('type' 'integer')",
            ],
            'number, no numbers' => [
                '{"type": "number", "enum": ["a", "b"]}',
                $enumViolation . "\"a\" ('type' 'number'), \"b\" ('type' 'number')",
            ],
            'integer or number, no numbers' => [
                '{"type": ["integer", "number"], "enum": ["a", "b"]}',
                $enumViolation . "\"a\" ('type' ['integer', 'number']), \"b\" ('type' ['integer', 'number'])",
            ],
            'retyped number, no numbers' => [
                '{"type": "number", "anyOf": [{"type": "integer"}, {"type": "number"}], "enum": ["a", "b"]}',
                $enumViolation . "\"a\" ('type' ['integer', 'number']), \"b\" ('type' ['integer', 'number'])",
            ],
            'integer, only fractional floats' => [
                '{"type": "integer", "enum": [1.5, 2.5]}',
                $enumViolation . "1.5 ('type' 'integer'), 2.5 ('type' 'integer')",
            ],
            'integer, fractional const' => [
                '{"type": "integer", "const": 5.5}',
                "its const 5.5 violates 'type' 'integer'",
            ],
            'integer, string const' => [
                '{"type": "integer", "const": "a"}',
                "its const \"a\" violates 'type' 'integer'",
            ],
            'number, string const' => ['{"type": "number", "const": "a"}', "its const \"a\" violates 'type' 'number'"],
            'integer or number, string const' => [
                '{"type": ["integer", "number"], "const": "a"}',
                "its const \"a\" violates 'type' ['integer', 'number']",
            ],
            'retyped number, string const' => [
                '{"type": "number", "anyOf": [{"type": "integer"}, {"type": "number"}], "const": "a"}',
                "its const \"a\" violates 'type' ['integer', 'number']",
            ],
        ];
    }

    /**
     * The combinations of the matrix above which can never be valid: no enum value or the const has a type the
     * property accepts.
     */
    #[DataProvider('numericTypeCombinationWhichCanNeverBeValidDataProvider')]
    public function testNumericTypeCombinationWhichCanNeverBeValidIsRejected(
        string $propertySchema,
        string $reason,
    ): void {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . preg_quote("Property 'property' in file ", '/') . '\S+\.json'
                . preg_quote(" can never be valid: $reason", '/') . ' at line \d+, column \d+$/',
        );

        $this->generateClassFromFileTemplate('PropertyTemplate.json', [$propertySchema], escape: false);
    }
}
