<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Validator\TypeCheckInterface;

/**
 * JSON Schema compares numbers by their value, so 1 and 1.0 are the same `enum` / `const` value, while the generated
 * checks compare strictly. Each numeric literal is therefore compared in every PHP form which holds exactly its value
 * (see withEqualNumbers()), independent of the type of the property: the type only decides the form the property
 * stores a number in (see NumericCastDecorator), the comparison accepts every form.
 *
 * Comparing loosely (`==`) was rejected: it matches the float 2^53 to the int 2^53 + 1, a different number. Converting
 * the literals to the numeric type of the property was rejected: the literals had to be converted again at every
 * place which changes the type of a property afterwards (a composition, a merge), and a property holding both types
 * replaced the provided number with the literal it equals, so it stored 1 or 1.0 depending on how the schema spelled
 * the literal instead of the number provided.
 */
class NumericLiteral
{
    /** 2^63, the first float beyond the int range */
    private const float INT_RANGE_END = 9223372036854775808.0;

    /**
     * The literals as the strict comparison of a generated check compares them: every number followed by the number
     * of the other PHP type with exactly the same value (1 by 1.0, 1.0 by 1). A number without such a counterpart is
     * listed alone: 2.5, an int beyond 2^53 (its float is another number) and a float beyond the int range.
     */
    public static function withEqualNumbers(array $literals): array
    {
        $comparedLiterals = [];

        foreach ($literals as $literal) {
            $forms = [$literal];

            if (is_int($literal) && self::toInteger((float) $literal) === $literal) {
                $forms[] = (float) $literal;
            } elseif (is_float($literal) && self::toInteger($literal) !== null) {
                $forms[] = self::toInteger($literal);
            }

            foreach ($forms as $form) {
                if (!in_array($form, $comparedLiterals, true)) {
                    $comparedLiterals[] = $form;
                }
            }
        }

        return $comparedLiterals;
    }

    /**
     * $literal in the numeric type the type check of $property admits, if it admits a single one: the float 5.0 for
     * the const 5 of a `number`. Derives the type of a const property from the value the property holds; typing
     * `{"type": "number", "const": 5}` by the int literal was rejected, the property holds the float 5.0.
     */
    public static function inNumericTypeOf(PropertyInterface $property, mixed $literal): mixed
    {
        $numericTypes = self::getValidatedNumericTypes($property);

        if ($numericTypes === ['float'] && is_int($literal)) {
            return (float) $literal;
        }

        // Only an integral float within the int range has an int counterpart; any other float stays a float.
        if ($numericTypes === ['int'] && is_float($literal)) {
            return self::toInteger($literal) ?? $literal;
        }

        return $literal;
    }

    /**
     * The default $defaultValue in the numeric type the type checks of $property hold, converted from the value the
     * schema declares: an int for a property admitting only ints (5 for a declared 5.0), a float for a property
     * admitting only floats (5.0 for a declared 5), the declared value for a property admitting both or no type check.
     * Used wherever the type of a property changes after its default was converted (a number narrowed to int, the
     * default of a referenced `number` definition taken over by an `integer` sibling). Converting the converted value
     * was rejected: an `int | float` property can't tell the declared 5 from the declared 5.0 by the float 5.0.
     */
    public static function fitDefault(PropertyInterface $property, DefaultValue $defaultValue): DefaultValue
    {
        if (!$defaultValue->hasValue()) {
            return $defaultValue;
        }

        $declaredValue = $defaultValue->getDeclaredValue();

        if (!is_int($declaredValue) && !is_float($declaredValue)) {
            return $defaultValue;
        }

        $numericTypes = self::getValidatedNumericTypes($property);

        if ($numericTypes === ['int']) {
            $integerValue = self::toInteger($declaredValue);

            return $integerValue === null
                ? $defaultValue
                : DefaultValue::fromConvertedValue($integerValue, $declaredValue);
        }

        if ($numericTypes === ['float']) {
            return DefaultValue::fromConvertedValue((float) $declaredValue, $declaredValue);
        }

        // An int | float property and a property without a type check hold the value as declared. A type check
        // without a numeric type rejects the number whatever it is converted to.
        return $numericTypes === [] ? $defaultValue : DefaultValue::fromValue($declaredValue);
    }

    /**
     * The numeric PHP types ('int', 'float') the type checks of $property admit, or null when the property has no
     * type check, so a value of any type reaches the following validators.
     *
     * @return string[]|null
     */
    private static function getValidatedNumericTypes(PropertyInterface $property): ?array
    {
        $typeNames = null;

        foreach ($property->getValidators() as $validator) {
            if ($validator->getValidator() instanceof TypeCheckInterface) {
                $typeNames = array_merge($typeNames ?? [], $validator->getValidator()->getTypes());
            }
        }

        return $typeNames === null ? null : array_values(array_intersect(['int', 'float'], $typeNames));
    }

    /**
     * The int of the same value as $value: $value itself for an int, the int counterpart of an integral float, null for
     * any other value. A float beyond the int range (2^63 and above, below -2^63) has no int counterpart: casting it
     * was rejected, PHP wraps it around (2^63 becomes PHP_INT_MIN). The bound is checked against 2^63 instead of
     * PHP_INT_MAX: PHP_INT_MAX compared with a float is converted to the float 2^63, so `<= PHP_INT_MAX` let 2^63 pass.
     */
    public static function toInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (
            !is_float($value)
            || floor($value) !== $value
            || $value >= self::INT_RANGE_END
            || $value < -self::INT_RANGE_END
        ) {
            return null;
        }

        return (int) $value;
    }

    /**
     * Whether both values are the same JSON value, a number being equal to the number of the other PHP type with the
     * same value (5 and 5.0) also outside of a structure. For values which aren't held by a property of a type derived
     * from them, e.g. two defaults stated for the same property or the enum value a default stands for. Comparing
     * them with JsonValue::equals() alone was rejected: it distinguishes 5 from 5.0 outside of a structure, as the type
     * of an enum or const property is derived from its values. The int and the float are compared via toInteger(), a
     * loose comparison was rejected: it converts the int to a float, which loses the precision of a large int.
     */
    public static function isSameJsonValue(mixed $left, mixed $right): bool
    {
        if (is_int($left) && is_float($right)) {
            return self::toInteger($right) === $left;
        }

        if (is_float($left) && is_int($right)) {
            return self::toInteger($left) === $right;
        }

        return JsonValue::equals($left, $right);
    }
}
