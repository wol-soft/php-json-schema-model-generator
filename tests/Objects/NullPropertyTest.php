<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use stdClass;

#[ApplicableDrafts]
class NullPropertyTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * A `null` property holds null only, so its getter and setter are typed `null`, like the property of a null const.
     * Typing them `mixed` was rejected: the type hint claimed any value although the type check rejects every value but
     * null.
     */
    public function testNullProperty(): void
    {
        $className = $this->generateClassFromFile(
            'NullProperty.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $this->assertSame(['null'], $this->getReturnTypeNames($className, 'getProperty'));
        $this->assertSame(['null'], $this->getParameterTypeNames($className, 'setProperty'));

        // not provided and provided
        $this->assertNull((new $className([]))->getProperty());
        $this->assertNull((new $className(['property' => null]))->getProperty());
        $this->assertNull((new $className([]))->setProperty(null)->getProperty());

        foreach ([0, 0.92, true, [], new stdClass(), 'null'] as $invalidValue) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['property' => $invalidValue],
                ValidationException::class,
                sprintf(
                    "Invalid type for 'property': requires 'null', got '%s'",
                    is_object($invalidValue) ? $invalidValue::class : gettype($invalidValue),
                ),
            );
        }
    }
}
