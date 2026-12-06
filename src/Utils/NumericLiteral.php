<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Model\Validator\ConstValidator;
use PHPModelGenerator\Model\Validator\EnumValidator;
use PHPModelGenerator\Model\Validator\TypeCheckInterface;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\NumericLiteralNormalizationDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\PropertyDecoratorInterface;

/**
 * JSON Schema compares numbers by their value, so 1 and 1.0 are the same `enum` / `const` value, while the generated
 * checks compare strictly. The value and the literals are therefore brought to the same PHP type before the check:
 *
 * - When the type check of the property admits a single numeric type (a `number`, which casts an int to float before
 *   it is checked, or an `integer`), the literals are converted to that type at generation time.
 * - Otherwise (no type check, or one admitting both int and float) the type of the value isn't known before runtime:
 *   a NumericLiteralNormalizationDecorator replaces a value equal to a literal of the other numeric type with the
 *   literal.
 *
 * Comparing loosely (`==`) was rejected: it accepts values the type hint derived from the literals rejects (5.0 for the
 * `int` hint of `{"const": 5}`). Replacing the value with the literal for every property was rejected: a `number`
 * would store the int literal behind its `float` type hint.
 */
class NumericLiteral
{
    /** 2^63, the first float beyond the int range */
    private const float INT_RANGE_END = 9223372036854775808.0;

    /**
     * The literals of an enum / const as the strict comparison of the generated check compares them: converted to the
     * numeric type of $property where its type check admits a single one, unchanged otherwise (see
     * registerNormalization() for that case).
     *
     * @return array the literals to compare against
     */
    public static function comparedLiterals(PropertyInterface $property, array $literals): array
    {
        $numericTypes = self::getValidatedNumericTypes($property);

        if ($numericTypes === null || count($numericTypes) !== 1) {
            return $literals;
        }

        return array_map(static fn(mixed $literal): mixed => self::convert($literal, $numericTypes[0]), $literals);
    }

    /**
     * Registers the value normalization on $property for literals which comparedLiterals() can't convert, as the type
     * check of the property doesn't fix the numeric type of the value. Registering the literals again after the type
     * check of the property changed requires removing the normalization first (see removeNormalization()). Kept apart
     * from comparedLiterals() so the conversion of the literals has no side effect on the property.
     */
    public static function registerNormalization(PropertyInterface $property, array $literals): void
    {
        $numericTypes = self::getValidatedNumericTypes($property);

        // A single numeric type converts the literals, a type check without a numeric type rejects every number
        // before the comparison.
        if ($numericTypes !== null && count($numericTypes) <= 1) {
            return;
        }

        $integralLiterals = array_values(array_filter(
            $literals,
            static fn(mixed $literal): bool => self::toInteger($literal) !== null,
        ));

        if ($integralLiterals !== []) {
            $property->addDecorator(new NumericLiteralNormalizationDecorator($integralLiterals));
        }
    }

    /**
     * Builds the enum and const validators of $property again after its type check changed: their numbers were
     * converted to the single numeric type the property held before (e.g. the float a `number` casts to), which a
     * property narrowed to int, or retyped to int | float without the cast, never holds - `{"$ref": <number enum
     * [1, 2]>, "type": "integer"}` rejected 1. Called by every place which retypes a number after its enum / const
     * validators were built: the composition retyping and the merges of two declarations of a property.
     */
    public static function rebuildLiteralValidators(PropertyInterface $property): void
    {
        $literalValidators = array_filter(
            $property->getValidators(),
            static fn(Validator $validator): bool => $validator->getValidator() instanceof EnumValidator
                || $validator->getValidator() instanceof ConstValidator,
        );

        if ($literalValidators === []) {
            return;
        }

        self::removeNormalization($property);
        $property->filterValidators(
            static fn(Validator $validator): bool => !in_array($validator, $literalValidators, true),
        );

        foreach ($literalValidators as $literalValidator) {
            $validator = $literalValidator->getValidator();
            $literals = $validator instanceof EnumValidator ? $validator->getAllowedValues() : [$validator->getConst()];

            self::registerNormalization($property, $literals);

            $rebuiltValidator = $validator instanceof EnumValidator
                ? new EnumValidator(
                    $property,
                    $literals,
                    self::comparedLiterals($property, $literals),
                    $validator->isImplicitNullAdded(),
                )
                : new ConstValidator(
                    $property,
                    $validator->getConst(),
                    self::comparedLiterals($property, $literals)[0],
                    $validator->isImplicitNullAllowed(),
                );

            $property->addValidator(
                $rebuiltValidator->withJsonPointer($validator->getJsonPointer()),
                $literalValidator->getPriority(),
                $literalValidator->getSourceKey(),
            );
        }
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

    private static function convert(mixed $literal, string $numericType): mixed
    {
        if ($numericType === 'float' && is_int($literal)) {
            return (float) $literal;
        }

        // Only an integral float within the int range has an int counterpart; any other float never matches an int.
        if ($numericType === 'int' && is_float($literal)) {
            return self::toInteger($literal) ?? $literal;
        }

        return $literal;
    }

    /**
     * Removes the value normalizations registered by registerNormalization(), for literals which are registered again
     */
    public static function removeNormalization(PropertyInterface $property): void
    {
        $property->filterDecorators(
            static fn(PropertyDecoratorInterface $decorator): bool =>
                !($decorator instanceof NumericLiteralNormalizationDecorator),
        );
    }
}
