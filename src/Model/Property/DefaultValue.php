<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Property;

use LogicException;
use PHPModelGenerator\Exception\MessageFormatter;
use PHPModelGenerator\Utils\NumericLiteral;
use PHPModelGenerator\Utils\RenderHelper;

/**
 * The default value of a property: the PHP code the generated class assigns, together with the value the code was
 * rendered from. A property without a default holds no DefaultValue.
 *
 * `"default": null` is a default as well: the generated class doesn't assign it (a property which isn't provided is
 * null anyway), but the schema states it, so the property has to accept it. Representing the null default like no
 * default (null) was rejected: the null default of a declaration merged into another one (the definition of a `$ref`
 * with sibling keywords) was lost, so it was never validated.
 */
final class DefaultValue
{
    private function __construct(
        private readonly string $code,
        private readonly bool $hasValue,
        private readonly mixed $value,
        private readonly mixed $declaredValue,
        private readonly bool $statedBySchema = true,
    ) {}

    /**
     * A default the schema states (or the generator derives from it), rendered as PHP code
     */
    public static function fromValue(mixed $value): self
    {
        return new self(RenderHelper::varExportArray($value), true, $value, $value);
    }

    /**
     * A default the generator converted from the value the schema declares, e.g. the int default 5 of a `number`,
     * which the class holds as the float 5.0. The declared value is kept, so a property retyped later (a number
     * narrowed to int) can convert the declared value again; converting the converted value was rejected, as it can't
     * tell the declared 5 (an int for an `int | float` property) from the declared 5.0 (a float).
     */
    public static function fromConvertedValue(mixed $value, mixed $declaredValue): self
    {
        return new self(RenderHelper::varExportArray($value), true, $value, $declaredValue);
    }

    /**
     * A default the generator assigns to a property of the schema although the schema states none, e.g. the empty
     * array of an optional array with setDefaultArraysToEmptyArray(). It isn't validated against the schema: the
     * schema doesn't state it, so a schema rejecting it (an array with a minItems) isn't contradictory. Validating it
     * like a stated default was rejected: the generation failed for a valid schema with a message naming a default
     * the author never wrote.
     */
    public static function fromGeneratedValue(mixed $value): self
    {
        return new self(RenderHelper::varExportArray($value), true, $value, $value, false);
    }

    /**
     * A default which is PHP code without a value known at generation time, e.g. the case of a generated enum
     */
    public static function fromCode(string $code): self
    {
        return new self($code, false, null, null);
    }

    /**
     * The default the generated class assigns to $property: none for a property without a default and for the null
     * default, which isn't assigned (see isNull()).
     */
    public static function assignedTo(PropertyInterface $property): ?self
    {
        $defaultValue = $property->getDefaultValue();

        return $defaultValue === null || $defaultValue->isNull() ? null : $defaultValue;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    /**
     * Whether the value is known at generation time, false for a default built from code
     */
    public function hasValue(): bool
    {
        return $this->hasValue;
    }

    /**
     * @throws LogicException for a default built from code, which has no value known at generation time
     */
    public function getValue(): mixed
    {
        if (!$this->hasValue) {
            throw new LogicException("The default {$this->code} has no value known at generation time");
        }

        return $this->value;
    }

    /**
     * The value as the schema declares it, before the generator converted it for the type of the property
     *
     * @throws LogicException for a default built from code, which has no value known at generation time
     */
    public function getDeclaredValue(): mixed
    {
        if (!$this->hasValue) {
            throw new LogicException("The default {$this->code} has no value known at generation time");
        }

        return $this->declaredValue;
    }

    /**
     * Whether the schema states the default (directly, or as the value the generator converted), false for a default
     * the generator assigns on its own (see fromGeneratedValue())
     */
    public function isStatedBySchema(): bool
    {
        return $this->statedBySchema;
    }

    /**
     * Whether both defaults state the same value, compared by the values the schema declares (see
     * NumericLiteral::isSameJsonValue()): the default 5 of a `number` (the float 5.0) and the default 5 of an `integer`
     * are the same default. Comparing the code was rejected: it reported the same number of an `integer` and a
     * `number` declaration as conflicting defaults. Defaults built from code are compared by their code.
     */
    public function declaresSameValueAs(self $other): bool
    {
        if (!$this->hasValue || !$other->hasValue) {
            return $this->code === $other->code;
        }

        return NumericLiteral::isSameJsonValue($this->declaredValue, $other->declaredValue);
    }

    /**
     * Whether it is the null default the schema states, which the generated class doesn't assign
     */
    public function isNull(): bool
    {
        return $this->hasValue && $this->value === null;
    }

    /**
     * The default formatted for a message like every other value (see MessageFormatter); a default built from code is
     * named by its code. Printing the code of every default was rejected: it differs from the format of every other
     * value in a message (a string in single quotes, the float 5.0 for the default 5 of a number).
     */
    public function format(): string
    {
        return $this->hasValue ? MessageFormatter::format($this->value) : $this->code;
    }
}
