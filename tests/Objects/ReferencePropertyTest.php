<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Attributes\SchemaName;
use PHPModelGenerator\Exception\ComposedValue\AllOfException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Exception\Object\AdditionalPropertiesException;
use PHPModelGenerator\Exception\Object\InvalidAdditionalPropertiesException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Exception\RenderException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\Attributes\PhpAttribute;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use ReflectionClass;
use ReflectionProperty;
use stdClass;

#[ApplicableDrafts]
class ReferencePropertyTest extends AbstractPHPModelGeneratorTestCase
{
    protected const EXTERNAL_JSON_DIRECTORIES = ['../ReferencePropertyTest_external'];

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('internalReferenceProvider')]
    public function testNotResolvedInternalReferenceThrowsAnException(string $reference): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . preg_quote("Unresolved Reference $reference in file ", '/') . '.*\.json$/',
        );

        $this->generateClassFromFileTemplate('NotResolvedReference.json', [$reference]);
    }

    public static function internalReferenceProvider(): array
    {
        return [
            'Internal path reference'  => ['#/definitions/person'],
            'Internal direct reference' => ['#person'],
        ];
    }

    /**
     * A reference inside a composition is peeked before the property is built (the composition cycle detection
     * follows it statically). A reference which can't be resolved isn't followed there: the reference resolution
     * reports it as unresolved, also for a pointer to an empty key (`#/`) which leads to no definition at all.
     *
     * @throws FileSystemException
     * @throws RenderException
     */
    #[DataProvider('notResolvedReferenceInACompositionProvider')]
    public function testNotResolvedReferenceInACompositionThrowsAnException(string $reference): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . preg_quote("Unresolved Reference $reference in file ", '/') . '.*\.json$/',
        );

        $this->generateClassFromFileTemplate('NotResolvedReferenceInAComposition.json', [$reference]);
    }

    public static function notResolvedReferenceInACompositionProvider(): array
    {
        return [
            'pointer to an empty key' => ['#/'],
            'pointer to a missing definition' => ['#/definitions/person'],
            'missing anchor' => ['#person'],
        ];
    }

    /**
     * A fault in the referenced definition itself (here a type the draft doesn't know) is reported with its own
     * message instead of being restated as an unresolved reference: the reference resolved perfectly well, the
     * definition behind it is broken. The reference chain and the external file are covered as well, as the fault
     * is raised at a different depth there.
     *
     * @throws FileSystemException
     * @throws RenderException
     */
    #[DataProvider('failingReferencedDefinitionProvider')]
    public function testFaultInReferencedDefinitionIsReportedWithItsOwnCause(string $reference): void
    {
        try {
            $this->generateClassFromFileTemplate('FailingReferencedDefinition.json', [$reference]);
            $this->fail('Expected a SchemaException for the broken definition');
        } catch (SchemaException $exception) {
            $this->assertSame('Unsupported property type unknownType', $exception->getMessage());
        }
    }

    public static function failingReferencedDefinitionProvider(): array
    {
        return [
            'definition of the same file' => ['#/definitions/broken'],
            'definition behind a reference chain' => ['#/definitions/alias'],
            'definition of an external file' => [
                '../ReferencePropertyTest_external/brokenLibrary.json#/definitions/broken',
            ],
        ];
    }

    /**
     * internalReferenceProvider() plus the empty-string $ref form, for use at a position nested
     * inside the "person" $id scope (e.g. the "children" array's items). There, an empty $ref
     * resolves to the enclosing "#person" scope (RFC 3986 base-URI scoping) and is a real,
     * spec-valid recursive-schema idiom - unlike at the document's own top level (see
     * internalReferenceProvider()), it is not a stand-in for a named reference.
     */
    public static function recursiveInternalReferenceProvider(): array
    {
        return self::internalReferenceProvider() + ['Empty string reference' => ['']];
    }

    public static function externalReferenceProvider(): array
    {
        return [
            'external path reference' => ['../ReferencePropertyTest_external/library.json#/definitions/person'],
            'external direct reference' => ['../ReferencePropertyTest_external/library.json#person'],
            'external file' => ['../ReferencePropertyTest_external/person.json']
        ];
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('internalReferenceProvider')]
    #[DataProvider('externalReferenceProvider')]
    public function testNotProvidedOptionalReferenceObjectPropertyIsValid(string $reference): void
    {
        $className = $this->generateClassFromFileTemplate('ObjectReference.json', [$reference]);

        $object = new $className([]);
        $this->assertNull($object->getPerson());
    }

    public function testIdWithoutHashSymbolIsResolved(): void
    {
        $className = $this->generateClassFromFile('IdWithoutHashSymbolReference.json');

        $object = new $className([]);
        $this->assertNull($object->getPerson());
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('validReferenceObjectInputProvider')]
    public function testProvidedReferenceObjectPropertyIsValid(
        string $reference,
        ?array $input,
        string $typeCheck,
    ): void {
        $className = $this->generateClassFromFileTemplate('ObjectReference.json', [$reference]);

        $object = new $className(['person' => $input]);
        $this->assertTrue(('is_' . $typeCheck)($object->getPerson()));

        // The outer property always carries the pointer to where $ref appears in the schema,
        // regardless of where the definition lives (inline, path-ref, or external file).
        $this->assertPropertyHasJsonPointer($object, 'person', '/properties/person');

        if ($object->getPerson() !== null) {
            $this->assertSame($input['name'] ?? null, ($object->getPerson()->getName()));
            $this->assertSame($input['age'] ?? null, ($object->getPerson()->getAge()));
            $this->assertSame($input, ($object->getPerson()->meta()->rawInput()));

            // The nested class pointer reflects WHERE THE DEFINITION IS in the schema:
            // at the external file root ('') or at '/definitions/person' for internal refs.
            $person = $object->getPerson();
            if (str_ends_with($reference, 'person.json')) {
                $this->assertClassHasJsonPointer($person, '');
                $this->assertPropertyHasJsonPointer($person, 'name', '/properties/name');
            } else {
                $this->assertClassHasJsonPointer($person, '/definitions/person');
                $this->assertPropertyHasJsonPointer($person, 'name', '/definitions/person/properties/name');
            }
        }
    }

    public static function validReferenceObjectInputProvider(): array
    {
        return self::combineDataProvider(
            array_merge(self::internalReferenceProvider(), self::externalReferenceProvider()),
            [
                'Empty object' => [[], 'object'],
                'Object with property' => [['name' => 'Hannes', 'age' => 42, 'stringProperty' => 'Hello'], 'object'],
                'Null' => [null, 'null'],
            ],
        );
    }

    /**
     * A property-level $ref: "" resolves to the enclosing document's own root (RFC 3986
     * §5.2.2's empty path/fragment case), not to a named "person" definition living elsewhere in
     * the same file - "person" ends up typed as another instance of the outer schema itself
     * (which only has a "person" property), not as the definitions.person shape (which has
     * name/age). This is a distinct, legitimate recursive pattern, not an alias for the named
     * forms covered by validReferenceObjectInputProvider() above.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testPropertyReferencingDocumentRootIsValid(): void
    {
        $className = $this->generateClassFromFileTemplate('ObjectReference.json', ['']);

        $object = new $className([]);
        $this->assertNull($object->getPerson());

        $object = new $className(['person' => ['person' => null]]);
        $this->assertInstanceOf($className, $object->getPerson());
        $this->assertNull($object->getPerson()->getPerson());
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('invalidInternalReferenceObjectPropertyTypeDataProvider')]
    #[DataProvider('invalidExternalReferenceObjectPropertyTypeDataProvider')]
    public function testInvalidReferenceObjectPropertyTypeThrowsAnException(
        string $reference,
        mixed $propertyValue,
    ): void {
        $this->expectException(ValidationException::class);
        if ($propertyValue instanceof stdClass) {
            $this->expectExceptionMessageMatches(
                "/Invalid class for 'person': requires 'ReferencePropertyTest_.*', got 'stdClass'/",
            );
        } else {
            $this->expectExceptionMessage(
                "Invalid type for 'person': requires 'object', got '" . gettype($propertyValue) . "'",
            );
        }

        $className = $this->generateClassFromFileTemplate('ObjectReference.json', [$reference]);

        new $className(['person' => $propertyValue]);
    }

    public static function invalidInternalReferenceObjectPropertyTypeDataProvider(): array
    {
        return self::combineDataProvider(
            self::internalReferenceProvider(),
            static::invalidObjectPropertyTypeDataProvider(),
        );
    }

    public static function invalidExternalReferenceObjectPropertyTypeDataProvider(): array
    {
        return self::combineDataProvider(
            self::externalReferenceProvider(),
            static::invalidObjectPropertyTypeDataProvider(),
        );
    }

    public static function invalidObjectPropertyTypeDataProvider(): array
    {
        return [
            'bool' => [true],
            'float' => [0.92],
            'int' => [2],
            'object' => [new stdClass()],
            'string' => ['1']
        ];
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('validReferenceIntInputProvider')]
    public function testProvidedReferenceIntPropertyIsValid(string $reference, ?int $input): void
    {
        $className = $this->generateClassFromFileTemplate('IntReference.json', [$reference]);

        $object = new $className(['year' => $input]);
        $this->assertSame($input, $object->getYear());

        // The $ref property's JsonPointer always reflects the reference site, not the definition.
        $this->assertPropertyHasJsonPointer($object, 'year', '/properties/year');
    }

    public static function intReferenceProvider(): array
    {
        return [
            'Internal path reference' => ['#/definitions/yearBetween1900and2000'],
            'Internal direct reference' => ['#yearBetween1900and2000'],
            'External path reference' => [
                '../ReferencePropertyTest_external/library.json#/definitions/yearBetween1900and2000',
            ],
            'External direct reference' => [
                '../ReferencePropertyTest_external/library.json#yearBetween1900and2000',
            ],
        ];
    }

    public static function validReferenceIntInputProvider(): array
    {
        return self::combineDataProvider(
            static::intReferenceProvider(),
            [
                'Null' => [null],
                'Upper limit' => [2000],
                'Lower limit' => [1900],
            ],
        );
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('invalidReferenceIntPropertyTypeDataProvider')]
    public function testInvalidReferenceIntPropertyTypeThrowsAnException(
        string $reference,
        mixed $propertyValue,
        string $message,
    ): void {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage($message);

        $className = $this->generateClassFromFileTemplate('IntReference.json', [$reference]);

        new $className(['year' => $propertyValue]);
    }

    public static function invalidReferenceIntPropertyTypeDataProvider(): array
    {
        return self::combineDataProvider(
            static::intReferenceProvider(),
            [
                'bool' => [true, "Invalid type for 'year'"],
                'float' => [0.92, "Invalid type for 'year'"],
                'array' => [[2], "Invalid type for 'year'"],
                'object' => [new stdClass(), "Invalid type for 'year'"],
                'string' => ['1', "Invalid type for 'year'"],
                'int too low' => [1899, "Value for 'year' must not be smaller than 1900"],
                'int too high' => [2001, "Value for 'year' must not be larger than 2000"],
            ],
        );
    }

    public static function recursiveExternalReferenceProvider(): array
    {
        return [
            'external path reference to direct recursion' => [
                '../ReferencePropertyTest_external/recursiveLibrary.json#/definitions/personDirect',
            ],
            'external direct reference to direct recursion' => [
                '../ReferencePropertyTest_external/recursiveLibrary.json#personDirect',
            ],
            'external path reference to path recursion' => [
                '../ReferencePropertyTest_external/recursiveLibrary.json#/definitions/personPath',
            ],
            'external direct reference to path recursion' => [
                '../ReferencePropertyTest_external/recursiveLibrary.json#personPath',
            ],
        ];
    }

    public static function combinedReferenceProvider(): array
    {
        return array_merge(
            self::combineDataProvider(self::recursiveInternalReferenceProvider(), self::internalReferenceProvider()),
            self::combineDataProvider(static::recursiveExternalReferenceProvider(), self::internalReferenceProvider()),
            self::combineDataProvider(
                static::recursiveExternalReferenceProvider(),
                static::recursiveExternalReferenceProvider(),
            ),
        );
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('combinedReferenceProvider')]
    public function testNotProvidedOptionalRecursiveReferenceObjectPropertyIsValid(
        string $reference1,
        string $reference2,
    ): void {
        $className = $this->generateClassFromFileTemplate('RecursiveObjectReference.json', [$reference1, $reference2]);

        $object = new $className(['person' => ['name' => 'Hannes']]);
        $this->assertSame('Hannes', $object->getPerson()->getName());
        $this->assertEmpty($object->getPerson()->getChildren());
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('combinedReferenceProvider')]
    public function testProvidedRecursiveReferenceObjectPropertyIsValid(
        string $reference1,
        string $reference2,
    ): void {
        $className = $this->generateClassFromFileTemplate('RecursiveObjectReference.json', [$reference1, $reference2]);

        $object = new $className([
            'person' => [
                'name' => 'Hannes',
                'children' => [
                    [
                        'name' => 'Louis'
                    ],
                    [
                        'name' => 'Karl',
                        'children' => [
                            [
                                'name' => 'Yoshi'
                            ],
                        ],
                    ],
                ]
            ]
        ]);

        $this->assertSame('Hannes', $object->getPerson()->getName());
        $this->assertCount(2, $object->getPerson()->getChildren());
        $this->assertSame('Louis', $object->getPerson()->getChildren()[0]->getName());
        $this->assertEmpty($object->getPerson()->getChildren()[0]->getChildren());
        $this->assertSame('Karl', $object->getPerson()->getChildren()[1]->getName());
        $this->assertCount(1, $object->getPerson()->getChildren()[1]->getChildren());
        $this->assertSame('Yoshi', $object->getPerson()->getChildren()[1]->getChildren()[0]->getName());
        $this->assertEmpty($object->getPerson()->getChildren()[1]->getChildren()[0]->getChildren());
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('invalidCombinedReferenceObjectPropertyTypeDataProvider')]
    public function testInvalidProvidedRecursiveReferenceObjectPropertyValueThrowsAnException(
        string $reference1,
        string $reference2,
        mixed $propertyValue,
    ): void {
        $this->expectException(ValidationException::class);

        // TODO: all tests should throw an exception "invalid array item". Currently the messages may differ due to
        // TODO: PropertyProxy resolving
        $this->expectExceptionMessageMatches(
            $propertyValue instanceof stdClass
                ? '/Invalid class for .*/'
                : '/Invalid type for .*/',
        );

        $className = $this->generateClassFromFileTemplate('RecursiveObjectReference.json', [$reference1, $reference2]);

        new $className([
            'person' => [
                'name' => 'Hannes',
                'children' => [$propertyValue]
            ]
        ]);
    }

    public static function invalidCombinedReferenceObjectPropertyTypeDataProvider(): array
    {
        // the combination external reference - external reference must'nt be tested. If the internal person definition
        // from the RecursiveObjectReference.json maps to an external definition and the object reference maps to an
        // external definition the internal definition is never used and thus can be ignored
        return array_merge(
            self::combineDataProvider(
                self::recursiveInternalReferenceProvider(),
                self::invalidInternalReferenceObjectPropertyTypeDataProvider(),
            ),
            self::combineDataProvider(
                self::externalReferenceProvider(),
                self::invalidInternalReferenceObjectPropertyTypeDataProvider(),
            ),
            self::combineDataProvider(
                self::recursiveInternalReferenceProvider(),
                self::combineDataProvider(
                    static::recursiveExternalReferenceProvider(),
                    static::invalidObjectPropertyTypeDataProvider(),
                )
            ),
        );
    }

    public static function recursivePathRefSchemaProvider(): array
    {
        return [
            // definitions keyword (Draft-07): self-ref via path only, no $id anchor
            'definitions keyword' => ['RecursivePathDefinitionsRef.json'],
            // $defs keyword (Draft 2019-09): self-ref via path only, no $id anchor
            '$defs keyword' => ['RecursivePathDefsRef.json'],
        ];
    }

    /**
     * A definition that refers to itself by path (no $id anchor) must be generated correctly.
     * This covers both the definitions (Draft-07) and $defs (Draft 2019-09) container keywords.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('recursivePathRefSchemaProvider')]
    public function testRecursivePathRefGeneratesAndWorksCorrectly(string $schemaFile): void
    {
        $className = $this->generateClassFromFile($schemaFile);

        // No root provided — optional property is null
        $object = new $className([]);
        $this->assertNull($object->getRoot());

        // Flat usage: root present, no child
        $object = new $className(['root' => ['value' => 'hello']]);
        $this->assertSame('hello', $object->getRoot()->getValue());
        $this->assertNull($object->getRoot()->getChild());

        // Nested usage: one level of recursion
        $object = new $className([
            'root' => [
                'value'  => 'parent',
                'child'  => ['value' => 'child'],
            ],
        ]);
        $this->assertSame('parent', $object->getRoot()->getValue());
        $this->assertSame('child', $object->getRoot()->getChild()->getValue());
        $this->assertNull($object->getRoot()->getChild()->getChild());
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('recursivePathRefSchemaProvider')]
    public function testRecursivePathRefWithInvalidTypeThrowsException(string $schemaFile): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Invalid type for 'root': requires 'object', got 'integer'");

        $className = $this->generateClassFromFile($schemaFile);
        new $className(['root' => 42]);
    }

    // =========================================================================
    // $defs keyword parity (Draft 2019-09)
    // =========================================================================

    public static function defsObjectReferenceProvider(): array
    {
        return [
            // Internal path ref via $defs container
            '$defs internal path ref' => ['#/$defs/person'],
            // External $defs-only library file: no top-level type:object, so it becomes an
            // ExternalSchema; the path ref navigates into its $defs section
            '$defs external path ref (defs-only library)' => [
                '../ReferencePropertyTest_external/defsLibrary.json#/$defs/person',
            ],
        ];
    }

    /**
     * A property whose $ref targets a $defs entry (internal or external) must behave identically
     * to one targeting a definitions entry: null when not provided, correct values when provided,
     * and JsonPointer attributes reflecting /$defs/... path conventions.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('defsObjectReferenceProvider')]
    public function testDefsObjectRefPropertyBehavesCorrectly(string $reference): void
    {
        $className = $this->generateClassFromFileTemplate('DefsObjectReference.json', [$reference]);

        // Not provided — optional property is null
        $object = new $className([]);
        $this->assertNull($object->getPerson());

        // Valid: full object with all properties
        $object = new $className(['person' => ['name' => 'Alice', 'age' => 30]]);
        $this->assertSame('Alice', $object->getPerson()->getName());
        $this->assertSame(30, $object->getPerson()->getAge());
        $this->assertSame(['name' => 'Alice', 'age' => 30], $object->getPerson()->meta()->rawInput());

        // Ref site pointer is always /properties/person regardless of where the definition lives
        $this->assertPropertyHasJsonPointer($object, 'person', '/properties/person');
        // Class pointer reflects /$defs/... for both internal and external $defs refs
        $this->assertClassHasJsonPointer($object->getPerson(), '/$defs/person');
        $this->assertPropertyHasJsonPointer($object->getPerson(), 'name', '/$defs/person/properties/name');
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('defsObjectReferenceProvider')]
    public function testDefsObjectRefInvalidTypeThrowsException(string $reference): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Invalid type for 'person': requires 'object', got 'integer'");

        $className = $this->generateClassFromFileTemplate('DefsObjectReference.json', [$reference]);
        new $className(['person' => 42]);
    }

    public static function defsRecursiveExternalReferenceProvider(): array
    {
        return [
            // Direct-id recursion: $ref uses the $id anchor (#personDirect)
            '$defs external path ref to direct recursion' => [
                '../ReferencePropertyTest_external/defsRecursiveLibrary.json#/$defs/personDirect',
            ],
            '$defs external id ref to direct recursion' => [
                '../ReferencePropertyTest_external/defsRecursiveLibrary.json#personDirect',
            ],
            // Path recursion: $ref uses the /$defs/personPath path; $id anchor also present
            '$defs external path ref to path recursion' => [
                '../ReferencePropertyTest_external/defsRecursiveLibrary.json#/$defs/personPath',
            ],
            '$defs external id ref to path recursion' => [
                '../ReferencePropertyTest_external/defsRecursiveLibrary.json#personPath',
            ],
        ];
    }

    /**
     * Recursive definitions under $defs with $id anchors must behave identically to equivalent
     * recursive definitions under the definitions keyword.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('defsRecursiveExternalReferenceProvider')]
    public function testDefsExternalRecursiveRefWithIdAnchorBehavesCorrectly(string $reference): void
    {
        $className = $this->generateClassFromFileTemplate('RecursiveObjectReference.json', [$reference, $reference]);

        // No children provided
        $object = new $className(['person' => ['name' => 'Alice']]);
        $this->assertSame('Alice', $object->getPerson()->getName());
        $this->assertEmpty($object->getPerson()->getChildren());

        // One level of recursion
        $object = new $className([
            'person' => [
                'name' => 'Alice',
                'children' => [
                    ['name' => 'Bob', 'children' => []],
                    ['name' => 'Carol'],
                ],
            ],
        ]);
        $this->assertSame('Alice', $object->getPerson()->getName());
        $this->assertCount(2, $object->getPerson()->getChildren());
        $this->assertSame('Bob', $object->getPerson()->getChildren()[0]->getName());
        $this->assertSame('Carol', $object->getPerson()->getChildren()[1]->getName());
    }

    public static function defsBaseReferenceProvider(): array
    {
        return [
            // Path ref into $defs
            '$defs internal path ref' => ['#/$defs/person'],
            // Id ref: $id anchor inside $defs is registered the same way as one inside definitions
            '$defs internal id ref' => ['#person'],
        ];
    }

    /**
     * A root-level $ref targeting a $defs entry must merge the referenced object's properties
     * into the generated class, identical to a definitions-based base reference.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('defsBaseReferenceProvider')]
    public function testDefsBaseReferenceGeneratesCorrectly(string $reference): void
    {
        $className = $this->generateClassFromFileTemplate('DefsBaseReference.json', [$reference]);

        $object = new $className(['name' => 'Alice', 'age' => 30]);
        $this->assertSame('Alice', $object->getName());
        $this->assertSame(30, $object->getAge());
        $this->assertSame(['name' => 'Alice', 'age' => 30], $object->meta()->rawInput());
    }

    /**
     * A schema containing both definitions (Draft-07) and $defs (Draft 2019-09) must resolve
     * refs from each container independently. Properties from definitions carry /definitions/...
     * pointers; properties from $defs carry /$defs/... pointers.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testMixedDefsAndDefinitionsGeneratesCorrectly(): void
    {
        $className = $this->generateClassFromFile('MixedDefsAndDefinitions.json');

        $object = new $className([
            'contact' => ['name' => 'Alice'],
            'user'    => ['email' => 'alice@example.com'],
        ]);

        $this->assertSame('Alice', $object->getContact()->getName());
        $this->assertSame('alice@example.com', $object->getUser()->getEmail());

        // Ref site pointers reflect where each $ref appears in the root schema
        $this->assertPropertyHasJsonPointer($object, 'contact', '/properties/contact');
        $this->assertPropertyHasJsonPointer($object, 'user', '/properties/user');
        // Definition pointers reflect which container keyword was used
        $this->assertClassHasJsonPointer($object->getContact(), '/definitions/legacyPerson');
        $this->assertClassHasJsonPointer($object->getUser(), '/$defs/modernPerson');
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('nestedReferenceProvider')]
    public function testNestedExternalReference(string $id, string $reference): void
    {
        $className = $this->generateClassFromFileTemplate('NestedExternalReference.json', [$id, $reference]);

        $object = new $className([
            'family' => [
                'member' => [
                    [
                        'name' => 'Hannes',
                        'children' => [
                            ['name' => 'Louis'],
                        ],
                    ],
                    [
                        'name' => 'Anette',
                    ],
                ],
            ]
        ]);

        $this->assertCount(2, $object->getFamily()->getMember());
        $this->assertSame('Hannes', $object->getFamily()->getMember()[0]->getName());
        $this->assertCount(1, $object->getFamily()->getMember()[0]->getChildren());
        $this->assertSame('Louis', $object->getFamily()->getMember()[0]->getChildren()[0]->getName());
        $this->assertEmpty($object->getFamily()->getMember()[0]->getChildren()[0]->getChildren());
        $this->assertSame('Anette', $object->getFamily()->getMember()[1]->getName());
        $this->assertEmpty($object->getFamily()->getMember()[1]->getChildren());
    }

    public static function nestedReferenceProvider(): array
    {
        $baseURL = 'https://raw.githubusercontent.com/wol-soft/php-json-schema-model-generator/master/tests/Schema/';

        return [
            'local reference - relative' => [
                'NestedExternalReference.json',
                '../ReferencePropertyTest_external/library.json',
            ],
            'local reference - context absolute' => [
                'NestedExternalReference.json',
                '/ReferencePropertyTest_external/library.json',
            ],
            'network reference - full URL' => [
                'NestedExternalReference.json',
                $baseURL . 'ReferencePropertyTest_external/library.json',
            ],
            'network reference - relative path to full URL $id' => [
                $baseURL . 'ReferencePropertyTest/NestedExternalReference.json',
                '../ReferencePropertyTest_external/library.json',
            ],
            'network reference - absolute path to full URL $id' => [
                $baseURL . 'ReferencePropertyTest/NestedExternalReference.json',
                '/wol-soft/php-json-schema-model-generator/master/tests/Schema/'
                    . 'ReferencePropertyTest_external/library.json',
            ],
        ];
    }

    #[DataProvider('nonResolvableExternalReferenceProvider')]
    #[WithoutErrorHandler]
    public function testNonResolvableExternalReference(string $id, string $reference): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            sprintf(
                '/Unresolved Reference %s#\/definitions\/family in file .*\.json/',
                str_replace('/', '\/', $reference),
            ),
        );

        $this->generateClassFromFileTemplate('NestedExternalReference.json', [$id, $reference]);
    }

    public static function nonResolvableExternalReferenceProvider(): array
    {
        $baseURL = 'https://raw.githubusercontent.com/wol-soft/php-json-schema-model-generator/master/tests/Schema/';

        return [
            'local reference - relative' => [
                'NestedExternalReference.json',
                '../ReferencePropertyTest_external/nonexistent.json',
            ],
            'local reference - context absolute' => [
                'NestedExternalReference.json',
                '/ReferencePropertyTest_external/nonexistent.json',
            ],
            'network reference - full URL' => [
                'NestedExternalReference.json',
                $baseURL . 'ReferencePropertyTest_external/nonexistent.json',
            ],
            'network reference - relative path to full URL $id' => [
                $baseURL . 'ReferencePropertyTest/NestedExternalReference.json',
                '../ReferencePropertyTest_external/nonexistent.json',
            ],
            'network reference - absolute path to full URL $id' => [
                $baseURL . 'ReferencePropertyTest/NestedExternalReference.json',
                '/wol-soft/php-json-schema-model-generator/master/tests/Schema/'
                    . 'ReferencePropertyTest_external/nonexistent.json',
            ],
        ];
    }

    /**
     * An absolute external $ref written inside a $id-scoped subschema (here: definitions.person)
     * resolves against that scope's own $id, not the document's top-level $id (there is none in
     * this schema) - proving SchemaDefinitionDictionary::parseExternalFile() picks up
     * JsonSchema::getBaseId() (the nearest enclosing $id) rather than always the document root's.
     * An absolute-style ref is used deliberately (mirroring
     * testNestedExternalReference()'s "absolute path to full URL $id" case): it can never
     * coincidentally resolve via the local-file fallback the way a relative ref could, since
     * getLocalRefPath() would need a matching ancestor directory literally named "wol-soft" -
     * this makes success possible only via the network URL built from the correct $id.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testNestedIdScopedExternalReferenceIsResolvedAgainstItsOwnId(): void
    {
        $baseURL = 'https://raw.githubusercontent.com/wol-soft/php-json-schema-model-generator/master/tests/Schema/';

        $className = $this->generateClassFromFileTemplate(
            'NestedIdScopedExternalReference.json',
            [$baseURL . 'ReferencePropertyTest/NestedExternalReference.json'],
        );

        $object = new $className(['person' => ['colleague' => ['name' => 'Hannes', 'age' => 42]]]);

        $this->assertSame('Hannes', $object->getPerson()->getColleague()->getName());
        $this->assertSame(42, $object->getPerson()->getColleague()->getAge());
    }

    /**
     * The same relative external $ref written in two different $id scopes of one document names two
     * different files: the documentScoped property resolves it against the document (a string
     * target), the target property of the idScoped definition against the $id of its definition (an
     * integer target). Caching the resolved file by the raw $ref string alone was rejected: the
     * reference resolved first decided the file for both, so the idScoped target rejected an int.
     * The $id is a file://localhost URL, which resolves like a network $id without leaving the
     * machine; its directory is chosen so the relative $ref leads to the nested copy of the target.
     */
    public function testSameRelativeReferenceInDifferentIdScopesResolvesAgainstEachScope(): void
    {
        $idScopeDirectory = dirname(TEST_BASE_DIR) . '/ReferencePropertyTest_external/idScope/scope';

        $className = $this->generateClassFromFileTemplate(
            'SameRelativeReferenceInDifferentIdScopes.json',
            [$this->getLocalFileUrl("$idScopeDirectory/anchor.json")],
        );

        $object = new $className([
            'documentScoped' => ['value' => 'text'],
            'idScoped' => ['target' => ['value' => 42]],
        ]);

        $this->assertSame('text', $object->getDocumentScoped()->getValue());
        $this->assertSame(42, $object->getIdScoped()->getTarget()->getValue());
    }

    /**
     * The same relative external $ref next to the same object keywords in two $id scopes names two different files (see
     * testSameRelativeReferenceInDifferentIdScopesResolvesAgainstEachScope()). Identical keywords next to the same
     * reference share one class otherwise: sharing it by the JSON only was rejected, the integer target of the $id
     * scope would be validated against the string target of the document.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testSameRelativeReferenceWithSiblingsInDifferentIdScopesGetsClassesOfItsOwn(): void
    {
        $idScopeDirectory = dirname(TEST_BASE_DIR) . '/ReferencePropertyTest_external/idScope/scope';

        $className = $this->generateClassFromFileTemplate(
            'SameRelativeReferenceWithSiblingsInDifferentIdScopes.json',
            [$this->getLocalFileUrl("$idScopeDirectory/anchor.json")],
            originalClassNames: true,
        );

        $object = new $className([
            'target' => ['value' => 'text', 'note' => 'first'],
            'idScoped' => ['target' => ['value' => 42, 'note' => 'second']],
        ]);

        $this->assertSame('text', $object->getTarget()->getValue());
        $this->assertSame('first', $object->getTarget()->getNote());
        $this->assertSame(42, $object->getIdScoped()->getTarget()->getValue());
        $this->assertSame('second', $object->getIdScoped()->getTarget()->getNote());
    }

    /**
     * The items of a definition reference a file which is nothing but a reference to this definition. The class of the
     * file took over the definition while it was still being built: the class had no properties and accepted every
     * object.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testRecursionOverAFileReferencingTheDefinitionTakesOverTheWholeDefinition(
        GeneratorConfiguration $configuration,
    ): void {
        $this->generateDirectory(
            'RecursionOverAReferencingFile',
            $configuration->setNamespacePrefix('RecursionOverAReferencingFile' . uniqid()),
        );

        $catalogClassName = "\\{$this->lastGeneratedNamespacePrefix}\\Catalog";
        $nodeClassName = "\\{$this->lastGeneratedNamespacePrefix}\\Node";

        $node = new $nodeClassName(['children' => [['name' => 'child']], 'name' => 'node']);
        $this->assertSame('node', $node->getName());
        $this->assertSame('child', $node->getChildren()[0]->getName());

        $this->assertInstantiationFailsWithMessage(
            $nodeClassName,
            ['name' => 1],
            $this->getExpectedExceptionClass($configuration, InvalidTypeException::class),
            "Invalid type for 'name': requires 'string', got 'integer'",
        );
        $this->assertInstantiationFailsWithMessage(
            $nodeClassName,
            ['other' => 1],
            $this->getExpectedExceptionClass($configuration, AdditionalPropertiesException::class),
            "Provided JSON for '%class%' contains not allowed additional properties ['other']",
        );
        $this->assertInstantiationFailsWithMessage(
            $catalogClassName,
            ['root' => ['children' => [['name' => 1]]]],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'root':
              - Invalid items in array 'children':
                  - invalid item #0
                    * Invalid type for 'name': requires 'string', got 'integer'
            MSG,
        );
    }

    public function testInvalidBaseReferenceThrowsAnException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('A referenced schema on base level must provide an object definition');

        $this->generateClassFromFile('InvalidBaseReference.json');
    }

    /**
     * '' and '#' both resolve to the schema's own document root (RFC 3986 §5.2.2's empty
     * path/fragment case). Referencing it at the base level would merge the schema with itself,
     * which has no fixed point - PropertyProxy::getNestedSchema() would need to fully resolve the
     * schema in order to build the schema. Unlike the same forms at a nested property position
     * (see testPropertyReferencingDocumentRootIsValid()), there is no containment boundary here
     * to give instance data a way to terminate, so this is rejected outright.
     */
    #[DataProvider('baseReferenceSelfReferenceProvider')]
    public function testBaseReferenceSelfReferenceThrowsAnException(string $reference): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^A referenced schema on base level must not reference itself for property '.+' in file .+\.json$/",
        );

        $this->generateClassFromFileTemplate('BaseReference.json', [$reference]);
    }

    public static function baseReferenceSelfReferenceProvider(): array
    {
        return [
            'Empty string reference' => [''],
            'Root fragment reference' => ['#'],
        ];
    }

    /**
     * When a $ref points at an external file that isn't valid JSON, PropertyFactory wraps the
     * underlying SchemaException into a generic "Unresolved Reference" message - but the
     * structured accessors must still expose the referenced file's own line/column, falling back
     * through the wrapped exception rather than reporting the referencing file's location.
     */
    public function testExternalReferenceToMalformedJsonReportsTheReferencedFilesOwnLocation(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^Unresolved Reference \.\.\/ReferencePropertyTest_external\/malformed\.json in file (.*)\.json$/',
        );

        try {
            $this->generateClassFromFileTemplate(
                'ObjectReference.json',
                ['../ReferencePropertyTest_external/malformed.json'],
            );
        } catch (SchemaException $exception) {
            $this->assertStringEndsWith('malformed.json', $exception->getSchemaFile());
            $this->assertSame(7, $exception->getSourceLine());
            $this->assertSame(3, $exception->getSourceColumn());

            throw $exception;
        }
    }

    /**
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[DataProvider('validBaseReferenceObjectInputProvider')]
    public function testValidBaseReference(
        string $reference,
        ?array $input,
    ): void {
        $className = $this->generateClassFromFileTemplate('BaseReference.json', [$reference]);

        $object = new $className($input);

        $this->assertSame($input['name'] ?? null, ($object->getName()));
        $this->assertSame($input['age'] ?? null, ($object->getAge()));
        $this->assertSame($input, ($object->meta()->rawInput()));
    }

    public static function validBaseReferenceObjectInputProvider(): array
    {
        return self::combineDataProvider(
            array_merge(self::internalReferenceProvider(), self::externalReferenceProvider()),
            [
                'Empty object' => [[]],
                'Object with one property' => [['name' => 'Hannes']],
                'Object with nulled property' => [['name' => 'Hannes', 'age' => null]],
                'Object with additional property' => [['name' => 'Hannes', 'age' => 42, 'stringProperty' => 'Hello']],
            ],
        );
    }

    /**
     * A base-level $ref (the entire top-level schema is `{"$ref": "..."}`) must transfer not only
     * the referenced object's properties but also its base validators - the validators attached to
     * the object itself rather than to one of its properties (additionalProperties, minProperties,
     * maxProperties). Before RefResolver::resolveBaseReference() copied getBaseValidators()
     * onto the referencing schema, all three were silently dropped: additional properties were
     * accepted, and neither properties count boundary was enforced.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testBaseLevelReferenceTransfersObjectBaseValidators(): void
    {
        $className = $this->generateClassFromFile('BaseReferenceObjectValidators.json');

        // Accepted: exactly one known property satisfies minProperties = maxProperties = 1
        $object = new $className(['name' => 'Hannes']);
        $this->assertSame('Hannes', $object->getName());

        // Rejected: additionalProperties = false must still reject a property unknown to the
        // referenced definition, even though the property arrived via a base-level $ref.
        // These base validators carry the referenced Person class's own generated (uniqid-suffixed)
        // class name as their "property name" placeholder rather than the referencing class's name -
        // the validator instance is transferred as-is, not rebuilt for the new context - so the
        // quoted identifier is matched by pattern instead of asserted verbatim.
        try {
            new $className(['extra' => 1]);
            $this->fail('Expected AdditionalPropertiesException');
        } catch (ValidationException $exception) {
            $this->assertMatchesRegularExpression(
                "/^Provided JSON for '.+' contains not allowed additional properties \['extra'\]\$/",
                $exception->getMessage(),
            );
        }

        // Rejected: minProperties = 1 must still reject an empty object
        try {
            new $className([]);
            $this->fail('Expected MinPropertiesException');
        } catch (ValidationException $exception) {
            $this->assertMatchesRegularExpression(
                "/^Provided object for '.+' must not contain less than 1 properties\$/",
                $exception->getMessage(),
            );
        }

        // Rejected: maxProperties = 1 must still reject two known properties provided together
        try {
            new $className(['name' => 'Hannes', 'age' => 30]);
            $this->fail('Expected MaxPropertiesException');
        } catch (ValidationException $exception) {
            $this->assertMatchesRegularExpression(
                "/^Provided object for '.+' must not contain more than 1 properties\$/",
                $exception->getMessage(),
            );
        }
    }

    /**
     * A base-level $ref to a target schema which is itself a root-level composition (`allOf`) must
     * enforce that composition at construction time. Before RefResolver::resolveBaseReference()
     * copied getBaseValidators() onto the referencing schema, the allOf branch's own base validator
     * never ran for the referencing class: the class still constructed successfully, and the
     * missing required property only surfaced later as a PHP TypeError from the typed getter.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testBaseLevelReferenceToRootCompositionEnforcesCompositionAtConstruction(): void
    {
        $className = $this->generateClassFromFile('BaseReferenceRootComposition.json');

        // Accepted: the allOf branch's required property is provided
        $object = new $className(['name' => 'Hannes']);
        $this->assertSame('Hannes', $object->getName());

        // Rejected: the allOf branch requires 'name'; construction must fail immediately instead of
        // succeeding and only failing later when the typed getName() getter is called. The
        // transferred composition validator reports the referenced definition's own generated class
        // name, which carries a per-run suffix, so only that identifier is matched by pattern.
        try {
            new $className([]);
            $this->fail('Expected AllOfException');
        } catch (AllOfException $exception) {
            $this->assertMatchesRegularExpression(
                <<<'REGEX'
                /^Invalid value for '\w+_Composed\w*' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    \* Missing required value for 'name'$/
                REGEX,
                $exception->getMessage(),
            );
        }
    }

    /**
     * Two schema files whose ROOT compositions require each other can't be generated.
     *
     * SchemaProcessor::checkObjectRepresentability() classifies the root before any property is
     * processed, and that classification peeks through `$ref` chains - for a cross-file reference
     * the peek runs the real SchemaDefinitionDictionary::parseExternalFile(), which processes the
     * target eagerly. The peek therefore re-enters the SchemaProcessor, which
     * ObjectShapeResolver's own $visitedReferences cycle guard cannot see: it is local to one
     * classify() call. Only the file-path registration performed before the check stops the
     * mutual references from recursing until the stack is exhausted, the rejection of the cycle
     * relies on the same registration.
     *
     * Neither file declares any property, so the pair is deliberately degenerate: each file is
     * nothing but the other one. Although an allOf of objects is flattened into one class per file
     * and the pair would construct, the schema requires itself for the very same value and is
     * rejected like every other composition which leads back to its own schema without descending
     * into the value.
     *
     * The file which is processed first processes the other file eagerly, the cycle is reported for the
     * second file: the property is named after the class of the reporting file, the cycle starts and ends at
     * that file.
     *
     * @throws FileSystemException
     * @throws RenderException
     */
    public function testMutuallyReferencingRootCompositionsAreRejected(): void
    {
        $namespace = 'MutuallyReferencingRootCompositions';

        try {
            $this->generateDirectory('MutuallyReferencingRootCompositions', $this->directoryConfig($namespace));
        } catch (SchemaException $exception) {
            $this->assertMatchesRegularExpression(
                // the separator of the directories is a backslash on Windows
                "~^Composition of property '(?<reporting>[AB])' in file .+[\\\\/](?P=reporting)\\.json references "
                    . "itself without descending into the value: '\\#' -> '.+[\\\\/](?!(?P=reporting))[AB]\\.json\\#' "
                    . "-> '\\#' "
                    . "at line \\d+, column \\d+$~",
                $exception->getMessage(),
            );

            return;
        }

        $this->fail('Expected a SchemaException for the allOf compositions which require each other');
    }

    /**
     * The `anyOf`/`oneOf` analogue of the `allOf` case above can't be generated. `allOf` branches
     * referencing each other get flattened into one class per file at generation time (`RefResolver`'s
     * `hasComposedPropertyValidator()` + `SchemaProcessor::transferComposedPropertiesToSchema()` merge a
     * referenced allOf's properties/validators directly into the referencing schema, since allOf requires
     * every branch simultaneously). `anyOf`/`oneOf` can't use the same trick: only one branch must hold, so
     * each branch stays an independently instantiable class, and testing a mutually-referencing branch means
     * actually constructing the referenced class. Constructing `A` would try the second `anyOf` branch (a
     * full `B`), which tries *its* second branch (a full `A`), forever - the compositions require each other
     * for the very same value, there is no base case. The generator rejects the cycle instead of generating a
     * model which overflows the stack on construction.
     *
     * The file which is processed first processes the other file eagerly, the cycle is reported for the
     * second file: the property is named after the class of the reporting file, the cycle starts and ends at
     * that file.
     */
    public function testMutuallyReferencingAnyOfRootCompositionsAreRejected(): void
    {
        $namespace = 'MutuallyReferencingAnyOfRootCompositions';

        try {
            $this->generateDirectory('MutuallyReferencingAnyOfRootCompositions', $this->directoryConfig($namespace));
        } catch (SchemaException $exception) {
            $this->assertMatchesRegularExpression(
                // the separator of the directories is a backslash on Windows
                "~^Composition of property '(?<reporting>[AB])' in file .+[\\\\/](?P=reporting)\\.json references "
                    . "itself without descending into the value: '\\#' -> '.+[\\\\/](?!(?P=reporting))[AB]\\.json\\#' "
                    . "-> '\\#' "
                    . "at line \\d+, column \\d+$~",
                $exception->getMessage(),
            );

            return;
        }

        $this->fail('Expected a SchemaException for the anyOf compositions which require each other');
    }

    /**
     * A recursive cross-file schema pair - A's root is an `allOf` of a `$ref` to B, and B has a
     * property referencing A back - must produce exactly one class per file.
     *
     * The reference from B back to A is resolved while A's own representability check is still
     * running (that check's `$ref` peek is what triggers B's eager processing in the first place),
     * so A must already be registered in processedFileSchemas by then. Otherwise
     * parseExternalFile()'s dedup short-circuit misses and A is processed a second time,
     * failing with "File A.php already exists. Make sure object IDs are unique."
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testMutuallyRecursiveCrossFileSchemasProduceOneClassPerFile(): void
    {
        $namespace = 'MutuallyRecursiveCrossFileSchemas';
        $this->generateDirectory('MutuallyRecursiveCrossFileSchemas', $this->directoryConfig($namespace));

        $namespacePrefix = $this->lastGeneratedNamespacePrefix;
        $aClass = "\\{$namespacePrefix}\\A";

        // A's root $ref transfers B's properties onto A, so A exposes both of them directly.
        $object = new $aClass([
            'name' => 'Hannes',
            'parent' => ['name' => 'Dieter'],
        ]);

        $this->assertSame('Hannes', $object->getName());

        // Both files plus the single nested class the recursive property resolves to - three
        // classes, not a second copy of A.
        $this->assertCount(3, $this->getGeneratedFiles());

        // The class which closes the cycle takes over the properties of B as well, on every level
        $object = new $aClass(['parent' => ['name' => 'Dieter', 'parent' => ['name' => 'Anna']]]);
        $this->assertSame('Dieter', $object->getParent()->getName());
        $this->assertSame('Anna', $object->getParent()->getParent()->getName());

        $this->assertInstantiationFailsWithMessage(
            $aClass,
            ['parent' => ['parent' => ['name' => 1]]],
            AllOfException::class,
            <<<'MSG'
            Invalid value for '%class%' declined by composition constraint
              Requires to match all composition elements but matched 0 elements
              - Composition element #1: Failed
                * Invalid nested object for property 'parent':
                  - Invalid value for '%class%' declined by composition constraint
                      Requires to match all composition elements but matched 0 elements
                      - Composition element #1: Failed
                        * Invalid nested object for property 'parent':
                          - Invalid value for '%class%' declined by composition constraint
                              Requires to match all composition elements but matched 0 elements
                              - Composition element #1: Failed
                                * Invalid type for 'name': requires 'string', got 'integer'
            MSG,
        );
    }

    // -------------------------------------------------------------------------
    // T1: Two schemas in the same base dir both use an out-of-base-dir fragment
    //     ref pointing to the same file. The second schema must reuse the
    //     ExternalSchema from the global processedFileSchemas dedup without
    //     re-parsing the file or producing a duplicate class.
    // -------------------------------------------------------------------------

    public function testOutOfBaseDirFragmentRefReusedAcrossMultipleReferrers(): void
    {
        $namespace = 'T1OutOfBaseDirRef';
        $this->generateDirectory('OutOfBaseDirFragmentRefMultipleReferrers', $this->directoryConfig($namespace));

        $namespacePrefix = $this->lastGeneratedNamespacePrefix;
        $schemaAClass = "\\{$namespacePrefix}\\SchemaA";
        $schemaBClass = "\\{$namespacePrefix}\\SchemaB";

        $objectA = new $schemaAClass(['person' => ['name' => 'Alice', 'age' => 30]]);
        $objectB = new $schemaBClass(['person' => ['name' => 'Bob', 'age' => 25]]);

        $this->assertSame('Alice', $objectA->getPerson()->getName());
        $this->assertSame('Bob', $objectB->getPerson()->getName());

        // Both schemas resolve the same ref; the person objects must share one class
        $this->assertSame(
            $objectA->getPerson()::class,
            $objectB->getPerson()::class,
            'Both schemas must resolve the out-of-base-dir ref to the same class',
        );
    }

    // -------------------------------------------------------------------------
    // T2: Two schemas in the same base dir both reference the same in-base-dir
    //     file. The second schema's $ref must reuse the already-registered
    //     canonical class via processedFileSchemas.
    // -------------------------------------------------------------------------

    public function testMultipleReferrersToSharedInBaseDirFileProduceSingleClass(): void
    {
        $namespace = 'T2SharedInBaseDirRef';
        $this->generateDirectory('MultipleReferrersSharedInBaseDirFile', $this->directoryConfig($namespace));

        $namespacePrefix = $this->lastGeneratedNamespacePrefix;
        $schemaAClass = "\\{$namespacePrefix}\\SchemaA";
        $schemaBClass = "\\{$namespacePrefix}\\SchemaB";
        $personClass  = "\\{$namespacePrefix}\\Person";

        $objectA = new $schemaAClass(['person' => ['name' => 'Alice']]);
        $objectB = new $schemaBClass(['person' => ['name' => 'Bob']]);

        $this->assertInstanceOf($personClass, $objectA->getPerson());
        $this->assertInstanceOf($personClass, $objectB->getPerson());

        $this->assertSame(
            $objectA->getPerson()::class,
            $objectB->getPerson()::class,
            'Both schemas must share the same canonical Person class',
        );
    }

    // -------------------------------------------------------------------------
    // T3: A file has both a top-level type:object definition and a definitions
    //     section. One schema refs the file top-level, another refs a fragment.
    //     Both must resolve to correct classes.
    // -------------------------------------------------------------------------

    public function testTopLevelAndFragmentRefToBothWorkCorrectly(): void
    {
        $namespace = 'T3TopLevelAndFragment';
        $this->generateDirectory('TopLevelAndFragmentRef', $this->directoryConfig($namespace));

        $namespacePrefix = $this->lastGeneratedNamespacePrefix;
        $employeeClass = "\\{$namespacePrefix}\\Employee";
        $personClass   = "\\{$namespacePrefix}\\PersonWithHistory";

        $employee = new $employeeClass([
            'profile' => ['name' => 'Alice', 'age' => 30],
            'home'    => ['street' => '123 Main St', 'city' => 'Springfield'],
        ]);

        // Top-level ref resolves to canonical PersonWithHistory class
        $this->assertInstanceOf($personClass, $employee->getProfile());
        $this->assertSame('Alice', $employee->getProfile()->getName());

        // Fragment ref resolves to the definitions/address inline schema
        $this->assertNotNull($employee->getHome());
        $this->assertSame('123 Main St', $employee->getHome()->getStreet());
    }

    // -------------------------------------------------------------------------
    // T5: BasereferenceProcessor with an in-base-dir external file. A schema
    //     with a root-level $ref to another in-base-dir file must merge the
    //     referenced schema's properties into itself.
    // -------------------------------------------------------------------------

    public function testBaseRefToInBaseDirFileMergesProperties(): void
    {
        $namespace = 'T5BaseDirBaseRef';
        $this->generateDirectory('BaseDirBaseRef', $this->directoryConfig($namespace));

        $locationClass = "\\{$this->lastGeneratedNamespacePrefix}\\Location";

        $location = new $locationClass(['street' => '42 Elm St', 'city' => 'Shelbyville']);

        // Properties from Address.json must be merged directly into Location
        $this->assertSame('42 Elm St', $location->getStreet());
        $this->assertSame('Shelbyville', $location->getCity());
    }

    public function testBaseRefToInBaseDirFileEnforcesRequiredProperty(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Missing required value for 'street'");

        $namespace = 'T5BaseDirBaseRefRequired';
        $this->generateDirectory('BaseDirBaseRef', $this->directoryConfig($namespace));

        $locationClass = "\\{$this->lastGeneratedNamespacePrefix}\\Location";
        new $locationClass(['city' => 'Shelbyville']);
    }

    // -------------------------------------------------------------------------
    // T6: $ref inside allOf/anyOf/oneOf pointing to an in-base-dir external
    //     file. The referenced file must resolve to the canonical class.
    // -------------------------------------------------------------------------

    public function testAllOfRefToInBaseDirFile(): void
    {
        $namespace = 'T6AllOfRef';
        $this->generateDirectory('CompositionInBaseDirRef', $this->directoryConfig($namespace));

        $allOfClass = "\\{$this->lastGeneratedNamespacePrefix}\\AllOfRef";
        $object = new $allOfClass(['label' => 'urgent']);

        // allOf with $ref Tag.json: label property must be merged in and required
        $this->assertSame('urgent', $object->getLabel());
    }

    public function testAllOfRefToInBaseDirFileEnforcesTagValidation(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageMatches('/declined by composition constraint/');

        $namespace = 'T6AllOfRefValidation';
        $this->generateDirectory('CompositionInBaseDirRef', $this->directoryConfig($namespace));

        $allOfClass = "\\{$this->lastGeneratedNamespacePrefix}\\AllOfRef";
        new $allOfClass([]);
    }

    public function testAnyOfRefToInBaseDirFileAcceptsTagInstance(): void
    {
        $namespace = 'T6AnyOfRef';
        $this->generateDirectory('CompositionInBaseDirRef', $this->directoryConfig($namespace));

        $namespacePrefix = $this->lastGeneratedNamespacePrefix;
        $anyOfClass = "\\{$namespacePrefix}\\AnyOfRef";
        $tagClass   = "\\{$namespacePrefix}\\Tag";

        $object = new $anyOfClass(['tag' => ['label' => 'feature']]);

        $this->assertInstanceOf($tagClass, $object->getTag());
        $this->assertSame('feature', $object->getTag()->getLabel());
    }

    public function testOneOfRefToInBaseDirFileAcceptsTagInstance(): void
    {
        $namespace = 'T6OneOfRef';
        $this->generateDirectory('CompositionInBaseDirRef', $this->directoryConfig($namespace));

        $namespacePrefix = $this->lastGeneratedNamespacePrefix;
        $oneOfClass = "\\{$namespacePrefix}\\OneOfRef";
        $tagClass   = "\\{$namespacePrefix}\\Tag";

        $object = new $oneOfClass(['tag' => ['label' => 'bugfix']]);

        $this->assertInstanceOf($tagClass, $object->getTag());
        $this->assertSame('bugfix', $object->getTag()->getLabel());
    }

    private function directoryConfig(string $namespace): GeneratorConfiguration
    {
        return (new GeneratorConfiguration())
            ->setNamespacePrefix($namespace)
            ->setCollectErrors(false);
    }

    public function testMultiplePropertiesWithIdenticalReference(): void
    {
        $className = $this->generateClassFromFile('multiplePropertiesIdenticalReference.json');

        $object = new $className([
            'personA' => ['name' => 'Hannes'],
            'personB' => ['name' => 'Susi']],);

        $this->assertTrue(is_callable([$object, 'getPersonA']));
        $this->assertTrue(is_callable([$object, 'getPersonB']));

        // test if the properties are typed correctly
        $returnTypePersonA = $this->getReturnType($object, 'getPersonA');
        $returnTypePersonB = $this->getReturnType($object, 'getPersonB');
        $this->assertSame($returnTypePersonA->getName(), $returnTypePersonB->getName());
        // as the property is optional they may contain an initial null value
        $this->assertTrue($returnTypePersonA->allowsNull());
        $this->assertTrue($returnTypePersonB->allowsNull());

        $this->assertSame('Hannes', $object->getPersonA()->getName());
        $this->assertSame('Susi', $object->getPersonB()->getName());

        // Each property sharing the same $ref definition must have its own reference site pointer.
        // The proxy mechanism must not leak one property's pointer into the other.
        $this->assertPropertyHasJsonPointer($object, 'personA', '/properties/personA');
        $this->assertPropertyHasJsonPointer($object, 'personB', '/properties/personB');
    }

    #[DataProvider('invalidValuesForMultiplePropertiesWithIdenticalReferenceDataProvider')]
    public function testInvalidValuesForMultiplePropertiesWithIdenticalReferenceThrowsAnException(
        array $input,
        string $exceptionMessage,
    ): void {
        $this->expectException(ErrorRegistryException::class);
        $this->expectExceptionMessage($exceptionMessage);

        $className = $this->generateClassFromFile(
            'multiplePropertiesIdenticalReference.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        new $className($input);
    }

    public static function invalidValuesForMultiplePropertiesWithIdenticalReferenceDataProvider(): array
    {
        return [
            "Invalid value for 'personA'" => [
                ['personA' => 10],
                "Invalid type for 'personA': requires 'object', got 'integer'",
            ],
            "Invalid value for 'both persons'" => [
                ['personA' => 10, 'personB' => false],
                <<<ERROR
                Invalid type for 'personA': requires 'object', got 'integer'
                Invalid type for 'personB': requires 'object', got 'boolean'
                ERROR,
            ],
            'Invalid names for personB' => [
                ['personA' => ['name' => 'A'], 'personB' => ['name' => 10]],
                <<<ERROR
                Invalid nested object for property 'personA':
                  - Value for 'name' must not be shorter than 3
                Invalid nested object for property 'personB':
                  - Invalid type for 'name': requires 'string', got 'integer'
                ERROR,
            ],
            'Combined top level validation error and nested error' => [
                ['personA' => ['name' => 'A'], 'personB' => 10],
                <<<ERROR
                Invalid nested object for property 'personA':
                  - Value for 'name' must not be shorter than 3
                Invalid type for 'personB': requires 'object', got 'integer'
                ERROR,
            ],
        ];
    }

    /**
     * When two properties share a $ref to the same definition, the second property is resolved
     * as a PropertyProxy. The SchemaName attribute must reflect the proxy's own property name,
     * not the name from the underlying shared definition (which belongs to the first property).
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testProxiedPropertyHasOwnSchemaNameAttribute(): void
    {
        $configuration = (new GeneratorConfiguration())
            ->setEnabledAttributes(PhpAttribute::SCHEMA_NAME);

        $className = $this->generateClassFromFile('multiplePropertiesIdenticalReference.json', $configuration);
        $rc = new ReflectionClass($className);

        foreach (['personA', 'personB'] as $propertyName) {
            $attributes = $rc->getProperty($propertyName)->getAttributes(SchemaName::class);
            $this->assertCount(1, $attributes, "Expected one SchemaName attribute on $propertyName");
            $this->assertSame(
                $propertyName,
                $attributes[0]->getArguments()[0],
                "SchemaName for $propertyName should be '$propertyName'",
            );
        }
    }

    /**
     * When a property uses $ref to point to a definition that carries $comment and examples
     * annotations, the PropertyProxy delegates getComment() and getExamples() to the
     * underlying property. The template calls both methods on every rendered property, so
     * generation successfully produces a class and the proxy delegation is exercised.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testRefPropertyWithCommentAndExamplesAnnotationsGeneratesSuccessfully(): void
    {
        $className = $this->generateClassFromFile('AnnotatedDefinitionRef.json');

        $object = new $className([]);
        $this->assertNull($object->getLabel());

        $object = new $className(['label' => 'hello']);
        $this->assertSame('hello', $object->getLabel());
    }

    /**
     * When the root schema carries an $id and a property uses $ref to that $id, the
     * resolved definition's pointer is '' (the document root). The property's JsonPointer
     * must still be the reference site pointer, not the empty string.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testRootIdRefPropertyJsonPointerIsReferencePointer(): void
    {
        $className = $this->generateClassFromFile('RootIdSelfRef.json');

        $object = new $className([]);
        $this->assertPropertyHasJsonPointer($object, 'label', '/properties/label');
        $this->assertPropertyHasJsonPointer($object, 'child', '/properties/child');
    }

    // Draft 2019-09+: $ref and sibling keywords apply simultaneously (conjunction).

    /**
     * Draft 2019-09+: both ref properties and sibling properties appear on the generated class;
     * pointers reflect the authored schema locations without a synthetic /allOf/ segment.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testRefWithSiblingsBothApplyForDraft201909(): void
    {
        $className = $this->generateClassFromFile('RefWithSiblings.json');

        $object = new $className(['name' => 'Alice', 'street' => 'Main St']);

        // Both ref properties (street, city) and sibling properties (name, zip) are present.
        $this->assertSame('Alice', $object->getName());
        $this->assertSame('Main St', $object->getStreet());
        $this->assertNull($object->getZip());
        $this->assertNull($object->getCity());

        // Sibling properties point to where they appear in the authored schema.
        $this->assertPropertyHasJsonPointer($object, 'name', '/properties/name');
        $this->assertPropertyHasJsonPointer($object, 'zip', '/properties/zip');

        // Ref properties point into the referenced definition, not into a synthetic /allOf.
        $this->assertPropertyHasJsonPointer($object, 'street', '/definitions/address/properties/street');
        $this->assertPropertyHasJsonPointer($object, 'city', '/definitions/address/properties/city');
    }

    /**
     * Draft 2019-09+: missing required fields (from either the ref or the sibling) trigger a
     * validation error.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('invalidRefWithSiblingsDataProvider')]
    public function testRefWithSiblingsMissingRequiredThrowsForDraft201909(array $data): void
    {
        $className = $this->generateClassFromFile(
            'RefWithSiblings.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        $this->expectException(ErrorRegistryException::class);

        new $className($data);
    }

    public static function invalidRefWithSiblingsDataProvider(): array
    {
        return [
            // Sibling-required field missing
            'missing sibling-required name' => [['street' => 'Main St']],
            // Ref-required field missing
            'missing ref-required street'   => [['name' => 'Alice']],
            // Both required fields missing
            'missing both required'         => [[]],
            // Sibling property with wrong type
            'invalid zip type'              => [['name' => 'Alice', 'street' => 'Main St', 'zip' => 'ABC']],
            // Ref property with wrong type
            'invalid city type'             => [['name' => 'Alice', 'street' => 'Main St', 'city' => 42]],
        ];
    }

    /**
     * Draft 07: $ref siblings are silently ignored — only the referenced schema's properties
     * appear on the generated class and only the ref's required constraint is enforced.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testRefWithSiblingsSilentlyDroppedForDraft07(): void
    {
        // Section 1: sibling properties (name, zip) and sibling-required (name) are absent.
        $className = $this->generateClassFromFile('RefWithSiblings.json');

        $object = new $className(['street' => 'Main St']);

        $this->assertSame('Main St', $object->getStreet());
        $this->assertNull($object->getCity());
        $this->assertFalse(method_exists($object, 'getName'));
        $this->assertFalse(method_exists($object, 'getZip'));

        // Section 2: with error collection — sibling-required (name) is dropped, but
        // ref-required (street) is still enforced.
        $className = $this->generateClassFromFile(
            'RefWithSiblings.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        // name is a sibling-required field, so providing no name is valid under Draft 07.
        $object = new $className(['street' => 'Main St']);
        $this->assertSame('Main St', $object->getStreet());

        // Ref-required constraint on street still fires.
        $this->expectException(ErrorRegistryException::class);
        new $className([]);
    }

    // Draft 2019-09+: $ref with scalar/array sibling constraints.

    /**
     * Draft 2019-09+: a sibling minLength alongside a string $ref is enforced. The property
     * accepts any string when the constraint is met and rejects strings that are too short.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testRefWithPropertyLevelScalarSiblingsApplyForDraft201909(): void
    {
        $className = $this->generateClassFromFile(
            'RefWithPropertyLevelScalarSiblings.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        // Happy path: name is absent (optional) or at least 3 characters long.
        $object = new $className([]);
        $this->assertNull($object->getName());

        $object = new $className(['name' => 'Alice']);
        $this->assertSame('Alice', $object->getName());

        // Violation: name is present but shorter than minLength: 3.
        $this->expectException(ErrorRegistryException::class);
        $this->expectExceptionMessage("Value for 'name' must not be shorter than 3");
        new $className(['name' => 'Jo']);
    }

    /**
     * Draft 07: a sibling minLength alongside a string $ref is silently ignored. Short strings
     * that would violate the sibling constraint are accepted.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testRefWithPropertyLevelScalarSiblingsIgnoredForDraft07(): void
    {
        $className = $this->generateClassFromFile('RefWithPropertyLevelScalarSiblings.json');

        // The sibling minLength is not applied under Draft 07, so short strings are accepted.
        $object = new $className(['name' => 'Jo']);
        $this->assertSame('Jo', $object->getName());
    }

    /**
     * Draft 2019-09+: a sibling 'type: integer' alongside a 'number' $ref narrows the
     * effective type to integer. Float values are rejected by the TypeCheck validator.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testRefWithPropertyLevelTypeNarrowingForDraft201909(): void
    {
        $className = $this->generateClassFromFile(
            'RefWithPropertyLevelTypeNarrowing.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        // Integer value satisfies both the $ref number type and the sibling integer type.
        $object = new $className(['score' => 42]);
        $this->assertSame(42, $object->getScore());

        // Float value is rejected: the effective type after intersection is integer only.
        $this->expectException(ErrorRegistryException::class);
        $this->expectExceptionMessage("Invalid type for 'score': requires 'int', got 'double'");
        new $className(['score' => 42.5]);
    }

    /**
     * Draft 07: a sibling 'type' alongside a $ref is silently ignored. The effective type
     * remains the $ref type (number), so float values are accepted.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testRefWithPropertyLevelTypeNarrowingIgnoredForDraft07(): void
    {
        $className = $this->generateClassFromFile('RefWithPropertyLevelTypeNarrowing.json');

        // Under Draft 07 the sibling type is ignored: the $ref number type accepts floats.
        $object = new $className(['score' => 42.5]);
        $this->assertSame(42.5, $object->getScore());
    }

    /**
     * Draft 2019-09+: a sibling 'type' that is incompatible with the $ref type produces a
     * SchemaException at generation time.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testRefWithPropertyLevelTypeConflictThrowsForDraft201909(): void
    {
        $this->expectException(SchemaException::class);
        // The exception is thrown against the temp-copy of the schema (the test harness
        // copies schemas to a session temp directory before processing). The file path
        // in the message is the temp-copy path, so match only the invariant parts.
        $this->expectExceptionMessageMatches(
            '/Property \'name\' in file .*:'
            . ' \$ref resolves to type \'string\' but sibling \'type\' declares \'integer\';'
            . ' the types are incompatible/',
        );

        $this->generateClassFromFile('RefWithPropertyLevelTypeConflict.json');
    }

    /**
     * The same $ref used both as an array's `items` and as a plain optional object property must
     * not share metadata (isArrayItem, isRequired) between the two usages, even when implicit
     * null is disabled (the default). SchemaDefinition::resolveReference() caches the resolved
     * property per (path, required, isArrayItem, dependencies); dropping isArrayItem from that
     * key whenever implicit null is off would collide these two usages onto one shared property,
     * silently flipping the optional 'single' property's generated getter from nullable to
     * non-nullable because RenderHelper::isPropertyNullable() bases output-type nullability on
     * !isRequired() regardless of the implicit-null setting. Implicit null is explicitly disabled
     * here since that is precisely the condition under which such a gated key would collide.
     */
    public function testSharedRefAsArrayItemAndObjectPropertyKeepIndependentNullability(): void
    {
        $className = $this->generateClassFromFile('SharedRefAsArrayItemAndObjectProperty.json', implicitNull: false);

        $object = new $className(['list' => [['name' => 'Alice']]]);
        $this->assertNull($object->getSingle());
        $this->assertSame('Alice', $object->getList()[0]->getName());

        // 'list' items and 'single' resolve the same $ref and must share one generated class,
        // but 'single' (an optional plain property) must keep its own nullable getter type hint
        // rather than inheriting the array item's non-nullable one.
        $itemClass = $object->getList()[0]::class;
        $this->assertSame([$itemClass, 'null'], $this->getReturnTypeNames($className, 'getSingle'));
    }

    /**
     * An empty reference token of a JSON pointer selects the member with the empty key (RFC 6901): the pointer
     * `#/$defs//$defs/` walks `$defs`, the empty key, `$defs` and the empty key again, and `#/` selects the empty key
     * of the document root. Neither the registration of the definitions of a schema nor the resolution of the pointer
     * may drop the empty tokens or loop on them.
     */
    public function testRefPointerWithEmptyReferenceTokensResolvesTheMemberWithTheEmptyKey(): void
    {
        $className = $this->generateClassFromFile('EmptyTokensInRefPointer.json');

        $object = new $className(['item' => 1.5, 'rootEmptyKey' => 'a']);
        $this->assertSame(1.5, $object->getItem());
        $this->assertSame('a', $object->getRootEmptyKey());

        try {
            new $className(['item' => 'a']);
            $this->fail('Expected a ValidationException for the item');
        } catch (ValidationException $exception) {
            $this->assertSame("Invalid type for 'item': requires 'float', got 'string'", $exception->getMessage());
        }

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Invalid type for 'rootEmptyKey': requires 'string', got 'integer'");

        new $className(['rootEmptyKey' => 1]);
    }

    /**
     * A pointer with empty reference tokens which doesn't select a member is an unresolved reference, as it is
     * without empty tokens: the tokens must neither be dropped (which would resolve the pointer to a different
     * schema) nor exhaust the memory.
     */
    #[DataProvider('unresolvedEmptyTokenReferenceProvider')]
    public function testRefPointerWithEmptyReferenceTokensWhichIsNotResolvedThrowsAnException(string $reference): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            sprintf('/^Unresolved Reference %s in file .*\.json$/', preg_quote($reference, '/')),
        );

        $this->generateClassFromFileTemplate('EmptyTokensInUnresolvedRefPointer.json', [$reference]);
    }

    public static function unresolvedEmptyTokenReferenceProvider(): array
    {
        return [
            'missing member behind an empty token' => ['#/$defs//missing'],
            'trailing empty token below a schema without the empty key' => ['#/$defs//$defs//'],
            'empty token of a member which does not exist' => ['#/$defs///'],
        ];
    }

    /**
     * A base-level $ref transfers the base validators of the referenced schema onto the referencing class. The
     * AdditionalPropertiesValidator among them is one instance shared with the referenced schema, which has already
     * switched it to collecting the additional properties into `_additionalProperties`. The referencing class
     * renders the same code, so it has to declare the field although its own JSON never spells
     * `additionalProperties`: created dynamically it is deprecated since PHP 8.2 and an error in PHP 9.
     *
     * The transferred validator stores the additional properties itself, so the class must not add a second storage
     * for the keys the referenced schema merely declares (`a`).
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testBaseRefTransfersTheAdditionalPropertiesFieldWithTheValidator(): void
    {
        $className = $this->generateClassFromFile(
            'BaseRefAdditionalProperties.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertTrue(
            (new ReflectionClass($className))->hasProperty('_additionalProperties'),
            'The field the transferred validator writes must be declared on the class.',
        );

        $deprecations = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;
            return true;
        });

        try {
            $object = new $className(['a' => 'x', 'b' => 'y', 'zz' => 's']);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);

        $collectedProperty = new ReflectionProperty($className, '_additionalProperties');
        $collected = $collectedProperty->getValue($object);
        $this->assertSame('s', $collected['zz']);
        $this->assertArrayNotHasKey('a', $collected);

        // The transferred validator still validates the additional properties.
        $this->expectException(InvalidAdditionalPropertiesException::class);
        $this->expectExceptionMessageMatches(<<<'MSG'
        /^Provided JSON for '\S+' contains invalid additional properties
          - invalid additional property 'zz'
            \* Invalid type for 'additional property': requires 'string', got 'integer'$/
        MSG);

        new $className(['zz' => 5]);
    }
}
