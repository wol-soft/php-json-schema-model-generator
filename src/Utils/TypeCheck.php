<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Model\Validator\MultiTypeCheckValidator;
use PHPModelGenerator\Model\Validator\PassThroughTypeCheckValidator;
use PHPModelGenerator\Model\Validator\TypeCheckValidator;

/**
 * Utility for building runtime type-check expressions in generated PHP code,
 * and for upgrading TypeCheckValidator instances to PassThroughTypeCheckValidator.
 *
 * Converts PHP type names to expressions like is_string($value) for primitives
 * or $value instanceof ClassName for classes.
 */
class TypeCheck
{
    /**
     * Whether the given PHP type name is a primitive (scalar/null/array/object).
     */
    public static function isPrimitive(string $typeName): bool
    {
        return in_array($typeName, ['int', 'float', 'string', 'bool', 'array', 'object', 'null'], true);
    }

    /**
     * Build a positive runtime check for a single type.
     *
     * Primitives: is_string($value)
     * Classes:    $value instanceof ClassName
     */
    public static function buildCheck(string $typeName): string
    {
        if (self::isPrimitive($typeName)) {
            return "is_{$typeName}(\$value)";
        }

        $parts = explode('\\', $typeName);
        return '$value instanceof ' . end($parts);
    }

    /**
     * Build a compound positive check from multiple type names.
     *
     * Example: (is_string($value) || $value instanceof DateTime)
     *
     * @param string[] $typeNames
     */
    public static function buildCompound(array $typeNames): string
    {
        $checks = array_map([self::class, 'buildCheck'], $typeNames);

        return '(' . implode(' || ', $checks) . ')';
    }

    /**
     * Build a negated compound check from multiple type names.
     *
     * For a single primitive, uses !is_string($value) without wrapping parentheses.
     * For a single class or multiple types, wraps in !(…).
     *
     * @param string[] $typeNames
     */
    public static function buildNegatedCompound(array $typeNames): string
    {
        $checks = array_map([self::class, 'buildCheck'], $typeNames);

        if (count($checks) === 1) {
            $check = reset($checks);
            return str_starts_with($check, 'is_') ? '!' . $check : '!(' . $check . ')';
        }

        return '!(' . implode(' || ', $checks) . ')';
    }

    /**
     * Build a negated runtime check for a single JSON Schema type name, as used by the "type"
     * keyword. Differs from negating buildCheck() for "array"/"object" because
     * json_decode($x, true) maps both an empty JSON object `{}` and an empty JSON array `[]` to
     * the same empty PHP array - see ObjectInstantiationDecorator.phptpl for the same ambiguity
     * handled on the instantiation side. "array" requires array_is_list($value) to reject a PHP
     * map masquerading as an array. This must NOT bleed into buildCheck()/buildCompound()/
     * buildNegatedCompound(), which are general PHP-type checks for filter input/output and must
     * keep accepting any PHP array.
     *
     * $treatObjectAsUninstantiatedShape applies the mirror-image "object" carve-out
     * (`$value === []` also counts as an object), needed only by MultiTypeCheckValidator: when a
     * multi-type property's own composition validator - not ObjectInstantiationDecorator - owns
     * instantiation, "object" candidacy must be checked against the raw, not-yet-instantiated
     * value. Without the carve-out, `{}` is wrongly rejected as "not an object" whenever the
     * property's other candidate type isn't "array" too (pairing with "array" masks the gap,
     * since `[]` then legitimately matches that candidate anyway).
     *
     * "int" and "float" judge a number by its value, like JSON Schema does: "int" (`integer`) accepts an integral
     * float within the int range as well (an integer from Draft 6 on), "float" (`number`) accepts every int. A property
     * stores a number in its own PHP type before the check runs (see NumericCastDecorator), so these only matter for a
     * schema which validates the value without storing it (a composition branch), which gets the number in the form
     * the property stores. Checking the PHP type was rejected: an `integer` branch rejected the 5.0 an `int | float`
     * property holds, so the branches had to cast the value, and the composition stored the cast value. The int range
     * is kept, a float beyond it is no integer the generated class can hold as an int.
     */
    public static function buildNegatedJsonSchemaTypeCheck(
        string $typeName,
        bool $treatObjectAsUninstantiatedShape = false,
    ): string {
        if ($typeName === 'array') {
            return '!(is_array($value) && array_is_list($value))';
        }

        // A conjunction of negated terms, like the checks of a type list, so buildPassingCondition() negates it term by
        // term
        if ($typeName === 'int') {
            return '!is_int($value) && !(is_float($value) && floor($value) === $value'
                . ' && $value >= -9.2233720368547758E+18 && $value < 9.2233720368547758E+18)';
        }

        if ($typeName === 'float') {
            return '!is_int($value) && !is_float($value)';
        }

        if ($typeName === 'object' && $treatObjectAsUninstantiatedShape) {
            return '!(is_object($value) || (is_array($value) && (!array_is_list($value) || $value === [])))';
        }

        return self::buildNegatedCompound([$typeName]);
    }

