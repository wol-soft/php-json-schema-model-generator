<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Arrays;

use PHPModelGenerator\Exception\Arrays\UniqueItemsException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\Factory\AbstractValidatorFactory;
use PHPModelGenerator\Model\Validator\PropertyTemplateValidator;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;

class UniqueItemsValidatorFactory extends AbstractValidatorFactory
{
    public function modify(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        $json = $propertySchema->getJson();

        if (!isset($json[$this->key]) || $json[$this->key] !== true) {
            return;
        }

        $validator = new PropertyTemplateValidator(
            $property,
            DIRECTORY_SEPARATOR . 'Validator' . DIRECTORY_SEPARATOR . 'ArrayUnique.phptpl',
            [],
            UniqueItemsException::class,
        );

        // The validator depends on no other property, it is resolved right away. A template validator starts
        // unresolved (most of them wait for a nested property), an unresolved validator keeps the property and its
        // schema unresolved: the properties of a composition branch were never transferred, a merged class
        // received no property.
        $validator->resolve();

        $property->addValidator($validator);
    }
}
