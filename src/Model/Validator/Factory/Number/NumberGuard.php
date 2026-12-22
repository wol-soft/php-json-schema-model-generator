<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Number;

/**
 * The condition a range keyword (minimum, maximum, exclusiveMinimum, exclusiveMaximum, multipleOf) checks a value
 * under. A JSON Schema range keyword applies to every number and ignores every other value, so by default it guards
 * the check by the value being an int or a float: a schema which only validates the value (a composition branch)
 * gets the number in the form the property stores it, `{"type": "integer", "maximum": 3}` checks the float 5.0 and
 * `{"type": "number", "minimum": 10}` the int 5. Guarding by the PHP type of the JSON Schema type (`is_int` for
 * `integer`, `is_float` for `number`) was rejected: a branch whose type didn't match the PHP type of the value
 * skipped its range keywords, so branches cast the value to their type, and the composition stored the cast value.
 */
final class NumberGuard
{
    /**
     * @param string|null $typeCheck the PHP function guarding the check (e.g. `is_int`), null for every number
     */
    public static function render(?string $typeCheck): string
    {
        return $typeCheck === null ? '(is_int($value) || is_float($value))' : "$typeCheck(\$value)";
    }
}
