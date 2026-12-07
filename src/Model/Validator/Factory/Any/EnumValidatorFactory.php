<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Any;

use PHPModelGenerator\Exception\MessageFormatter;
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
        $this->warnAboutEqualNumbers($schemaProcessor, $property, $propertySchema, $allowedValues);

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

    /**
     * JSON Schema counts an int and a float of the same value (1 and 1.0) as the same value, so an enum listing both
     * lists one value twice, which JsonValue::unique() keeps as it tells the int from the float. Both values are kept
     * and only reported: the values decide the type of an untyped enum (`int | float`) and the cases of a generated
     * enum class, so dropping one silently was rejected. Keeping them without a warning was rejected as well: the
     * generated enum class has two cases for one value, which is rarely intended.
     */
    private function warnAboutEqualNumbers(
        SchemaProcessor $schemaProcessor,
        PropertyInterface $property,
        JsonSchema $propertySchema,
        array $allowedValues,
    ): void {
        $integers = array_values(array_filter($allowedValues, is_int(...)));

        foreach (array_filter($allowedValues, is_float(...)) as $float) {
            $integer = NumericLiteral::toInteger($float);

            if ($integer === null || !in_array($integer, $integers, true)) {
                continue;
            }

            $schemaProcessor->getGeneratorConfiguration()->getLogger()->warning(
                "Enum values {integer} and {float} of property '{property}' in file {file} are the same number in"
                    . ' JSON Schema: both are kept',
                [
                    'integer' => MessageFormatter::format($integer),
                    'float' => MessageFormatter::format($float),
                    'property' => $property->getName(),
                    'file' => $propertySchema->getFile(),
                ],
            );
        }
    }
}
