<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Utils;

use PHPModelGenerator\Utils\Importer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImporterTest extends TestCase
{
    #[DataProvider('functionDataProvider')]
    #[DataProvider('classDataProvider')]
    public function testImport(string $code, string $expected): void
    {
        $this->assertSame($expected, Importer::import($code));
        // everything which can be imported is imported
        $this->assertSame($expected, Importer::import($expected));
    }

    public static function functionDataProvider(): array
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

                use function count;
                use function strlen;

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
                <<<'PHP'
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
                <<<'PHP'
                <?php

                namespace App\Model;

                use function App\Math\sin;
                use function App\Math\sum as array_sum;
                use function App\Math\tan;
                use function App\Text\size as count;
                use function App\Text\strlen;
                use function COS;

                class Person
                {
                    public function getLength(): float
                    {
                        return strlen('a') + count([]) + cos(1) + sin(1) + tan(1) + array_sum([1]);
                    }
                }
                PHP,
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

                        return \strlen('a') + (new end())->pos + $key + \Other\reset() + PHP_INT_MAX;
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

    public static function classDataProvider(): array
    {
        return [
            'every reference, sorted with the existing imports' => [
                <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Model;

                use Lib\Registered;

                #[\Lib\Attribute]
                class Person extends \Lib\Base implements \Lib\First, \JsonSerializable
                {
                    use \Lib\SomeTrait;

                    private ?\Lib\Typed $typed = null;

                    /**
                     * \Lib\Mentioned
                     *
                     * @param \Lib\Item[]|array<string, \Lib\Value>|null $value \Lib\Described
                     *
                     * @throws \Lib\Failure
                     */
                    public function check(\App\Model\Other | \Lib\Unknown | array $value): \Lib\Result | int | null
                    {
                        if ($value instanceof \Lib\Value || \Lib\Check::isValid($value)) {
                            throw new \Lib\Failure('\Lib\Failure');
                        }

                        $callback = static fn(int $key) use ($value): ?\Lib\Returned => $key ? null : \Lib\CONSTANT;

                        try {
                            return new \lib\Value();
                        } catch (\Lib\Problem | \Exception $exception) {
                            return $value instanceof \App\Model\Person ? $callback(1) : new Registered();
                        }
                    }
                }
                PHP,
                <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Model;

                use Exception;
                use JsonSerializable;
                use Lib\Attribute;
                use Lib\Base;
                use Lib\Check;
                use Lib\Failure;
                use Lib\First;
                use Lib\Item;
                use Lib\Problem;
                use Lib\Registered;
                use Lib\Result;
                use Lib\Returned;
                use Lib\SomeTrait;
                use Lib\Typed;
                use Lib\Unknown;
                use Lib\Value;

                #[Attribute]
                class Person extends Base implements First, JsonSerializable
                {
                    use SomeTrait;

                    private ?Typed $typed = null;

                    /**
                     * \Lib\Mentioned
                     *
                     * @param Item[]|array<string, Value>|null $value \Lib\Described
                     *
                     * @throws Failure
                     */
                    public function check(Other | Unknown | array $value): Result | int | null
                    {
                        if ($value instanceof Value || Check::isValid($value)) {
                            throw new Failure('\Lib\Failure');
                        }

                        $callback = static fn(int $key) use ($value): ?Returned => $key ? null : \Lib\CONSTANT;

                        try {
                            return new Value();
                        } catch (Problem | Exception $exception) {
                            return $value instanceof Person ? $callback(1) : new Registered();
                        }
                    }
                }
                PHP,
            ],
            'names which are taken' => [
                <<<'PHP'
                <?php
                namespace App;
                class Item
                {
                    /** @return Documented|null a Mentioned value */
                    public function get(): Used
                    {
                        \Lib\Item::x(\Lib\Used::X, \Lib\Documented::X, \App\Free::X, \Lib\Free::X, \Exception::X);
                        \App\Vehicle\Item::x(\App\Animal\Item::X, \Zoo\Animal\Item::X, \App\Exception::X);
                        \Lib\Mentioned::x(\Other\Mentioned::X, \App\Filter\Media::X);
                        \App\Used::x(\App\Documented::X);
                    }

                    /** @return \Lib\Media */
                    public function getMedia(): \Lib\Media
                    {
                    }
                }
                PHP,
                <<<'PHP'
                <?php
                namespace App;

                use App\Animal\Item as AnimalItem;
                use App\Exception;
                use App\Filter\Media as FilterMedia;
                use App\Vehicle\Item as VehicleItem;
                use Lib\Documented as LibDocumented;
                use Lib\Free as LibFree;
                use Lib\Item as LibItem;
                use Lib\Media;
                use Lib\Mentioned;
                use Lib\Used as LibUsed;
                use Other\Mentioned as OtherMentioned;
                use Zoo\Animal\Item as ZooAnimalItem;
                class Item
                {
                    /** @return Documented|null a Mentioned value */
                    public function get(): Used
                    {
                        LibItem::x(LibUsed::X, LibDocumented::X, Free::X, LibFree::X, \Exception::X);
                        VehicleItem::x(AnimalItem::X, ZooAnimalItem::X, Exception::X);
                        Mentioned::x(OtherMentioned::X, FilterMedia::X);
                        Used::x(Documented::X);
                    }

                    /** @return Media */
                    public function getMedia(): Media
                    {
                    }
                }
                PHP,
            ],
            'imports of the rendered code keep their names' => [
                <<<'PHP'
                <?php
                namespace App;
                use Lib\{A, B as Second, Sub\C};
                use Lib\D, Lib\D, App\Own;
                use const Lib\LIMIT;
                class Person
                {
                    public array $all = [\Lib\A::X, \Lib\B::X, \Lib\Sub\C::X, D::X, \Other\A::X, Own::X, LIMIT];
                }
                PHP,
                <<<'PHP'
                <?php
                namespace App;

                use Lib\A;
                use Lib\B as Second;
                use Lib\D;
                use Lib\Sub\C;
                use Other\A as OtherA;

                use const Lib\LIMIT;
                class Person
                {
                    public array $all = [A::X, Second::X, C::X, D::X, OtherA::X, Own::X, LIMIT];
                }
                PHP,
            ],
            // an import of a class without a namespace has no effect in code without a namespace and raises a warning
            'classes in code without a namespace' => [
                <<<'PHP'
                <?php

                declare(strict_types=1);

                use Closure;

                class Person
                {
                    public array $all = [\Exception::class, \Lib\A::X, \Other::X, Closure::class];
                }
                PHP,
                <<<'PHP'
                <?php

                declare(strict_types=1);

                use Lib\A;

                class Person
                {
                    public array $all = [Exception::class, A::X, Other::X, Closure::class];
                }
                PHP,
            ],
            'neither namespace nor declaration' => [
                "<?php\nclass Person extends \\Lib\\Base {}",
                "<?php\n\nuse Lib\\Base;\nclass Person extends Base {}",
            ],
            'functions, constants and unknown names' => [
                $unchanged = <<<'PHP'
                <?php
                namespace App;
                class Person
                {
                    public function get(bool $value): mixed
                    {
                        return [\strlen('a'), \Lib\call(), \PHP_INT_MAX, ($value) ? (1) : \Lib\VALUE, \Lib\FLAG | 1];
                    }

                    public function check(mixed $value): bool
                    {
                        return call($value instanceof self, \Lib\LIMIT) && call(new self, \Lib\LIMIT);
                    }
                }
                PHP,
                $unchanged,
            ],
        ];
    }

    /**
     * The description of a schema is part of the doc comments and may hold any text behind a tag
     */
    #[DataProvider('textWhichIsNoClassDataProvider')]
    public function testTextBehindATagWhichIsNoClassNameIsKept(string $text): void
    {
        $code = <<<PHP
            <?php

            namespace App;

            class Person
            {
                /** $text */
                private \$name;
            }

            PHP;

        $this->assertSame($code, Importer::import($code));
    }

    public static function textWhichIsNoClassDataProvider(): array
    {
        return [
            'a path' => ['@var C:\Users\ on Windows'],
            'a keyword' => ['@return \List of things'],
            'a built-in type' => ['@return \String'],
            'a segment which starts with a digit' => ['@param \App\1st value'],
            'two backslashes' => ['@var \App\\\\Double value'],
        ];
    }

    public function testClassNamedLikeAReservedWordGetsAnAlias(): void
    {
        $this->assertSame(
            <<<'PHP'
            <?php

            namespace App;

            use Vendor\List as VendorList;
            use Vendor\String as VendorString;

            class Person
            {
                /** @var VendorList|VendorString */
                private $name;
            }

            PHP,
            Importer::import(<<<'PHP'
                <?php

                namespace App;

                class Person
                {
                    /** @var \Vendor\List|\Vendor\String */
                    private $name;
                }

                PHP),
        );
    }

    /**
     * Whether a name is the name of a class is told by the code only, the class may not exist yet and isn't loaded
     */
    public function testClassesAreDetectedWithoutLoadingThem(): void
    {
        $loaded = [];
        $autoloader = static function (string $class) use (&$loaded): void {
            $loaded[] = $class;
        };
        spl_autoload_register($autoloader, true, true);

        try {
            $code = Importer::import(<<<'PHP'
                <?php

                namespace App;

                class Person
                {
                    use \Vendor\One, \Vendor\Two {
                        \Vendor\One::run insteadof \Vendor\Two;
                    }

                    public function getName()
                    {
                        try {
                            return $this->call(\Vendor\LIMIT);
                        } catch (\Vendor\Failure | \ValueError) {
                            return \Vendor\FALLBACK;
                        }
                    }
                }

                PHP);
        } finally {
            spl_autoload_unregister($autoloader);
        }

        $this->assertSame(
            <<<'PHP'
            <?php

            namespace App;

            use ValueError;
            use Vendor\Failure;
            use Vendor\One;
            use Vendor\Two;

            class Person
            {
                use One, Two {
                    One::run insteadof Two;
                }

                public function getName()
                {
                    try {
                        return $this->call(\Vendor\LIMIT);
                    } catch (Failure | ValueError) {
                        return \Vendor\FALLBACK;
                    }
                }
            }

            PHP,
            $code,
        );
        $this->assertSame([], $loaded);
    }

    /**
     * The code of a post processor may contain the names as they are returned by Money::class, or the plain name of a
     * class of PHP. Both would refer to a class of the namespace of the model, which is never meant.
     */
    public function testNamesWithoutALeadingBackslashReferToTheClassTheyName(): void
    {
        $this->assertSame(
            <<<'PHP'
            <?php

            namespace App\Model;

            use App\Text;
            use App\ValueObject\Money;
            use DateTimeInterface;
            use Exception;
            use Vendor\Failure;

            class DateTime
            {
                const Countable = 1;

                /** @var Money|DateTimeInterface|null */
                private ?Money $money = null;

                public function getMoney(DateTimeInterface $date): ?Money
                {
                    try {
                        return Money::from(\App\format($date, \App\LIMIT), Text\trim(''), Text\Name::class);
                    } catch (Failure | Exception $exception) {
                        return $date instanceof DateTime ? new Money(self::Countable) : new Person();
                    }
                }
            }

            PHP,
            Importer::import(<<<'PHP'
                <?php

                namespace App\Model;

                use App\Text;

                class DateTime
                {
                    const Countable = 1;

                    /** @var App\ValueObject\Money|DateTimeInterface|null */
                    private ?App\ValueObject\Money $money = null;

                    public function getMoney(DateTimeInterface $date): ?\App\ValueObject\Money
                    {
                        try {
                            return App\ValueObject\Money::from(App\format($date, App\LIMIT), Text\trim(''), Text\Name::class);
                        } catch (Vendor\Failure | Exception $exception) {
                            return $date instanceof DateTime ? new App\ValueObject\Money(self::Countable) : new Person();
                        }
                    }
                }

                PHP),
        );
    }

    public function testPlainNameOfAClassOfPhpKeepsTheRegisteredClass(): void
    {
        $code = <<<'PHP'
            <?php

            namespace App;

            use Vendor\DateTime;

            class Person
            {
                private ?DateTime $date = null;
            }

            PHP;

        $this->assertSame($code, Importer::import($code));
    }

    /**
     * The code of a post processor could always use the classes a model imports by their plain name. It has to keep
     * working: an `instanceof` with a class which doesn't exist is false, PHP doesn't report it.
     */
    public function testPlainNameRefersToTheOnlyClassOfThisNameTheFileRefersTo(): void
    {
        $this->assertSame(
            <<<'PHP'
            <?php

            namespace App;

            use Lib\Item as LibItem;
            use Lib\Meta;
            use Lib\Twice;
            use Other\Twice as OtherTwice;
            use Vendor\Enum as VendorEnum;

            class Person implements Meta
            {
                public function check(Item | LibItem $item, Twice | OtherTwice $twice, VendorEnum $enum): bool
                {
                    /** @var Meta $this */
                    return $this instanceof Meta && $enum instanceof VendorEnum and $this instanceof Unknown;
                }
            }

            PHP,
            Importer::import(<<<'PHP'
                <?php

                namespace App;

                class Person implements \Lib\Meta
                {
                    public function check(\App\Item | \Lib\Item $item, \Lib\Twice | \Other\Twice $twice, \Vendor\Enum $enum): bool
                    {
                        /** @var Meta $this */
                        return $this instanceof Meta && $enum instanceof \Vendor\Enum and $this instanceof Unknown;
                    }
                }

                PHP),
        );
    }

    /**
     * A plain name isn't guessed: with two classes of this name, or one in the own namespace, it stays the class of the
     * own namespace
     */
    public function testAmbiguousPlainNameRefersToTheOwnNamespace(): void
    {
        $this->assertSame(
            <<<'PHP'
            <?php

            namespace App;

            use Lib\Item as LibItem;
            use Lib\Twice as LibTwice;
            use Other\Twice as OtherTwice;

            class Person
            {
                public array $all = [Item::X, Item::X, LibItem::X, Twice::X, LibTwice::X, OtherTwice::X];
            }

            PHP,
            Importer::import(<<<'PHP'
                <?php

                namespace App;

                class Person
                {
                    public array $all = [Item::X, \App\Item::X, \Lib\Item::X, Twice::X, \Lib\Twice::X, \Other\Twice::X];
                }

                PHP),
        );
    }

    public function testPlainNameIsFoundInEveryPositionOfAClass(): void
    {
        $this->assertSame(
            <<<'PHP'
            <?php

            namespace App;

            use Countable;
            use Lib\Item;
            use Vendor\Item as VendorItem;
            use Vendor\Meta;

            enum Kind
            {
                use Tool {
                    meta as private item;
                }

                case Item;
                case Meta;

                const VendorItem FIRST = VendorItem::X;

                public function get(Meta&Countable $first, Meta &$second, Meta|null ...$rest): Meta&Countable
                {
                    return $this->call(meta: $first, item: meta($second)) ?: fn(): ?Meta => new Meta();
                }
            }

            PHP,
            Importer::import(<<<'PHP'
                <?php

                namespace App;

                use Lib\Item;

                enum Kind
                {
                    use Tool {
                        meta as private item;
                    }

                    case Item;
                    case Meta;

                    const \Vendor\Item FIRST = \Vendor\Item::X;

                    public function get(Meta&Countable $first, Meta &$second, Meta|null ...$rest): Meta&Countable
                    {
                        return $this->call(meta: $first, item: meta($second)) ?: fn(): ?Meta => new \Vendor\Meta();
                    }
                }

                PHP),
        );
    }
}
