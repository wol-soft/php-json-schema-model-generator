<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use FilesystemIterator;
use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Interfaces\SerializationInterface;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;
use PHPModelGenerator\SchemaProvider\RecursiveDirectoryProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class GeneratorTest extends TestCase
{
    public function testNonExistingSourceDirectoryThrowsAnException(): void
    {
        $this->expectException(FileSystemException::class);
        $this->expectExceptionMessage("Source directory '" . __DIR__ . "/NonExistingDirectory' doesn't exist");

        (new ModelGenerator())->generateModels(
            new RecursiveDirectoryProvider(__DIR__ . '/NonExistingDirectory'),
            __DIR__,
        );
    }

    public function testNonExistingDestinationDirectoryThrowsAnException(): void
    {
        $this->expectException(FileSystemException::class);
        $this->expectExceptionMessage(
            "Destination directory '" . __DIR__ . "/NonExistingDirectory' doesn't exist or is not empty",
        );

        (new ModelGenerator())->generateModels(
            new RecursiveDirectoryProvider(__DIR__),
            __DIR__ . '/NonExistingDirectory',
        );
    }

    public function testNotEmptyDestinationDirectoryThrowsAnException(): void
    {
        $this->expectException(FileSystemException::class);
        $this->expectExceptionMessage("Destination directory '" . __DIR__ . "' doesn't exist or is not empty");

        (new ModelGenerator())->generateModels(new RecursiveDirectoryProvider(__DIR__), __DIR__);
    }

    /**
     * One generator instance generates several runs, each with the configuration it holds at the time of the run.
     * Runs in a separate process: the generated classes are loaded into the generating process.
     */
    #[RunInSeparateProcess]
    public function testGeneratorInstanceCanBeReusedForSeveralRuns(): void
    {
        $configuration = (new GeneratorConfiguration())->setLogger(new NullLogger());
        $generator = new ModelGenerator($configuration);

        $processedClasses = [];
        $generator->addPostProcessor(new class ($processedClasses) extends PostProcessor {
            public function __construct(private array &$processedClasses)
            {}

            public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
            {
                $this->processedClasses[] = $schema->getClassName();
            }
        });

        $baseDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('ReusedGenerator', true);
        $schemaProvider = new RecursiveDirectoryProvider(__DIR__ . '/../Schema/GeneratorTest/ReusedGenerator');

        try {
            $runs = [
                'ReusedGeneratorFirst' => true,
                'ReusedGeneratorSecond' => false,
                'ReusedGeneratorThird' => true,
            ];

            foreach ($runs as $namespacePrefix => $serialization) {
                $destination = $baseDirectory . DIRECTORY_SEPARATOR . $namespacePrefix;
                mkdir($destination, 0777, true);

                $configuration->setNamespacePrefix($namespacePrefix)->setSerialization($serialization);

                $this->assertCount(2, $generator->generateModels($schemaProvider, $destination));

                $className = $namespacePrefix . '\\Person';
                $person = new $className(['name' => 'Ada', 'address' => ['city' => 'London']]);

                $this->assertSame('London', $person->getAddress()->getCity());
                // the serialization setting of the run applies, not the one of an earlier run
                $this->assertSame($serialization, $person instanceof SerializationInterface);

                if ($serialization) {
                    $this->assertSame(['name' => 'Ada', 'address' => ['city' => 'London']], $person->toArray());
                }
            }
        } finally {
            $this->removeDirectory($baseDirectory);
        }

        // the post processor added once applies to every run
        $this->assertSame(
            ['Person_Address', 'Person', 'Person_Address', 'Person', 'Person_Address', 'Person'],
            $processedClasses,
        );
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($directory);
    }
}
