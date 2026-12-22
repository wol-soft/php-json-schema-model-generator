<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Filter\IncompatibleFilterException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;

/**
 * Converts the value of a property which the base model takes over from schema dependencies like the dependency
 * schemas declare it: each dependency schema is represented by a probe class which declares its properties only, the
 * value is converted by an instance of the probe if the declaration holds and stays as provided otherwise (see
 * PropertyDependencyTrait). The conversion never reports an error: an invalid value is reported by the dependency
 * schema itself if its trigger is present. The conversion method is rendered by
 * DependencyPropertyConversionPostProcessor.
 *
 * Like the filter validators the check substitutes the value by reference and never fails, so the exception is never
 * thrown.
 */
class DependencyPropertyConversionValidator extends PropertyTemplateValidator
{
    /**
     * The declaring dependencies, trigger => declaration. A probe of null marks a property which the dependency schema
     * doesn't declare unambiguously: the dependency never converts it.
     *
     * @var array<string, array{probe: ?Schema, signature: ?string}>
     */
    private array $declarations = [];

    private ?PropertyInterface $mergedProperty = null;

    public function __construct(PropertyInterface $property)
    {
        parent::__construct(
            $property,
            DIRECTORY_SEPARATOR . 'Validator' . DIRECTORY_SEPARATOR . 'DependencyPropertyConversion.phptpl',
            ['conversionMethod' => ''],
            IncompatibleFilterException::class,
            [''],
        );

        $this->isResolved = true;
    }

    /**
     * The name of the method converting the value, reserved once the property and its attribute are final
     */
    public function setConversionMethod(string $conversionMethod): void
    {
        $this->templateValues['conversionMethod'] = $conversionMethod;
    }

    public function getConversionMethod(): string
    {
        return $this->templateValues['conversionMethod'];
    }

    /**
     * Registers the dependency schema of the trigger as a declaration of the property. Called with a probe once the
     * properties of the dependency schema are resolved, so a declaration may be recorded without a probe first.
     */
    public function addDeclaration(string $trigger, ?Schema $probe, ?string $signature): void
    {
        $this->declarations[$trigger] = ['probe' => $probe, 'signature' => $signature];
    }

    /**
     * @return array<string, array{probe: ?Schema, signature: ?string}>
     */
    public function getDeclarations(): array
    {
        return $this->declarations;
    }

    /**
     * The property of the probe which converts the value for the trigger, null if the dependency doesn't convert it
     */
    public function getProbeProperty(string $trigger): ?PropertyInterface
    {
        return $this->declarations[$trigger]['probe']?->getProperty($this->property->getName());
    }

    /**
     * The declarations of the dependencies which declare the property as an object: a value they all convert is an
     * instance of the class merging the objects
     *
     * @return array<string, PropertyInterface> trigger => the object property of the probe
     */
    public function getObjectDeclarations(): array
    {
        $objectDeclarations = [];

        foreach (array_keys($this->declarations) as $trigger) {
            $probeProperty = $this->getProbeProperty((string) $trigger);

            if ($probeProperty?->getNestedSchema() !== null) {
                $objectDeclarations[(string) $trigger] = $probeProperty;
            }
        }

        return $objectDeclarations;
    }

    /**
     * Whether a probe serializes the value it converts with a serializer of its own (e.g. of a transforming filter).
     * Known once the post processors processed the probes, i.e. when the classes are rendered.
     */
    public function hasProbeSerializer(): bool
    {
        foreach ($this->declarations as $trigger => ['probe' => $probe]) {
            $probeProperty = $this->getProbeProperty((string) $trigger);

            if ($probeProperty !== null && $probe->hasMethod('_serialize' . $probeProperty->getAttribute())) {
                return true;
            }
        }

        return false;
    }

    public function setMergedProperty(PropertyInterface $mergedProperty): void
    {
        $this->mergedProperty = $mergedProperty;
    }

    public function getMergedProperty(): ?PropertyInterface
    {
        return $this->mergedProperty;
    }

    /**
     * The conversion of the property the schema registered for the name. A property the schema declares itself takes
     * precedence over the declaration of a dependency schema and has no conversion.
     */
    public static function of(Schema $schema, string $propertyName): ?self
    {
        $property = $schema->getProperty($propertyName);

        // A property referencing a definition which is still being created has no validators yet: a transferred
        // property gets its conversion once the reference is resolved (see PropertyDependencyTrait)
        if ($property === null || !$property->isResolved()) {
            return null;
        }

        foreach ($property->getValidators() as $wrapper) {
            if ($wrapper->getValidator() instanceof self) {
                return $wrapper->getValidator();
            }
        }

        return null;
    }
}
