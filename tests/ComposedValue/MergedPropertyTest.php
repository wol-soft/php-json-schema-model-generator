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

    /**
     * The default of an anyOf branch applies only if the branch succeeds for the value. The merged class doesn't apply
     * the default itself: the merged class holds the properties of every branch, it would apply the default also if
     * only another branch succeeds.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testMergedClassAppliesTheDefaultsOfTheSuccessfulAnyOfBranchesOnly(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'AnyOfBranchDefault.json',
            $configuration->setSerialization(true)->setImmutable(false),
            true,
            false,
        );
        $mergedClassName = "{$className}_Merged_Owner";

        $this->assertEqualsCanonicalizing(['bool', 'null'], $this->getReturnTypeNames($mergedClassName, 'getVerified'));

        // Only the branch without the default succeeds: the other branch rejects the additional property 'name'
        $person = new $className(['owner' => ['name' => 'Ann']]);
        $this->assertSame($mergedClassName, $person->getOwner()::class);
        $this->assertSame('Ann', $person->getOwner()->getName());
        $this->assertNull($person->getOwner()->getEmail());
        $this->assertNull($person->getOwner()->getVerified());
        $this->assertSame(['owner' => ['name' => 'Ann']], $person->toArray());

        // The branch declaring the default succeeds
        $contact = new $className(['owner' => ['email' => 'ann@example.com']]);
        $this->assertNull($contact->getOwner()->getName());
        $this->assertSame('ann@example.com', $contact->getOwner()->getEmail());
        $this->assertFalse($contact->getOwner()->getVerified());
        $this->assertSame(['owner' => ['email' => 'ann@example.com', 'verified' => false]], $contact->toArray());

        // A provided value replaces the default
        $verifiedContact = new $className(['owner' => ['email' => 'ann@example.com', 'verified' => true]]);
        $this->assertTrue($verifiedContact->getOwner()->getVerified());

        // An update builds the merged object from the branches which succeed for the new value
        $contact->setOwner(['name' => 'Bob']);
        $this->assertSame('Bob', $contact->getOwner()->getName());
        $this->assertNull($contact->getOwner()->getVerified());

        $person->setOwner(['email' => 'bob@example.com']);
        $this->assertSame('bob@example.com', $person->getOwner()->getEmail());
        $this->assertFalse($person->getOwner()->getVerified());
    }

    /**
     * Every allOf branch applies to the value: the default of each branch is provided to the merged class.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testMergedClassAppliesTheDefaultsOfEveryAllOfBranch(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile(
            'AllOfBranchDefault.json',
            $configuration->setSerialization(true),
            true,
            false,
        );
        $mergedClassName = "{$className}_Merged_Owner";

        $object = new $className(['owner' => ['name' => 'Ann']]);
        $this->assertSame($mergedClassName, $object->getOwner()::class);
        $this->assertSame('Ann', $object->getOwner()->getName());
        $this->assertFalse($object->getOwner()->getVerified());
        $this->assertSame(['owner' => ['name' => 'Ann', 'verified' => false]], $object->toArray());

        $verified = new $className(['owner' => ['name' => 'Ann', 'verified' => true]]);
        $this->assertTrue($verified->getOwner()->getVerified());
    }

    /**
     * The merged class takes over the properties of the objects once every property of the objects is resolved. A
     * property with uniqueItems or contains must not keep its object unresolved: the merged class would provide no
     * property at all.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testMergedClassHoldsThePropertiesOfObjectsWithUniqueItemsAndContains(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('AnyOfArrayValidators.json', $configuration, true);

        $object = new $className(['owner' => ['name' => 'Ann', 'tags' => ['a', 'b'], 'id' => 5, 'refs' => ['x', 1]]]);
        $this->assertSame("{$className}_Merged_Owner", $object->getOwner()::class);
        $this->assertSame('Ann', $object->getOwner()->getName());
        $this->assertSame(['a', 'b'], $object->getOwner()->getTags());
        $this->assertSame(5, $object->getOwner()->getId());
        $this->assertSame(['x', 1], $object->getOwner()->getRefs());
    }
}
