<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Support;

use ArrayObject;
use FilesystemIterator;
use PHPModelGenerator\Draft\Draft_07;
use PHPModelGenerator\Draft\Draft_2020_12;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProvider\OpenAPIv3Provider;
use PHPModelGenerator\SchemaProvider\RecursiveDirectoryProvider;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\RecordingLogger;
use PHPModelGenerator\Utils\ClassNameGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[ApplicableDrafts]
final class GeneratedClassCacheTest extends AbstractPHPModelGeneratorTestCase
{
    private const string SCHEMA = '{"type": "object", "properties": {"name": {"type": "string"}}}';

    public function testClassIsReusedByTheNextTest(): void
    {
        $className = $this->generateClass(self::SCHEMA);
        $generatedFiles = $this->getGeneratedFiles();
        $directoryContents = $this->getDirectoryContents();
        $this->assertCount(2, $directoryContents, 'Expected the class and the schema file');

        $this->startNextTest();
        $this->assertSame([], $this->getDirectoryContents());

        // all files are available as after a generation, a failing test dumps the class together with its schema
        $this->assertSame($className, $this->generateClass(self::SCHEMA));
        $this->assertSame($generatedFiles, $this->getGeneratedFiles());
        $this->assertSame($directoryContents, $this->getDirectoryContents());

        // another configuration needs another class
        $this->startNextTest();
        $this->assertNotSame($className, $this->generateClass(self::SCHEMA, new GeneratorConfiguration()));
        $this->assertNotSame($className, $this->generateClass(self::SCHEMA, implicitNull: false));
    }

    /**
     * A test which generates a class twice compares the two results.
     */
    public function testClassIsNotReusedWithinOneTest(): void
    {
        $this->assertNotSame($this->generateClass(self::SCHEMA), $this->generateClass(self::SCHEMA));

        // also not if the first request of the test already got the class of a previous test
        $this->startNextTest();
        $this->assertNotSame($this->generateClass(self::SCHEMA), $this->generateClass(self::SCHEMA));
    }

    public function testClassOfAModifiedGeneratorIsNotReused(): void
    {
        $className = $this->generateClass(self::SCHEMA);

        $this->startNextTest();
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
        };

        $this->assertNotSame($className, $this->generateClass(self::SCHEMA));
    }

    public function testClassesOfAnotherTestClassAreNotReused(): void
    {
        $className = $this->generateClass(self::SCHEMA);

        $this->startNextTest();
        self::forgetGeneratedClasses();

        $this->assertNotSame($className, $this->generateClass(self::SCHEMA));
    }

    public function testKeyDependsOnEverythingWhichChangesTheClass(): void
    {
        $getKey = static fn(
            GeneratorConfiguration $configuration,
            string $schema = '{}',
            bool $originalClassNames = false,
            string $provider = RecursiveDirectoryProvider::class,
        ): ?string => (new GeneratedClassCache())->getKey($schema, $configuration, $originalClassNames, $provider);

        $keys = [
            'default' => $getKey(self::createConfiguration()),
            'schema' => $getKey(self::createConfiguration(), schema: '[]'),
            'class names' => $getKey(self::createConfiguration(), originalClassNames: true),
            'schema provider' => $getKey(self::createConfiguration(), provider: OpenAPIv3Provider::class),
            'draft' => $getKey(self::createConfiguration()->setDraft(new Draft_07())),
            'error mode' => $getKey(self::createConfiguration()->setCollectErrors(false)),
            // values which are written identically by print_r()
            'state null' => $getKey(self::createConfigurationContaining(null)),
            'state false' => $getKey(self::createConfigurationContaining(false)),
            'state empty string' => $getKey(self::createConfigurationContaining('')),
            'state int' => $getKey(self::createConfigurationContaining(1)),
            'state float' => $getKey(self::createConfigurationContaining(1.0)),
        ];

        $this->assertNotContains(null, $keys);
        $this->assertSame($keys, array_unique($keys));

        // equal configurations of different tests share a key
        $this->assertSame($keys['default'], $getKey(self::createConfiguration()));
        $this->assertSame($keys['state false'], $getKey(self::createConfigurationContaining(false)));
    }

    #[DataProvider('notReusableConfigurationDataProvider')]
    public function testConfigurationWithUnknownStateHasNoKey(GeneratorConfiguration $configuration): void
    {
        $this->assertNull(
            (new GeneratedClassCache())->getKey('{}', $configuration, false, RecursiveDirectoryProvider::class),
        );
    }

    public static function notReusableConfigurationDataProvider(): array
    {
        return [
            // the log entries of the generation would be missing
            'recording logger' => [(new GeneratorConfiguration())->setLogger(new RecordingLogger())],
            // two closures can't be compared
            'closure' => [self::createConfigurationContaining(static fn(): int => 1)],
            'closure in a nested array' => [
                self::createConfigurationContaining([['callback' => static fn(): int => 1]]),
            ],
            // the array cast doesn't show the elements
            'internal class with state' => [self::createConfigurationContaining(new ArrayObject([1]))],
        ];
    }

    private static function createConfiguration(): GeneratorConfiguration
    {
        return (new GeneratorConfiguration())->setLogger(new NullLogger())->setDraft(new Draft_2020_12());
    }

    private static function createConfigurationContaining(mixed $state): GeneratorConfiguration
    {
        return self::createConfiguration()->setClassNameGenerator(new class ($state) extends ClassNameGenerator {
            public function __construct(private readonly mixed $state)
            {
            }
        });
    }

    /**
     * @return array<string, string> the contents of all files in the directory of the test, by their path
     */
    private function getDirectoryContents(): array
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(TEST_BASE_DIR, FilesystemIterator::SKIP_DOTS),
        );

        $contents = [];
        foreach ($files as $file) {
            $contents[$file->getPathname()] = file_get_contents($file->getPathname());
        }
        ksort($contents);

        return $contents;
    }

    private function startNextTest(): void
    {
        $this->tearDown();
        $this->setUp();
    }
}
