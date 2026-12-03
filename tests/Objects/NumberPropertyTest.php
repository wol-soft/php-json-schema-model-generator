<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Exception\RenderException;
use PHPModelGenerator\Exception\SchemaException;
use Override;
use stdClass;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Class NumberPropertyTest
 *
 * @package PHPModelGenerator\Tests\Objects
 */
#[ApplicableDrafts]
class NumberPropertyTest extends AbstractNumericPropertyTestCase
{
    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testNotProvidedOptionalNumberPropertyIsValid(): void
    {
        $className = $this->generateClassFromFile('NumberProperty.json');

        $object = new $className([]);
        $this->assertNull($object->getProperty());
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testProvidedOptionalNumberPropertyIsValid(): void
    {
        $className = $this->generateClassFromFile('NumberProperty.json');

        $object = new $className(['property' => null]);
        $this->assertNull($object->getProperty());
    }

    /**
     * @param $input
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('validInputProvider')]
    public function testProvidedNumberPropertyIsValid(int|float|null $input): void
    {
        $className = $this->generateClassFromFile('NumberProperty.json');

        $object = new $className(['property' => $input]);
        $this->assertEquals($input, $object->getProperty());
    }

    public static function validInputProvider(): array
    {
        return [
            'Positive int' => [1],
            'Positive float' => [1.5],
            'Zero int' => [0],
            'Zero float' => [.0],
            'Negative int' => [-1],
            'Negative float' => [-1.5],
            'Null' => [null],
        ];
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('invalidPropertyTypeDataProvider')]
    public function testInvalidPropertyTypeThrowsAnException(mixed $propertyValue): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(
            "Invalid type for 'property': requires 'float', got '" .
                (is_object($propertyValue) ? $propertyValue::class : gettype($propertyValue)) . "'",
        );

        $className = $this->generateClassFromFile('NumberProperty.json');

        new $className(['property' => $propertyValue]);
    }

    public static function invalidPropertyTypeDataProvider(): array
    {
        return [
            'bool' => [true],
            'array' => [[]],
            'object' => [new stdClass()],
            'string' => ['1']
        ];
    }

    #[Override]
    protected function getMultipleOfFile(): string
    {
        return 'NumberPropertyMultipleOf.json';
    }

    #[Override]
    public static function validMultipleOfDataProvider(): iterable
    {
        return [
            // check valid integers
            '30 is multiple of 5' => [5, 30],
            '-6 is multiple of 2' => [2, -6],
            '33 is multiple of -11' => [-11, 33],
            '-8 is multiple of -4' => [-4, -8],
            '0 is multiple of 0' => [0, 0],
            // check valid floats
            '2.4 is multiple of 1.2' => [1.2, 2.4],
            '-4.5 is multiple of 1.5' => [1.5, -4.5],
            '4.4 is multiple of -2.2' => [-2.2, 4.4],
            '-2.4 is multiple of -1.2' => [-1.2, -2.4],
            '0.0 is multiple of 0.0' => [.0, .0],
            // check mixed multiples
            '3 is multiple of 1.5' => [1.5, 3],
            // 0.1 has no exact float representation, fmod(0.3, 0.1) is about 0.0999
            '0.3 is multiple of 0.1' => [0.1, 0.3],
            '0.7 is multiple of 0.1' => [0.1, 0.7],
            '7 is multiple of 0.1' => [0.1, 7],
            // an integral divisor is checked exactly, also beyond 2^53 where every float quotient is integral
            '1e20 is multiple of 4' => [4, 1e20],
            '1e20 is multiple of 4.0' => [4.0, 1e20],
            'Null is multiple of 2' => [2, null],
        ];
    }

    #[Override]
    public static function invalidMultipleOfDataProvider(): iterable
    {
        return [
            // check valid integers
            '30 is multiple of 7' => [7, 30],
            '-5 is multiple of 2' => [2, -5],
            '33 is multiple of -10' => [-10, 33],
            '-8 is multiple of -3' => [-3, -8],
            '1 is multiple of 0' => [0, 1],
            '-1 is multiple of 0' => [0, -1],
            // check valid floats
            '2.4 is multiple of 1.7' => [1.7, 2.4],
            '-4.5 is multiple of 1.6' => [1.6, -4.5],
            '4.4 is multiple of -1.4' => [-1.4, 4.4],
            '-2.4 is multiple of -1.1' => [-1.1, -2.4],
            '0.1 is multiple of 0.0' => [.0, .1],
            '-0.1 is multiple of 0.0' => [.0, -.1],
            // check mixed multiples
            '4 is multiple of 1.5' => [1.5, 4],
            '2.7 is multiple of 2' => [2, 2.7],
            '0.35 is multiple of 0.1' => [0.1, 0.35],
            // 1e20 is exactly 100000000000000000000, which leaves the remainder 1. Checking the quotient only was
            // rejected: beyond 2^53 every float quotient is integral, so 1e20 was accepted.
            '1e20 is multiple of 3' => [3, 1e20],
            '1e20 is multiple of 3.0' => [3.0, 1e20],
        ];
    }

    #[Override]
    protected function getRangeFile(bool $exclusive): string
    {
        return $exclusive ? 'NumberPropertyRangeExclusive.json' : 'NumberPropertyRange.json';
    }

    #[Override]
    public static function validRangeDataProvider(): iterable
    {
        return [
            'Upper limit float' => [1.6],
            'Upper limit int' => [1],
            'Zero' => [0],
            'Zero float' => [.0],
            'Lower limit float' => [-1.6],
            'Lower limit int' => [-1],
            'Null' => [null],
        ];
    }

    #[Override]
    public static function invalidRangeDataProvider(): iterable
    {
        return [
            'Too large number int' => [2, "Value for 'property' must not be larger than 1.6", 'maximum'],
            'Too large number float' => [1.7, "Value for 'property' must not be larger than 1.6", 'maximum'],
            'Too small number int' => [-2, "Value for 'property' must not be smaller than -1.6", 'minimum'],
            'Too small number float' => [-1.7, "Value for 'property' must not be smaller than -1.6", 'minimum'],
        ];
    }
    #[Override]
    public static function validExclusiveRangeDataProvider(): iterable
    {
        return [
            'Upper limit float' => [1.59],
            'Upper limit int' => [1],
            'Zero' => [0],
            'Zero float' => [.0],
            'Lower limit float' => [-1.59],
            'Lower limit int' => [-1],
            'Null' => [null],
        ];
    }

    #[Override]
    public static function invalidExclusiveRangeDataProvider(): iterable
    {
        return [
            'Too large number int' => [2, "Value for 'property' must be smaller than 1.6", 'exclusiveMaximum'],
            'Too large number float 1' => [1.6, "Value for 'property' must be smaller than 1.6", 'exclusiveMaximum'],
            'Too large number float 2' => [1.9, "Value for 'property' must be smaller than 1.6", 'exclusiveMaximum'],
            'Too small number int' => [-2, "Value for 'property' must be larger than -1.6", 'exclusiveMinimum'],
            'Too small number float 1' => [-1.6, "Value for 'property' must be larger than -1.6", 'exclusiveMinimum'],
            'Too small number float 2' => [-1.9, "Value for 'property' must be larger than -1.6", 'exclusiveMinimum'],
        ];
    }
}
