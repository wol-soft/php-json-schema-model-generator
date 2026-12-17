<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Utils;

use PHPModelGenerator\Accessor\Meta;
use PHPModelGenerator\Exception\MessageFormatter;
use PHPModelGenerator\Interfaces\JSONModelInterface;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\AbstractPropertyValidator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\ObjectInstantiationDecorator;
use PHPModelGenerator\Tests\Fixtures\JsonValueEqualityCases;
use PHPModelGenerator\Utils\JsonValueCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Executes the expressions which are embedded into the generated code. The generated code must come to the same
 * result as the comparison used while the code is generated (JsonValue of the production library, whose own tests
 * cover the comparison itself).
 */
class JsonValueCheckTest extends TestCase
{
    #[DataProvider('equalityCasesDataProvider')]
    public function testNotOneOf(mixed $provided, mixed $allowed, bool $expected): void
    {
        // the order of the allowed values doesn't matter, the provided value is looked up in all of them
        foreach ([[$allowed, 'other'], ['other', $allowed], [$allowed]] as $allowedValues) {
            $this->assertSame(!$expected, $this->evaluate(JsonValueCheck::notOneOf($allowedValues), $provided));
        }
    }

    #[DataProvider('equalityCasesDataProvider')]
    public function testNotEqualTo(mixed $provided, mixed $allowed, bool $expected): void
    {
        $this->assertSame(!$expected, $this->evaluate(JsonValueCheck::notEqualTo($allowed), $provided));
    }

    /**
     * The checks compare a number by its value also when it isn't part of a structure, unlike JsonValue: it tells the
     * enum values 1 and 1.0 apart while the code is generated (e.g. to report them as the same number). A number only
     * equals a number of the other type which holds exactly its value: beyond 2^53 a float and an int which PHP
     * compares as equal (`==`) are different numbers, and no int equals a float beyond the int range.
     */
    public static function equalityCasesDataProvider(): array
    {
        return array_replace(
            JsonValueEqualityCases::cases(),
            [
                'integer and float with the same value' => [1, 1.0, true],
                'float and integer with the same value' => [1.0, 1, true],
                'integer beyond the float precision and the float of the next integer' => [
                    9007199254740993,
                    9007199254740992.0,
                    false,
                ],
                'float and the integer beyond the float precision next to it' => [
                    9007199254740992.0,
                    9007199254740993,
                    false,
                ],
                'float beyond the int range and the largest integer' => [9223372036854775808.0, PHP_INT_MAX, false],
                'largest integer and the float beyond the int range' => [PHP_INT_MAX, 9223372036854775808.0, false],
            ],
        );
    }

    /**
     * Every number is listed in each PHP form which holds exactly its value, so the strict comparison compares it by
     * its value
     */
    public function testNotOneOfOfScalarsIsAStrictMembershipCheck(): void
    {
        $this->assertSame(
            '!in_array($value, [\'a\', 1, 1.0, true, null], true)',
            JsonValueCheck::notOneOf(['a', 1, true, null]),
        );
        $this->assertSame('$value !== \'a\'', JsonValueCheck::notEqualTo('a'));
        $this->assertSame('$value !== null', JsonValueCheck::notEqualTo(null));
        $this->assertSame('!in_array($value, [1, 1.0], true)', JsonValueCheck::notEqualTo(1));
        $this->assertSame('$value !== 2.5', JsonValueCheck::notEqualTo(2.5));
    }

    public function testStructuresAreComparedByTheJsonValueOfTheProductionLibrary(): void
    {
        $this->assertSame(
            '!\PHPModelGenerator\Utils\JsonValue::contains('
                . '[\'a\', [\'b\' => 1]], \PHPModelGenerator\Utils\JsonValue::normalize($value))',
            JsonValueCheck::notOneOf(['a', ['b' => 1]]),
        );
        $this->assertSame(
            '!\PHPModelGenerator\Utils\JsonValue::contains('
                . '[[\'b\' => 1]], \PHPModelGenerator\Utils\JsonValue::normalize($value))',
            JsonValueCheck::notEqualTo(['b' => 1]),
        );
        $this->assertSame(
            <<<'CODE'
            ($value ?? null) instanceof \PHPModelGenerator\Interfaces\JSONModelInterface
                ? (object) \PHPModelGenerator\Utils\JsonValue::normalize($value ?? null)
                : \PHPModelGenerator\Utils\JsonValue::normalize($value ?? null)
            CODE,
            JsonValueCheck::providedValue([['b' => 1]], $this->createProperty()),
        );
    }

