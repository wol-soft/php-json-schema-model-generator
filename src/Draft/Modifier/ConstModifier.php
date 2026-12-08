<?php

declare(strict_types=1);

namespace PHPModelGenerator\Draft\Modifier;

use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\ConstValidator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\DefaultArrayToEmptyArrayDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\ObjectInstantiationDecorator;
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

        // The type is derived from the const only for a property which holds the provided value as it is:
        // - An array defaulting to the empty array holds an array whatever its const is: the generated class stores
        //   the empty array for null and for a not provided value, and every other value has passed the array type
        //   check. Typing it by the const was rejected: the getter of `{"type": "array", "const": null}` was typed
        //   null and failed on the empty array it returned.
        // - A property which holds the model of a nested class holds the model, the const compares the provided data.
        //   Typing it by the const was rejected: the getter of an object const returned the model but was typed array.
        // - The schema of a class (the root of a schema file) is held by no property.
        if (
            !$property instanceof BaseProperty
            && !DefaultArrayToEmptyArrayDecorator::isAppliedTo($property)
            && !ObjectInstantiationDecorator::isAppliedTo($property)
        ) {
            $property->setType(
                new PropertyType(TypeConverter::gettypeToInternal(gettype($comparedConst))),
            );
        }

        $validator = (new ConstValidator(
            $property,
            $json['const'],
            $comparedConst,
            $schemaProcessor->getGeneratorConfiguration()->isImplicitNullAllowed() && !$property->isRequired(),
        ))->withJsonPointer($propertySchema->getPointer() . '/const');

        // The const of the schema of a class (the root of a schema file) constrains the object itself. No property of
        // a class holds the object, so the validator is rendered with the validators of the object. It compares the
        // data of the whole object: as a post composition validator it validates the state of the object after an
        // update. An object level validator (eg. maxProperties) only receives the updated key of an update.
        if ($property instanceof BaseProperty) {
            $schema->addPostCompositionValidator($validator);

            return;
        }

        $property->addValidator($validator);
    }
}
