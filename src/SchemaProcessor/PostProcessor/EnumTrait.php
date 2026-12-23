<?php

declare(strict_types=1);

namespace PHPModelGenerator\SchemaProcessor\PostProcessor;

use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Utils\NormalizedName;
use PHPModelGenerator\Utils\NumericLiteral;

/**
 * Share common enum code for enum generation in different languages
 */
trait EnumTrait
{
    /**
     * @throws SchemaException
     */
    private function validateEnum(
        PropertyInterface $property,
        array $json,
        array $values,
        bool $skipNonMappedEnums = false,
    ): bool {
        $throw = function (string $message) use ($property): void {
            throw new SchemaException(
                sprintf(
                    $message,
                    $property->getName(),
                    $property->getJsonSchema()->getFile(),
                ),
                $property->getJsonSchema(),
            );
        };

        $types = $this->getArrayTypes($values);

        // the enum must contain either only string values or provide a value map to resolve the values
        if ($types !== ['string'] && !isset($json['enum-map'])) {
            if ($skipNonMappedEnums) {
                return false;
            }

            $throw('Unmapped enum %s in file %s');
        }

        if (
            isset($json['enum-map'])
            && (
                !is_array($json['enum-map'])
                || $this->getArrayTypes(array_keys($json['enum-map'])) !== ['string']
                || !$this->mapsEveryValueOnce($json['enum-map'], $json['enum'], $values)
            )
        ) {
            $throw('invalid enum map %s in file %s');
        }

        return true;
    }

    /**
     * The enum-map maps every value of the enum to exactly one case: each entry maps a value of the enum, no value is
     * mapped twice and each of the $values (the values of the enum which fit the declared type) is mapped. An entry may
     * map a value of the enum which doesn't fit the declared type: the value is removed from the enum (see
     * filterValuesByDeclaredType()), its entry is never used. The values are compared strictly, the loosely equal 1,
     * '1' and true are values of their own.
     *
     * Rejected alternatives: intersecting the map with the values by array_uintersect() with a comparator which only
     * tells equal from unequal, as array_uintersect() sorts both arrays by the comparator, which is no ordering: the
     * intersection missed values depending on the order of the entries, a valid map of mixed values was rejected in one
     * order and accepted in another, a map with too many entries was rejected only by chance. Comparing the number of
     * entries with the number of $values, as it rejected the entry of a value removed for its type.
     */
    private function mapsEveryValueOnce(array $enumMap, array $enumValues, array $values): bool
    {
        $mappedValues = [];

        foreach ($enumMap as $mappedValue) {
            if (in_array($mappedValue, $mappedValues, true) || !in_array($mappedValue, $enumValues, true)) {
                return false;
            }

            $mappedValues[] = $mappedValue;
        }

        foreach ($values as $value) {
            if (!in_array($value, $mappedValues, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * JSON Schema compares numbers by their value, so the integral float 1.0 is the value 1 of an integer property,
     * which the generated class holds as the int 1. The enum values and the values of the enum-map are therefore
     * converted to int when the property only accepts integers. Leaving 1.0 out of the enum as a value which can't be
     * an integer was rejected: the input 1 was no valid backing value of the enum, and the value was dropped silently
     * (the literal value check accepts 1.0 for an integer property).
     */
    private function convertIntegralFloatsOfIntegerEnum(array $json): array
    {
        $declaredTypes = (array) ($json['type'] ?? []);

        if (!in_array('integer', $declaredTypes, true) || in_array('number', $declaredTypes, true)) {
            return $json;
        }

        $convert = static fn(mixed $value): mixed => is_float($value)
            ? NumericLiteral::toInteger($value) ?? $value
            : $value;

        $json['enum'] = array_map($convert, $json['enum']);

        if (is_array($json['enum-map'] ?? null)) {
            $json['enum-map'] = array_map($convert, $json['enum-map']);
        }

        return $json;
    }

    /**
     * Return the enum values restricted to those compatible with the declared "type" keyword.
     * Removes values that can never satisfy the type constraint and emits a warning for each
     * removed value so the developer is aware at generation time.
     */
    private function filterValuesByDeclaredType(array $json): array
    {
        $values = $json['enum'];

        if (!isset($json['type'])) {
            return $values;
        }

        $declaredTypes = is_array($json['type']) ? $json['type'] : [$json['type']];

        // Map JSON Schema type names to PHP gettype() return values
        $phpTypeMap = [
            'string'  => ['string'],
            'integer' => ['integer'],
            'number'  => ['integer', 'double'],
            'boolean' => ['boolean'],
            'null'    => ['NULL'],
            'array'   => ['array'],
            'object'  => ['object'],
        ];

        $allowedPhpTypes = [];
        foreach ($declaredTypes as $declaredType) {
            if (isset($phpTypeMap[$declaredType])) {
                $allowedPhpTypes = array_merge($allowedPhpTypes, $phpTypeMap[$declaredType]);
            }
        }

        if (empty($allowedPhpTypes)) {
            return $values;
        }

        // The values which can't have a declared type are left out of the enum. They are not reported here:
        // LiteralValueValidationPostProcessor already reported every enum value the property can never accept (with
        // the generation-time value validation disabled they are left out silently, the generated class rejects them).
        $compatibleValues = array_values(array_filter(
            $values,
            static fn(mixed $value): bool => in_array(gettype($value), $allowedPhpTypes, true),
        ));

        return $compatibleValues;
    }

    private function getArrayTypes(array $array): array
    {
        return array_unique(array_map(
            static fn($item): string => gettype($item),
            $array,
        ));
    }

    private function getCaseName(?array $map, mixed $value, JsonSchema $jsonSchema): string
    {
        $caseName = ucfirst(NormalizedName::from($map ? array_search($value, $map, true) : $value, $jsonSchema));

        if (preg_match('/^\d/', $caseName) === 1) {
            return "_$caseName";
        }

        return $caseName;
    }
}
