<?php

declare(strict_types=1);

namespace PHPModelGenerator\SchemaProcessor\PostProcessor\Internal;

use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\Validator\DependencyPropertyConversionValidator;
use PHPModelGenerator\SchemaProcessor\Hook\SetterAfterValidationHookInterface;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\RenderedMethod;
use PHPModelGenerator\Utils\RenderHelper;

/**
 * Renders the conversion of the properties a schema takes over from its schema dependencies (see
 * DependencyPropertyConversionValidator): a method per property, which converts the value with the probe of the
 * declaring dependency, and for a property declared by several dependencies a hook converting the stored value again
 * once a trigger is added by a setter or by populate, as the conversion depends on the triggers which are present.
 */
class DependencyPropertyConversionPostProcessor extends PostProcessor
{
    public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
    {
        $conversionsByTrigger = [];

        foreach ($schema->getProperties() as $property) {
            $conversion = DependencyPropertyConversionValidator::of($schema, $property->getName());

            if ($conversion === null) {
                continue;
            }

            $conversion->setConversionMethod(
                $schema->reserveMethodName('_convertDependencyProperty' . ucfirst($property->getAttribute())),
            );

            $this->addConversionMethod($schema, $generatorConfiguration, $property, $conversion);

            if (count($conversion->getDeclarations()) > 1) {
                foreach (array_keys($conversion->getDeclarations()) as $trigger) {
                    $conversionsByTrigger[(string) $trigger][] = [$property, $conversion];
                }
            }
        }

        if ($conversionsByTrigger !== []) {
            $this->addTriggerUpdateHook($schema, $conversionsByTrigger);
        }
    }

    private function addConversionMethod(
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
        PropertyInterface $property,
        DependencyPropertyConversionValidator $conversion,
    ): void {
        $declarations = [];
        $groups = [];
        $componentIndex = 0;

        foreach ($conversion->getDeclarations() as $trigger => ['probe' => $probe, 'signature' => $signature]) {
            $probeProperty = $conversion->getProbeProperty((string) $trigger);

            // Dependencies which declare the property identically convert the value alike
            $group = $signature !== null && $probeProperty !== null
                ? ($groups[$signature] ??= count($groups))
                : 'unconverted' . $componentIndex;

            if ($probeProperty === null) {
                $declarations[] = sprintf(
                    '%s => [null, null, %s, false, %d]',
                    RenderHelper::exportScalar((string) $trigger),
                    RenderHelper::exportScalar($group),
                    $componentIndex++,
                );

                continue;
            }

            $this->addUsedClass($schema, $generatorConfiguration, $probe);

            $declarations[] = sprintf(
                '%s => [%s::class, %s, %s, %s, %d]',
                RenderHelper::exportScalar((string) $trigger),
                $probe->getClassName(),
                RenderHelper::exportScalar('get' . ucfirst($probeProperty->getAttribute())),
                RenderHelper::exportScalar($group),
                $probeProperty->getNestedSchema() !== null ? 'true' : 'false',
                $componentIndex++,
            );
        }

        $mergedProperty = $conversion->getMergedProperty();
        $mergedValuesMethod = $mergedProperty !== null
            ? $this->addMergedValuesMethod($schema, $generatorConfiguration, $property, $conversion)
            : '';

        $schema->addMethod(
            $conversion->getConversionMethod(),
            new RenderedMethod(
                $schema,
                $generatorConfiguration,
                'DependencyPropertyConversion.phptpl',
                [
                    'property' => $property,
                    'conversionMethod' => $conversion->getConversionMethod(),
                    'key' => RenderHelper::exportScalar($property->getName()),
                    'single' => count($declarations) === 1,
                    'declarations' => '[' . implode(', ', $declarations) . ']',
                    'mergedClass' => $mergedProperty?->getNestedSchema()->getClassName() ?? '',
                    'mergedValuesMethod' => $mergedValuesMethod,
                ],
            ),
        );
    }

    /**
     * The values the objects of the probes produced, which differ from the provided value (instantiated nested
     * objects, filtered values, defaults): the merged object is created from the provided value replaced by them,
     * like the merged value of a composition (see AbstractComposedPropertyValidator::addMergedBranchProperty()).
     */
    private function addMergedValuesMethod(
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
        PropertyInterface $property,
        DependencyPropertyConversionValidator $conversion,
    ): string {
        $method = $schema->reserveMethodName('_getMergedDependencyValues' . ucfirst($property->getAttribute()));
        $componentDefaultValueMap = [];
        $propertyAccessors = [];
        $componentIndex = 0;

        foreach (array_keys($conversion->getDeclarations()) as $trigger) {
            $probeProperty = $conversion->getProbeProperty((string) $trigger);

            foreach ($probeProperty?->getNestedSchema()?->getProperties() ?? [] as $objectProperty) {
                if ($objectProperty->isInternal()) {
                    continue;
                }

                $propertyAccessors[$objectProperty->getName()] = 'get' . ucfirst($objectProperty->getAttribute());

                if ($objectProperty->getDefaultValue() !== null) {
                    $componentDefaultValueMap[$componentIndex][] = $objectProperty->getName();
                }
            }

            $componentIndex++;
        }

        $schema->addMethod(
            $method,
            new RenderedMethod(
                $schema,
                $generatorConfiguration,
                'GetModifiedValues.phptpl',
                [
                    'modifiedValuesMethod' => $method,
                    'componentDefaultValueMap' => RenderHelper::varExportArray($componentDefaultValueMap),
                    'propertyAccessors' => RenderHelper::varExportArray($propertyAccessors),
                    'filteredKeys' => RenderHelper::varExportArray([]),
                    'sourceTrackedKeys' => RenderHelper::varExportArray([]),
                ],
            ),
        );

        return $method;
    }

    /**
     * @param array<string, list<array{PropertyInterface, DependencyPropertyConversionValidator}>> $byTrigger
     *        trigger => the properties declared by several dependencies including the one of the trigger, with their
     *        conversion
     */
    private function addTriggerUpdateHook(Schema $schema, array $byTrigger): void
    {
        $schema->addSchemaHook(new class ($byTrigger) implements SetterAfterValidationHookInterface {
            public function __construct(private readonly array $conversionsByTrigger)
            {
            }

            public function getCode(PropertyInterface $property, bool $batchUpdate = false): string
            {
                return implode(
                    "\n\n",
                    array_map(
                        static function (array $dependentConversion): string {
                            [$dependentProperty, $conversion] = $dependentConversion;
                            $key = RenderHelper::exportScalar($dependentProperty->getName());

                            return sprintf(
                                "if (array_key_exists(%s, \$this->_rawModelDataInput)) {\n"
                                    . "    \$this->%s = \$this->%s(\$this->_rawModelDataInput[%s], []);\n"
                                    . '}',
                                $key,
                                $dependentProperty->getAttribute(true),
                                $conversion->getConversionMethod(),
                                $key,
                            );
                        },
                        $this->conversionsByTrigger[$property->getName()] ?? [],
                    ),
                );
            }
        });
    }

    private function addUsedClass(Schema $schema, GeneratorConfiguration $generatorConfiguration, Schema $probe): void
    {
        $schema->addUsedClass(
            join(
                '\\',
                array_filter([
                    $generatorConfiguration->getNamespacePrefix(),
                    $probe->getClassPath(),
                    $probe->getClassName(),
                ]),
            ),
        );
    }
}
