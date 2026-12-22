<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Object\InvalidPatternPropertiesException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\ReservedMethodName;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\PropertyProcessor\PropertyFactory;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\PcrePattern;
use PHPModelGenerator\Utils\RenderHelper;

class PatternPropertiesValidator extends PropertyTemplateValidator implements ObjectUpdateDependentValidatorInterface
{
    private readonly PropertyInterface $validationProperty;
    private readonly string $key;

    /**
     * @throws SchemaException
     */
    public function __construct(
        private readonly SchemaProcessor $schemaProcessor,
        Schema $schema,
        private readonly string $pattern,
        private readonly JsonSchema $propertyStructure,
    ) {
        $this->key = md5($propertyStructure->getJson()['key'] ?? $this->pattern);

        $propertyFactory = new PropertyFactory();

        $this->validationProperty = $propertyFactory->create(
            $schemaProcessor,
            $schema,
            'pattern property',
            $propertyStructure,
            true,
        );

        $this->validationProperty->onResolve(function (): void {
            $this->resolve();
        });

        parent::__construct(
            new Property($schema->getClassName(), null, $propertyStructure),
            DIRECTORY_SEPARATOR . 'Validator' . DIRECTORY_SEPARATOR . 'PatternProperties.phptpl',
            [
                'patternHash' => $this->key,
                'pattern' => base64_encode(PcrePattern::fromSchemaPattern($this->pattern)),
                'validationProperty' => $this->validationProperty,
                'schema' => $schema,
                'generatorConfiguration' => $schemaProcessor->getGeneratorConfiguration(),
                'viewHelper' => new RenderHelper($schemaProcessor->getGeneratorConfiguration()),
            ],
            InvalidPatternPropertiesException::class,
            [$this->pattern, '&$invalidProperties'],
        );

        $this->templateValues['validationMethod'] = ReservedMethodName::reserve(
            $schema,
            RenderHelper::extractedMethodNameCandidate($this->property, 'PatternProperty'),
        );
    }

    /**
     * @inheritDoc
     */
    public function getCheck(): string
    {
        $this->removeRequiredPropertyValidator($this->validationProperty);

        return parent::getCheck();
    }

    /**
     * The processor which built the pattern property: a declared property matching the pattern is narrowed to the type
     * of the pattern property after the schema is processed, which may rebuild its validators from the draft.
     */
    public function getSchemaProcessor(): SchemaProcessor
    {
        return $this->schemaProcessor;
    }

    /**
     * The schema of the pattern. The schema of the object doesn't necessarily contain the pattern, it may only refer to
     * the definition declaring it.
     */
    public function getPatternSchema(): JsonSchema
    {
        return $this->propertyStructure;
    }

    public function getPattern(): string
    {
        return $this->pattern;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getValidationProperty(): PropertyInterface
    {
        return $this->validationProperty;
    }

    /**
     * The values are validated by a closure which reads them as `$properties` and reports the invalid ones by
     * `$invalidProperties`
     */
    public function getValidatorSetUp(): string
    {
        return <<<'CODE'
            $properties = $value;
            $invalidProperties = [];
            CODE;
    }

    /**
     * A key matching the pattern is validated with its value against the schema of the pattern.
     */
    public function getObjectUpdateDependency(string $key): ObjectUpdateDependency
    {
        return preg_match(PcrePattern::fromSchemaPattern($this->pattern), $key) === 1
            ? ObjectUpdateDependency::Value
            : ObjectUpdateDependency::None;
    }

    /**
     * Any undeclared key may match the pattern.
     */
    public function getUndeclaredKeyDependency(): ObjectUpdateDependency
    {
        return ObjectUpdateDependency::Value;
    }
}
