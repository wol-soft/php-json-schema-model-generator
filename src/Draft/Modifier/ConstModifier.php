<?php

declare(strict_types=1);

namespace PHPModelGenerator\Draft\Modifier;

use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\ConstValidator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\DefaultArrayToEmptyArrayDecorator;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\NumericLiteral;
use PHPModelGenerator\Utils\TypeConverter;

class ConstModifier implements ModifierInterface
{
    public function modify(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        $json = $propertySchema->getJson();

        if (!array_key_exists('const', $json)) {
            return;
        }

        // The number of a const is compared like JSON Schema compares numbers (see NumericLiteral): for a property
        // whose type check admits a single numeric type the literal is converted to it, so `{"type": "number",
        // "const": 5}` compares (and is typed) as the float 5.0 its cast value is. Typing it by the int literal was
        // rejected: the cast value 5.0 never matched the int, so the property rejected every value.
        NumericLiteral::registerNormalization($property, [$json['const']]);
        [$comparedConst] = NumericLiteral::comparedLiterals($property, [$json['const']]);

        // An array defaulting to the empty array holds an array whatever its const is: the generated class stores the
        // empty array for null and for a not provided value, and every other value has passed the array type check.
        // Typing it by the const was rejected: the getter of `{"type": "array", "const": null}` was typed null and
        // failed on the empty array it returned.
        if (!DefaultArrayToEmptyArrayDecorator::isAppliedTo($property)) {
            $property->setType(
                new PropertyType(TypeConverter::gettypeToInternal(gettype($comparedConst))),
            );
        }

        $property->addValidator(
            (new ConstValidator(
                $property,
                $json['const'],
                $comparedConst,
                $schemaProcessor->getGeneratorConfiguration()->isImplicitNullAllowed() && !$property->isRequired(),
            ))->withJsonPointer($propertySchema->getPointer() . '/const'),
        );
    }
}
