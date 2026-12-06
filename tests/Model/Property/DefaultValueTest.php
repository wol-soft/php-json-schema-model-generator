<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Model\Property;

use LogicException;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPUnit\Framework\TestCase;

class DefaultValueTest extends TestCase
{
    public function testDefaultFromValueKeepsTheValueAndRendersItsCode(): void
    {
        $defaultValue = DefaultValue::fromValue(['a' => 'b', 'c' => 5.0]);

        $this->assertTrue($defaultValue->hasValue());
        $this->assertFalse($defaultValue->isNull());
        $this->assertSame(['a' => 'b', 'c' => 5.0], $defaultValue->getValue());
        $this->assertSame("['a' => 'b', 'c' => 5.0]", $defaultValue->getCode());
        // Formatted like every other value of a message, keeping the fractional part of the float like the code
        $this->assertSame('{"a":"b","c":5.0}', $defaultValue->format());

        $this->assertSame("'text'", DefaultValue::fromValue('text')->getCode());
        $this->assertSame('"text"', DefaultValue::fromValue('text')->format());
        $this->assertSame('0', DefaultValue::fromValue(0)->getCode());
        $this->assertFalse(DefaultValue::fromValue(0)->isNull());
        $this->assertFalse(DefaultValue::fromValue(false)->isNull());
        $this->assertTrue(DefaultValue::fromValue(0)->isStatedBySchema());
        $this->assertTrue(DefaultValue::fromConvertedValue(5.0, 5)->isStatedBySchema());
    }

    public function testGeneratedDefaultIsNotStatedBySchema(): void
    {
        $defaultValue = DefaultValue::fromGeneratedValue([]);

        $this->assertFalse($defaultValue->isStatedBySchema());
        $this->assertTrue($defaultValue->hasValue());
        $this->assertSame([], $defaultValue->getValue());
        $this->assertSame([], $defaultValue->getDeclaredValue());
        $this->assertSame('[]', $defaultValue->getCode());
    }

    public function testDefaultsAreComparedByTheDeclaredValue(): void
    {
        // the default 5 of a number (held as the float 5.0) states the same value as the default 5 of an integer
        $this->assertTrue(DefaultValue::fromConvertedValue(5.0, 5)->declaresSameValueAs(DefaultValue::fromValue(5)));
        $this->assertTrue(DefaultValue::fromValue(5.0)->declaresSameValueAs(DefaultValue::fromValue(5)));
        $this->assertFalse(DefaultValue::fromValue(5)->declaresSameValueAs(DefaultValue::fromValue(6)));
        $this->assertFalse(DefaultValue::fromValue(5)->declaresSameValueAs(DefaultValue::fromValue('5')));

        // defaults built from code have no value: they are compared by their code
        $this->assertTrue(DefaultValue::fromCode('Enum::A')->declaresSameValueAs(DefaultValue::fromCode('Enum::A')));
        $this->assertFalse(DefaultValue::fromCode('Enum::A')->declaresSameValueAs(DefaultValue::fromCode('Enum::B')));
        $this->assertFalse(DefaultValue::fromCode('5')->declaresSameValueAs(DefaultValue::fromValue(5.0)));
    }

    public function testNullDefaultIsNotAssigned(): void
    {
        $defaultValue = DefaultValue::fromValue(null);

        $this->assertTrue($defaultValue->hasValue());
        $this->assertTrue($defaultValue->isNull());
        $this->assertNull($defaultValue->getValue());
        $this->assertSame('null', $defaultValue->format());

        $property = new Property('property', null, new JsonSchema('file.json', []));
        $this->assertNull(DefaultValue::assignedTo($property));

        $property->setDefaultValue($defaultValue);
        $this->assertSame($defaultValue, $property->getDefaultValue());
        $this->assertNull(DefaultValue::assignedTo($property));

        $assignedDefault = DefaultValue::fromValue(0);
        $property->setDefaultValue($assignedDefault);
        $this->assertSame($assignedDefault, DefaultValue::assignedTo($property));

        $property->setDefaultValue(null);
        $this->assertNull($property->getDefaultValue());
    }

    public function testDefaultFromCodeHasNoValue(): void
    {
        $defaultValue = DefaultValue::fromCode('GeneratedEnum::A');

        $this->assertFalse($defaultValue->hasValue());
        $this->assertFalse($defaultValue->isNull());
        $this->assertSame('GeneratedEnum::A', $defaultValue->getCode());
        $this->assertSame('GeneratedEnum::A', $defaultValue->format());

        // A code which happens to read null is no null default: its value isn't known
        $this->assertFalse(DefaultValue::fromCode('null')->isNull());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The default GeneratedEnum::A has no value known at generation time');

        $defaultValue->getValue();
    }

    public function testDeclaredValueOfADefaultFromCodeThrowsAnException(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The default GeneratedEnum::A has no value known at generation time');

        DefaultValue::fromCode('GeneratedEnum::A')->getDeclaredValue();
    }
}
