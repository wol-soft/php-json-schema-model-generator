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
     *
     * A property which isn't declared by every object branch holds any value: while only another branch applies, the
     * value is kept as provided without being validated. Typing it by its declaration was rejected: the getter threw
     * a TypeError for the valid value {"name": 7} of an object matching the second branch only, and the class of the
     * first branch was instantiated with an address the first branch rejects, which made the valid value fail.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testPropertiesOfSomeAnyOfBranchesAreOptionalAndUntypedInTheMergedClass(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'AnyOfRequiredProperties.json',
            $configuration->setImmutable(false)->setSerialization(true),
            true,
            false,
        );
        $mergedClassName = "{$className}_Merged_Owner";

        $this->assertEqualsCanonicalizing(['mixed', 'null'], $this->getReturnTypeNames($mergedClassName, 'getName'));
        $this->assertEqualsCanonicalizing(['mixed', 'null'], $this->getParameterTypeNames($mergedClassName, 'setName'));
        $this->assertEqualsCanonicalizing(['mixed', 'null'], $this->getReturnTypeNames($mergedClassName, 'getId'));
        $this->assertEqualsCanonicalizing(['mixed', 'null'], $this->getReturnTypeNames($mergedClassName, 'getAddress'));
        // Declared by every object branch, but required by the first one only
        $this->assertEqualsCanonicalizing(['string', 'null'], $this->getReturnTypeNames($mergedClassName, 'getLabel'));
        // Required by every object branch
        $this->assertSame(['string'], $this->getReturnTypeNames($mergedClassName, 'getShared'));
        $this->assertSame(['string'], $this->getParameterTypeNames($mergedClassName, 'setShared'));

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

        // Only the second branch applies: the name and the address are invalid for the first one
        $other = new $className(['owner' => ['id' => 5, 'shared' => 'y', 'name' => 7, 'address' => ['foo' => 1]]]);
        $this->assertSame($mergedClassName, $other->getOwner()::class);
        $this->assertSame(7, $other->getOwner()->getName());
        $this->assertSame(['foo' => 1], $other->getOwner()->getAddress());
        $this->assertSame(
            ['owner' => ['name' => 7, 'shared' => 'y', 'address' => ['foo' => 1], 'id' => 5]],
            $other->toArray(),
        );

        // The first branch applies: the address is the object of its class
        $address = new $className(
            ['owner' => ['name' => 'Ann', 'label' => 'A', 'shared' => 'x', 'address' => ['zip' => 1]]],
        );
        $this->assertSame("{$className}_Address", $address->getOwner()->getAddress()::class);
        $this->assertSame(1, $address->getOwner()->getAddress()->getZip());
    }

    /**
     * A property declared with different types by the object branches holds a value of either type, an object of the
     * class of either branch. While both branches apply the object of the second branch is kept, the values only the
     * first branch declares are available from the raw input only. A property only the first branch declares is
     * typed nevertheless: the second branch doesn't allow additional properties, so it can't hold a value while only
     * the second branch applies.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testPropertyDeclaredDifferentlyByTheAnyOfBranchesHoldsTheValueOfEitherDeclaration(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'AnyOfDifferentlyDeclaredProperties.json',
            $configuration->setImmutable(false),
            true,
        );
        $mergedClassName = "{$className}_Merged_Owner";
        $personAddress = $this->getReturnTypeNames("{$className}_Person", 'getAddress')[0];
        $companyAddress = $this->getReturnTypeNames("{$className}_Company", 'getAddress')[0];

        $this->assertEqualsCanonicalizing(
            ['string', 'int', 'null'],
            $this->getReturnTypeNames($mergedClassName, 'getCode'),
        );
        $this->assertEqualsCanonicalizing(
            ['string', 'int', 'null'],
            $this->getParameterTypeNames($mergedClassName, 'setCode'),
        );
        $this->assertEqualsCanonicalizing(
            [$personAddress, $companyAddress, 'null'],
            $this->getReturnTypeNames($mergedClassName, 'getAddress'),
        );
        $this->assertEqualsCanonicalizing(
            [$personAddress, $companyAddress, 'null'],
            $this->getParameterTypeNames($mergedClassName, 'setAddress'),
        );
        $this->assertEqualsCanonicalizing(
            ['string', 'null'],
            $this->getReturnTypeNames($mergedClassName, 'getNickname'),
        );

        $person = new $className(['owner' => ['code' => 'P1', 'address' => ['street' => 'Main'], 'nickname' => 'A']]);
        $this->assertSame($mergedClassName, $person->getOwner()::class);
        $this->assertSame('P1', $person->getOwner()->getCode());
        $this->assertSame($personAddress, $person->getOwner()->getAddress()::class);
        $this->assertSame('Main', $person->getOwner()->getAddress()->getStreet());
        $this->assertSame('A', $person->getOwner()->getNickname());

        $company = new $className(['owner' => ['code' => 5, 'address' => ['zip' => 1]]]);
        $this->assertSame(5, $company->getOwner()->getCode());
        $this->assertSame($companyAddress, $company->getOwner()->getAddress()::class);
        $this->assertSame(1, $company->getOwner()->getAddress()->getZip());
        $this->assertNull($company->getOwner()->getNickname());

        $both = new $className(['owner' => ['address' => ['street' => 'Main', 'zip' => 1]]]);
        $this->assertSame($companyAddress, $both->getOwner()->getAddress()::class);
        $this->assertSame(1, $both->getOwner()->getAddress()->getZip());
        $this->assertSame(['street' => 'Main', 'zip' => 1], $both->getOwner()->getAddress()->meta()->rawInput());

        $company->getOwner()->setAddress($person->getOwner()->getAddress());
        $this->assertSame($personAddress, $company->getOwner()->getAddress()::class);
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
