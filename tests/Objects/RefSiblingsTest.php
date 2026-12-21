<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Attributes\JsonSchema as JsonSchemaAttribute;
use PHPModelGenerator\Exception\Arrays\InvalidItemException;
use PHPModelGenerator\Exception\Arrays\MaxItemsException;
use PHPModelGenerator\Exception\Arrays\UniqueItemsException;
use PHPModelGenerator\Exception\ComposedValue\AllOfException;
use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\ComposedValue\ConditionalException;
use PHPModelGenerator\Exception\ComposedValue\InvalidComposedValueException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\Generic\EnumException;
use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Exception\Number\MaximumException;
use PHPModelGenerator\Exception\Number\MinimumException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Exception\String\MaxLengthException;
use PHPModelGenerator\Exception\String\MinLengthException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\Attributes\PhpAttribute;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

/**
 * Tests for property-level $ref + non-structural sibling keywords, type parity, and pointer
 * correctness. Structural sibling tests (properties, required, object×object merge) live in
 * RefSiblingsPropertyLevelTest and Issue79Test.
 */
class RefSiblingsTest extends AbstractPHPModelGeneratorTestCase
{
    protected const EXTERNAL_JSON_DIRECTORIES = ['../RefSiblingsTest_external'];
    // -------------------------------------------------------------------------
    // $ref alone — unchanged behavior across all drafts
    // -------------------------------------------------------------------------

