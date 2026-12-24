<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use DateTime;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PopulatePostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Several branches of a composition of the schema itself may declare the same property with different objects. The
 * property of the schema mirrors a composition on a property: oneOf and if/then/else hold the value of the active
 * branch (an instance of the class of that branch), anyOf and allOf hold an instance of a merged class which
 * provides the properties of all objects.
 */
class ComposedBranchObjectPropertyTest extends AbstractPHPModelGeneratorTestCase
{
    #[DataProvider('validationMethodDataProvider')]
    public function testOneOfPropertyHoldsTheValueOfTheActiveBranch(GeneratorConfiguration $configuration): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'OneOfObjects.json',
            $configuration->setImmutable(false)->setSerialization(true),
            true,
        );

        // An object of the active branch is an instance of the class of the branch
        $person = new $className(['kind' => 'person', 'owner' => ['name' => 'Ann'], 'contact' => ['email' => 'a@b.c']]);
        $this->assertSame("{$className}_Person", $person->getOwner()::class);
        $this->assertSame('Ann', $person->getOwner()->getName());
        $this->assertSame("{$className}_ContactCard", $person->getContact()::class);

        $company = new $className(['kind' => 'company', 'owner' => ['id' => 5], 'contact' => 'ACME']);
        $this->assertSame("{$className}_Company", $company->getOwner()::class);
        $this->assertSame(5, $company->getOwner()->getId());
        // A branch which declares a scalar leaves the scalar as it is
        $this->assertSame('ACME', $company->getContact());
        $this->assertSame(['kind' => 'company', 'owner' => ['id' => 5], 'contact' => 'ACME'], $company->toArray());

        // A branch which doesn't declare the property leaves the value as provided
        $other = new $className(['kind' => 'other', 'owner' => ['free' => true], 'contact' => 3]);
        $this->assertSame(['free' => true], $other->getOwner());
        $this->assertSame(3, $other->getContact());

        // The object is validated by the class of the active branch. The direct exception reports the first
        // violation of each branch only.
        $rejection = $this->catchException(
            static fn() => new $className(['kind' => 'company', 'owner' => ['name' => 'Ann']]),
        );
        $this->assertSame(
            $configuration->collectErrors()
                ? <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Value for 'kind' must be "person", got "company"
                  - Composition element #2: Failed
                    * Invalid nested object for property 'owner':
                      - Missing required value for 'id'
                      - Invalid type for 'id': requires 'int', got 'NULL'
                  - Composition element #3: Failed
                    * Value for 'kind' must be "other", got "company"
                ERROR
                : <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Value for 'kind' must be "person", got "company"
                  - Composition element #2: Failed
                    * Invalid nested object for property 'owner':
                      - Missing required value for 'id'
                  - Composition element #3: Failed
                    * Value for 'kind' must be "other", got "company"
                ERROR,
            $rejection?->getMessage(),
        );

        // An update which switches the active branch switches the class of the object
        $person->populate(['kind' => 'company', 'owner' => ['id' => 7], 'contact' => 'ACME']);
        $this->assertSame("{$className}_Company", $person->getOwner()::class);
        $this->assertSame(7, $person->getOwner()->getId());
        $this->assertSame('ACME', $person->getContact());

        $person->populate(['kind' => 'other']);
        $this->assertSame(['id' => 7], $person->getOwner());
    }

    #[DataProvider('validationMethodDataProvider')]
    public function testConditionalPropertyHoldsTheValueOfTheActiveBranch(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('ConditionalObjects.json', $configuration, true);

        $person = new $className(['kind' => 'person', 'owner' => ['name' => 'Ann']]);
        $this->assertSame("{$className}_Person", $person->getOwner()::class);
        $this->assertSame('Ann', $person->getOwner()->getName());

        $company = new $className(['kind' => 'company', 'owner' => ['id' => 5]]);
        $this->assertSame("{$className}_Company", $company->getOwner()::class);
        $this->assertSame(5, $company->getOwner()->getId());
    }

    #[DataProvider('validationMethodDataProvider')]
    public function testAnyOfPropertyHoldsTheMergedObject(GeneratorConfiguration $configuration): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'AnyOfObjects.json',
            $configuration->setImmutable(false)->setSerialization(true),
            true,
            false,
        );
        $mergedClassName = "{$className}_Merged_Owner";

        $person = new $className(['a' => 1, 'owner' => ['name' => 'Ann']]);
        $this->assertSame($mergedClassName, $person->getOwner()::class);
        $this->assertSame('Ann', $person->getOwner()->getName());
        $this->assertNull($person->getOwner()->getId());
        $this->assertSame(['a' => 1, 'owner' => ['name' => 'Ann']], $person->toArray());

        $both = new $className(['a' => 1, 'b' => 2, 'owner' => ['name' => 'Ann', 'id' => 5]]);
        $this->assertSame($mergedClassName, $both->getOwner()::class);
        $this->assertSame('Ann', $both->getOwner()->getName());
        $this->assertSame(5, $both->getOwner()->getId());
        $this->assertSame(['a' => 1, 'b' => 2, 'owner' => ['name' => 'Ann', 'id' => 5]], $both->toArray());

        // Only a branch which doesn't declare the property succeeds: the value stays as provided
        $other = new $className(['c' => 1, 'owner' => ['free' => true]]);
        $this->assertSame(['free' => true], $other->getOwner());

        // A property declared by a single branch object holds any value: the second branch fails, its id stays as
        // provided
        $this->assertEqualsCanonicalizing(['mixed', 'null'], $this->getReturnTypeNames($mergedClassName, 'getId'));
        $failedBranch = new $className(['a' => 1, 'owner' => ['name' => 'Ann', 'id' => 'x']]);
        $this->assertSame('Ann', $failedBranch->getOwner()->getName());
        $this->assertSame('x', $failedBranch->getOwner()->getId());
        $this->assertSame(['a' => 1, 'owner' => ['name' => 'Ann', 'id' => 'x']], $failedBranch->toArray());

        // An address declared by both branch objects holds the object of either class, the object of the second
        // branch while both branches apply
        $personAddressClass = $this->getReturnTypeNames("{$className}_Person", 'getAddress')[0];
        $companyAddressClass = $this->getReturnTypeNames("{$className}_Company", 'getAddress')[0];
        $this->assertEqualsCanonicalizing(
            [$personAddressClass, $companyAddressClass, 'null'],
            $this->getReturnTypeNames($mergedClassName, 'getAddress'),
        );
        $personAddress = new $className(['a' => 1, 'owner' => ['name' => 'Ann', 'address' => ['street' => 'Main']]]);
        $this->assertSame($personAddressClass, $personAddress->getOwner()->getAddress()::class);
        $this->assertSame('Main', $personAddress->getOwner()->getAddress()->getStreet());

        $bothAddresses = new $className(
            [
                'a' => 1,
                'b' => 2,
                'owner' => ['name' => 'Ann', 'id' => 5, 'address' => ['street' => 'Main', 'zip' => 1]],
            ],
        );
        $this->assertSame($companyAddressClass, $bothAddresses->getOwner()->getAddress()::class);
        $this->assertSame(1, $bothAddresses->getOwner()->getAddress()->getZip());

        // An update which lets another branch succeed provides the properties of its object
        $person->populate(['b' => 2, 'owner' => ['id' => 7]]);
        $this->assertSame($mergedClassName, $person->getOwner()::class);
        $this->assertNull($person->getOwner()->getName());
        $this->assertSame(7, $person->getOwner()->getId());

        $person->setOwner(['name' => 'Bob', 'id' => 8]);
        $this->assertSame($mergedClassName, $person->getOwner()::class);
        $this->assertSame('Bob', $person->getOwner()->getName());
        $this->assertSame(8, $person->getOwner()->getId());

        // An update which evaluates only the first branch answers the second one from its known state: the merged
        // object keeps the values the object of the second branch produced
        $since = new $className(
            ['a' => 1, 'b' => 2, 'owner' => ['name' => 'Ann', 'id' => 5, 'since' => '2020-01-01T00:00:00+00:00']],
        );
        $this->assertInstanceOf(DateTime::class, $since->getOwner()->getSince());
        // The merged object serializes the value which the filter of a branch object transformed
        $this->assertSame(
            ['a' => 1, 'b' => 2, 'owner' => ['name' => 'Ann', 'id' => 5, 'since' => '2020-01-01T00:00:00+0000']],
            $since->toArray(),
        );

        $since->setA(3);
        $this->assertSame($mergedClassName, $since->getOwner()::class);
        $this->assertSame('Ann', $since->getOwner()->getName());
        $this->assertInstanceOf(DateTime::class, $since->getOwner()->getSince());

        $since->populate(['a' => 4]);
        $this->assertInstanceOf(DateTime::class, $since->getOwner()->getSince());
    }

    /**
     * The merged object holds the default which the object of a successful branch applied.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testAnyOfPropertyHoldsTheDefaultsOfTheBranchObjects(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile(
            'AnyOfObjectsWithDefault.json',
            $configuration->setSerialization(true),
            true,
            false,
        );

        $company = new $className(['b' => 1, 'owner' => ['id' => 5]]);
        $this->assertSame("{$className}_Merged_Owner", $company->getOwner()::class);
        $this->assertFalse($company->getOwner()->getVerified());
        $this->assertSame(['b' => 1, 'owner' => ['id' => 5, 'verified' => false]], $company->toArray());

        $both = new $className(['a' => 1, 'b' => 2, 'owner' => ['name' => 'Ann', 'verified' => true]]);
        $this->assertSame('Ann', $both->getOwner()->getName());
        $this->assertTrue($both->getOwner()->getVerified());

        // The second branch fails, its object applies no default
        $person = new $className(['a' => 1, 'owner' => ['name' => 'Ann']]);
        $this->assertNull($person->getOwner()->getVerified());
        $this->assertSame(['a' => 1, 'owner' => ['name' => 'Ann']], $person->toArray());
    }

    #[DataProvider('validationMethodDataProvider')]
    public function testAllOfPropertyHoldsTheMergedObject(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile(
            'AllOfObjects.json',
            $configuration->setImmutable(false)->setSerialization(true),
            true,
            false,
        );

        $object = new $className(['owner' => ['name' => 'Ann', 'id' => 5]]);
        $this->assertSame("{$className}_Merged_Owner", $object->getOwner()::class);
        $this->assertSame('Ann', $object->getOwner()->getName());
        $this->assertSame(5, $object->getOwner()->getId());
        $this->assertSame(['owner' => ['name' => 'Ann', 'id' => 5]], $object->toArray());

        // Both branch objects apply and declare an address: the merged object holds the object of the second branch
        $companyAddressClass = $this->getReturnTypeNames("{$className}_Company", 'getAddress')[0];
        $this->assertEqualsCanonicalizing(
            [$this->getReturnTypeNames("{$className}_Person", 'getAddress')[0], $companyAddressClass, 'null'],
            $this->getReturnTypeNames("{$className}_Merged_Owner", 'getAddress'),
        );
        $address = new $className(
            ['owner' => ['name' => 'Ann', 'id' => 5, 'address' => ['street' => 'Main', 'zip' => 1]]],
        );
        $this->assertSame($companyAddressClass, $address->getOwner()->getAddress()::class);
        $this->assertSame(1, $address->getOwner()->getAddress()->getZip());

        // An update which evaluates only the first branch answers the second one from its known state: the merged
        // object keeps the values the object of the second branch produced
        $since = new $className(
            ['a' => 1, 'owner' => ['name' => 'Ann', 'id' => 5, 'since' => '2020-01-01T00:00:00+00:00']],
        );
        $this->assertInstanceOf(DateTime::class, $since->getOwner()->getSince());
        $this->assertSame(
            ['a' => 1, 'owner' => ['name' => 'Ann', 'id' => 5, 'since' => '2020-01-01T00:00:00+0000']],
            $since->toArray(),
        );

        $since->setA(3);
        $this->assertSame('Ann', $since->getOwner()->getName());
        $this->assertInstanceOf(DateTime::class, $since->getOwner()->getSince());
    }

    /**
     * No merged class is needed if the branches which declare the property declare a single class: identical objects
     * share one class, a single declaring branch holds the object of its class. A value for which only a branch which
     * doesn't declare the property succeeds stays as provided instead of being validated against the class of another
     * branch.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testAnyOfPropertyDeclaredWithASingleClassHoldsTheObjectOfTheClass(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('AnyOfSingleClassObjects.json', $configuration, true);

        // Identical item objects share the class as well: no merged item class is needed
        $this->assertFalse(class_exists("{$className}_Merged_OwnersItem"));

        $person = new $className([
            'a' => 1,
            'owner' => ['name' => 'Ann'],
            'contact' => ['email' => 'a@b.c'],
            'owners' => [['name' => 'Ann']],
        ]);
        $this->assertSame("{$className}_Person", $person->getOwner()::class);
        $this->assertSame('Ann', $person->getOwner()->getName());
        $this->assertSame("{$className}_Card", $person->getContact()::class);
        $this->assertSame('a@b.c', $person->getContact()->getEmail());
        $this->assertSame("{$className}_Person", $person->getOwners()[0]::class);
        $this->assertSame('Ann', $person->getOwners()[0]->getName());

        $other = new $className(['b' => 2, 'owner' => ['name' => 'Bob'], 'owners' => [['name' => 'Bob']]]);
        $this->assertSame("{$className}_Person", $other->getOwner()::class);
        $this->assertSame('Bob', $other->getOwner()->getName());
        $this->assertSame("{$className}_Person", $other->getOwners()[0]::class);

        $free = new $className(
            ['c' => 3, 'owner' => ['free' => true], 'contact' => ['phone' => 1], 'owners' => [['free' => true]]],
        );
        $this->assertSame(['free' => true], $free->getOwner());
        $this->assertSame(['phone' => 1], $free->getContact());
        $this->assertSame([['free' => true]], $free->getOwners());
    }

    /**
     * The if schema only selects the branch which applies: an object declared by the if schema alone is not
     * instantiated, a value which doesn't satisfy it selects the else branch instead of being rejected.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testObjectDeclaredByTheIfSchemaOnlyStaysAsProvided(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('ConditionalIfObject.json', $configuration, true);

        $then = new $className(['owner' => ['name' => 'Ann'], 'x' => 1]);
        $this->assertSame(['name' => 'Ann'], $then->getOwner());

        $else = new $className(['owner' => ['id' => 5], 'y' => 1]);
        $this->assertSame(['id' => 5], $else->getOwner());
    }

    /**
     * The merged class declares the properties of objects from schema files in other directories, so it imports their
     * classes.
     */
    public function testMergedClassImportsTheClassesOfObjectsFromOtherNamespaces(): void
    {
        $this->generateDirectory(
            'CrossNamespace',
            (new GeneratorConfiguration())->setNamespacePrefix('ComposedBranchObjectCrossNamespace'),
        );
        $namespacePrefix = $this->lastGeneratedNamespacePrefix;

        $object = new ("\\{$namespacePrefix}\\Root")(
            ['owner' => ['name' => 'Ann', 'address' => ['city' => 'Berlin'], 'id' => 5]],
        );
        $this->assertSame("{$namespacePrefix}\\Root_Merged_Owner", $object->getOwner()::class);
        $this->assertSame('Ann', $object->getOwner()->getName());
        $this->assertSame("{$namespacePrefix}\\Sub\\Person_Address", $object->getOwner()->getAddress()::class);
        $this->assertSame('Berlin', $object->getOwner()->getAddress()->getCity());
        $this->assertSame(5, $object->getOwner()->getId());
    }

    /**
     * Branches which declare an array property with different item objects: like an object property the array holds
     * the items of the active branch, instances of the item class of that branch.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testOneOfArrayPropertyHoldsTheItemsOfTheActiveBranch(GeneratorConfiguration $configuration): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'OneOfArrayItems.json',
            $configuration->setImmutable(false)->setSerialization(true),
            true,
        );

        $person = new $className(['kind' => 'person', 'owners' => [['name' => 'Ann'], ['name' => 'Bob']]]);
        $this->assertSame(
            ["{$className}_Person", "{$className}_Person"],
            array_map(static fn(object $owner): string => $owner::class, $person->getOwners()),
        );
        $this->assertSame('Ann', $person->getOwners()[0]->getName());

        $company = new $className(['kind' => 'company', 'owners' => [['id' => 5]]]);
        $this->assertSame("{$className}_Company", $company->getOwners()[0]::class);
        $this->assertSame(5, $company->getOwners()[0]->getId());
        $this->assertSame(['kind' => 'company', 'owners' => [['id' => 5]]], $company->toArray());

        // A branch which doesn't declare the property leaves the value as provided
        $other = new $className(['kind' => 'other', 'owners' => [['free' => true], 3]]);
        $this->assertSame([['free' => true], 3], $other->getOwners());

        // The items are validated by the item class of the active branch
        $rejection = $this->catchException(
            static fn() => new $className(['kind' => 'company', 'owners' => [['name' => 'Ann']]]),
        );
        $this->assertSame(
            $configuration->collectErrors()
                ? <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Value for 'kind' must be "person", got "company"
                  - Composition element #2: Failed
                    * Invalid items in array 'owners':
                      - invalid item #0
                        * Missing required value for 'id'
                        * Invalid type for 'id': requires 'int', got 'NULL'
                  - Composition element #3: Failed
                    * Value for 'kind' must be "other", got "company"
                ERROR
                : <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Value for 'kind' must be "person", got "company"
                  - Composition element #2: Failed
                    * Invalid items in array 'owners':
                      - invalid item #0
                        * Missing required value for 'id'
                  - Composition element #3: Failed
                    * Value for 'kind' must be "other", got "company"
                ERROR,
            $rejection?->getMessage(),
        );

        // An update which switches the active branch switches the class of the items
        $person->populate(['kind' => 'company', 'owners' => [['id' => 7]]]);
        $this->assertSame("{$className}_Company", $person->getOwners()[0]::class);
        $this->assertSame(7, $person->getOwners()[0]->getId());

        $person->populate(['kind' => 'other']);
        $this->assertSame([['id' => 7]], $person->getOwners());
    }

    #[DataProvider('validationMethodDataProvider')]
    public function testConditionalArrayPropertyHoldsTheItemsOfTheActiveBranch(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('ConditionalArrayItems.json', $configuration, true);

        $this->assertSame(
            "{$className}_Person[]|{$className}_Company[]|null",
            $this->getReturnTypeAnnotation($className, 'getOwners'),
        );

        $person = new $className(['kind' => 'person', 'owners' => [['name' => 'Ann']]]);
        $this->assertSame("{$className}_Person", $person->getOwners()[0]::class);
        $this->assertSame('Ann', $person->getOwners()[0]->getName());

        $company = new $className(['kind' => 'company', 'owners' => [['id' => 5]]]);
        $this->assertSame("{$className}_Company", $company->getOwners()[0]::class);
        $this->assertSame(5, $company->getOwners()[0]->getId());
    }

    /**
     * Several anyOf branches may succeed for an array whose items they declare with different objects: each item is an
     * instance of a merged item class, built from the provided item and the values which the item objects of the
     * successful branches produced. A branch which fails for the array contributes nothing, also not to the items
     * which satisfy its item schema.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testAnyOfArrayPropertyHoldsTheMergedItems(GeneratorConfiguration $configuration): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'AnyOfArrayItems.json',
            $configuration->setImmutable(false)->setSerialization(true),
            true,
            false,
        );
        $mergedItemClassName = "{$className}_Merged_OwnersItem";
        $describeOwner = static fn(object $owner): array => [
            $owner->getName(),
            $owner->getEmail(),
            $owner->getVerified(),
        ];

        // A branch which doesn't declare the property may apply alone and leaves the value as provided: the property
        // stays mixed instead of announcing items of the merged class
        $this->assertSame('mixed', $this->getReturnTypeAnnotation($className, 'getOwners'));

        $person = new $className(['a' => 1, 'owners' => [['name' => 'Ann']]]);
        $this->assertSame($mergedItemClassName, $person->getOwners()[0]::class);
        $this->assertSame(
            ['Ann', null, null],
            $describeOwner($person->getOwners()[0]),
        );
        $this->assertSame(['a' => 1, 'owners' => [['name' => 'Ann']]], $person->toArray());

        $contact = new $className(['b' => 2, 'owners' => [['email' => 'bob@example.com']]]);
        $this->assertSame($mergedItemClassName, $contact->getOwners()[0]::class);
        $this->assertSame(
            [null, 'bob@example.com', false],
            $describeOwner($contact->getOwners()[0]),
        );

        $both = new $className(['a' => 1, 'b' => 2, 'owners' => [['name' => 'Ann', 'email' => 'ann@example.com']]]);
        $this->assertSame(
            ['Ann', 'ann@example.com', false],
            $describeOwner($both->getOwners()[0]),
        );
        $this->assertSame(
            ['a' => 1, 'b' => 2, 'owners' => [['name' => 'Ann', 'email' => 'ann@example.com', 'verified' => false]]],
            $both->toArray(),
        );

        // An update which evaluates only the first branch answers the second one from its known state: the merged
        // items keep the values the item objects of the second branch produced
        $both->setA(3);
        $this->assertSame(
            ['Ann', 'ann@example.com', false],
            $describeOwner($both->getOwners()[0]),
        );

        // The second branch fails for the array (an item without email): its default doesn't apply to any item
        $partial = new $className(
            ['a' => 1, 'b' => 2, 'owners' => [['name' => 'Ann', 'email' => 'ann@example.com'], ['name' => 'Bob']]],
        );
        $this->assertSame(
            [['Ann', 'ann@example.com', null], ['Bob', null, null]],
            array_map($describeOwner, $partial->getOwners()),
        );

        // Only a branch which doesn't declare the property succeeds: the value stays as provided
        $other = new $className(['c' => 3, 'owners' => [['free' => true]]]);
        $this->assertSame([['free' => true]], $other->getOwners());

        // Each item satisfies one of the item schemas, but no branch is satisfied by the whole array
        $rejection = $this->catchException(
            static fn() => new $className(
                ['a' => 1, 'b' => 2, 'owners' => [['name' => 'Ann'], ['email' => 'bob@example.com']]],
            ),
        );
        $this->assertSame(
            $configuration->collectErrors()
                ? <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Invalid items in array 'owners':
                      - invalid item #1
                        * Missing required value for 'name'
                        * Invalid type for 'name': requires 'string', got 'NULL'
                  - Composition element #2: Failed
                    * Invalid items in array 'owners':
                      - invalid item #0
                        * Missing required value for 'email'
                        * Invalid type for 'email': requires 'string', got 'NULL'
                  - Composition element #3: Failed
                    * Missing required value for 'c'
                ERROR
                : <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Invalid items in array 'owners':
                      - invalid item #1
                        * Missing required value for 'name'
                  - Composition element #2: Failed
                    * Invalid items in array 'owners':
                      - invalid item #0
                        * Missing required value for 'email'
                  - Composition element #3: Failed
                    * Missing required value for 'c'
                ERROR,
            $rejection?->getMessage(),
        );

        // An update which lets the second branch succeed adds the values of its item objects
        $person->populate(['b' => 2, 'owners' => [['name' => 'Ann', 'email' => 'ann@example.com']]]);
        $this->assertSame($mergedItemClassName, $person->getOwners()[0]::class);
        $this->assertSame(
            ['Ann', 'ann@example.com', false],
            $describeOwner($person->getOwners()[0]),
        );

        $person->setOwners([['name' => 'Bob']]);
        $this->assertSame($mergedItemClassName, $person->getOwners()[0]::class);
        $this->assertSame(
            ['Bob', null, null],
            $describeOwner($person->getOwners()[0]),
        );
    }

    /**
     * All allOf branches apply: each item is an instance of a merged item class which keeps the values of every item
     * object. An invalid item is reported once, by the branch which declares the item schema.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testAllOfArrayPropertyHoldsTheMergedItems(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile(
            'AllOfArrayItems.json',
            $configuration->setSerialization(true),
            true,
            false,
        );

        $this->assertSame(
            "{$className}_Merged_OwnersItem[]|null",
            $this->getReturnTypeAnnotation($className, 'getOwners'),
        );

        $object = new $className(['owners' => [['name' => 'Ann', 'email' => 'ann@example.com']]]);
        $describeOwner = static fn(object $owner): array => [
            $owner->getName(),
            $owner->getEmail(),
            $owner->getVerified(),
        ];
        $this->assertSame("{$className}_Merged_OwnersItem", $object->getOwners()[0]::class);
        $this->assertSame(
            ['Ann', 'ann@example.com', false],
            $describeOwner($object->getOwners()[0]),
        );
        $this->assertSame(
            ['owners' => [['name' => 'Ann', 'email' => 'ann@example.com', 'verified' => false]]],
            $object->toArray(),
        );

        $rejection = $this->catchException(
            static fn() => new $className(['owners' => [['email' => 'ann@example.com']]]),
        );
        $this->assertSame(
            $configuration->collectErrors()
                ? <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match all composition elements but matched 1 element
                  - Composition element #1: Failed
                    * Invalid items in array 'owners':
                      - invalid item #0
                        * Missing required value for 'name'
                        * Invalid type for 'name': requires 'string', got 'NULL'
                  - Composition element #2: Valid
                ERROR
                : <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match all composition elements but matched 1 element
                  - Composition element #1: Failed
                    * Invalid items in array 'owners':
                      - invalid item #0
                        * Missing required value for 'name'
                  - Composition element #2: Valid
                ERROR,
            $rejection?->getMessage(),
        );
    }

    /**
     * Some branches declare the property with different objects, others with arrays of different item objects: an
     * object is an instance of the class merging the objects, the items of an array are instances of the class merging
     * the item objects. Each merge collects the values of the branches of its own kind.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testAnyOfPropertyDeclaredAsObjectAndAsArrayHoldsTheMergedValueOfItsKind(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'AnyOfObjectsAndArrayItems.json',
            $configuration->setSerialization(true),
            true,
            false,
        );
        $mergedClassName = "{$className}_Merged_Owner";
        $mergedItemClassName = "{$className}_Merged_OwnerItem";
        $describeOwner = static fn(object $owner): array => [$owner::class, $owner->getName(), $owner->getVat()];
        $describeItem = static fn(object $item): array => [$item::class, $item->getEmail(), $item->getNumber()];

        $this->assertSame(
            "{$mergedItemClassName}[]|{$mergedClassName}|null",
            $this->getReturnTypeAnnotation($className, 'getOwner'),
        );

        // An object which one object branch accepts
        $person = new $className(['owner' => ['name' => 'Ann']]);
        $this->assertSame([$mergedClassName, 'Ann', null], $describeOwner($person->getOwner()));
        $this->assertSame(['owner' => ['name' => 'Ann']], $person->toArray());

        // An object which both object branches accept
        $both = new $className(['owner' => ['name' => 'Ann', 'vat' => 'DE1']]);
        $this->assertSame([$mergedClassName, 'Ann', 'DE1'], $describeOwner($both->getOwner()));
        $this->assertSame(['owner' => ['name' => 'Ann', 'vat' => 'DE1']], $both->toArray());

        // An array whose items both item branches accept
        $contactItems = [
            ['email' => 'ann@example.com', 'number' => '1'],
            ['email' => 'bob@example.com', 'number' => '2'],
        ];
        $contacts = new $className(['owner' => $contactItems]);
        $this->assertSame(
            [[$mergedItemClassName, 'ann@example.com', '1'], [$mergedItemClassName, 'bob@example.com', '2']],
            array_map($describeItem, $contacts->getOwner()),
        );
        $this->assertSame(['owner' => $contactItems], $contacts->toArray());

        // An array whose items one item branch accepts
        $phones = new $className(['owner' => [['number' => '1']]]);
        $this->assertSame([[$mergedItemClassName, null, '1']], array_map($describeItem, $phones->getOwner()));
        $this->assertSame(['owner' => [['number' => '1']]], $phones->toArray());

        // An empty array: both item branches accept it, no object branch does
        $empty = new $className(['owner' => []]);
        $this->assertSame([], $empty->getOwner());
        $this->assertSame(['owner' => []], $empty->toArray());
    }

    /**
     * The merged object holds the items which the filter of a branch object transformed and serializes them with the
     * serializer of the filter.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testMergedObjectSerializesTheItemsTransformedByABranchObject(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'AnyOfFilteredItems.json',
            $configuration->setSerialization(true),
            true,
            false,
        );

        $object = new $className(
            ['a' => 1, 'b' => 2, 'owner' => ['name' => 'Ann', 'id' => 5, 'dates' => ['2020-01-01T00:00:00+00:00']]],
        );
        $this->assertSame("{$className}_Merged_Owner", $object->getOwner()::class);
        $this->assertInstanceOf(DateTime::class, $object->getOwner()->getDates()[0]);
        $this->assertSame(
            ['a' => 1, 'b' => 2, 'owner' => ['name' => 'Ann', 'dates' => ['2020-01-01T00:00:00+0000'], 'id' => 5]],
            $object->toArray(),
        );
    }
}
