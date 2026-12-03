<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Property;

use LogicException;
use PHPModelGenerator\Exception\MessageFormatter;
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
    ) {}

    /**
     * A default the schema states (or the generator derives from it), rendered as PHP code
     */
    public static function fromValue(mixed $value): self
    {
        return new self(RenderHelper::varExportArray($value), true, $value);
    }

    /**
     * A default which is PHP code without a value known at generation time, e.g. the case of a generated enum
     */
    public static function fromCode(string $code): self
    {
        return new self($code, false, null);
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
