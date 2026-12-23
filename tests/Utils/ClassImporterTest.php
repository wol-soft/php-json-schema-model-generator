<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Utils;

use PHPModelGenerator\Utils\ClassImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ClassImporterTest extends TestCase
{
    #[DataProvider('codeDataProvider')]
    public function testAddImports(string $code, string $expected): void
    {
        $this->assertSame($expected, ClassImporter::addImports($code));
    }

    public static function codeDataProvider(): array
    {
        return [
            'sorted behind the existing class imports' => [
                <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Model;

                use App\Attribute\Internal;

                use function count;

                #[Internal]
                class Person
                {
                    public function check(mixed $value): \Lib\Result | \Exception
                    {
                        if ($value instanceof \Lib\Value || \Lib\Check::isValid($value)) {
                            throw new \Lib\Failure('\Lib\Failure');
                        }

                        try {
                            return new \lib\Value();
                        } catch (\Lib\Problem $problem) {
                            return $value instanceof \Exception ? $value : new \App\Model\Other();
                        }
                    }
                }
                PHP,
                <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Model;

                use App\Attribute\Internal;
                use Exception;
                use Lib\Check;
                use Lib\Failure;
                use Lib\Problem;
                use Lib\Value;

                use function count;

                #[Internal]
                class Person
                {
                    public function check(mixed $value): \Lib\Result | Exception
                    {
                        if ($value instanceof Value || Check::isValid($value)) {
                            throw new Failure('\Lib\Failure');
                        }

                        try {
                            return new Value();
                        } catch (Problem $problem) {
                            return $value instanceof Exception ? $value : new Other();
                        }
                    }
                }
                PHP,
            ],
            'existing imports' => [
                <<<'PHP'
                <?php
                namespace App;
                use Lib\{A, B as Second, Sub\C};
                use Lib\D, Lib\E as Fifth;
                class F
                {
                    public array $all = [\Lib\A::X, \Lib\B::X, \Lib\Sub\C::X, \Lib\D::X, \Lib\E::X, \Other\A::X, \Other\Second::X];
                }
                PHP,
                <<<'PHP'
                <?php
                namespace App;
                use Lib\{A, B as Second, Sub\C};
                use Lib\D, Lib\E as Fifth;
                class F
                {
                    public array $all = [A::X, Second::X, C::X, D::X, Fifth::X, \Other\A::X, \Other\Second::X];
                }
                PHP,
            ],
            'names which are taken' => [
                <<<'PHP'
                <?php
                namespace App;
                class JsonValue
                {
                    /** @return Documented|null a Mentioned value */
                    public function get(): Used
                    {
                        \Lib\JsonValue::x(\Lib\Used::X, \Lib\Documented::X, \Lib\Nested::X, \Lib\Free::X, \Other\Free::X);
                        return new Nested\Used();
                    }
                }
                PHP,
                <<<'PHP'
                <?php
                namespace App;

                use Lib\Free;
                class JsonValue
                {
                    /** @return Documented|null a Mentioned value */
                    public function get(): Used
                    {
                        \Lib\JsonValue::x(\Lib\Used::X, \Lib\Documented::X, \Lib\Nested::X, Free::X, \Other\Free::X);
                        return new Nested\Used();
                    }
                }
                PHP,
            ],
            // an import of a class without a namespace has no effect in code without a namespace and raises a warning
            'no namespace' => [
                <<<'PHP'
                <?php
                declare(strict_types=1);
                class Person
                {
                    public array $all = [\Exception::class, \Lib\A::X];
                }
                PHP,
                <<<'PHP'
                <?php
                declare(strict_types=1);

                use Lib\A;
                class Person
                {
                    public array $all = [Exception::class, A::X];
                }
                PHP,
            ],
            'functions, constants and unknown names' => [
                $unchanged = <<<'PHP'
                <?php
                namespace App;
                class Person
                {
                    public array $all = [\strlen('a'), \Lib\call(), \PHP_INT_MAX, \true, \Lib\VALUE];
                }
                PHP,
                $unchanged,
            ],
        ];
    }
}
