<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Object;

use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\Factory\AbstractValidatorFactory;
use PHPModelGenerator\Model\Validator\ForbiddenPatternPropertiesValidator;
use PHPModelGenerator\Model\Validator\PatternPropertiesValidator;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\JsonSchema as JsonSchemaUtil;
use PHPModelGenerator\Utils\PcrePattern;

class PatternPropertiesValidatorFactory extends AbstractValidatorFactory
{
    /**
     * @throws SchemaException
     */
    public function modify(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        $json = $propertySchema->getJson();

        if (!isset($json[$this->key])) {
            return;
        }

        foreach ($json[$this->key] as $pattern => $patternSchema) {
            // a numeric pattern ("1") is an integer key of the decoded JSON
            $pattern = (string) $pattern;

            if (@preg_match(PcrePattern::fromSchemaPattern($pattern), '') === false) {
                throw new SchemaException(
                    "Invalid pattern '$pattern' for pattern property in file {$propertySchema->getFile()}",
                    $propertySchema,
                );
            }

            if ($patternSchema === true) {
                continue;
            }

            if ($patternSchema === false) {
                $schema->addBaseValidator(
                    (new ForbiddenPatternPropertiesValidator(
                        $pattern,
                        $schema->getClassName(),
                        $propertySchema,
                    ))->withJsonPointer(
                        $propertySchema->getPointer() . '/' . $this->key
                            . '/' . JsonSchemaUtil::encodePointer($pattern),
                    ),
                );
                continue;
            }

            $schema->addBaseValidator(
                (new PatternPropertiesValidator(
                    $schemaProcessor,
                    $schema,
                    $pattern,
                    // Navigated by segments: the string form "patternProperties/" would trim the empty token of
                    // the empty pattern and resolve to the patternProperties object instead of its "" entry.
                    $propertySchema->navigate([$this->key, JsonSchemaUtil::encodePointer((string) $pattern)]),
                ))->withJsonPointer(
                    $propertySchema->getPointer() . '/' . $this->key . '/' . JsonSchemaUtil::encodePointer($pattern),
                ),
            );
        }
    }
}
