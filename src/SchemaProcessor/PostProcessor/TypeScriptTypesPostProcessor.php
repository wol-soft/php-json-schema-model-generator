<?php

declare(strict_types=1);

namespace PHPModelGenerator\SchemaProcessor\PostProcessor;

use PHPMicroTemplate\Render;
use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Interfaces\JSONModelInterface;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\Utils\RenderFactory;
use PHPModelGenerator\Utils\RenderHelper;

class TypeScriptTypesPostProcessor extends PostProcessor
{
    use EnumTrait;

    private string $targetDirectory;
    private bool $renderEnums;
    private Render $renderer;
    private GeneratorConfiguration $generatorConfiguration;
    private RenderHelper $renderHelper;

    /** @var Schema[] */
    private array $schemas = [];

    public function __construct(string $targetDirectory, bool $renderEnums = true)
    {
        (new ModelGenerator())->generateModelDirectory($targetDirectory);

        $this->targetDirectory = $targetDirectory;
        $this->renderEnums = $renderEnums;
        $this->renderer = RenderFactory::create(__DIR__ . DIRECTORY_SEPARATOR . 'Templates' . DIRECTORY_SEPARATOR);
    }

    public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
    {
        $this->generatorConfiguration ??= $generatorConfiguration;
        $this->renderHelper ??= new RenderHelper($generatorConfiguration);

        $this->schemas[] = $schema;
    }

    public function postProcess(): void
    {
        parent::postProcess();

        foreach ($this->schemas as $schema) {
            $enumMap = [];

            foreach ($schema->getProperties() as $property) {
                $json = $property->getJsonSchema()->getJson();

                if (!$this->renderEnums || !isset($json['enum'])) {
                    continue;
                }

                // the same values and cases as the PHP enum, see EnumPostProcessor
                $json = $this->convertIntegralFloatsOfIntegerEnum($json);
                $values = $this->filterValuesByDeclaredType($json);

                if ($this->validateEnum($property, $json, $values)) {
                    // TODO: deduplicate
                    $enumMap[$property->getName()] = $this->renderEnum($schema, $property, $json, $values);
                }
            }

            $result = file_put_contents(
                // TODO nested directory structure from namespaces
                $this->targetDirectory . DIRECTORY_SEPARATOR . $schema->getClassName() . '.ts',
                $this->renderer->renderTemplate(
                    'TypeScriptType.tstpl',
                    [
                        'name' => $schema->getClassName(),
                        'properties' => array_filter(
                            $schema->getProperties(),
                            fn(PropertyInterface $property): bool => !$property->isInternal(),
                        ),
                        'imports' => [
                            ...$this->getTypeScriptImports($schema),
                            ...array_map(fn (string $enum): array => ['name' => $enum, 'path' => "./$enum"], $enumMap),
                        ],
                        'typescriptType' => fn (PropertyInterface $property): string => join(
                            ' | ',
                            array_unique(
                                array_map(
                                    function (string $type) use ($property, $enumMap): string {
                                        if (isset($enumMap[$property->getName()]) && $type !== 'null') {
                                            return $enumMap[$property->getName()];
                                        }

                                        return match (str_replace('[]', '', $type)) {
                                            'null' => 'null',
                                            'string' => 'string',
                                            'int', 'float' => 'number',
                                            'bool' => 'boolean',
                                            '', 'mixed' => 'any',
                                            default => str_replace('[]', '', $type),
                                        } . (str_contains($type, '[]') ? '[]' : '');
                                    },
                                    explode('|', $this->renderHelper->getTypeHintAnnotation($property)),
                                ),
                            ),
                        ),
                    ],
                )
            );

            if ($result === false) {
                // @codeCoverageIgnoreStart
                throw new FileSystemException("Can't write TypeScript type {$schema->getClassName()}.",);
                // @codeCoverageIgnoreEnd
            }

            $this->generatorConfiguration->getLogger()->info(
                'Rendered TypeScript type {type}',
                ['type' => $schema->getClassName()],
            );
        }
    }

    /**
     * @return array<int, array{name: string, path: string}>
     */
    private function getTypeScriptImports(Schema $schema): array
    {
        $imports = [];

        foreach ($schema->getProperties() as $property) {
            // use typehint instead of type to cover multi-types
            $types = array_unique(
                [...explode('|', $property->getTypeHint()), ...explode('|', $property->getTypeHint(true))],
            );

            foreach ($types as $type) {
                $type = str_replace('[]', '', $type);

                // as the typehint only knows the class name but not the fqcn, lookup in the original imports
                foreach ($schema->getUsedClasses() as $originalClassImport) {
                    if (str_ends_with($originalClassImport, "\\$type")) {
                        $type = $originalClassImport;
                    }
                }

                if (class_exists($type) && in_array(JSONModelInterface::class, class_implements($type))) {
                    // keyed by the class: a class used by several properties is imported once
                    $imports[$type] = [
                        // not basename(): it splits a class name by the backslash on Windows only
                        'name' => substr((string) strrchr("\\$type", '\\'), 1),
                        'path' => $this->relativeNamespacePath($schema, $type),
                    ];
                }
            }
        }

        return array_values($imports);
    }

    private function relativeNamespacePath(Schema $schema, string $targetNS): string
    {
        $baseParts = preg_split(
            '/\\\\+/',
            trim($this->generatorConfiguration->getNamespacePrefix() . '\\' . $schema->getClassPath(), '\\'),
        ) ?: [];
        $targetParts = preg_split('/\\\\+/', trim($targetNS, '\\')) ?: [];

        $i = 0;
        $max = min(count($baseParts), count($targetParts));
        while ($i < $max && $baseParts[$i] === $targetParts[$i]) {
            $i++;
        }

        $ups   = array_fill(0, max(count($baseParts) - $i, 0), '..');
        $downs = array_slice($targetParts, $i);
        $parts = array_merge($ups, $downs);
        $rel   = implode('/', $parts);

        return './' . $rel;
    }

    private function renderEnum(Schema $schema, PropertyInterface $property, array $json, array $values): string
    {
        $enumName = $json['$id'] ?? $schema->getClassName() . ucfirst($property->getName());
        $cases = [];

        foreach ($values as $value) {
            $caseName = $this->getCaseName($json['enum-map'] ?? null, $value, $property->getJsonSchema());
            $cases[$caseName] = var_export($value, true);
        }

        $result = file_put_contents(
            $this->targetDirectory . DIRECTORY_SEPARATOR . $enumName . '.ts',
            $this->renderer->renderTemplate(
                'TypeScriptEnum.tstpl',
                ['name' => $enumName, 'cases' => $cases],
            ),
        );

        if ($result === false) {
            // @codeCoverageIgnoreStart
            throw new FileSystemException("Can't write TypeScript enum $enumName.",);
            // @codeCoverageIgnoreEnd
        }

        $this->generatorConfiguration->getLogger()->info('Rendered TypeScript enum {enum}', ['enum' => $enumName]);

        return $enumName;
    }
}
