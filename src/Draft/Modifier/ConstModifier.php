<?php

declare(strict_types=1);

namespace PHPModelGenerator\Draft\Modifier;

use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\ConstValidator;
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

        $property->setType(
            new PropertyType(TypeConverter::gettypeToInternal(gettype($comparedConst))),
        );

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
