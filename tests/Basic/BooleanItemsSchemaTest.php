<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\Arrays\MaxItemsException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPUnit\Framework\Attributes\DataProvider;

#[ApplicableDrafts]
class BooleanItemsSchemaTest extends AbstractPHPModelGeneratorTestCase
{
    public function testItemsTrueAcceptsAnyContent(): void
    {
        $className = $this->generateClassFromFile('TrueItems.json');

        $object = new $className(['items' => [1, 'hello', true, null]]);
        $this->assertSame([1, 'hello', true, null], $object->getItems());
    }

    /**
     * With implicit null the validators run for a property which isn't provided: the count of the items must only be
     * checked for an array.
     */
    #[DataProvider('implicitNullDataProvider')]
    public function testItemsFalseAcceptsAMissingPropertyAndAnEmptyArray(bool $implicitNull): void
    {
        $className = $this->generateClassFromFile('FalseItems.json', implicitNull: $implicitNull);

        $this->assertNull((new $className([]))->getItems());
        $this->assertSame([], (new $className(['items' => []]))->getItems());
    }

    #[DataProvider('validationMethodDataProvider')]
    public function testItemsFalseRejectsNonEmptyArray(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('FalseItems.json', $configuration);

        foreach ([[42], ['hello'], [1, 2, 3], [true, null, 'x']] as $value) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['items' => $value],
                $this->getExpectedExceptionClass($configuration, MaxItemsException::class),
                "Array 'items' must not contain more than 0 items",
            );
        }
    }
}
