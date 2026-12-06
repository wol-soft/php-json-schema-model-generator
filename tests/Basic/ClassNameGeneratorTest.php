<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ClassNameGeneratorTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * All six named naming levels are exercised in a single generation run:
     *
     *  1. title      — "labeled" definition carries title "PostalAddress"; title wins.
     *  2. $id        — not exercised here (covered by existing object tests).
     *  3. $anchor    — "anchored" carries $anchor "AnchoredContent"; wins over pointer fallbacks.
     *  4. Definition — "address" and "contact_info" have no title/$id/$anchor; definition key used.
     *  5. Inline     — "location" is an inline object under "properties"; key used, no hash suffix.
     *  6. Array item — "tags" items schema sits at /properties/tags/items; "tags" + "Item" suffix.
     */
    public function testNamingLevels(): void
    {
        $this->generateDirectory(
            'NamingLevels',
            (new GeneratorConfiguration())->setNamespacePrefix('ClassNameGeneratorTest'),
        );

        $rootFqcn        = 'ClassNameGeneratorTest\NamingLevels';
        $addressFqcn     = 'ClassNameGeneratorTest\NamingLevels_Address';
        $postalFqcn      = 'ClassNameGeneratorTest\NamingLevels_PostalAddress';
        $contactInfoFqcn = 'ClassNameGeneratorTest\NamingLevels_Contact_Info';
        $anchoredFqcn    = 'ClassNameGeneratorTest\NamingLevels_AnchoredContent';
        $locationFqcn    = 'ClassNameGeneratorTest\NamingLevels_Location';
        $tagItemFqcn     = 'ClassNameGeneratorTest\NamingLevels_TagsItem';

        $object = new $rootFqcn([
            'home'     => ['street' => 'Main St'],
            'office'   => ['street' => 'Work Rd'],
            'postal'   => ['zip' => '12345'],
            'contact'  => ['email' => 'test@example.com'],
            'anchored' => ['text' => 'hello'],
            'location' => ['city' => 'Berlin'],
            'tags'     => [['id' => 1, 'name' => 'php']],
        ]);

        // Level 4: definition key "address" used when no title/$id/$anchor
        $this->assertSame($addressFqcn, $object->getHome()::class);

        // Two properties referencing the same definition resolve to the same class
        $this->assertSame($object->getHome()::class, $object->getOffice()::class);

        // Level 1: title "PostalAddress" wins over the definition key "labeled"
        $this->assertSame($postalFqcn, $object->getPostal()::class);

        // Level 4: snake_case definition key "contact_info" preserved as Contact_Info
        $this->assertSame($contactInfoFqcn, $object->getContact()::class);

        // Level 3: $anchor "AnchoredContent" wins over the inline-property fallback
        $this->assertSame($anchoredFqcn, $object->getAnchored()::class);

        // Level 5: inline property key used without a hash suffix
        $this->assertSame($locationFqcn, $object->getLocation()::class);

        // Level 6: array property name "tags" + "Item" suffix, no hash
        $tags = $object->getTags();
        $this->assertSame($tagItemFqcn, $tags[0]::class);

        // None of the named levels should produce a hex content hash
        foreach ([$addressFqcn, $postalFqcn, $contactInfoFqcn, $anchoredFqcn, $locationFqcn, $tagItemFqcn] as $fqcn) {
            $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{13}/', $fqcn);
        }

        // Functional assertions
        $this->assertSame('Main St', $object->getHome()->getStreet());
        $this->assertSame('Work Rd', $object->getOffice()->getStreet());
        $this->assertSame('12345', $object->getPostal()->getZip());
        $this->assertSame('test@example.com', $object->getContact()->getEmail());
        $this->assertSame('hello', $object->getAnchored()->getText());
        $this->assertSame('Berlin', $object->getLocation()->getCity());
        $this->assertSame(1, $tags[0]->getId());
        $this->assertSame('php', $tags[0]->getName());
    }

    /**
     * Several schemas of one class may declare the same property with different objects: the
     * branches of a composition and the schemas of schema dependencies. A class name which is
     * derived from the property name (inline property, array item, merged composition) is the
     * same for all of them, so the classes processed later get the content hash of their schema
     * appended. The class processed first keeps the name it always had, and identical schemas still
     * share one class.
     */
    public function testDerivedClassNamesOfDifferentSchemasAreDisambiguated(): void
    {
        $className = $this->generateClassFromFile('DerivedClassNameCollision.json', null, true);

        $person = new $className([
            'kind' => 'person',
            'holder' => ['race' => 'cat'],
            'owner' => ['name' => 'Ann'],
            'tags' => [['label' => 'php']],
            'contact' => ['email' => 'ann@example.com'],
            'vehicle' => ['gears' => 21],
            'pet' => ['wheels' => 3],
        ]);

        // The classes of the second branch are instantiated directly: the model itself instantiates a
        // property which several branches declare with different objects with the class of the first
        // branch, a separate defect independent of the naming.

        // Inline objects: the first branch keeps the plain name, the second one gets the hash
        $this->assertSame("{$className}_Owner", $person->getOwner()::class);
        $this->assertSame('Ann', $person->getOwner()->getName());
        $companyOwnerClass = $this->getHashedClassName("{$className}_Owner");
        $this->assertSame(42, (new $companyOwnerClass(['id' => 42]))->getId());
        $this->assertNestedObjectRejected($companyOwnerClass, ['name' => 'Ann'], 'id');

        // Array items
        $this->assertSame("{$className}_TagsItem", $person->getTags()[0]::class);
        $this->assertSame('php', $person->getTags()[0]->getLabel());
        $companyTagClass = $this->getHashedClassName("{$className}_TagsItem");
        $this->assertSame(7, (new $companyTagClass(['code' => 7]))->getCode());
        $this->assertNestedObjectRejected($companyTagClass, ['label' => 'php'], 'code');

        // Identical objects still share one class
        $this->assertSame("{$className}_Contact", $person->getContact()::class);
        $this->assertSame([], $this->getHashedClassNames("{$className}_Contact"));

        // Merged classes of a property level composition
        $this->assertSame("{$className}_Merged_Vehicle", $person->getVehicle()::class);
        $this->assertSame(21, $person->getVehicle()->getGears());
        $companyVehicleClass = $this->getHashedClassName("{$className}_Merged_Vehicle");
        $this->assertSame(2, (new $companyVehicleClass(['sails' => 2]))->getSails());

        // An explicit name (title "Pet") processed first keeps its name, the derived name yields
        $this->assertSame("{$className}_Pet", $person->getHolder()::class);
        $this->assertSame('cat', $person->getHolder()->getRace());
        $this->assertSame($this->getHashedClassName("{$className}_Pet"), $person->getPet()::class);
        $this->assertSame(3, $person->getPet()->getWheels());

        // Schema dependencies: each dependency schema gets a partner class of its own
        $personPartnerClass = "{$className}_Partner";
        $this->assertSame('Bob', (new $personPartnerClass(['nickname' => 'Bob']))->getNickname());
        $this->assertNestedObjectRejected($personPartnerClass, ['number' => 5], 'nickname');
        $companyPartnerClass = $this->getHashedClassName("{$className}_Partner");
        $this->assertSame(5, (new $companyPartnerClass(['number' => 5]))->getNumber());
        $this->assertNestedObjectRejected($companyPartnerClass, ['nickname' => 'Bob'], 'number');
    }

    /**
     * The merged class of a $ref with object keywords beside it is named after the property as
     * well: differing merges get the content hash appended, identical merges share one class.
     */
    public function testMergedClassNamesOfReferencesWithSiblingsAreDisambiguated(): void
    {
        $className = $this->generateClassFromFile('RefSiblingClassNameCollision.json', null, true);

        $person = new $className([
            'kind' => 'person',
            'owner' => ['name' => 'Ann', 'age' => 30],
            'partner' => ['name' => 'Bob', 'since' => 2001],
        ]);

        // The class of the second branch is instantiated directly, see the test above
        $this->assertSame("{$className}_Merged_Owner", $person->getOwner()::class);
        $this->assertSame(30, $person->getOwner()->getAge());
        $companyOwnerClass = $this->getHashedClassName("{$className}_Merged_Owner");
        $companyOwner = new $companyOwnerClass(['name' => 'ACME', 'id' => 42]);
        $this->assertSame('ACME', $companyOwner->getName());
        $this->assertSame(42, $companyOwner->getId());
        $this->assertNestedObjectRejected($companyOwnerClass, ['name' => 'ACME'], 'id');

        $this->assertSame("{$className}_Merged_Partner", $person->getPartner()::class);
        $this->assertSame([], $this->getHashedClassNames("{$className}_Merged_Partner"));
    }

    /**
     * The class of a schema file is never renamed. Here the reference processes the file
     * Shop_Owner.json before the inline object of the property owner claims the same name, so the
     * inline object yields.
     */
    public function testInitialClassNameIsNotChangedByACollidingDerivedName(): void
    {
        $this->generateDirectory(
            'InitialClassNameCollision',
            (new GeneratorConfiguration())->setNamespacePrefix('InitialClassNameCollision')->setCollectErrors(false),
        );

        $shopFqcn = 'InitialClassNameCollision\Shop';
        $shop = new $shopFqcn(['registeredOwner' => ['id' => 42], 'owner' => ['name' => 'Ann']]);

        $this->assertSame('InitialClassNameCollision\Shop_Owner', $shop->getRegisteredOwner()::class);
        $this->assertSame(42, $shop->getRegisteredOwner()->getId());
        $this->assertMatchesRegularExpression(
            '/^InitialClassNameCollision\\\\Shop_Owner[0-9a-f]{32}$/',
            $shop->getOwner()::class,
        );
        $this->assertSame('Ann', $shop->getOwner()->getName());
    }

    /**
     * A class name chosen by the schema author (title, $id, $anchor, definition key) is never
     * changed: when it is already taken, generation fails as before. This includes a name which
     * was taken by a derived name processed earlier, as the derived class is in use already.
     */
    #[DataProvider('explicitClassNameCollisionDataProvider')]
    public function testCollidingExplicitClassNameThrowsAnException(string $file): void
    {
        $this->expectException(FileSystemException::class);
        $this->expectExceptionMessageMatches(
            '/^File .+\/ClassNameGeneratorTest_\w+_Owner\.php already exists\. Make sure object IDs are unique\.$/',
        );

        $this->generateClassFromFile($file, null, true);
    }

    public static function explicitClassNameCollisionDataProvider(): array
    {
        return [
            'two explicit names' => ['ExplicitClassNameCollision.json'],
            'derived name before explicit name' => ['DerivedBeforeExplicitClassNameCollision.json'],
        ];
    }

    private function getHashedClassName(string $baseName): string
    {
        $classNames = $this->getHashedClassNames($baseName);
        $this->assertCount(1, $classNames, "Expected exactly one class $baseName with a content hash");

        return $classNames[0];
    }

    /**
     * @return string[]
     */
    private function getHashedClassNames(string $baseName): array
    {
        return array_values(preg_grep(
            '/^' . preg_quote($baseName, '/') . '[0-9a-f]{32}$/',
            array_map(static fn(string $file): string => basename($file, '.php'), $this->getGeneratedFiles()),
        ));
    }

    private function assertNestedObjectRejected(string $class, array $input, string $missingProperty): void
    {
        try {
            new $class($input);
            $this->fail("$class must reject an object without '$missingProperty'");
        } catch (ValidationException $exception) {
            $this->assertSame("Missing required value for '$missingProperty'", $exception->getMessage());
        }
    }
}
