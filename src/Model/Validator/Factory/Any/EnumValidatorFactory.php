<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Any;

use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\EnumValidator;
use PHPModelGenerator\Model\Validator\Factory\AbstractValidatorFactory;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\TypeHintDecorator;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\JsonValue;
use PHPModelGenerator\Utils\NumericLiteral;
use PHPModelGenerator\Utils\TypeConverter;

class EnumValidatorFactory extends AbstractValidatorFactory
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

        $allowedValues = $json[$this->key];

        if (empty($allowedValues)) {
            throw new SchemaException(
                sprintf(
                    "Empty enum property '%s' in file %s",
                    $property->getName(),
                    $propertySchema->getFile(),
                ),
                $propertySchema,
            );
        }

        // Deduplicated by the JSON value: array_unique() compares strings, which turns every object and array value
        // into "Array" (keeping only the first of them) and merges 1, "1" and true.
        $allowedValues = JsonValue::unique($allowedValues);

        // no type information provided - inherit the types from the enum values
        if (!$property->getType()) {
            $typesOfEnum = array_unique(array_map(
                static fn($value): string => TypeConverter::gettypeToInternal(gettype($value)),
                $allowedValues,
            ));

            if (count($typesOfEnum) === 1) {
                $property->setType(new PropertyType($typesOfEnum[0]));
            } else {
                $hasNull = in_array('null', $typesOfEnum, true);
                $nonNullTypes = array_values(array_filter(
                    $typesOfEnum,
                    static fn(string $typeName): bool => $typeName !== 'null',
                ));

                if ($nonNullTypes) {
                    $propertyType = new PropertyType($nonNullTypes, $hasNull ? true : null);
                    $property->setType($propertyType, $propertyType);
                }
            }

            $property->addTypeHintDecorator(new TypeHintDecorator($typesOfEnum));
        }

        $implicitNullAllowed = $schemaProcessor->getGeneratorConfiguration()->isImplicitNullAllowed()
            && !$property->isRequired();

        $implicitNullAdded = $implicitNullAllowed && !in_array(null, $allowedValues, true);

        if ($implicitNullAdded) {
            $allowedValues[] = null;
        }

        NumericLiteral::registerNormalization($property, $allowedValues);

        $property->addValidator(
            (new EnumValidator(
                $property,
                $allowedValues,
                NumericLiteral::comparedLiterals($property, $allowedValues),
                $implicitNullAdded,
            ))->withJsonPointer($propertySchema->getPointer() . '/enum'),
            3,
        );
    }
}
