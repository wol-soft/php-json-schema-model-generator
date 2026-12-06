<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An anyOf on a property which combines several objects generates a merged class holding the properties of every
 * object (see docs/source/combinedSchemas/mergedProperty.rst).
 */
class MergedPropertyTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * The merged class doesn't validate its properties, the branches did. A property which references a definition
     * must not take the validators away from the definition, which other properties share.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testMergedClassKeepsTheValidatorsOfASharedDefinition(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('AnyOfSharedDefinition.json', $configuration, true);

        $object = new $className(['code' => 'abc', 'owner' => ['code' => 'def']]);
        $this->assertSame('abc', $object->getCode());
        $this->assertSame("{$className}_Merged_Owner", $object->getOwner()::class);
        $this->assertSame('def', $object->getOwner()->getCode());

        $rejection = $this->catchException(static fn() => new $className(['code' => 'x']));
        $this->assertSame("Value for 'code' must not be shorter than 3", $rejection?->getMessage());
    }
}