    /**
     * A bare $ref with no siblings behaves identically in all drafts: the referenced schema's
     * constraints are applied and the property type matches.
     */
    public function testRefAloneUnchangedAllDrafts(): void
    {
        $className = $this->generateClassFromFile(
            'RefAlone.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className(['name' => 'Hi']);
        $this->assertSame('Hi', $object->getName());
        $this->assertNull($object->getName() === 'Hi' ? null : 'unexpected');
    }

    public function testRefAloneEnforcesRefConstraints(): void
    {
        $className = $this->generateClassFromFile(
            'RefAlone.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->expectException(ValidationException::class);

        new $className(['name' => 'x']); // minLength: 2 from ref
    }

    // -------------------------------------------------------------------------
    // Non-structural property siblings (Draft 2019-09+: applied; Draft 07: ignored)
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: sibling minLength alongside $ref→string narrows the minimum length.
     * The effective minimum is max(ref minLength, sibling minLength) because both constraints
     * are added to the property.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testNonStructuralMinLengthSiblingApplied(): void
    {
        $className = $this->generateClassFromFile('NonStructuralPropertySiblings.json');

        // Exactly 5 characters: satisfies both ref minLength:1 and sibling minLength:5
        $object = new $className(['withMinLength' => 'Hello', 'withEnum' => 'Alice', 'withConst' => 'fixed']);
        $this->assertSame('Hello', $object->getWithMinLength());

        // 4 characters: fails sibling minLength:5
        $className2 = $this->generateClassFromFile(
            'NonStructuralPropertySiblings.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        $this->expectException(ErrorRegistryException::class);

        new $className2(['withMinLength' => 'Hi!']);
    }

    /**
     * Draft 2019-09+: sibling enum alongside $ref→string constrains the allowed values.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testNonStructuralEnumSiblingApplied(): void
    {
        $className = $this->generateClassFromFile('NonStructuralPropertySiblings.json');

        // Valid enum value
        $object = new $className(['withMinLength' => 'Hello', 'withEnum' => 'Bob', 'withConst' => 'fixed']);
        $this->assertSame('Bob', $object->getWithEnum());

        // Not in enum: rejected
        $className2 = $this->generateClassFromFile(
            'NonStructuralPropertySiblings.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        $this->expectException(ErrorRegistryException::class);

        new $className2(['withMinLength' => 'Hello', 'withEnum' => 'Dave', 'withConst' => 'fixed']);
    }

    /**
     * Draft 2019-09+: sibling const alongside $ref→string constrains the property to one exact
     * value.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testNonStructuralConstSiblingApplied(): void
    {
        $className = $this->generateClassFromFile('NonStructuralPropertySiblings.json');

        // Correct const value
        $object = new $className(['withMinLength' => 'Hello', 'withEnum' => 'Alice', 'withConst' => 'fixed']);
        $this->assertSame('fixed', $object->getWithConst());

        // Wrong value: rejected
        $className2 = $this->generateClassFromFile(
            'NonStructuralPropertySiblings.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        $this->expectException(ErrorRegistryException::class);

        new $className2(['withMinLength' => 'Hello', 'withEnum' => 'Alice', 'withConst' => 'other']);
    }

    /**
     * Draft 07: non-structural sibling keywords (minLength, enum, const) alongside $ref are
     * silently ignored. Only the ref's constraints apply, so any string satisfying minLength:1
     * is valid regardless of the siblings.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testNonStructuralSiblingsDraft07Ignored(): void
    {
        $className = $this->generateClassFromFile('NonStructuralPropertySiblings.json');

        // 'xx' satisfies ref minLength:1; it is not in the enum but siblings are ignored.
        $object = new $className([
            'withMinLength' => 'xx',  // only 2 chars: passes ref minLength:1, no sibling minLength:5
            'withEnum'      => 'Dave', // not in sibling enum, but enum is ignored
            'withConst'     => 'other', // not the const value, but const is ignored
        ]);

        $this->assertSame('xx', $object->getWithMinLength());
        $this->assertSame('Dave', $object->getWithEnum());
        $this->assertSame('other', $object->getWithConst());
    }

    /**
     * Draft 07: the ref's own constraints (minLength:1) are still enforced.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testNonStructuralSiblingsDraft07RefConstraintsStillEnforced(): void
    {
        $className = $this->generateClassFromFile(
            'NonStructuralPropertySiblings.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        $this->expectException(ErrorRegistryException::class);

        // Empty string violates ref's minLength:1
        new $className(['withMinLength' => '']);
    }

    // -------------------------------------------------------------------------
    // Scalar type narrowing — Draft 2019-09+
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: when $ref resolves to number (float) and the sibling specifies
     * type: integer, the effective PHP type is int (integer is a subtype of number).
     * The ref's minimum: 0 constraint is also preserved.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testScalarTypeNarrowsToSubtype(): void
    {
        $className = $this->generateClassFromFile(
            'ScalarTypeMerge.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className(['count' => 5]);
        $this->assertSame(5, $object->getCount());

        // float not accepted when narrowed to int
        $this->expectException(ValidationException::class);

        new $className(['count' => 1.5]);
    }

    /**
     * Draft 2019-09+: the ref's constraints (minimum: 0) are still enforced after narrowing.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testScalarTypeNarrowingPreservesRefConstraints(): void
    {
        $className = $this->generateClassFromFile(
            'ScalarTypeMerge.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->expectException(ValidationException::class);

        new $className(['count' => -1]); // violates ref's minimum: 0
    }

    /**
     * Draft 2019-09+: when $ref resolves to a nullable string (string|null) and the sibling
     * specifies type: string (non-null), null is rejected when implicitNull is disabled
     * (the sibling narrows away the ref's nullability). With implicitNull enabled (the
     * default), the generator still accepts null for absent optional properties — this
     * is the global implicit-null contract, not overridden by type narrowing.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testNullableRefNarrowedToNonNullBySibling(): void
    {
        // String value is always accepted.
        $className = $this->generateClassFromFile(
            'ScalarTypeMerge.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className(['count' => 1, 'label' => 'hello']);
        $this->assertSame('hello', $object->getLabel());

        // With implicitNull disabled, null is no longer valid after the sibling narrows
        // away the ref's nullability: the TypeCheck for 'string' does not allow null.
        $strictClassName = $this->generateClassFromFile(
            'ScalarTypeMerge.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
            implicitNull: false,
        );

        $this->expectException(ValidationException::class);

        new $strictClassName(['count' => 1, 'label' => null]);
    }

    /**
     * Draft 07: sibling type is ignored. The property keeps the ref's original type (number /
     * float), so floating-point values are accepted and ref constraints still apply.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testScalarTypeSiblingIgnoredDraft07(): void
    {
        $className = $this->generateClassFromFile(
            'ScalarTypeMerge.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // Sibling type: integer is ignored; float (number) is still accepted
        $object = new $className(['count' => 1.5]);
        $this->assertSame(1.5, $object->getCount());
    }

    /**
     * Draft 07: ref's nullable string remains nullable (sibling type: string is ignored).
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testNullableRefRemainsNullableDraft07(): void
    {
        $className = $this->generateClassFromFile(
            'ScalarTypeMerge.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // null accepted: sibling type: string is ignored, ref stays string|null
        $object = new $className(['count' => 0, 'label' => null]);
        $this->assertNull($object->getLabel());
    }

    // -------------------------------------------------------------------------
    // Scalar type contradiction (Draft 2019-09+ → SchemaException)
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: when the sibling type is incompatible with the $ref's resolved type,
     * schema generation must fail with a SchemaException citing the incompatibility.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testScalarTypeContradictionThrowsSchemaException(): void
    {
        $this->expectException(SchemaException::class);

        $this->generateClassFromFile('ScalarTypeConflict.json');
    }

    /**
     * Draft 07: the contradictory sibling type is silently ignored, so no SchemaException is
     * thrown and the ref's type (string) applies.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testScalarTypeContradictionIgnoredDraft07(): void
    {
        $className = $this->generateClassFromFile(
            'ScalarTypeConflict.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // Sibling type: integer is ignored, so string is accepted
        $object = new $className(['value' => 'hello']);
        $this->assertSame('hello', $object->getValue());
    }

    // -------------------------------------------------------------------------
    // Object-level type intersection (Draft 2019-09+)
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: when a property is declared by both the $ref'd object and a sibling
     * 'properties' entry, the effective type is their allOf intersection. Here the ref
     * contributes 'count: number' and the sibling contributes 'count: integer'; the
     * intersection (integer ⊂ number) narrows the type to int. Float values must be rejected.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testObjectLevelTypeIntersectionNarrowsToInteger(): void
    {
        $className = $this->generateClassFromFile(
            'ObjectLevelTypeIntersection.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className(['count' => 5]);
        $this->assertSame(5, $object->getCount());

        // float not accepted after narrowing to integer
        $this->expectException(ValidationException::class);

        new $className(['count' => 1.5]);
    }

    /**
     * Draft 2019-09+: the ref's minimum: 0 constraint is preserved after the integer
     * narrowing — the allOf intersection applies both type and value constraints.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testObjectLevelTypeIntersectionPreservesRefConstraints(): void
    {
        $className = $this->generateClassFromFile(
            'ObjectLevelTypeIntersection.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->expectException(ValidationException::class);

        new $className(['count' => -1]); // violates ref minimum: 0
    }

    /**
     * Draft 07: the sibling 'count: integer' entry is silently ignored. The ref's
     * 'count: number' type (float in PHP) is used as-is, so float values are accepted.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testObjectLevelTypeIntersectionSiblingIgnoredDraft07(): void
    {
        $className = $this->generateClassFromFile(
            'ObjectLevelTypeIntersection.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // float is accepted: sibling integer narrowing is ignored
        $object = new $className(['count' => 1.5]);
        $this->assertSame(1.5, $object->getCount());
    }

    // -------------------------------------------------------------------------
    // Default value parity for overlapping $ref + sibling properties (Draft 2019-09+)
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: when the $ref'd object and the sibling 'properties' entry declare
     * the same default for a shared property, generation succeeds and the default is applied.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testDefaultValuesAgreeNoError(): void
    {
        $className = $this->generateClassFromFile(
            'DefaultValuesAgree.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // Default 'World' applied when property is absent from input
        $object = new $className([]);
        $this->assertSame('World', $object->getName());
    }

    /**
     * Draft 2019-09+: when the $ref'd object and the sibling 'properties' entry declare
     * conflicting defaults for the same property, generation must fail with a SchemaException
     * that cites the authored property pointers — never a synthetic allOf/N path.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testDefaultValuesConflictThrowsSchemaException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . preg_quote(
                "Conflicting default values for property 'name': \"Bob\" declared at '/properties/name' conflicts"
                    . " with \"Alice\" declared at '/definitions/base/properties/name' in file ",
                '/',
            ) . '\S+\.json$/',
        );

        $this->generateClassFromFile('DefaultValuesConflict.json');
    }

    /**
     * Draft 07: sibling 'properties' are ignored, so the conflicting defaults are never
     * compared and no SchemaException is thrown. Only the ref's default ('Alice') applies.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testDefaultConflictIgnoredDraft07(): void
    {
        $className = $this->generateClassFromFile(
            'DefaultValuesConflict.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // Sibling default 'Bob' is ignored; only ref default 'Alice' is active.
        $object = new $className([]);
        $this->assertSame('Alice', $object->getName());
    }

    /**
     * Draft 2019-09+: when a property is declared by the $ref'd object with a default
     * value and the sibling 'properties' entry for the same property has no default,
     * the ref's default is propagated to the merged property.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testDefaultValuePropagatedFromRef(): void
    {
        $className = $this->generateClassFromFile(
            'DefaultValuePropagation.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // Ref's default 'World' propagated even though sibling declared 'name' without a default.
        $object = new $className([]);
        $this->assertSame('World', $object->getName());
    }

    /**
     * Draft 2019-09+: a null default is no conflict with the default of the other declaration, whichever side states
     * it: the class doesn't assign a null default, so the assigned default of the other declaration replaces it.
     * Comparing the null default like any other default was rejected: the schema states null as the value of a
     * property which isn't provided, which the other default narrows rather than contradicts.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testNullDefaultIsReplacedByTheDefaultOfTheOtherDeclaration(): void
    {
        $className = $this->generateClassFromFile(
            'NullDefaultNextToReferenceDefault.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className([]);
        // The null default of the sibling is replaced by the default of the definition
        $this->assertSame('World', $object->getName());
        // The null default of the definition is replaced by the default of the sibling
        $this->assertSame('Hello', $object->getTitle());
    }

    /**
     * Draft 2019-09+: PropertyMerger::merge() reconciles defaults on every path that can merge a
     * $ref'd property into a sibling-declared slot, not just the typed intersection path exercised
     * by testDefaultValuesConflictThrowsSchemaException() above. When the $ref'd definition's
     * property carries no type keyword at all (genuinely untyped, not an explicit "type":"null"
     * branch), it still merges via the same allOf-style path and its default must still be
     * reconciled against the sibling's.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testDefaultValuesConflictWithUntypedRefPropertyThrowsSchemaException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . preg_quote(
                "Conflicting default values for property 'name': \"Bob\" declared at '/properties/name' conflicts"
                    . " with \"Alice\" declared at '/definitions/base/properties/name' in file ",
                '/',
            ) . '\S+\.json$/',
        );

        $this->generateClassFromFile('DefaultValuesConflictUntypedRef.json');
    }

    /**
     * Draft 2019-09+: the referenced `string` and the `null` sibling both apply, so they contradict
     * each other like a `string` and an `integer` sibling and the generation fails. Merging the null
     * sibling as a nullable widening was rejected: the property was typed `?string` and accepted
     * every string, which the null sibling rejects.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testNullTypedSiblingOfARefToAStringThrowsSchemaException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'name' is defined with conflicting types across allOf branches: allOf requires all"
                . ' constraints to hold simultaneously, making this schema unsatisfiable at line \\d+, column \\d+$/',
        );

        $this->generateClassFromFile('RefToStringWithNullTypedSibling.json');
    }

    /**
     * Draft 2019-09+: a referenced `["string", "null"]` and a `null` sibling hold null together, so
     * the property is narrowed to null only: it is typed `null`, and its rebuilt type check rejects
     * a string.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testNullTypedSiblingOfARefToANullableStringNarrowsThePropertyToNull(): void
    {
        $className = $this->generateClassFromFile(
            'RefToNullableStringWithNullTypedSibling.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertSame(['null'], $this->getReturnTypeNames($className, 'getName'));
        $this->assertNull((new $className([]))->getName());
        $this->assertNull((new $className(['name' => null]))->getName());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['name' => 'text'],
            ValidationException::class,
            "Invalid type for 'name': requires 'null', got 'string'",
        );
    }

    /**
     * Draft 2019-09+: analogous to testDefaultValuesConflictThrowsSchemaException() above, but
     * for a plain (non-structural, scalar) property-level $ref+sibling merge instead of a
     * base-level one — both the ref's definition and the sibling declare conflicting defaults
     * for the same scalar property, which must be detected the same way at this merge path too.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testPropertyLevelDefaultValuesConflictThrowsSchemaException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . preg_quote(
                "Conflicting default values for property 'name': \"Bob\" declared at '/properties/name' conflicts"
                    . " with \"Alice\" declared at '/definitions/nameDef' in file ",
                '/',
            ) . '\S+\.json$/',
        );

        $this->generateClassFromFile('PropertyLevelDefaultValuesConflict.json');
    }

    // -------------------------------------------------------------------------
    // Root-level pointer assertions (no /allOf/ segment)
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: properties contributed by a root-level $ref+siblings schema carry their
     * authored JSON pointers, not synthetic /allOf/N paths.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testRootLevelRefSiblingPropertyPointersAreAuthored(): void
    {
        $className = $this->generateClassFromFile(
            'NonStructuralPropertySiblings.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className([
            'withMinLength' => 'Hello',
            'withEnum'      => 'Alice',
            'withConst'     => 'fixed',
        ]);

        // Each property's pointer must reflect its authored location in the schema, not a
        // synthetic /allOf/N path that the old constructor wrap used to generate.
        $this->assertPropertyHasJsonPointer($object, 'withMinLength', '/properties/withMinLength');
        $this->assertPropertyHasJsonPointer($object, 'withEnum', '/properties/withEnum');
        $this->assertPropertyHasJsonPointer($object, 'withConst', '/properties/withConst');
    }

    // -------------------------------------------------------------------------
    // Recursive $ref with siblings — no crash (Draft 2019-09+)
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: when the $ref'd object contains a recursive self-reference (next →
     * node), adding a sibling 'label' property at the root must not crash. All three
     * properties — from the ref (value, next) and from the sibling (label) — must be
     * accessible on the generated class.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testRecursiveRefWithSiblingsMergesCorrectly(): void
    {
        $className = $this->generateClassFromFile('RecursiveRefSiblings.json');

        // All properties — from ref (value, next) and from sibling (label) — must be present.
        $object = new $className(['value' => 'root', 'label' => 'tag']);
        $this->assertSame('root', $object->getValue());
        $this->assertSame('tag', $object->getLabel());
        $this->assertNull($object->getNext());
    }

    /**
     * Draft 07: sibling 'label' is silently ignored; only properties from the $ref'd
     * recursive object (value, next) appear on the generated class.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testRecursiveRefDraft07SiblingIgnored(): void
    {
        $className = $this->generateClassFromFile('RecursiveRefSiblings.json');

        // Only ref properties (value, next) are present; sibling label is absent.
        $object = new $className(['value' => 'root']);
        $this->assertSame('root', $object->getValue());
        $this->assertFalse(method_exists($object, 'getLabel'));
    }

    // -------------------------------------------------------------------------
    // External-file $ref with siblings (Draft 2019-09+)
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: when the root $ref resolves to an external JSON file and the schema
     * has sibling 'properties' (city), the generated class must expose both properties from
     * the external file (street, required) and from the sibling (city, optional).
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testExternalFileRefWithSiblingsMerged(): void
    {
        $className = $this->generateClassFromFile('ExternalRefSiblings.json');

        // street (from external ref, required) and city (from sibling) both accessible.
        $object = new $className(['street' => 'Main St', 'city' => 'Berlin']);
        $this->assertSame('Main St', $object->getStreet());
        $this->assertSame('Berlin', $object->getCity());
    }

    /**
     * Draft 2019-09+: the external ref's required constraint (street) is enforced.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testExternalFileRefEnforcesRefConstraints(): void
    {
        $className = $this->generateClassFromFile(
            'ExternalRefSiblings.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        $this->expectException(ErrorRegistryException::class);

        new $className(['city' => 'Berlin']); // missing required 'street' from external ref
    }

    /**
     * Draft 07: sibling 'city' is silently ignored; only properties from the external
     * $ref file (street) appear on the generated class.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testExternalFileRefDraft07SiblingIgnored(): void
    {
        $className = $this->generateClassFromFile('ExternalRefSiblings.json');

        // Only ref property 'street' is present; sibling 'city' is absent.
        $object = new $className(['street' => 'Main St']);
        $this->assertSame('Main St', $object->getStreet());
        $this->assertFalse(method_exists($object, 'getCity'));
    }

    // -------------------------------------------------------------------------
    // {$ref, siblings} nested inside a real allOf branch (Draft 2019-09+)
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: when an allOf branch contains {$ref → location, properties: {city}},
     * the branch is treated as an object×object merge — the resulting nested class for
     * 'address' exposes both properties from the ref (street) and from the sibling (city).
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testRefSiblingsInsideAllOfBranchMerged(): void
    {
        $className = $this->generateClassFromFile('RefSiblingsInsideAllOf.json');

        $object  = new $className(['address' => ['street' => 'Main St', 'city' => 'Berlin']]);
        $address = $object->getAddress();

        $this->assertSame('Main St', $address->getStreet());
        $this->assertSame('Berlin', $address->getCity());
    }

    /**
     * Draft 07: when an allOf branch contains {$ref → location, properties: {city}}, the
     * sibling 'city' is silently ignored (ExclusiveProducer). Only the ref's property
     * 'street' is present on the nested address object.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testRefSiblingsInsideAllOfBranchDraft07SiblingIgnored(): void
    {
        $className = $this->generateClassFromFile('RefSiblingsInsideAllOf.json');

        $object  = new $className(['address' => ['street' => 'Main St']]);
        $address = $object->getAddress();

        $this->assertSame('Main St', $address->getStreet());
        $this->assertFalse(method_exists($address, 'getCity'));
    }

    // -------------------------------------------------------------------------
    // Object-level multi-type collision — reapplyTypeSpecificRefConstraints no-op
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: when a property is declared by both the root schema and the $ref'd
     * object with identical multi-type arrays (["string", "integer"]), the type intersection
     * equals the existing type — no narrowing occurs. reapplyTypeSpecificRefConstraints returns
     * early because the effective type is multi-type (not a single scalar), so the property
     * continues to accept both string and integer values.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testObjectLevelMultiTypeCollisionPreservesMultiType(): void
    {
        $className = $this->generateClassFromFile(
            'ObjectLevelMultiTypeCollision.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $objectWithString = new $className(['count' => 'hello']);
        $this->assertSame('hello', $objectWithString->getCount());

        $objectWithInt = new $className(['count' => 42]);
        $this->assertSame(42, $objectWithInt->getCount());
    }

    /**
     * Draft 2019-09+: the definition declares ["string", "integer", "boolean"], the root schema
     * ["string", "integer", "null"]. The property is narrowed to the types both lists share and
     * rejects a value of a type only one of them declares. Implicit null is disabled: the null is
     * judged by the declared types only.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testObjectLevelMultiTypeCollisionChecksTheSharedTypes(): void
    {
        $className = $this->generateClassFromFile('ObjectLevelMultiTypeNarrowing.json', implicitNull: false);

        $this->assertSame('hello', (new $className(['count' => 'hello']))->getCount());
        $this->assertSame(42, (new $className(['count' => 42]))->getCount());

        $rejectedValues = [
            // declared by the definition only
            [true, 'boolean'],
            // declared by the root schema only
            [null, 'NULL'],
            // declared by neither of them
            [1.5, 'double'],
        ];

        foreach ($rejectedValues as [$value, $providedType]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['count' => $value],
                InvalidTypeException::class,
                "Invalid type for 'count': requires ['string', 'int'], got '$providedType'",
            );
        }
    }

    /**
     * Draft 2019-09+: the definition declares ["string", "null"], the root schema ["string", "integer", "null"]. Both
     * allow null, so the narrowed property accepts it, and the minLength of the definition applies to the strings.
     * Implicit null is disabled: it would let the null pass independently of the declared types.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testObjectLevelTypeListNarrowedToANullableTypeAcceptsNull(): void
    {
        $className = $this->generateClassFromFile('ObjectLevelNullableNarrowing.json', implicitNull: false);

        $this->assertSame(['string', 'null'], $this->getReturnTypeNames($className, 'getLabel'));
        $this->assertNull((new $className(['label' => null]))->getLabel());
        $this->assertSame('ab', (new $className(['label' => 'ab']))->getLabel());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['label' => 'a'],
            MinLengthException::class,
            "Value for 'label' must not be shorter than 2",
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['label' => 5],
            InvalidTypeException::class,
            "Invalid type for 'label': requires ['string', 'null'], got 'integer'",
        );
    }

    // -------------------------------------------------------------------------
    // Untyped $ref with scalar sibling
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: a definition without a 'type' keyword adds no type, so the keywords next to
     * the $ref build the property like a schema without the reference, and the constraints of the
     * definition apply on top:
     * - a type-less sibling keyword (minLength) applies to the strings only, like the minLength of
     *   an untyped schema (name);
     * - a sibling type is enforced with its keywords (count, label), also a list of types
     *   (nullableLabel);
     * - the default of the definition is applied to the declared type (amount), and the numbers of
     *   its enum are compared in the declared type (number).
     * Transferring only the validators of the definition was rejected: every sibling keyword was
     * dropped, so the property accepted "abc" for a sibling 'type' 'integer'.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testUntypedRefAppliesTheKeywordsNextToTheReference(): void
    {
        $className = $this->generateClassFromFile(
            'UntypedRefWithScalarSibling.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $defaultObject = new $className([]);
        $this->assertSame('abc', $defaultObject->getLabel());
        $this->assertSame(5, $defaultObject->getAmount());

        // name: the minLength of the sibling and the one of the definition apply to strings only
        $this->assertSame('hello', (new $className(['name' => 'hello']))->getName());
        $this->assertSame(5, (new $className(['name' => 5]))->getName());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['name' => 'ab'],
            MinLengthException::class,
            "Value for 'name' must not be shorter than 3",
        );

        // count: the sibling type and its minimum are enforced
        $this->assertSame(['int', 'null'], $this->getReturnTypeNames($className, 'getCount'));
        $this->assertSame(5, (new $className(['count' => 5]))->getCount());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['count' => 'abc'],
            InvalidTypeException::class,
            "Invalid type for 'count': requires 'int', got 'string'",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['count' => 1],
            MinimumException::class,
            "Value for 'count' must not be smaller than 2",
        );

        // label: the sibling type, the minLength of the definition applies to the string
        $this->assertSame(['string', 'null'], $this->getReturnTypeNames($className, 'getLabel'));
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['label' => ''],
            MinLengthException::class,
            "Value for 'label' must not be shorter than 1",
        );

        // nullableLabel: a list of types next to the reference
        $this->assertNull((new $className(['nullableLabel' => null]))->getNullableLabel());
        $this->assertSame('a', (new $className(['nullableLabel' => 'a']))->getNullableLabel());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['nullableLabel' => 5],
            InvalidTypeException::class,
            "Invalid type for 'nullableLabel': requires ['string', 'null'], got 'integer'",
        );

        // amount: the default of the definition, typed by the sibling
        $this->assertSame(['int', 'null'], $this->getReturnTypeNames($className, 'getAmount'));
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['amount' => 'abc'],
            InvalidTypeException::class,
            "Invalid type for 'amount': requires 'int', got 'string'",
        );

        // number: the enum of the definition compares the float the number property holds; the message matches the one
        // of a number with the enum, including the implicit null
        $this->assertSame(1.0, (new $className(['number' => 1]))->getNumber());
        $this->assertSame(2.5, (new $className(['number' => 2.5]))->getNumber());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['number' => 3],
            EnumException::class,
            "Value for 'number' must be one of [1,2.5,null], got 3.0",
        );
    }

    /**
     * Draft 2019-09+: a sibling 'object' next to a reference to a definition which generates no class
     * (`true`, or a definition without object keywords) is enforced: the property holds the model of
     * the class generated for the keywords next to the reference and rejects a string. Accepting
     * every value because the definition has no class to wire the object type to was rejected: the
     * sibling type applies alongside the reference.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testObjectTypedSiblingOfADefinitionWithoutClassIsEnforced(): void
    {
        $className = $this->generateClassFromFile(
            'ObjectTypedSiblingOfAClasslessDefinition.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertSame(['a' => 1], (new $className(['anything' => ['a' => 1]]))->getAnything()->meta()->rawInput());
        $this->assertSame(['a' => 1], (new $className(['bare' => ['a' => 1]]))->getBare()->meta()->rawInput());

        foreach (['anything', 'bare'] as $propertyName) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => 'abc'],
                InvalidTypeException::class,
                "Invalid type for '$propertyName': requires 'object', got 'string'",
            );
        }
    }

    /**
     * An enum, a const or a composition only derives a type for the declarations of the property, the definition
     * asserts none: next to a reference nothing is added to what the definition accepts (a null, an object), and a
     * branch which inherits another type is dead instead of failing the generation.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testDefinitionWithoutADeclaredTypeNextToAReferenceIsNotNarrowedToItsDerivedType(): void
    {
        $className = $this->generateClassFromFile(
            'DefinitionsWithoutADeclaredType.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
            implicitNull: false,
        );

        foreach (
            [
                'status' => ['on', null],
                'typedStatus' => ['on', null],
                'amount' => [2.5, null],
                'name' => ['abc', null],
                'names' => [['abc', null]],
                'origin' => [['x' => 0]],
                'textNotListed' => ['abc', null],
                'shortText' => ['a'],
                'conditionalText' => ['abc'],
            ] as $propertyName => $values
        ) {
            foreach ($values as $value) {
                $object = new $className([$propertyName => $value]);
                $this->assertSame($value, $object->{'get' . ucfirst($propertyName)}());
            }
        }

        foreach (['originObject', 'objectNotWhole'] as $propertyName) {
            $object = new $className([$propertyName => ['x' => 0]]);
            $this->assertSame(['x' => 0], $object->{'get' . ucfirst($propertyName)}()->meta()->rawInput());
        }

        foreach (
            [
                ['status', 'x', EnumException::class, <<<'MSG'
                    Value for 'status' must be one of ["on","off",null], got "x"
                    MSG],
                ['typedStatus', 1, InvalidTypeException::class, <<<'MSG'
                    Invalid type for 'typedStatus': requires ['string', 'null'], got 'integer'
                    MSG],
                ['amount', 1, MinimumException::class, <<<'MSG'
                    Value for 'amount' must not be smaller than 2
                    MSG],
                ['amount', 'a', AllOfException::class, <<<'MSG'
                    Invalid value for 'amount' declined by composition constraint
                      Requires to match all composition elements but matched 0 elements
                      - Composition element #1: Failed
                        * Invalid type for 'amount': requires ['float', 'null'], got 'string'
                    MSG],
                ['name', 'abcd', MaxLengthException::class, <<<'MSG'
                    Value for 'name' must not be longer than 3
                    MSG],
                ['origin', ['x' => 1], EnumException::class, <<<'MSG'
                    Value for 'origin' must be one of [{"x":0}], got {"x":1}
                    MSG],
                ['originObject', ['x' => 1], EnumException::class, <<<'MSG'
                    Value for 'originObject' must be one of [{"x":0}], got {"x":1}
                    MSG],
                ['textNotListed', 1, InvalidTypeException::class, <<<'MSG'
                    Invalid type for 'textNotListed': requires ['string', 'null'], got 'integer'
                    MSG],
                ['shortText', 'ab', AnyOfException::class, <<<'MSG'
                    Invalid value for 'shortText' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Value for 'shortText' must be one of [1,2], got "ab"
                      - Composition element #2: Failed
                        * Value for 'shortText' must be 3, got "ab"
                      - Composition element #3: Failed
                        * Invalid value for 'shortText' declined by composition constraint
                          Requires to match all composition elements but matched 0 elements
                          - Composition element #1: Failed
                            * Invalid type for 'shortText': requires 'int', got 'string'
                      - Composition element #4: Failed
                        * Value for 'shortText' must not be longer than 1
                    MSG],
                ['conditionalText', 'a', ConditionalException::class, <<<'MSG'
                    Invalid value for 'conditionalText' declined by conditional composition constraint
                      - Condition: Failed
                        * Value for 'conditionalText' must be one of [1,2], got "a"
                      - Conditional branch failed:
                        * Value for 'conditionalText' must not be shorter than 2
                    MSG],
                ['objectNotWhole', 1, InvalidTypeException::class, <<<'MSG'
                    Invalid type for 'objectNotWhole': requires 'object', got 'integer'
                    MSG],
            ] as [$propertyName, $value, $exceptionClass, $message]
        ) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => $value],
                $exceptionClass,
                $message,
            );
        }

        // the derived types are the declared types of the accessors
        foreach (
            [
                'getStatus' => ['string', 'null'],
                'getAmount' => ['float', 'null'],
                'getName' => ['string', 'null'],
                'getOrigin' => ['array', 'null'],
                'getTextNotListed' => ['string', 'null'],
            ] as $getter => $types
        ) {
            $this->assertEqualsCanonicalizing($types, $this->getReturnTypeNames($className, $getter));
        }
    }

    public static function definitionExcludingAStringDataProvider(): array
    {
        return [
            'enum without a string' => [
                '{"enum": [1, 2]}',
                "can never be valid: every enum value violates the schema of the property: 1 ('type' 'string'),"
                    . " 2 ('type' 'string')",
            ],
            'const of another type' => [
                '{"const": 3}',
                "can never be valid: its const 3 violates 'type' 'string'",
            ],
            'composition of another type' => [
                '{"allOf": [{"type": "integer"}]}',
                ": \$ref resolves to type 'integer' but sibling 'type' declares 'string'; the types are incompatible",
            ],
        ];
    }

    /**
     * A definition which excludes every value of the type next to the reference can never be satisfied
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('definitionExcludingAStringDataProvider')]
    public function testDefinitionExcludingTheTypeNextToTheReferenceThrowsSchemaException(
        string $definition,
        string $expectedReason,
    ): void {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'value' in file [^ ]+\\.json ?" . preg_quote($expectedReason, '/')
                . '( at line 1, column \d+)?$/',
        );

        $this->generateClassFromFileTemplate('StringNextToAReference.json', [$definition], escape: false);
    }

    /**
     * A reference to a definition with a type list next to one of its types builds a property of this type: a
     * composition next to the reference, whose branches accept other types as well, doesn't replace the type.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testSingleTypeOfAReferencedTypeListIsKeptNextToAComposition(): void
    {
        $className = $this->generateClassFromFile(
            'SingleTypeOfAReferencedTypeList.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
            implicitNull: false,
        );

        $object = new $className(['nothing' => null, 'nothingByReference' => null, 'text' => 'abc']);
        $this->assertNull($object->getNothing());
        $this->assertNull($object->getNothingByReference());
        $this->assertSame('abc', $object->getText());
        // the default of the definition is converted to the type which is left
        $this->assertSame(5, $object->getInteger());
        $this->assertSame(6, (new $className(['integer' => 6.0]))->getInteger());

        foreach (
            [
                ['nothing', 'abc', InvalidTypeException::class, <<<'MSG'
                    Invalid type for 'nothing': requires 'null', got 'string'
                    MSG],
                ['nothingByReference', 'abc', InvalidTypeException::class, <<<'MSG'
                    Invalid type for 'nothingByReference': requires 'null', got 'string'
                    MSG],
                ['text', null, InvalidTypeException::class, <<<'MSG'
                    Invalid type for 'text': requires 'string', got 'NULL'
                    MSG],
                ['text', 'a', MinLengthException::class, <<<'MSG'
                    Value for 'text' must not be shorter than 2
                    MSG],
                ['text', 'abcd', AnyOfException::class, <<<'MSG'
                    Invalid value for 'text' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Invalid type for 'text': requires 'null', got 'string'
                      - Composition element #2: Failed
                        * Value for 'text' must not be longer than 3
                    MSG],
                ['integer', 2.5, InvalidTypeException::class, <<<'MSG'
                    Invalid type for 'integer': requires 'int', got 'double'
                    MSG],
                ['integer', 11, MaximumException::class, <<<'MSG'
                    Value for 'integer' must not be larger than 10
                    MSG],
                ['integer', 1, AnyOfException::class, <<<'MSG'
                    Invalid value for 'integer' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Invalid type for 'integer': requires 'string', got 'integer'
                      - Composition element #2: Failed
                        * Value for 'integer' must not be smaller than 2
                    MSG],
            ] as [$propertyName, $value, $exceptionClass, $message]
        ) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => $value],
                $exceptionClass,
                $message,
            );
        }
    }

    /**
     * The schema pointer of a type error leads to the `type` keyword which declares the violated type: the one of the
     * definition, also behind a further reference, unless a type next to the reference narrows it.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testTypeErrorOfAReferenceNextToOtherKeywordsPointsToTheDeclaredType(): void
    {
        $className = $this->generateClassFromFile(
            'TypePointersOfReferencedDefinitions.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        foreach (
            [
                'text' => '/definitions/text/type',
                'nullableText' => '/definitions/nullableText/type',
                'chained' => '/definitions/nullableText/type',
                'narrowedText' => '/properties/narrowedText/type',
                'node' => '/definitions/node/type',
                'extendedNode' => '/definitions/node/type',
                'nullableNode' => '/definitions/nullableNode/type',
            ] as $propertyName => $expectedPointer
        ) {
            try {
                new $className([$propertyName => 1]);
                $this->fail("Expected an integer to be rejected for '$propertyName'");
            } catch (InvalidTypeException $exception) {
                $this->assertSame($expectedPointer, $exception->getJsonPointer()->pointer);
            }
        }

        try {
            new $className(['texts' => ['a', 1]]);
            $this->fail('Expected an integer item to be rejected');
        } catch (InvalidItemException $exception) {
            $this->assertSame(
                '/definitions/nullableText/type',
                $exception->getInvalidItems()[1][0]->getJsonPointer()->pointer,
            );
        }
    }

    /**
     * A composition branch without a type inherits the type of the property. The schema doesn't contain this type, so
     * the type error of a referenced definition points to the type of the definition, not to a type of the branch.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testTypeErrorOfAReferenceInABranchInheritingTheTypePointsToTheDefinition(): void
    {
        $className = $this->generateClassFromFile(
            'TypePointersOfBranchesInheritingTheType.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        foreach (
            [
                'text' => ['/properties/text/anyOf', '/definitions/text/type'],
                'textOrNumber' => ['/properties/textOrNumber/oneOf', '/definitions/textOrNumber/type'],
                'nestedText' => [
                    '/properties/nestedText/allOf',
                    '/properties/nestedText/allOf/0/allOf',
                    '/definitions/text/type',
                ],
                'node' => ['/properties/node/anyOf', '/definitions/node/type'],
                'conditional' => ['/properties/conditional/if', '/definitions/text/type'],
                'declared' => ['/properties/declared/anyOf', '/properties/declared/anyOf/0/type'],
            ] as $propertyName => $expectedPointers
        ) {
            try {
                new $className([$propertyName => [1]]);
                $this->fail("Expected an array to be rejected for '$propertyName'");
            } catch (ErrorRegistryException $exception) {
                $this->assertCount(1, $exception->getErrors());
                $this->assertSame($expectedPointers, $this->collectPointers($exception->getErrors()[0]), $propertyName);
            }
        }
    }

    /**
     * @return string[] The schema pointers of the exception and of the errors of its composition branches
     */
    private function collectPointers(ValidationException $exception): array
    {
        $branchErrors = match (true) {
            $exception instanceof ConditionalException => [$exception->getThenException()],
            $exception instanceof InvalidComposedValueException => $exception->getCompositionErrorCollection(),
            default => [],
        };

        $pointers = [$exception->getJsonPointer()->pointer];

        foreach ($branchErrors as $branchError) {
            foreach ($branchError->getErrors() as $error) {
                $pointers = [...$pointers, ...$this->collectPointers($error)];
            }
        }

        return $pointers;
    }

    /**
     * Draft 2019-09+: a definition which consists of a composition constrains the properties of the provided object. An
     * 'object' next to the reference, also one inherited by the branch of a conditional, makes the property hold a
     * model: the composition has to validate the data the model is built from. Validating the model itself was the
     * defect: each value ended in a TypeError.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testObjectTypedSiblingOfACompositionDefinitionValidatesTheProvidedData(): void
    {
        $className = $this->generateClassFromFile(
            'ObjectTypedSiblingOfACompositionDefinition.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $validCases = [
            // only the type next to the reference
            ['typed' => ['mail' => 'a@b.c']],
            // the definition references another definition which consists of a composition
            ['nested' => ['phone' => '1']],
            // object keywords next to the reference
            ['structural' => ['mail' => 'a@b.c', 'age' => 1]],
            // the item of an array
            ['members' => [['mail' => 'a@b.c'], ['phone' => '1']]],
            // the then and the else branch of a property, which inherit the type
            ['conditional' => ['person' => 'A', 'mail' => 'a@b.c']],
            ['conditional' => ['mail' => 'a@b.c']],
            // the then branch of the model itself
            ['contact' => 'A', 'mail' => 'a@b.c'],
        ];

        foreach ($validCases as $data) {
            $object = new $className($data);
            $propertyName = array_key_first($data);

            $this->assertSame($data, $object->meta()->rawInput());

            if (in_array($propertyName, ['typed', 'nested', 'structural', 'conditional'], true)) {
                $this->assertSame(
                    $data[$propertyName],
                    $object->{'get' . ucfirst($propertyName)}()->meta()->rawInput(),
                    $propertyName,
                );
            }
        }

        $this->assertSame(
            ['phone' => '1'],
            (new $className(['members' => [['mail' => 'a@b.c'], ['phone' => '1']]]))->getMembers()[1]
                ->meta()->rawInput(),
        );

        // the class of a reference with the type only isn't shared with the one of another definition
        $this->assertNotSame(
            (new $className(['typed' => ['mail' => 'a@b.c']]))->getTyped()::class,
            (new $className(['nested' => ['mail' => 'a@b.c']]))->getNested()::class,
        );

        $invalidCases = [
            [['typed' => ['name' => 'A']], AnyOfException::class],
            [['nested' => ['name' => 'A']], AllOfException::class],
            [['nested' => ['phone' => '1', 'blocked' => true]], AllOfException::class],
            [['structural' => ['age' => 1]], AnyOfException::class],
            [['conditional' => ['person' => 'A']], ConditionalException::class],
            [['conditional' => ['mail' => 'a@b.c', 'blocked' => true]], ConditionalException::class],
        ];

        foreach ($invalidCases as [$data, $expectedException]) {
            try {
                new $className($data);
                $this->fail('Violated composition accepted: ' . json_encode($data));
            } catch (NestedObjectException $exception) {
                $this->assertInstanceOf($expectedException, $exception->getNestedException());
                $this->assertSame($data[$exception->getPropertyName()], $exception->getProvidedValue());
            }
        }
    }

    /**
     * Each violation is reported with the composition it violates, also for the definition behind the definition, an
     * item of an array and the branch of the model itself.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testViolationsOfACompositionDefinitionNextToAnObjectTypeAreCollected(): void
    {
        $className = $this->generateClassFromFile(
            'ObjectTypedSiblingOfACompositionDefinition.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        try {
            new $className([
                'typed' => ['name' => 'A'],
                'nested' => ['name' => 'A', 'blocked' => true],
                'members' => [['mail' => 'a@b.c'], ['name' => 'A']],
                'contact' => 'A',
            ]);
            $this->fail('Violated compositions accepted');
        } catch (ErrorRegistryException $exception) {
            // the class of a property contains a unique id
            $this->assertMatchesRegularExpression(
                <<<REGEX
                /^Invalid value for '$className' declined by conditional composition constraint
                  - Condition: Valid
                  - Conditional branch failed:
                    \* Invalid value for '{$className}_\w+' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        \* Missing required value for 'mail'
                      - Composition element #2: Failed
                        \* Missing required value for 'phone'
                Invalid nested object for property 'typed':
                  - Invalid value for '{$className}_Typed\w+' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        \* Missing required value for 'mail'
                      - Composition element #2: Failed
                        \* Missing required value for 'phone'
                Invalid nested object for property 'nested':
                  - Invalid value for '{$className}_Nested\w+' declined by composition constraint
                      Requires to match all composition elements but matched 0 elements
                      - Composition element #1: Failed
                        \* Invalid value for '{$className}_Typed\w+' declined by composition constraint
                          Requires to match at least one composition element
                          - Composition element #1: Failed
                            \* Missing required value for 'mail'
                          - Composition element #2: Failed
                            \* Missing required value for 'phone'
                      - Composition element #2: Failed
                        \* Invalid value for '{$className}_Nested\w+' declined by composition constraint
                          Requires to match none composition element but matched 1 element
                          - Composition element #1: Valid
                Invalid items in array 'members':
                  - invalid item #1
                    \* Invalid value for '{$className}_\w+' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        \* Missing required value for 'mail'
                      - Composition element #2: Failed
                        \* Missing required value for 'phone'$/
                REGEX,
                $exception->getMessage(),
            );
        }
    }

    /**
     * The properties a composition of the definition evaluates are known to the unevaluatedProperties next to the
     * reference, as the composition validates the same class.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testCompositionOfADefinitionCreditsTheUnevaluatedPropertiesNextToTheReference(): void
    {
        $className = $this->generateClassFromFile(
            'ObjectTypedSiblingOfACompositionDefinition.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertSame('A', (new $className(['closed' => ['name' => 'A']]))->getClosed()->getName());

        $this->expectException(NestedObjectException::class);
        $this->expectExceptionMessageMatches(
            <<<REGEX
            /^Invalid nested object for property 'closed':
              - Provided JSON for '{$className}_\w+' contains not allowed unevaluated properties \['age'\]$/
            REGEX,
        );

        new $className(['closed' => ['name' => 'A', 'age' => 1]]);
    }

    // -------------------------------------------------------------------------
    // #[JsonSchema] attribute reflects authored schema, not synthetic allOf
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: the #[JsonSchema] PHP attribute attached to the generated class must
     * encode the authored schema (with $ref and properties at the top level), not a
     * synthetic allOf wrapper that the old JsonSchema constructor used to inject.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testJsonSchemaAttributeReflectsAuthoredSchema(): void
    {
        $configuration = (new GeneratorConfiguration())
            ->setCollectErrors(false)
            ->setEnabledAttributes(PhpAttribute::JSON_SCHEMA | PhpAttribute::JSON_POINTER);

        $className = $this->generateClassFromFile('ObjectLevelTypeIntersection.json', $configuration);

        $classAttributes = (new ReflectionClass($className))->getAttributes();

        $jsonSchemaAttr = null;
        foreach ($classAttributes as $attr) {
            if ($attr->getName() === JsonSchemaAttribute::class) {
                $jsonSchemaAttr = $attr;
                break;
            }
        }

        $this->assertNotNull($jsonSchemaAttr, '#[JsonSchema] attribute missing from generated class');

        $jsonSchemaArg = $jsonSchemaAttr->getArguments()[0];

        // The authored $ref must be present at the top level of the embedded schema.
        $this->assertStringContainsString('"$ref"', $jsonSchemaArg);
        // A synthetic allOf wrapper must not appear — the schema is authored directly.
        $this->assertStringNotContainsString('"allOf"', $jsonSchemaArg);
    }

    /**
     * The uniqueItems next to a reference to a type list doesn't detach the other keywords: the type check, the
     * maxItems and the items are applied as well.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testUniqueItemsNextToAReferenceToATypeListKeepsTheOtherKeywords(): void
    {
        $className = $this->generateClassFromFile(
            'UniqueItemsNextToAReferenceToATypeList.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
            implicitNull: false,
        );

        foreach ([null, [], [1, 2]] as $value) {
            $object = new $className(['list' => $value, 'branch' => $value]);
            $this->assertSame($value, $object->getList());
            $this->assertSame($value, $object->getBranch());
        }

        // A type list without array has no use for the keyword, the class still takes over the property of the branch
        $this->assertSame('abc', (new $className(['text' => 'abc']))->getText());

        foreach (
            [
                [[1, 1], UniqueItemsException::class, "Items of array 'list' are not unique"],
                [[1, 2, 3], MaxItemsException::class, "Array 'list' must not contain more than 2 items"],
                [
                    'abc',
                    InvalidTypeException::class,
                    "Invalid type for 'list': requires ['array', 'null'], got 'string'",
                ],
                [
                    [1, 'abc'],
                    InvalidItemException::class,
                    <<<'MSG'
                    Invalid items in array 'list':
                      - invalid item #1
                        * Invalid type for 'list': requires 'int', got 'string'
                    MSG,
                ],
            ] as [$value, $exceptionClass, $message]
        ) {
            $this->assertInstantiationFailsWithMessage($className, ['list' => $value], $exceptionClass, $message);
        }

        foreach (
            [
                [[1, 1], "Items of array 'branch' are not unique"],
                [5, "Invalid type for 'branch': requires ['array', 'null'], got 'integer'"],
            ] as [$value, $branchMessage]
        ) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['branch' => $value],
                AnyOfException::class,
                <<<MSG
                Invalid value for 'branch' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * $branchMessage
                MSG,
            );
        }
    }

    /**
     * The uniqueItems of a type list doesn't detach the type check, the one of a definition doesn't detach the keywords
     * next to a reference: a description next to the reference made the property accept every value.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testUniqueItemsOfATypeListOrADefinitionKeepsTheOtherKeywords(): void
    {
        $className = $this->generateClassFromFile(
            'UniqueItemsOfATypeListOrADefinition.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
            implicitNull: false,
        );

        $object = new $className([
            'typeList' => 'abc',
            'described' => [1, 2, 3],
            'limited' => [1, 2],
            'matrix' => [[1]],
        ]);
        $this->assertSame('abc', $object->getTypeList());
        $this->assertSame([1, 2, 3], $object->getDescribed());
        $this->assertSame([1, 2], $object->getLimited());
        $this->assertSame([[1]], $object->getMatrix());

        foreach (
            [
                ['typeList', "requires ['array', 'string'], got 'integer'"],
                ['described', "requires 'array', got 'integer'"],
                ['limited', "requires 'array', got 'integer'"],
            ] as [$propertyName, $typeMismatch]
        ) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => 5],
                InvalidTypeException::class,
                "Invalid type for '$propertyName': $typeMismatch",
            );
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => [1, 1]],
                UniqueItemsException::class,
                "Items of array '$propertyName' are not unique",
            );
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['limited' => [1, 2, 3]],
            MaxItemsException::class,
            "Array 'limited' must not contain more than 2 items",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['matrix' => [[1], [1, 1]]],
            InvalidItemException::class,
            <<<'MSG'
            Invalid items in array 'matrix':
              - invalid item #1
                * Items of array 'matrix' are not unique
            MSG,
        );
    }
}
