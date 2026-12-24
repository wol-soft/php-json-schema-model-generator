<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use DateTime;
use PHPModelGenerator\Exception\Dependency\InvalidSchemaDependencyException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PopulatePostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\ThrowingFormatValidator;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * A property declared by a schema dependency is available on the base model. Its value is converted like the value of
 * a property the base model declares itself (objects, filters, array items, compositions) whenever the complete schema
 * of the property holds, also without the property which triggers the dependency: without the trigger the dependency
 * imposes no constraint, so an invalid value stays as provided and raises no error. With the trigger the dependency
 * schema reports an invalid value, once.
 */
#[ApplicableDrafts]
class DependencyPropertyConversionTest extends AbstractPHPModelGeneratorTestCase
{
    public function testPropertyOfASingleDependencySchemaIsConvertedIfItsSchemaHolds(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'SingleDependency.json',
            (new GeneratorConfiguration())
                ->setCollectErrors(false)
                ->setImmutable(false)
                ->setSerialization(true)
                ->addFormat('throwing', new ThrowingFormatValidator()),
            false,
            false,
        );

        $validInput = [
            'owner' => ['name' => 'Hannes'],
            'previous_owners' => [['name' => 'Dieter'], ['name' => 'Gisela']],
            'contact' => ['phone' => '0123'],
            'issued' => '2020-01-01T00:00:00+0000',
            'payments' => ['2021-01-01T00:00:00+0000'],
        ];

        // Valid without the trigger: converted like a property of the base model
        foreach ([$validInput, ['credit_card' => 12345] + $validInput] as $input) {
            $object = new $className($input);

            $this->assertSame('Hannes', $object->getOwner()->getName());
            $this->assertSame(
                ['Dieter', 'Gisela'],
                array_map(static fn(object $owner): string => $owner->getName(), $object->getPreviousOwners()),
            );
            $this->assertSame('0123', $object->getContact()->getPhone());
            $this->assertInstanceOf(DateTime::class, $object->getIssued());
            $this->assertSame('2020-01-01', $object->getIssued()->format('Y-m-d'));
            $this->assertInstanceOf(DateTime::class, $object->getPayments()[0]);

            // Serialized like the property of the dependency schema
            $this->assertSame($input, $object->toArray());
            // An excluded property switches to the generic serialization of the trait, which serializes alike
            $this->assertSame(array_diff_key($input, ['contact' => true]), $object->toArray(['contact']));
        }

        // Invalid without the trigger: the dependency imposes no constraint, the value stays as provided. A value is
        // never converted partially: an array with an invalid item keeps all items as provided.
        $invalidInput = [
            'owner' => ['name' => 'ab'],
            'previous_owners' => [['name' => 'Dieter'], ['name' => 'ab']],
            'contact' => ['phone' => '0123', 'email' => 'a@b.c'],
            'issued' => 'no date',
            'payments' => ['2021-01-01T00:00:00+0000', 'no date'],
        ];

        $object = new $className($invalidInput);

        $this->assertSame($invalidInput['owner'], $object->getOwner());
        $this->assertSame($invalidInput['previous_owners'], $object->getPreviousOwners());
        $this->assertSame($invalidInput['contact'], $object->getContact());
        $this->assertSame('no date', $object->getIssued());
        $this->assertSame($invalidInput['payments'], $object->getPayments());
        $this->assertSame($invalidInput, $object->toArray());

        // An array violating a constraint of the array itself stays as provided
        $object = new $className(['previous_owners' => []]);
        $this->assertSame([], $object->getPreviousOwners());

        // The setters and populate convert like the constructor
        $object = new $className([]);

        $object->setOwner(['name' => 'Hannes']);
        $this->assertSame('Hannes', $object->getOwner()->getName());

        $object->setOwner(['name' => 'ab']);
        $this->assertSame(['name' => 'ab'], $object->getOwner());

        $object->populate(['issued' => '2020-01-01T00:00:00+0000', 'owner' => ['name' => 'Gisela']]);
        $this->assertSame('2020-01-01', $object->getIssued()->format('Y-m-d'));
        $this->assertSame('Gisela', $object->getOwner()->getName());

        $object->setOwner(null);
        $this->assertNull($object->getOwner());

