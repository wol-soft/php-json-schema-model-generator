<?php

declare(strict_types=1);

namespace PHPModelGenerator\Draft\Modifier;

use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\TypeCheckInterface;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\NumericLiteral;
use PHPModelGenerator\Utils\TypeConverter;

class DefaultValueModifier implements ModifierInterface
{
    public function modify(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        $json = $propertySchema->getJson();

        if (!array_key_exists('default', $json)) {
            return;
        }

        // Scalar branch defaults are unreachable: the property value itself is what the
        // composition branch discriminates on, so a default can only fire when no value is
        // provided — but without a value there is no signal to select the branch in the
        // first place. Warn and drop rather than applying the default unconditionally.
        if ($this->isScalarInsideCompositionBranch($propertySchema)) {
            $schemaProcessor->getGeneratorConfiguration()->getLogger()->warning(
                "Property '{property}' declares a default value inside a composition branch in file"
                    . " '{file}': scalar branch defaults are unreachable and are ignored",
                ['property' => $property->getName(), 'file' => $propertySchema->getFile()],
            );

            return;
        }

        $default = $json['default'];

        if ($default === null) {
            $property->setDefaultValue(DefaultValue::fromValue(null));
            return;
        }

        $types   = isset($json['type']) ? (array) $json['type'] : [];

        if (empty($types)) {
            $property->setDefaultValue(DefaultValue::fromValue($default));
            return;
        }

        foreach ($types as $jsonType) {
            $phpType = TypeConverter::jsonSchemaToPHP($jsonType);

            // Allow integer literals as defaults for 'number' (float) properties. A number whose type
            // check a composition already made accept an int (int | float, or int when narrowed)
            // keeps the int the schema declares: the float would be rejected by an int property, and
            // an int | float property would hand out 5.0 for a default but 5 for the same input.
            // The type check is consulted, not getType(): a transforming filter replaces the type
            // with its output type, and an int output (e.g. a rounding filter) doesn't stop the
            // number from casting its input, so its default has to be cast as well.
            if ($phpType === 'float' && is_int($default)) {
                if ($this->typeCheckAccepts($property, 'int')) {
                    $property->setDefaultValue(DefaultValue::fromValue($default));
                    return;
                }

                $property->setDefaultValue(DefaultValue::fromConvertedValue((float) $default, $default));
                return;
            }

            // An integral float is the integer of the same value (JSON Schema compares numbers by their value, like
            // for the const and enum values of an integer), so a property holding only ints - an integer, or a number
            // its composition narrowed to int - holds the int. Keeping the float was rejected: the type check of the
            // generated class rejected its own default.
            $integerDefault = NumericLiteral::toInteger($default);

            if (
                $integerDefault !== null
                && is_float($default)
                && ($phpType === 'int'
                    || ($phpType === 'float'
                        && $this->typeCheckAccepts($property, 'int')
                        && !$this->typeCheckAccepts($property, 'float')))
            ) {
                $property->setDefaultValue(DefaultValue::fromConvertedValue($integerDefault, $default));
                return;
            }

            $typeCheckFn = 'is_' . $phpType;

            // "array" additionally requires array_is_list(): a JSON object and a JSON array
            // both decode to a PHP array, so is_array() alone cannot tell a JSON-object-shaped
            // default apart from a genuine JSON-array default.
            $matchesType = $phpType === 'array'
                ? is_array($default) && array_is_list($default)
                : (function_exists($typeCheckFn) && $typeCheckFn($default));

            if ($matchesType) {
                $property->setDefaultValue(DefaultValue::fromValue($default));
                return;
            }
        }

        // A default of none of the declared types is kept as stated: the generated class rejects it like any other
        // value, which LiteralValueValidationPostProcessor reports once every validator of the property is known
        // (unless the generation-time value validation is disabled).
        // Rejecting it here was rejected: a check by the declared type alone missed every other validator (e.g. a
        // default shorter than the minLength) and duplicated the check of the type.
        $property->setDefaultValue(DefaultValue::fromValue($default));
    }

    private function typeCheckAccepts(PropertyInterface $property, string $phpType): bool
    {
        foreach ($property->getValidators() as $validator) {
            $typeCheck = $validator->getValidator();

            if ($typeCheck instanceof TypeCheckInterface && in_array($phpType, $typeCheck->getTypes(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns true when the given property schema is a scalar branch schema (not an object
     * with declared sub-properties) that sits directly at a composition branch level.
     *
     * Two cases must be distinguished:
     *
     * - A *named property inside an object-typed branch* (e.g. `sandbox` in
     *   `oneOf/1/properties/sandbox`) — its pointer ends with `/properties/<name>`.
     *   This is an object-level branch default, applied per branch at runtime; it must not be dropped.
     *
     * - A *branch schema that is itself scalar* (e.g. `oneOf/0` → `{type:string, default:"x"}`
     *   where the property value IS the discriminant) — its pointer ends with a branch-index
     *   segment, not `/properties/<name>`. This default is unreachable and must be dropped.
     *
     * A property whose pointer ends with `/properties/<name>` is always in the first category.
     * For the remaining pointers, stripping all `/properties/<name>` segments removes noise
     * from intermediate object-nesting, and the regex tests whether a composition keyword
     * segment is present in the structural path.
     */
    private function isScalarInsideCompositionBranch(JsonSchema $propertySchema): bool
    {
        if (isset($propertySchema->getJson()['properties'])) {
            return false;
        }

        $pointer = $propertySchema->getPointer();

        // A pointer ending in /properties/<name> means this is a named property inside an
        // object-typed branch — handled by per-branch runtime application, not warned about.
        if (preg_match('#/properties/[^/]+$#', $pointer)) {
            return false;
        }

        // Strip intermediate /properties/<name> segments to prevent false positives from
        // root properties coincidentally named after a composition keyword, then append '/'
        // so end-of-string branch segments are catchable by the regex.
        $structuralPointer = preg_replace('#/properties/[^/]+#', '', $pointer) . '/';

        return preg_match('#/(allOf|anyOf|oneOf)/\d+/#', $structuralPointer)
            || preg_match('#/(if|then|else)/#', $structuralPointer);
    }
}
