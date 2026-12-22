<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Utils;

use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\MultiTypeCheckValidator;
use PHPModelGenerator\Model\Validator\TypeCheckValidator;
use PHPModelGenerator\Utils\NumericLiteral;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NumericLiteralTest extends TestCase
{
    #[DataProvider('toIntegerDataProvider')]
    public function testToInteger(mixed $value, ?int $expectedInteger): void
    {
        $this->assertSame($expectedInteger, NumericLiteral::toInteger($value));
    }

    /**
     * The bounds of the int range: comparing against PHP_INT_MAX was rejected, PHP_INT_MAX compared with a float is the
     * float 2^63, so 2^63 passed and was cast to PHP_INT_MIN.
     */
    public static function toIntegerDataProvider(): array
    {
        return [
            'int' => [5, 5],
            'integral float' => [5.0, 5],
            'negative integral float' => [-5.0, -5],
            'fractional float' => [5.5, null],
            'lowest int as float' => [-9223372036854775808.0, PHP_INT_MIN],
            'largest float below 2^63' => [9223372036854774784.0, 9223372036854774784],
            '2^63' => [9223372036854775808.0, null],
            'float below -2^63' => [-9223372036854777856.0, null],
            'infinity' => [INF, null],
            'not a number' => [NAN, null],
            'numeric string' => ['5', null],
            'null' => [null, null],
        ];
    }

    /**
     * A default is fitted to the numeric type the type checks of the property hold, from the value the schema declares.
     * A default the conversion doesn't apply to (no value known at generation time, no number, a float without an int
     * counterpart for an int property, a property whose type check admits no number) is returned unchanged: the literal
     * value validation reports the defaults the property rejects.
     *
     * @param string[]|null $types The types of the type check of the property, null for a property without one
     */
    #[DataProvider('fitDefaultDataProvider')]
    public function testFitDefault(
        ?array $types,
        DefaultValue $defaultValue,
        bool $expectedUnchanged,
        mixed $expectedValue,
    ): void {
        $property = new Property('property', null, new JsonSchema('test.json', []));

        if ($types !== null) {
            $property->addValidator(
                count($types) === 1
                    ? new TypeCheckValidator($types[0], $property, false)
                    : new MultiTypeCheckValidator($types, $property, false),
            );
        }

        $fittedDefault = NumericLiteral::fitDefault($property, $defaultValue);

        if ($expectedUnchanged) {
            $this->assertSame($defaultValue, $fittedDefault);

            return;
        }

        $this->assertSame($expectedValue, $fittedDefault->getValue());
        // the declared value is kept, so a property retyped later fits the default from it again
        $this->assertSame($defaultValue->getDeclaredValue(), $fittedDefault->getDeclaredValue());
    }

    public static function fitDefaultDataProvider(): array
    {
        return [
            'default without a value' => [['int'], DefaultValue::fromCode('Enum::A'), true, null],
            'no number' => [['int'], DefaultValue::fromValue('5'), true, null],
            'integral float for an int' => [['int'], DefaultValue::fromValue(5.0), false, 5],
            'fractional float for an int' => [['int'], DefaultValue::fromValue(5.5), true, null],
            'int for a float' => [['float'], DefaultValue::fromValue(5), false, 5.0],
            'converted default for an int | float' => [
                ['int', 'float'],
                DefaultValue::fromConvertedValue(5.0, 5),
                false,
                5,
            ],
            'no type check' => [null, DefaultValue::fromConvertedValue(5.0, 5), false, 5],
            'type check without a number' => [['string'], DefaultValue::fromValue(5), true, null],
        ];
    }

    #[DataProvider('isSameJsonValueDataProvider')]
    public function testIsSameJsonValue(mixed $left, mixed $right, bool $expectedSame): void
    {
        $this->assertSame($expectedSame, NumericLiteral::isSameJsonValue($left, $right));
        $this->assertSame($expectedSame, NumericLiteral::isSameJsonValue($right, $left));
    }

    /**
     * A loose comparison of the int and the float was rejected: it converts the int to a float, so 2^53 + 1 equalled
     * the float 2^53.
     */
    public static function isSameJsonValueDataProvider(): array
    {
        return [
            'int and integral float' => [5, 5.0, true],
            'int and fractional float' => [5, 5.5, false],
            'different ints' => [5, 6, false],
            'equal floats' => [5.5, 5.5, true],
            'int beyond the float precision' => [9007199254740993, 9007199254740992.0, false],
            'int and numeric string' => [5, '5', false],
            'int and bool' => [1, true, false],
            'zero and null' => [0, null, false],
            'numbers inside of a structure' => [['a' => 5], ['a' => 5.0], true],
            'different structures' => [['a' => 5], ['a' => 6], false],
        ];
    }
}
