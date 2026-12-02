<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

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
    /**
     * Prepares the literals of an enum / const for the strict comparison of the generated check. Where the literals
     * can't be converted, the value normalization is registered on $property. Preparing the literals again after the
     * type check of the property changed requires removing the normalization first (see removeNormalization()).
     *
     * @return array the literals to compare against
     */
    public static function prepareLiterals(PropertyInterface $property, array $literals): array
    {
        $numericTypes = self::getValidatedNumericTypes($property);

        if ($numericTypes !== null && count($numericTypes) === 1) {
            return array_map(
                static fn(mixed $literal): mixed => self::convert($literal, $numericTypes[0]),
                $literals,
            );
        }

        // A type check without a numeric type rejects every number before the comparison
        if ($numericTypes === []) {
            return $literals;
        }

        $integralLiterals = array_values(array_filter(
            $literals,
            static fn(mixed $literal): bool => is_int($literal) || (is_float($literal) && floor($literal) === $literal),
        ));

        if ($integralLiterals !== []) {
            $property->addDecorator(new NumericLiteralNormalizationDecorator($integralLiterals));
        }

        return $literals;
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

            $rebuiltValidator = $validator instanceof EnumValidator
                ? new EnumValidator(
                    $property,
                    $validator->getAllowedValues(),
                    self::prepareLiterals($property, $validator->getAllowedValues()),
                )
                : new ConstValidator(
                    $property,
                    $validator->getConst(),
                    self::prepareLiterals($property, [$validator->getConst()])[0],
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
     * Whether $value is one of $literals, comparing numbers by their value
     */
    public static function contains(array $literals, mixed $value): bool
    {
        if (in_array($value, $literals, true)) {
            return true;
        }

        if (!is_int($value) && !is_float($value)) {
            return false;
        }

        foreach ($literals as $literal) {
            if ((is_int($literal) || is_float($literal)) && $literal == $value) {
                return true;
            }
        }

        return false;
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

    private static function convert(mixed $literal, string $numericType): mixed
    {
        if ($numericType === 'float' && is_int($literal)) {
            return (float) $literal;
        }

        // Only an integral float has an int counterpart; any other float never matches an int value.
        if ($numericType === 'int' && is_float($literal) && floor($literal) === $literal) {
            return (int) $literal;
        }

        return $literal;
    }

    /**
     * Removes the value normalizations registered by prepareLiterals(), for literals which are prepared again
     */
    public static function removeNormalization(PropertyInterface $property): void
    {
        $property->filterDecorators(
            static fn(PropertyDecoratorInterface $decorator): bool =>
                !($decorator instanceof NumericLiteralNormalizationDecorator),
        );
    }
}
