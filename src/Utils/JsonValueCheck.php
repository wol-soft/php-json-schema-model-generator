<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PHPModelGenerator\Interfaces\JSONModelInterface;
use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Validator\AbstractPropertyValidator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\ObjectInstantiationDecorator;

/**
 * Renders the checks of an enum and a const which are embedded into the generated code. The checks compare the value
 * of the validated property ($value) with the allowed values like JsonValue (production library) does while the code
 * is generated.
 *
 * Scalars are compared with a strict comparison against the literals, every number listed in each PHP form which holds
 * exactly its value (see NumericLiteral::withEqualNumbers()), so 1.0 matches the literal 1 like JSON Schema compares
 * numbers. As soon as a structure (an array or an object, which both are arrays in the decoded JSON) is allowed the
 * check calls JsonValue: it compares the values recursively and replaces the model an object property holds by the
 * data it was set up with.
 *
 * Rendering the comparison into the generated code (a closure per check) was rejected: every check with a structure
 * carried a copy of the comparison, and the rules existed twice (generation time and generated code) and had to be
 * kept in sync by hand. JsonValue lives in the production library as the generated code calls it at runtime, without
 * the generator being installed.
 */
final class JsonValueCheck
{
    /**
     * The check which is true if the value is none of the allowed values
     */
    public static function notOneOf(array $allowedValues): string
    {
        $allowedValues = NumericLiteral::withEqualNumbers($allowedValues);

        if (!self::containsStructure($allowedValues)) {
            return sprintf('!in_array($value, %s, true)', RenderHelper::varExportArray($allowedValues));
        }

        return sprintf(
            '!\\%s::contains(%s, %s)',
            JsonValue::class,
            RenderHelper::varExportArray($allowedValues),
            self::normalizedValue('$value'),
        );
    }

    /**
     * The check which is true if the value is not equal to the expected value
     */
    public static function notEqualTo(mixed $expected): string
    {
        if (count(NumericLiteral::withEqualNumbers([$expected])) === 1 && !is_array($expected)) {
            return '$value !== ' . RenderHelper::varExportArray($expected);
        }

        return self::notOneOf([$expected]);
    }

    /**
     * The check of an enum or a const bound to $property. With collected errors a property which holds the model of a
     * nested class holds the exception of a failed instantiation instead (see ObjectInstantiationDecorator), whose
     * errors are reported already: the check skips it. Comparing the exception was rejected: every invalid nested
     * object got a second error, also for a value the enum allows, which rendered the serialized exception as the
     * provided value. Comparing the provided data instead was rejected: every place which validates an object value (a
     * property, an array item, an additional property, a composition branch) had to keep the provided data next to the
     * value the instantiation returned.
     *
     * Decided when the check is rendered, as the validator may be bound to another property (see withProperty()) after
     * the check was built.
     */
    public static function skippingFailedInstantiation(PropertyInterface $property, string $check): string
    {
        return ObjectInstantiationDecorator::isAppliedTo($property)
            ? sprintf('!($value instanceof \\Exception) && (%s)', $check)
            : $check;
    }

    /**
     * The code of the value which is provided to the exception if the value of $property is none of the allowed values.
     * A model is replaced by the data it was set up with, a model can't be rendered into the message of the exception
     * (it rendered as `{}`). The value may be a model if a structure is allowed (an object property compares its data)
     * or if $property holds the model of a nested class, also next to an enum or a const of scalars only (e.g. in a
     * composition branch of an object, which can never match).
     *
     * Normalizing the value of every enum and const was rejected: the generated code of every enum and const of
     * scalars would call the production library for a value which is never a model. Decided when the code is
     * rendered, like skippingFailedInstantiation().
     *
     * The data of a model, and the data a generated class validates itself (a BaseProperty), is provided as an object:
     * the data of an empty object is an empty array, which is reported as `[]`. The empty objects inside their data are
     * still reported as `[]` (a known gap): normalizing a model provides its raw input, which holds the data of the
     * nested objects as arrays. The nested models know that they are objects, reporting them as such needs a walk
     * through the properties of the model instead of its raw input.
     */
    public static function providedValue(array $allowedValues, PropertyInterface $property): string
    {
        if ($property instanceof BaseProperty) {
            return sprintf('(object) (%s)', AbstractPropertyValidator::VALIDATED_VALUE_CODE);
        }

        if (!self::containsStructure($allowedValues) && !ObjectInstantiationDecorator::isAppliedTo($property)) {
            return AbstractPropertyValidator::VALIDATED_VALUE_CODE;
        }

        $normalizedValue = self::normalizedValue(AbstractPropertyValidator::VALIDATED_VALUE_CODE);

        return sprintf(
            // the value code is an expression (`$value ?? null`), instanceof binds stronger than its operators
            "(%s) instanceof \\%s\n    ? (object) %s\n    : %s",
            AbstractPropertyValidator::VALIDATED_VALUE_CODE,
            JSONModelInterface::class,
            $normalizedValue,
            $normalizedValue,
        );
    }

    private static function containsStructure(array $allowedValues): bool
    {
        return array_filter($allowedValues, 'is_array') !== [];
    }

    private static function normalizedValue(string $valueCode): string
    {
        return sprintf('\\%s::normalize(%s)', JsonValue::class, $valueCode);
    }
}