    public function testModelsAreComparedWithTheirRawInput(): void
    {
        $model = $this->createModel(['x' => 'y', 'n' => 1]);
        $nestedModel = $this->createModel(['inner' => $model, 'list' => [$this->createModel([])]]);

        $check = JsonValueCheck::notOneOf([['n' => 1.0, 'x' => 'y'], 'other']);
        $this->assertFalse($this->evaluate($check, $model));
        $this->assertTrue($this->evaluate($check, $this->createModel(['x' => 'z', 'n' => 1])));
        $this->assertTrue($this->evaluate($check, $this->createModel([])));

        // models inside of structures and models inside of the raw input of a model
        $this->assertFalse($this->evaluate(
            JsonValueCheck::notEqualTo(['inner' => ['x' => 'y', 'n' => 1], 'list' => [[]]]),
            $nestedModel,
        ));
        $this->assertFalse($this->evaluate(
            JsonValueCheck::notEqualTo([['x' => 'y', 'n' => 1], []]),
            [$model, $this->createModel([])],
        ));
        $this->assertTrue($this->evaluate(JsonValueCheck::notEqualTo([['x' => 'y']]), [$model]));
    }

    /**
     * A model is provided as an object of its data, also if the data is empty. The models inside a structure and the
     * structures inside the data of a model are provided as arrays: the data of an empty object can't be told from an
     * empty array there.
     */
    public function testProvidedValueOfStructuresIsTheRawInputOfTheModels(): void
    {
        $model = $this->createModel(['x' => 'y', 'inner' => $this->createModel(['n' => 1])]);

        $code = JsonValueCheck::providedValue([['x' => 'y'], null], $this->createProperty());

        $this->assertSame('{"x":"y","inner":{"n":1}}', $this->format($code, $model));
        $this->assertSame('{}', $this->format($code, $this->createModel([])));
        $this->assertSame(
            '[{"x":"y"},{"a":[1,"b"]}]',
            $this->format($code, [$this->createModel(['x' => 'y']), ['a' => [1, 'b']]]),
        );
        $this->assertSame('[[]]', $this->format($code, [$this->createModel([])]));
        $this->assertSame('"text"', $this->format($code, 'text'));
        $this->assertSame('null', $this->format($code, null));
        $this->assertSame('[]', $this->format($code, []));
    }

    public function testProvidedValueOfScalarsIsTheValue(): void
    {
        $this->assertSame(
            AbstractPropertyValidator::VALIDATED_VALUE_CODE,
            JsonValueCheck::providedValue(['a', 1, null], $this->createProperty()),
        );
    }

    /**
     * A property which holds the model of a nested class provides the data of the model, also next to allowed values
     * which are scalars only (e.g. an enum in a composition branch of an object)
     */
    public function testProvidedValueOfAPropertyHoldingAModelIsTheRawInputOfTheModel(): void
    {
        $property = $this->createProperty()->addDecorator(
            new ObjectInstantiationDecorator('Nested', new GeneratorConfiguration()),
        );

        $code = JsonValueCheck::providedValue(['a', 1], $property);

        $this->assertSame('{"x":"y"}', $this->format($code, $this->createModel(['x' => 'y'])));
        $this->assertSame('{}', $this->format($code, $this->createModel([])));
        $this->assertSame('"text"', $this->format($code, 'text'));
        $this->assertSame('null', $this->format($code, null));
    }

    /**
     * The validators of a generated class validate the data of the class, which is an object also if it's empty
     */
    public function testProvidedValueOfTheDataOfAGeneratedClassIsAnObject(): void
    {
        $property = new BaseProperty('Model', null, new JsonSchema('schema.json', []));

        foreach ([['a', 1], [['x' => 'y']]] as $allowedValues) {
            $code = JsonValueCheck::providedValue($allowedValues, $property);

            $this->assertSame('{"x":"y"}', $this->format($code, ['x' => 'y']));
            $this->assertSame('{}', $this->format($code, []));
            $this->assertSame('{"0":"a"}', $this->format($code, ['a']));
        }
    }

    private function createProperty(): PropertyInterface
    {
        return new Property('value', null, new JsonSchema('schema.json', []));
    }

    private function evaluate(string $code, mixed $value): mixed
    {
        return eval('return ' . $code . ';');
    }

    /**
     * The provided value as the message of the exception renders it
     */
    private function format(string $code, mixed $value): string
    {
        return MessageFormatter::format($this->evaluate($code, $value));
    }

    private function createModel(array $rawInput): JSONModelInterface
    {
        return new class ($rawInput) implements JSONModelInterface {
            public function __construct(private array $rawInput)
            {
            }

            public function meta(): Meta
            {
                return new Meta($this->rawInput);
            }
        };
    }
}