        // An exception which is no validation result isn't swallowed by the conversion, also without the trigger
        $exception = $this->catchException(static fn() => new $className(['reference' => 'a']));
        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame('Format validator failed for: a', $exception->getMessage());
    }

    /**
     * The base model converts the value of a dependency property without reporting an error: an invalid value is
     * reported by the dependency schema only, so it shows up once in the error of the dependency.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testInvalidDependencyPropertyIsReportedOnceByTheDependencySchema(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'SingleDependency.json',
            $configuration->addFormat('throwing', new ThrowingFormatValidator()),
        );

        $exception = $this->catchException(
            static fn() => new $className(['credit_card' => 12345, 'owner' => ['name' => 'ab']]),
        );

        $this->assertInstanceOf(
            $configuration->collectErrors() ? ErrorRegistryException::class : InvalidSchemaDependencyException::class,
            $exception,
        );
        $this->assertSame(
            <<<ERROR
            Invalid schema which is dependant on 'credit_card':
              - Invalid nested object for property 'owner':
                  - Value for 'name' must not be shorter than 3
            ERROR,
            $exception->getMessage(),
        );
    }

    /**
     * A property declared by several dependency schemas is converted by the dependencies whose trigger is present:
     * - no trigger: no dependency applies, no declaration is unambiguous, the value stays as provided
     * - one trigger: the declaration of the active dependency
     * - several triggers which declare the property identically: that declaration
     * - several triggers which declare different objects: all apply, the value is an instance of the class merging the
     *   objects (like the objects of the branches of an allOf)
     * - several triggers with other differing declarations: the value stays as provided
     */
    public function testPropertyOfSeveralDependencySchemasIsConvertedByTheActiveDependencies(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'MultipleDependencies.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setImmutable(false)->setSerialization(true),
            false,
            false,
        );

        $partner = ['name' => 'Hannes', 'number' => 5];
        $signed = '2020-01-01T00:00:00+0000';

        $object = new $className(['partner' => $partner, 'signed' => $signed]);
        $this->assertSame($partner, $object->getPartner());
        $this->assertSame($signed, $object->getSigned());

        $object = new $className(['seller' => 1, 'partner' => $partner, 'signed' => $signed]);
        $this->assertSame('Hannes', $object->getPartner()->getName());
        $this->assertFalse(method_exists($object->getPartner(), 'getNumber'));
        $this->assertInstanceOf(DateTime::class, $object->getSigned());

        $object = new $className(['buyer' => 1, 'partner' => $partner, 'signed' => $signed]);
        $this->assertSame(5, $object->getPartner()->getNumber());
        $this->assertFalse(method_exists($object->getPartner(), 'getName'));

        $input = ['seller' => 1, 'buyer' => 2, 'partner' => $partner, 'signed' => $signed];
        $object = new $className($input);
        $this->assertSame(['Hannes', 5], [$object->getPartner()->getName(), $object->getPartner()->getNumber()]);
        // The merged class is used only while both objects apply, each of them provides its required property
        $this->assertSame(['string'], $this->getReturnTypeNames($object->getPartner(), 'getName'));
        $this->assertSame(['int'], $this->getReturnTypeNames($object->getPartner(), 'getNumber'));
        $this->assertInstanceOf(DateTime::class, $object->getSigned());
        $this->assertSame($input, $object->toArray());

        // The broker declares the partner without describing an object: the declarations of the active dependencies
        // differ
        $object = new $className(['seller' => 1, 'broker' => 3, 'partner' => ['name' => 'Hannes']]);
        $this->assertSame(['name' => 'Hannes'], $object->getPartner());

        // A trigger added by a setter or by populate converts the stored value again
        $object = new $className(['partner' => $partner, 'signed' => $signed]);

        $object->setSeller(1);
        $this->assertSame('Hannes', $object->getPartner()->getName());
        $this->assertInstanceOf(DateTime::class, $object->getSigned());

        $object->populate(['buyer' => 2]);
        $this->assertSame(['Hannes', 5], [$object->getPartner()->getName(), $object->getPartner()->getNumber()]);

        $object = new $className(['partner' => $partner]);
        $object->populate(['buyer' => 2]);
        $this->assertSame(5, $object->getPartner()->getNumber());
    }

    /**
     * Without a value for the property every probe holds with implicit null: there's no object to merge, the property
     * stays null.
     */
    public function testPropertyOfSeveralDependencySchemasWithoutValueStaysNull(): void
    {
        $className = $this->generateClassFromFile(
            'MultipleDependencies.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertNull((new $className(['seller' => 1, 'buyer' => 2]))->getPartner());
        $this->assertNull((new $className(['seller' => 1, 'buyer' => 2, 'partner' => null]))->getPartner());

        $partner = (new $className(['seller' => 1, 'buyer' => 2, 'partner' => ['name' => 'Hannes', 'number' => 5]]))
            ->getPartner();
        $this->assertSame(['Hannes', 5], [$partner->getName(), $partner->getNumber()]);
    }

    /**
     * The merged class of several dependency objects is used only while at least two of them apply. A property is
     * typed and required if at most one object lacks the declaration or the requirement: any two applying objects
     * validated it. A property of a single object keeps the value as provided while two other objects apply, the
     * default of an object applies only while the object applies.
     */
    public function testMergedClassOfThreeDependencyObjectsTypesThePropertiesOfTwoObjects(): void
    {
        $className = $this->generateClassFromFile(
            'ThreeObjectDependencies.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
            false,
            false,
        );

        $partner = (new $className(
            ['seller' => 1, 'buyer' => 2, 'partner' => ['id' => 1, 'name' => 'Ann', 'number' => 2, 'code' => 'zzz']],
        ))->getPartner();
        $this->assertSame(['int'], $this->getReturnTypeNames($partner, 'getId'));
        $this->assertEqualsCanonicalizing(['mixed', 'null'], $this->getReturnTypeNames($partner, 'getName'));
        $this->assertEqualsCanonicalizing(['mixed', 'null'], $this->getReturnTypeNames($partner, 'getNumber'));
        $this->assertEqualsCanonicalizing(['mixed', 'null'], $this->getReturnTypeNames($partner, 'getCode'));
        $this->assertSame(
            [1, 'Ann', 2, 'zzz'],
            [$partner->getId(), $partner->getName(), $partner->getNumber(), $partner->getCode()],
        );
        $this->assertSame(3, $partner->getRating());
        $mergedClassName = $partner::class;

        $partner = (new $className(
            ['seller' => 1, 'broker' => 3, 'partner' => ['id' => 1, 'number' => 'x', 'code' => 3]],
        ))->getPartner();
        $this->assertSame($mergedClassName, $partner::class);
        $this->assertSame([1, 'x', 3], [$partner->getId(), $partner->getNumber(), $partner->getCode()]);
        $this->assertNull($partner->getRating());
    }

    /**
     * An anyOf of the same objects as several dependencies merges them into another class: a single anyOf branch
     * applies to a value, two dependencies apply while the merged class of the dependencies is used.
     */
    public function testAnyOfOfTheDependencyObjectsDoesNotShareTheMergedClass(): void
    {
        $className = $this->generateClassFromFile(
            'AnyOfOfTheDependencyObjects.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
            false,
            false,
        );

        $object = new $className([
            'seller' => 1,
            'buyer' => 2,
            'owner' => ['name' => 7, 'number' => 5],
            'partner' => ['name' => 'Ann', 'number' => 5],
        ]);

        $this->assertNotSame($object->getOwner()::class, $object->getPartner()::class);
        $this->assertEqualsCanonicalizing(['mixed', 'null'], $this->getReturnTypeNames($object->getOwner(), 'getName'));
        $this->assertSame(7, $object->getOwner()->getName());
        $this->assertSame(['string'], $this->getReturnTypeNames($object->getPartner(), 'getName'));
        $this->assertSame(['Ann', 5], [$object->getPartner()->getName(), $object->getPartner()->getNumber()]);
    }

    /**
     * A property the dependency schema declares in its own properties (also of a referenced schema), in a single
     * allOf branch, which always applies, or in a dependency of its own (also of an allOf branch) is converted by that
     * declaration: a dependency of the dependency schema converts the value like a dependency of the base schema. A
     * property the dependency schema declares several times or inside anyOf/oneOf/if branches (also nested in an allOf
     * branch) stays as provided: which declaration applies depends on the whole object, which the base model doesn't
     * validate against the dependency schema without the trigger.
     */
    public function testPropertyReachedThroughTheStructureOfTheDependencySchema(): void
    {
        $className = $this->generateClassFromFile(
            'IndirectDeclarations.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $address = ['street' => 'Main Street'];
        $object = new $className([
            'address' => $address,
            'billing' => $address,
            'shipping' => $address,
            'invoice' => $address,
            'badge' => $address,
            'tag' => $address,
            'contact' => $address,
        ]);

        $this->assertSame('Main Street', $object->getAddress()->getStreet());
        $this->assertSame('Main Street', $object->getBilling()->getStreet());
        $this->assertSame($address, $object->getShipping());
        $this->assertSame($address, $object->getInvoice());
        $this->assertSame('Main Street', $object->getBadge()->getStreet());
        $this->assertSame('Main Street', $object->getTag()->getStreet());
        $this->assertSame($address, $object->getContact());

        // A value the declaration inside the dependency of the dependency schema rejects stays as provided
        $object = new $className(['badge' => ['street' => 5], 'tag' => []]);
        $this->assertSame(['street' => 5], $object->getBadge());
        $this->assertSame([], $object->getTag());
    }

    /**
     * A declaration located in another file than the dependency schema (a dependency schema referencing another file,
     * an allOf branch referencing one) references the definitions of its own file: it converts the value like the
     * declarations of the dependency schema's own file.
     */
    public function testPropertyDeclaredInAnotherFileIsConverted(): void
    {
        $this->generateDirectory(
            'CrossFile',
            (new GeneratorConfiguration())->setNamespacePrefix('DependencyPropertyConversionCrossFile'),
        );
        $className = "\\{$this->lastGeneratedNamespacePrefix}\\Root";

        $object = new $className([
            'contact' => ['email' => 'a@b.c'],
            'billing' => ['email' => 'd@e.f'],
            'note' => '  paid  ',
        ]);

        $this->assertSame('a@b.c', $object->getContact()->getEmail());
        $this->assertSame('d@e.f', $object->getBilling()->getEmail());
        $this->assertSame('paid', $object->getNote());

        $object = new $className(['contact' => ['email' => 'ab'], 'billing' => ['email' => 'ab']]);

        $this->assertSame(['email' => 'ab'], $object->getContact());
        $this->assertSame(['email' => 'ab'], $object->getBilling());
    }

    /**
     * Declarations which are written alike but reference different schemas (the same reference text resolved against
     * different files) are different declarations: each dependency converts the value by its own definition, and
     * with both triggers the value is an instance of the class merging both objects.
     */
    public function testDeclarationsWhoseReferencesPointToDifferentSchemasAreDifferentDeclarations(): void
    {
        $this->generateDirectory(
            'ReferencesToDifferentDefinitions',
            (new GeneratorConfiguration())->setNamespacePrefix('DependencyPropertyConversionReferences'),
        );
        $className = "\\{$this->lastGeneratedNamespacePrefix}\\Root";

        $this->assertSame(4, (new $className(['pet' => 'cat', 'item' => ['legs' => 4]]))->getItem()->getLegs());
        $this->assertSame(4, (new $className(['car' => 'van', 'item' => ['wheels' => 4]]))->getItem()->getWheels());

        $item = (new $className(['pet' => 'cat', 'car' => 'van', 'item' => ['legs' => 4, 'wheels' => 4]]))->getItem();
        $this->assertSame([4, 4], [$item->getLegs(), $item->getWheels()]);
    }

    /**
     * One dependency declares the property with a reference to the definition which is still being processed, so its
     * declaration is completed only once the definition is processed. The declaration of the other dependency counts
     * all the same, whichever dependency is processed first (the order of the properties decides): the property is
     * declared by several dependencies, and the active dependencies decide.
     */
    #[DataProvider('referencingDeclarationDataProvider')]
    public function testDeclarationReferencingTheDefinitionInProcessCountsAsOneOfSeveralDeclarations(
        string $file,
    ): void {
        $className = $this->generateClassFromFile($file);

        // No dependency applies
        $node = (new $className(['node' => ['child' => ['member' => 'Ann']]]))->getNode();
        $this->assertSame(['member' => 'Ann'], $node->getChild());

        $node = (new $className(['node' => ['parent' => 1, 'child' => ['group' => 2]]]))->getNode();
        $this->assertSame($node::class, $node->getChild()::class);
        $this->assertSame(2, $node->getChild()->getGroup());

        $node = (new $className(['node' => ['group' => 2, 'child' => ['member' => 'Ann']]]))->getNode();
        $this->assertNotSame($node::class, $node->getChild()::class);
        $this->assertSame('Ann', $node->getChild()->getMember());

        // Both dependencies apply: the value is an instance of the class merging both objects
        $child = (new $className(
            ['node' => ['parent' => 1, 'group' => 2, 'child' => ['member' => 'Ann', 'group' => 3]]],
        ))->getNode()->getChild();
        $this->assertSame(['Ann', 3], [$child->getMember(), $child->getGroup()]);
    }

    public static function referencingDeclarationDataProvider(): array
    {
        return [
            'referencing declaration processed first' => ['ReferencingDeclarationFirst.json'],
            'referencing declaration processed last' => ['ReferencingDeclarationLast.json'],
        ];
    }
}
