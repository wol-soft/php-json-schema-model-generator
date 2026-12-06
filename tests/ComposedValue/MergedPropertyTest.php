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

    /**
     * A property of the merged class is required only if every object branch requires it: a value matching a single
     * branch leaves the properties of the other branches unset. Without implicit null a property which isn't
     * provided is skipped by the serialization only if it isn't required.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testPropertyRequiredBySomeAnyOfBranchesIsOptionalInTheMergedClass(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'AnyOfRequiredProperties.json',
            $configuration->setSerialization(true),
            true,
            false,
        );
        $mergedClassName = "{$className}_Merged_Owner";

        $this->assertEqualsCanonicalizing(['string', 'null'], $this->getReturnTypeNames($mergedClassName, 'getName'));
        $this->assertEqualsCanonicalizing(['int', 'null'], $this->getReturnTypeNames($mergedClassName, 'getId'));
        // Declared by every object branch, but required by the first one only
        $this->assertEqualsCanonicalizing(['string', 'null'], $this->getReturnTypeNames($mergedClassName, 'getLabel'));
        // Required by every object branch
        $this->assertSame(['string'], $this->getReturnTypeNames($mergedClassName, 'getShared'));

        $person = new $className(['owner' => ['name' => 'Ann', 'label' => 'A', 'shared' => 'x']]);
        $this->assertSame($mergedClassName, $person->getOwner()::class);
        $this->assertSame('Ann', $person->getOwner()->getName());
        $this->assertNull($person->getOwner()->getId());
        $this->assertSame('A', $person->getOwner()->getLabel());
        $this->assertSame('x', $person->getOwner()->getShared());
        $this->assertSame(['owner' => ['name' => 'Ann', 'label' => 'A', 'shared' => 'x']], $person->toArray());

        $company = new $className(['owner' => ['id' => 5, 'shared' => 'y']]);
        $this->assertNull($company->getOwner()->getName());
        $this->assertSame(5, $company->getOwner()->getId());
        $this->assertNull($company->getOwner()->getLabel());
        $this->assertSame(['owner' => ['shared' => 'y', 'id' => 5]], $company->toArray());
    }

    /**
     * Every allOf branch applies to the value: a property required by a single branch is always provided, also if a
     * preceding branch declares it as optional. The branches don't declare a type: an allOf of object branches is
     * routed into a regular class instead of a merged class.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testPropertyRequiredBySomeAllOfBranchesIsRequiredInTheMergedClass(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'AllOfRequiredProperties.json',
            $configuration->setSerialization(true),
            true,
            false,
        );
        $mergedClassName = "{$className}_Merged_Owner";

        $this->assertSame(['string'], $this->getReturnTypeNames($mergedClassName, 'getName'));
        $this->assertEqualsCanonicalizing(['int', 'null'], $this->getReturnTypeNames($mergedClassName, 'getId'));

        $object = new $className(['owner' => ['name' => 'Ann']]);
        $this->assertSame($mergedClassName, $object->getOwner()::class);
        $this->assertSame('Ann', $object->getOwner()->getName());
        $this->assertNull($object->getOwner()->getId());
        $this->assertSame(['owner' => ['name' => 'Ann']], $object->toArray());
    }
}
