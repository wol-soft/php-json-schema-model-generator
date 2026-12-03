<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Utils;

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
}
