<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Utils;

use PHPModelGenerator\Utils\FunctionImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FunctionImporterTest extends TestCase
{
    #[DataProvider('codeDataProvider')]
    public function testAddImports(string $code, string $expected): void
    {
        $this->assertSame($expected, FunctionImporter::addImports($code));
    }

    public static function codeDataProvider(): array
    {
        return [
            'sorted once behind the class imports' => [
                <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Model;

                use App\Attribute\Internal;
                use DateTime;

                /**
                 * use the class; is_int() inside of a comment is no call
                 */
                #[Internal]
                class Person
                {
                    use SomeTrait;

                    public function check(mixed $value): bool
                    {
                        return is_string($value) && count([1]) && strlen ($value) && !is_string('is_float($value)')
                            && array_all([1], static function ($item) use ($value) { return $item; });
                    }
                }
                PHP,
                <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Model;

                use App\Attribute\Internal;
                use DateTime;

                use function array_all;
                use function count;
                use function is_string;
                use function strlen;

                /**
                 * use the class; is_int() inside of a comment is no call
                 */
                #[Internal]
                class Person
                {
                    use SomeTrait;

                    public function check(mixed $value): bool
                    {
                        return is_string($value) && count([1]) && strlen ($value) && !is_string('is_float($value)')
                            && array_all([1], static function ($item) use ($value) { return $item; });
                    }
                }
                PHP,
            ],
            'behind the namespace without class imports, also for an enum and a callable' => [
                <<<'PHP'
                <?php

                namespace App\Model;

                enum Color: string
                {
                    public static function names(): array
                    {
                        return array_map(strtolower(...), []);
                    }
                }
                PHP,
                <<<'PHP'
                <?php

                namespace App\Model;

                use function array_map;
                use function strtolower;

                enum Color: string
                {
                    public static function names(): array
                    {
                        return array_map(strtolower(...), []);
                    }
                }
                PHP,
            ],
            'a function which is imported already' => [
                <<<'PHP'
                <?php

                namespace App\Model;

                use function strlen;

                class Person
                {
                    public function getLength(): int
                    {
                        return strlen('a') + count([]);
                    }
                }
                PHP,
                <<<'PHP'
                <?php

                namespace App\Model;

                use function strlen;

                use function count;

                class Person
                {
                    public function getLength(): int
                    {
                        return strlen('a') + count([]);
                    }
                }
                PHP,
            ],
            'functions which are imported from a namespace, by an alias, in a list and in a group' => [
                $imported = <<<'PHP'
                <?php

                namespace App\Model;

                use function App\Text\strlen;
                use function App\Text\size as count;
                use function COS, App\Math\sin;
                use function App\Math\{tan, sum as array_sum,};

                class Person
                {
                    public function getLength(): float
                    {
                        return strlen('a') + count([]) + cos(1) + sin(1) + tan(1) + array_sum([1]);
                    }
                }
                PHP,
                $imported,
            ],
            'names which are no call of a global function' => [
                $noCall = <<<'PHP'
                <?php

                namespace App\Model;

                class Person
                {
                    public function count(): int
                    {
                        $key = $this->count() + $this?->current() + self::key() + unknownFunction();

                        return \strlen('a') + (new end())->pos + $key + Other\reset() + PHP_INT_MAX;
                    }
                }
                PHP,
                $noCall,
            ],
            'no namespace' => [
                $noNamespace = <<<'PHP'
                <?php

                class Person
                {
                    public function getLength(): int
                    {
                        return strlen('a');
                    }
                }
                PHP,
                $noNamespace,
            ],
        ];
    }
}
