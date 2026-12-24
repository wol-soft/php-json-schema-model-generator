<?php

declare(strict_types=1);

namespace PHPModelGenerator\SchemaProcessor\PostProcessor;

use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Interfaces\JSONModelInterface;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\TypeHintDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\TypeHintTransferDecorator;
use PHPModelGenerator\Utils\ClassReference;
use PHPModelGenerator\Utils\RenderFactory;
use PHPModelGenerator\Utils\RenderHelper;

class BuilderClassPostProcessor extends PostProcessor
{
    /** @var Schema[] */
    private array $schemas = [];
    private ?GeneratorConfiguration $generatorConfiguration = null;
    private ?RenderHelper $renderHelper = null;

    public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
    {
        // collect the schemas and generate builder classes in postProcess hook to make sure the related model class
        // already has been created
        $this->schemas[] = $schema;
        $this->generatorConfiguration ??= $generatorConfiguration;
        $this->renderHelper ??= new RenderHelper($generatorConfiguration);
    }

    /**
     * The post processor is used for every run of the generator it was added to: the schemas of an earlier run must
     * not be rendered again, which would overwrite their builder files with the configuration of the current run.
     */
    public function preProcess(): void
    {
        $this->schemas = [];
        $this->generatorConfiguration = null;
        $this->renderHelper = null;
    }

    public function postProcess(): void
    {
        parent::postProcess();

        foreach ($this->schemas as $schema) {
            $properties = [];
            foreach ($schema->getProperties() as $property) {
                if (!$property->isInternal()) {
                    $properties[] = (clone $property)
                        ->setReadOnly(false)
                        ->addTypeHintDecorator(new TypeHintTransferDecorator($property))
                        ->filterValidators(static fn(Validator $validator): bool => false);
                }
            }

            $this->acceptNestedBuilders($properties);

            $namespace = trim(
                join('\\', [$this->generatorConfiguration->getNamespacePrefix(), $schema->getClassPath()]),
                '\\',
            );

            $result = file_put_contents(
                $filename = str_replace('.php', 'Builder.php', $schema->getTargetFileName()),
                RenderHelper::finalizeCode(
                    RenderFactory::create(__DIR__ . DIRECTORY_SEPARATOR . 'Templates' . DIRECTORY_SEPARATOR)
                        ->renderTemplate(
                            'BuilderClass.phptpl',
                            [
                                'namespace'              => $namespace,
                                'class'                  => $schema->getClassName(),
                                'modelClass'             => ClassReference::fromSchema(
                                    $schema,
                                    $this->generatorConfiguration,
                                ),
                                'schema'                 => $schema,
                                'properties'             => $properties,
                                'generatorConfiguration' => $this->generatorConfiguration,
                                'viewHelper'             => new RenderHelper($this->generatorConfiguration),
                            ],
                        ),
                )
            );

            $fqcn = "$namespace\\{$schema->getClassName()}Builder";

            if ($result === false) {
                // @codeCoverageIgnoreStart
                throw new FileSystemException("Can't write builder class $fqcn.",);
                // @codeCoverageIgnoreEnd
            }

            require $filename;

            $this->generatorConfiguration->getLogger()->info('Rendered builder class {class}', ['class' => $fqcn]);
        }
    }

    /**
     * A property which holds a nested model accepts its builder and the plain data as well, which results in an object
     * instantiation and validation during the build process
     *
     * @param PropertyInterface[] $properties
     */
    private function acceptNestedBuilders(array $properties): void
    {
        foreach ($properties as $property) {
            // use typehint instead of type to cover multi-types
            foreach (
                array_unique([
                    ...explode('|', $this->renderHelper->getTypeHintAnnotation($property)),
                    ...explode('|', $this->renderHelper->getTypeHintAnnotation($property, true)),
                ]) as $typeAnnotation
            ) {
                $type = str_replace('[]', '', $typeAnnotation);

                if (is_subclass_of($type, JSONModelInterface::class)) {
                    $property->addTypeHintDecorator(new TypeHintDecorator(
                        [$type . 'Builder' . (str_contains($typeAnnotation, '[]') ? '[]' : ''), 'array'],
                    ));

                    $property->setType();
                }
            }
        }
    }
}
