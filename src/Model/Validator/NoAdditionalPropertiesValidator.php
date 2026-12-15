<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Object\AdditionalPropertiesException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Utils\PcrePattern;
use PHPModelGenerator\Utils\RenderHelper;

class NoAdditionalPropertiesValidator extends PropertyTemplateValidator implements
    ObjectUpdateDependentValidatorInterface
{
    /** @var string[] */
    private readonly array $declaredProperties;

    public function __construct(PropertyInterface $property, array $json)
    {
        $this->isResolved = true;
        // numeric property names are integer array keys
        $this->declaredProperties = array_map('strval', array_keys($json['properties'] ?? []));

        parent::__construct(
            $property,
            DIRECTORY_SEPARATOR . 'Validator' . DIRECTORY_SEPARATOR . 'NoAdditionalProperties.phptpl',
            [
                'properties' => RenderHelper::varExportArray(array_keys($json['properties'] ?? [])),
                'pattern' => self::patternPropertiesRegexLiteral($json),
            ],
            AdditionalPropertiesException::class,
            ['&$additionalProperties'],
        );
    }

    /**
     * A PHP string literal holding one regex which matches every key covered by patternProperties, or an empty
     * string if the schema declares no patternProperties. The complete regex is exported rather than spliced into a
     * quoted literal of the template: a single-quoted literal unescapes backslashes, so a pattern like ^a\\b$ would
     * otherwise reach preg_match as ^a\b$ (a word boundary instead of a literal backslash). The check is on the
     * declared keys, not on the joined regex: an empty pattern ("") matches every key but joins to an empty string.
     */
    private static function patternPropertiesRegexLiteral(array $json): string
    {
        if (empty($json['patternProperties'])) {
            return '';
        }

        return RenderHelper::exportScalar(
            PcrePattern::fromSchemaPattern(join('|', array_keys($json['patternProperties']))),
        );
    }

    /**
     * A declared property is no additional property, any other key is rejected by its presence.
     */
    public function getObjectUpdateDependency(string $key): ObjectUpdateDependency
    {
        return in_array($key, $this->declaredProperties, true)
            ? ObjectUpdateDependency::None
            : ObjectUpdateDependency::AddedKey;
    }

    public function getUndeclaredKeyDependency(): ObjectUpdateDependency
    {
        return ObjectUpdateDependency::AddedKey;
    }
}
