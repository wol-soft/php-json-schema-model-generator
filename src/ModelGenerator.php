<?php

declare(strict_types=1);

namespace PHPModelGenerator;

use FilesystemIterator;
use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Exception\RenderException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\SchemaProcessor\PostProcessor\Internal\ {
    AdditionalPropertiesPostProcessor,
    CompositionRequiredPromotionPostProcessor,
    CompositionValidationPostProcessor,
    DependencyPropertyConversionPostProcessor,
    ExtendObjectPropertiesMatchingPatternPropertiesPostProcessor,
    LiteralValueValidationPostProcessor,
    PatternPropertiesPostProcessor,
    SerializationPostProcessor,
    TransformingFilterOutputTypePostProcessor,
    UnevaluatedPropertiesPostProcessor
};
use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;
use PHPModelGenerator\SchemaProcessor\RenderQueue;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\SchemaProvider\SchemaProviderInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class ModelGenerator
{
    /** @var PostProcessor[] */
    protected $postProcessors = [];

    public function __construct(protected GeneratorConfiguration $generatorConfiguration = new GeneratorConfiguration())
    {
        // add internal post processors which must always be executed
        // A declared property matching a pattern property is final only once the pattern property is applied to it
        // (its type narrowed, its default and filter transferred), so the values of the schema are validated after.
        $this
            ->addPostProcessor(new ExtendObjectPropertiesMatchingPatternPropertiesPostProcessor())
            ->addPostProcessor(new LiteralValueValidationPostProcessor())
            ->addPostProcessor(new CompositionValidationPostProcessor())
            ->addPostProcessor(new UnevaluatedPropertiesPostProcessor())
            ->addPostProcessor(new AdditionalPropertiesPostProcessor())
            ->addPostProcessor(new PatternPropertiesPostProcessor())
            ->addPostProcessor(new CompositionRequiredPromotionPostProcessor())
            ->addPostProcessor(new TransformingFilterOutputTypePostProcessor())
            ->addPostProcessor(new DependencyPropertyConversionPostProcessor());
    }

    public function addPostProcessor(PostProcessor $postProcessor): self
    {
        $this->postProcessors[] = $postProcessor;

        return $this;
    }

    /**
     * Create an directory to store the models in. If the directory already exists and contains files all files will be
     * removed to provide an empty directory for model generation.
     *
     * @param string $modelPath     The absolute path to the directory
     * @param int    $directoryMode The mode to create the directory with
     */
    public function generateModelDirectory(string $modelPath, int $directoryMode = 0777): self
    {
        if (!is_dir($modelPath)) {
            mkdir($modelPath, $directoryMode, true);
        }

        $di = new RecursiveDirectoryIterator($modelPath, FilesystemIterator::SKIP_DOTS);
        $ri = new RecursiveIteratorIterator($di, RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($ri as $file) {
            $file->isDir() ?  rmdir($file->getRealPath()) : unlink($file->getRealPath());
        }

        return $this;
    }

    /**
     * Generate models from JSON-Schema files. Returns the paths of the generated files.
     *
     * The generator may be used for several runs. Each run applies the configuration as it is at the time of the
     * run, and the post processors added up to then. The generated classes are loaded into the running process, so
     * two runs in one process must not generate the same classes (e.g. use a different namespace prefix per run).
     *
     * @param SchemaProviderInterface $schemaProvider The provider used to fetch the JSON schemas to process
     * @param string $destination                     The directory where to put the generated PHP models
     *
     * @return string[]
     *
     * @throws FileSystemException      Will be thrown if the $destination directory doesn't exist or is not empty, or
     *                                  if a file system error occurred
     * @throws SchemaException          Will be thrown if a schema is invalid or can't be parsed
     * @throws RenderException          Will be thrown if a class can't be rendered correctly
     */
    public function generateModels(SchemaProviderInterface $schemaProvider, string $destination): array
    {
        if (!is_dir($destination) || count(scandir($destination)) > 2) {
            throw new FileSystemException("Destination directory '$destination' doesn't exist or is not empty");
        }

        // The post processors of this run: the serialization post processor depends on the configuration of the run
        // and is not added to the generator itself, where it would stay for later runs (also for a run with
        // serialization disabled, and twice for a second run with serialization enabled).
        $postProcessors = $this->postProcessors;
        if ($this->generatorConfiguration->hasSerializationEnabled()) {
            $postProcessors[] = new SerializationPostProcessor();
        }

        $renderQueue = new RenderQueue();
        $schemaProcessor = new SchemaProcessor(
            $schemaProvider,
            $destination,
            $this->generatorConfiguration,
            $renderQueue,
        );

        foreach ($schemaProvider->getSchemas() as $jsonSchema) {
            $schemaProcessor->process($jsonSchema);
        }

        // render all collected classes
        $renderQueue->execute($this->generatorConfiguration, $postProcessors);

        return $schemaProcessor->getGeneratedFiles();
    }
}