    /**
     * Build the condition which holds for a value that passes a type check, from the condition under which the type
     * check fails (the check of a TypeCheckInterface validator, e.g. `!is_string($value) && $value !== null`).
     *
     * The conjunction of negated terms the type checks consist of is negated term by term (De Morgan), which keeps the
     * generated code readable: `is_string($value) || $value === null` instead of `!(!is_string($value) && $value
     * !== null)`. A check of another shape is wrapped in a negation, which is always correct.
     */
    public static function buildPassingCondition(string $failingCheck): string
    {
        $passingTerms = [];

        foreach (self::splitAtTopLevel($failingCheck, ' && ') as $term) {
            $passingTerm = self::negateTerm($term);

            if ($passingTerm === null) {
                return '!(' . $failingCheck . ')';
            }

            $passingTerms[] = $passingTerm;
        }

        return count($passingTerms) === 1 ? $passingTerms[0] : '(' . implode(' || ', $passingTerms) . ')';
    }

    /**
     * @return string[]
     */
    private static function splitAtTopLevel(string $expression, string $separator): array
    {
        $parts = [];
        $current = '';
        $depth = 0;

        for ($position = 0, $length = strlen($expression); $position < $length; $position++) {
            if ($depth === 0 && substr($expression, $position, strlen($separator)) === $separator) {
                $parts[] = $current;
                $current = '';
                $position += strlen($separator) - 1;
                continue;
            }

            $depth += match ($expression[$position]) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            $current .= $expression[$position];
        }

        $parts[] = $current;

        return $parts;
    }

    /**
     * Negate a single term of a type check, null if the term has a shape which isn't known.
     */
    private static function negateTerm(string $term): ?string
    {
        if ($term === '$value !== null') {
            return '$value === null';
        }

        if (preg_match('/^!(is_[a-z]+\(\$value\))$/', $term, $matches) === 1) {
            return $matches[1];
        }

        // A negated group: `!($value instanceof DateTime)` or `!(is_array($value) && array_is_list($value))`
        if (str_starts_with($term, '!(') && str_ends_with($term, ')')) {
            $group = substr($term, 2, -1);

            // The parentheses have to enclose the complete term: `!(a) || !(b)` starts and ends with a parenthesis but
            // is no group. A disjunction inside of the group can't be negated term by term here.
            if (self::isBalanced($group) && count(self::splitAtTopLevel($group, ' || ')) === 1) {
                return count(self::splitAtTopLevel($group, ' && ')) === 1 ? $group : '(' . $group . ')';
            }
        }

        return null;
    }

    private static function isBalanced(string $expression): bool
    {
        $depth = 0;

        foreach (str_split($expression) as $character) {
            $depth += match ($character) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };

            if ($depth < 0) {
                return false;
            }
        }

        return $depth === 0;
    }

    /**
     * Replace the property's TypeCheckValidator / MultiTypeCheckValidator with a
     * PassThroughTypeCheckValidator that also allows the given pass-through type names.
     *
     * This ensures that an already-transformed value (e.g. an enum instance produced by a
     * transforming filter) bypasses the original scalar type check while non-conforming values
     * are still rejected.
     *
     * When called a second time the TypeCheckValidator has already been replaced by a
     * PassThroughTypeCheckValidator, which does not match the filter predicate, so the call
     * is silently skipped.
     *
     * @param string[] $passThroughTypeNames Simple PHP type names of the transformed output
     *                                       (e.g. ['DateTime'] or ['MyEnum'])
     */
    public static function extendTypeCheckValidatorToAllowTransformedValue(
        PropertyInterface $property,
        array $passThroughTypeNames,
    ): void {
        $typeCheckValidator = null;

        $property->filterValidators(static function (Validator $validator) use (&$typeCheckValidator): bool {
            if (
                is_a($validator->getValidator(), TypeCheckValidator::class) ||
                is_a($validator->getValidator(), MultiTypeCheckValidator::class)
            ) {
                $typeCheckValidator = $validator->getValidator();
                return false;
            }

            return true;
        });

        if (
            $typeCheckValidator instanceof TypeCheckValidator
            || $typeCheckValidator instanceof MultiTypeCheckValidator
        ) {
            $property->addValidator(
                (new PassThroughTypeCheckValidator($passThroughTypeNames, $property, $typeCheckValidator))
                    ->withJsonPointer($typeCheckValidator->getJsonPointer()),
                2,
            );
        }
    }
}
