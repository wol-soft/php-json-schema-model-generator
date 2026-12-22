<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Object\InvalidPatternPropertiesException;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Utils\JsonSchema as JsonSchemaUtil;
use PHPModelGenerator\Utils\PcrePattern;
use PHPModelGenerator\Utils\RenderHelper;

/**
 * Validator for patternProperties where the pattern schema is `false`.
 *
 * Any property whose key matches the pattern is forbidden. Throws
 * InvalidPatternPropertiesException listing the matched property names, consistent with the
 * exception thrown by PatternPropertiesValidator for schema-constrained pattern properties.
 */
class ForbiddenPatternPropertiesValidator extends AbstractPropertyValidator implements
    ObjectUpdateDependentValidatorInterface
{
    private readonly string $patternPointer;

    /**
     * @param string $pattern The unescaped regex pattern from the schema
     */
    public function __construct(private readonly string $pattern, string $className, JsonSchema $propertySchema)
    {
        parent::__construct(
            new Property($className, null, $propertySchema->withJson([])),
            InvalidPatternPropertiesException::class,
            [$pattern, '&$invalidProperties'],
        );

        $this->patternPointer = $propertySchema->getPointer()
            . '/patternProperties/'
            . JsonSchemaUtil::encodePointer($this->pattern);
    }

    public function getPattern(): string
    {
        return $this->pattern;
    }

    public function getValidatorSetUp(): string
    {
        return <<<'CODE'
            $properties = $value;
            $invalidProperties = [];
            CODE;
    }

    public function getCheck(): string
    {
        $patternLiteral = RenderHelper::exportScalar(PcrePattern::fromSchemaPattern($this->pattern));
        $pointerLiteral = RenderHelper::exportScalar($this->patternPointer);

        return <<<PHP
            (function () use (\$properties, &\$invalidProperties) {
                foreach (\$properties as \$propertyKey => \$propertyValue) {
                    \$propertyKey = (string) \$propertyKey;
                    if (!preg_match($patternLiteral, \$propertyKey)) {
                        continue;
                    }
                    \$invalidProperties[\$propertyKey] = [
                        new \PHPModelGenerator\Exception\Generic\DeniedPropertyException(
                            \$propertyValue,
                            \$propertyKey,
                            $pointerLiteral,
                        ),
                    ];
                }
                return !empty(\$invalidProperties);
            })()
            PHP;
    }

    /**
     * A key matching the pattern is rejected by its presence.
     */
    public function getObjectUpdateDependency(string $key): ObjectUpdateDependency
    {
        return preg_match(PcrePattern::fromSchemaPattern($this->pattern), $key) === 1
            ? ObjectUpdateDependency::AddedKey
            : ObjectUpdateDependency::None;
    }

    /**
     * Any undeclared key may match the pattern.
     */
    public function getUndeclaredKeyDependency(): ObjectUpdateDependency
    {
        return ObjectUpdateDependency::AddedKey;
    }
}
