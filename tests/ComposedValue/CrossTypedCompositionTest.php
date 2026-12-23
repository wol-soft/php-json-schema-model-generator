<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use PHPModelGenerator\Exception\ComposedValue\AllOfException;
use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\ComposedValue\OneOfException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionUnionType;

#[ApplicableDrafts]
class CrossTypedCompositionTest extends AbstractPHPModelGeneratorTestCase
{
    // --- oneOf cross-typed property ---

    public function testOneOfCrossTypedGetterReturnsUnionType(): void
    {
        $className = $this->generateClassFromFile(
            'AgeCrossTypedOneOf.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        // age is required in every branch → promoted to non-nullable union.
        $this->assertEqualsCanonicalizing(
            ['int', 'string'],
            $this->getReturnTypeNames($className, 'getAge'),
        );
        $this->assertEqualsCanonicalizing(
            ['int', 'string'],
            $this->getParameterTypeNames($className, 'setAge'),
        );
        // The annotations name every type of the union, not only the type of the first branch
        $this->assertSame('int|string', $this->getReturnTypeAnnotation($className, 'getAge'));
        $this->assertSame('int|string', $this->getParameterTypeAnnotation($className, 'setAge'));
    }

    public function testOneOfCrossTypedIntegerBranchIsValid(): void
    {
        $className = $this->generateClassFromFile('AgeCrossTypedOneOf.json');

        $object = new $className(['age' => 42]);
        $this->assertSame(42, $object->getAge());
    }

    public function testOneOfCrossTypedStringBranchIsValid(): void
    {
        $className = $this->generateClassFromFile('AgeCrossTypedOneOf.json');

        $object = new $className(['age' => '42']);
        $this->assertSame('42', $object->getAge());
    }

    public function testOneOfCrossTypedIntegerConstraintIsEnforced(): void
    {
        $this->expectException(OneOfException::class);

        $className = $this->generateClassFromFile('AgeCrossTypedOneOf.json');

        new $className(['age' => -1]);
    }

    public function testOneOfCrossTypedStringConstraintIsEnforced(): void
    {
        $this->expectException(OneOfException::class);

        $className = $this->generateClassFromFile('AgeCrossTypedOneOf.json');

        new $className(['age' => 'abc']);
    }

    public function testOneOfCrossTypedFloatMatchesNeitherBranch(): void
    {
        $this->expectException(OneOfException::class);

        $className = $this->generateClassFromFile('AgeCrossTypedOneOf.json');

        new $className(['age' => 3.14]);
    }

    public function testOneOfCrossTypedMissingRequiredPropertyThrows(): void
    {
        $this->expectException(OneOfException::class);

        $className = $this->generateClassFromFile('AgeCrossTypedOneOf.json');

        new $className([]);
    }

    // --- anyOf cross-typed property ---

    public function testAnyOfCrossTypedGetterReturnsUnionType(): void
    {
        $className = $this->generateClassFromFile(
            'AgeCrossTypedAnyOf.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        // age is required in every branch → promoted to non-nullable union.
        $this->assertEqualsCanonicalizing(
            ['int', 'string'],
            $this->getReturnTypeNames($className, 'getAge'),
        );
        $this->assertEqualsCanonicalizing(
            ['int', 'string'],
            $this->getParameterTypeNames($className, 'setAge'),
        );
        // The annotations name every type of the union, not only the type of the first branch
        $this->assertSame('int|string', $this->getReturnTypeAnnotation($className, 'getAge'));
        $this->assertSame('int|string', $this->getParameterTypeAnnotation($className, 'setAge'));
    }

    public function testAnyOfCrossTypedIntegerBranchIsValid(): void
    {
        $className = $this->generateClassFromFile('AgeCrossTypedAnyOf.json');

        $object = new $className(['age' => 42]);
        $this->assertSame(42, $object->getAge());
    }

    public function testAnyOfCrossTypedStringBranchIsValid(): void
    {
        $className = $this->generateClassFromFile('AgeCrossTypedAnyOf.json');

        $object = new $className(['age' => '42']);
        $this->assertSame('42', $object->getAge());
    }

    public function testAnyOfCrossTypedIntegerConstraintIsEnforced(): void
    {
        $this->expectException(AnyOfException::class);

        $className = $this->generateClassFromFile('AgeCrossTypedAnyOf.json');

        new $className(['age' => -1]);
    }

    public function testAnyOfCrossTypedStringConstraintIsEnforced(): void
    {
        $this->expectException(AnyOfException::class);

        $className = $this->generateClassFromFile('AgeCrossTypedAnyOf.json');

        new $className(['age' => 'abc']);
    }

    public function testAnyOfCrossTypedFloatMatchesNeitherBranch(): void
    {
        $this->expectException(AnyOfException::class);

        $className = $this->generateClassFromFile('AgeCrossTypedAnyOf.json');

        new $className(['age' => 3.14]);
    }

    public function testAnyOfCrossTypedMissingRequiredPropertyThrows(): void
    {
        $this->expectException(AnyOfException::class);

        $className = $this->generateClassFromFile('AgeCrossTypedAnyOf.json');

        new $className([]);
    }

    // --- 3-branch accumulation ---

    public function testThreeBranchesAccumulateIntoThreeTypeUnion(): void
    {
        $className = $this->generateClassFromFile(
            'AgeThreeBranchesOneOf.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        // age is required in all three branches → promoted to non-nullable union.
        $this->assertEqualsCanonicalizing(
            ['int', 'string', 'bool'],
            $this->getReturnTypeNames($className, 'getAge'),
        );
        $this->assertEqualsCanonicalizing(
            ['int', 'string', 'bool'],
            $this->getParameterTypeNames($className, 'setAge'),
        );
        // The annotations name every type of the union, not only the type of the first branch
        $this->assertSame('int|string|bool', $this->getReturnTypeAnnotation($className, 'getAge'));
        $this->assertSame('int|string|bool', $this->getParameterTypeAnnotation($className, 'setAge'));
    }

    // --- explicit null branch — nullable scalar, not union ---

    public function testNullBranchConvertsToNullableScalarNotUnion(): void
    {
        $className = $this->generateClassFromFile('AgeNullBranchOneOf.json');

        // 'null' in type names must be stripped and converted to nullable=true.
        // Result: ?int, not int|null as a union.
        $this->assertEqualsCanonicalizing(
            ['int', 'null'],
            $this->getReturnTypeNames($className, 'getAge'),
        );
        $this->assertFalse($this->getReturnType($className, 'getAge') instanceof ReflectionUnionType);
    }

    // --- no-type branch — no widening applied ---

    public function testUntypedBranchRemovesTypeHint(): void
    {
        $className = $this->generateClassFromFile(
            'AgeNoTypeBranchOneOf.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        // An untyped branch means "any value is valid", so the root property is unbounded.
        // Keeping the narrow int hint from the first branch would be misleading — the type
        // hint is widened to mixed.
        $this->assertSame('mixed', $this->getReturnType($className, 'getAge')->getName());
        $this->assertSame('mixed', $this->getParameterType($className, 'setAge')->getName());
    }

    // --- allOf with conflicting types — SchemaException ---

    /**
     * `null` is a type like any other (integer and null): merging a null declaration as a nullable
     * widening of the other one was rejected, it typed the property `?int` instead of rejecting the
     * schema.
     */
    #[DataProvider('conflictingAllOfBranchesDataProvider')]
    public function testAllOfWithConflictingTypesBranchesThrowsSchemaException(string $schemaFile): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'age' is defined with conflicting types across allOf branches: allOf requires all constraints"
                . ' to hold simultaneously, making this schema unsatisfiable at line \\d+, column \\d+$/',
        );

        $this->generateClassFromFile($schemaFile);
    }

    public static function conflictingAllOfBranchesDataProvider(): array
    {
        return [
            'integer and string' => ['AgeAllOfConflicting.json'],
            'integer and null' => ['AgeAllOfIntegerAndNull.json'],
        ];
    }

    /**
     * allOf branches whose declarations share null only are satisfiable by null, so the property is
     * typed `null`: a type list containing null and `null` (age), and two type lists containing null
     * with disjoint non-null types (name). Rejecting the latter as conflicting types was rejected:
     * null satisfies both declarations.
     */
    public function testAllOfBranchesSharingOnlyNullAreTypedNull(): void
    {
        $className = $this->generateClassFromFile(
            'AgeAllOfNullOnly.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        foreach (['getAge', 'getName'] as $getter) {
            $this->assertSame(['null'], $this->getReturnTypeNames($className, $getter), $getter);
        }

        $object = new $className(['age' => null, 'name' => null]);
        $this->assertNull($object->getAge());
        $this->assertNull($object->getName());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['age' => 42],
            AllOfException::class,
            <<<'ERROR'
            Invalid value for '%class%' declined by composition constraint
              Requires to match all composition elements but matched 1 element
              - Composition element #1: Valid
              - Composition element #2: Failed
                * Invalid type for 'age': requires 'null', got 'integer'
            ERROR,
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['name' => 'text'],
            AllOfException::class,
            <<<'ERROR'
            Invalid value for '%class%' declined by composition constraint
              Requires to match all composition elements but matched 1 element
              - Composition element #1: Failed
                * Invalid type for 'name': requires ['int', 'null'], got 'string'
              - Composition element #2: Valid
            ERROR,
        );
    }

    /**
     * An untyped allOf declaration adds no type constraint, so a `{"type": "null"}` declaration next to it leaves the
     * property untyped, whichever branch comes first, like a declaration of any other type next to an untyped one. The
     * null branch still rejects every other value. Intersecting the null declaration with the untyped one was rejected:
     * an untyped declaration has no type set to intersect with.
     */
    public function testAllOfUntypedAndNullDeclarationsAreAccepted(): void
    {
        $className = $this->generateClassFromFile(
            'AgeAllOfUntypedAndNull.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className(['age' => null, 'name' => null]);
        $this->assertNull($object->getAge());
        $this->assertNull($object->getName());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['age' => 5],
            AllOfException::class,
            <<<'ERROR'
            Invalid value for '%class%' declined by composition constraint
              Requires to match all composition elements but matched 1 element
              - Composition element #1: Valid
              - Composition element #2: Failed
                * Invalid type for 'age': requires 'null', got 'integer'
            ERROR,
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['name' => 'text'],
            AllOfException::class,
            <<<'ERROR'
            Invalid value for '%class%' declined by composition constraint
              Requires to match all composition elements but matched 1 element
              - Composition element #1: Failed
                * Invalid type for 'name': requires 'null', got 'string'
              - Composition element #2: Valid
            ERROR,
        );
    }

    // --- implicit null: required in one branch, optional in another ---

    public function testPropertyRequiredInOneBranchIsNullableWithImplicitNull(): void
    {
        $className = $this->generateClassFromFile(
            'AgeRequiredInOneBranchOneOf.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setImmutable(false),
            false,
            true,
        );

        $this->assertEqualsCanonicalizing(
            ['int', 'string', 'null'],
            $this->getReturnTypeNames($className, 'getAge'),
        );
        $this->assertEqualsCanonicalizing(
            ['int', 'string', 'null'],
            $this->getParameterTypeNames($className, 'setAge'),
        );

        // Absent age is valid (branch 2 matches with no age provided)
        $object = new $className([]);
        $this->assertNull($object->getAge());

        // null explicitly passed is accepted with implicit null (PHP-level bypass)
        $object = new $className(['age' => null]);
        $this->assertNull($object->getAge());

        // null via setter is also accepted
        $object->setAge(null);
        $this->assertNull($object->getAge());
    }

    public function testPropertyRequiredInOneBranchIsNullableRegardlessOfImplicitNull(): void
    {
        $className = $this->generateClassFromFile(
            'AgeRequiredInOneBranchOneOf.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setImmutable(false),
            false,
            false,
        );

        // The optional branch means age may not be provided, so the getter is always nullable.
        // This is independent of the implicit-null setting — the composition structure itself
        // makes the property optional at the root level.
        $this->assertEqualsCanonicalizing(
            ['int', 'string', 'null'],
            $this->getReturnTypeNames($className, 'getAge'),
        );
        $this->assertEqualsCanonicalizing(
            ['int', 'string', 'null'],
            $this->getParameterTypeNames($className, 'setAge'),
        );

        // Absent age is valid (branch 2 matches with no age provided)
        $object = new $className([]);
        $this->assertNull($object->getAge());

        // null explicitly passed is NOT valid when implicit null is disabled.
        // Branch 1 (required integer): null fails !is_int check.
        // Branch 2 (optional string): null fails !is_string check (no null bypass without implicit null).
        // Both branches fail → oneOf throws.
        $this->expectException(OneOfException::class);
        new $className(['age' => null]);
    }

    public function testPropertyRequiredInOneBranchNullViaSetterThrowsWithoutImplicitNull(): void
    {
        $className = $this->generateClassFromFile(
            'AgeRequiredInOneBranchOneOf.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setImmutable(false),
            false,
            false,
        );

        // Start with a valid value (branch 1: required integer matches).
        $object = new $className(['age' => 42]);
        $this->assertSame(42, $object->getAge());

        // Setting null explicitly is NOT valid when implicit null is disabled:
        // branch 1 fails !is_int(null), branch 2 fails !is_string(null) → oneOf throws.
        $this->expectException(OneOfException::class);
        $object->setAge(null);
    }

    // --- allOf with required in one branch, optional in another — not nullable ---

    public function testAllOfRequiredInOneBranchIsNotNullable(): void
    {
        $className = $this->generateClassFromFile(
            'AgeAllOfRequiredInOneBranch.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setImmutable(false),
        );

        // allOf semantics: all branches must hold simultaneously.
        // Branch 1 requires age, so age is required overall — the type must NOT be nullable.
        $this->assertEqualsCanonicalizing(
            ['int'],
            $this->getReturnTypeNames($className, 'getAge'),
        );
        $this->assertFalse($this->getReturnType($className, 'getAge')->allowsNull());

        // Valid: age provided and within both constraints.
        $object = new $className(['age' => 50]);
        $this->assertSame(50, $object->getAge());

        // Invalid: age absent — branch 1 requires it.
        $this->expectException(AllOfException::class);
        new $className([]);
    }

    // --- null branch first, typed branch second — still nullable scalar ---

    public function testNullBranchFirstConvertsToNullableScalar(): void
    {
        $className = $this->generateClassFromFile('AgeNullBranchFirstOneOf.json');

        // Same semantics as AgeNullBranchOneOf.json but with null branch listed first.
        // The result must be ?int regardless of branch order.
        $this->assertEqualsCanonicalizing(
            ['int', 'null'],
            $this->getReturnTypeNames($className, 'getAge'),
        );
        $this->assertFalse($this->getReturnType($className, 'getAge') instanceof ReflectionUnionType);
    }

    // --- untyped branch first, typed branch second — no hint regardless of order ---

    public function testUntypedBranchFirstRemovesTypeHint(): void
    {
        $className = $this->generateClassFromFile(
            'AgeUntypedFirstOneOf.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        // Same as AgeNoTypeBranchOneOf.json but with the untyped branch listed first.
        // The result must be identical: type is widened to mixed, because an untyped branch
        // means any value is structurally valid and the narrow int hint would be misleading.
        $this->assertSame('mixed', $this->getReturnType($className, 'getAge')->getName());
        $this->assertSame('mixed', $this->getParameterType($className, 'setAge')->getName());
    }

    // --- allOf with all-optional branches — nullable single type ---

    public function testAllOfAllOptionalBranchesIsNullable(): void
    {
        $className = $this->generateClassFromFile('AgeAllOfAllOptional.json');

        // allOf: both branches are optional, so age is optional overall → nullable.
        // Both branches agree on type=integer, so result is ?int (not a union).
        $this->assertEqualsCanonicalizing(
            ['int', 'null'],
            $this->getReturnTypeNames($className, 'getAge'),
        );
        $this->assertFalse($this->getReturnType($className, 'getAge') instanceof ReflectionUnionType);
    }

    // --- allOf with untyped branch alongside typed branch — type preserved ---

    public function testAllOfUntypedBranchPreservesTypeFromTypedBranch(): void
    {
        $className = $this->generateClassFromFile(
            'AgeAllOfUntypedBranch.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        // One allOf branch declares age as integer; the second branch adds only a constraint
        // (maximum) with no 'type' keyword. An untyped allOf branch must not wipe the type —
        // all branches apply simultaneously, so a branch with no type adds no type constraint.
        // The result must be ?int (same as AgeAllOfAllOptional.json with matching types).
        $this->assertEqualsCanonicalizing(
            ['int', 'null'],
            $this->getReturnTypeNames($className, 'getAge'),
        );

        $object = new $className(['age' => 50]);
        $this->assertSame(50, $object->getAge());
    }

    // --- same type in both branches — no widening to union ---

    public function testOneOfSameTypeBranchesRetainsNonNullableInt(): void
    {
        $className = $this->generateClassFromFile('AgeSameTypeOneOf.json');

        // age is required in both branches → promoted to non-nullable.
        $this->assertEqualsCanonicalizing(
            ['int'],
            $this->getReturnTypeNames($className, 'getAge'),
        );
        $this->assertFalse($this->getReturnType($className, 'getAge')->allowsNull());
    }

    // --- array and scalar branches ---

    /**
     * @return array<string, array{string, string}>
     */
    public static function arrayOrScalarSchemaProvider(): array
    {
        return [
            'array branch first' => ['ValueArrayOrStringOneOf.json', 'int[]|string'],
            'string branch first' => ['ValueStringOrArrayOneOf.json', 'string|int[]'],
        ];
    }

    /**
     * The items of the array replace the plain array in the annotation, the other types of the union are kept,
     * independent of the order of the branches. Taking the annotation of the items alone was rejected: it drops the
     * scalar type of the other branch.
     */
    #[DataProvider('arrayOrScalarSchemaProvider')]
    public function testArrayAndScalarBranchesAnnotateTheItemsAndTheScalar(
        string $schemaFile,
        string $expectedAnnotation,
    ): void {
        $className = $this->generateClassFromFile($schemaFile, (new GeneratorConfiguration())->setImmutable(false));

        $this->assertEqualsCanonicalizing(['array', 'string'], $this->getReturnTypeNames($className, 'getValue'));
        $this->assertSame($expectedAnnotation, $this->getReturnTypeAnnotation($className, 'getValue'));
        $this->assertSame($expectedAnnotation, $this->getParameterTypeAnnotation($className, 'setValue'));
    }

    /**
     * A branch declaring the property with a type list contributes every type of the list, the items of a listed
     * array included, and keeps the types the other branch contributes, independent of the order of the branches.
     * Annotating a type list with the hints its types had when the list was built was rejected: the union the
     * branches merge afterwards lost the types of the other branch, or collapsed to the items of an array branch.
     */
    public function testTypeListAndArrayBranchesAnnotateEveryType(): void
    {
        $className = $this->generateClassFromFile(
            'TypeListAndArrayBranchesOneOf.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        $expectations = [
            'ScalarListThenArray' => [['string', 'int', 'array'], 'string|int|int[]'],
            'ArrayThenScalarList' => [['array', 'string', 'int'], 'int[]|string|int'],
            'ArrayListThenScalar' => [['array', 'string', 'bool'], 'int[]|string|bool'],
            'ScalarThenArrayList' => [['bool', 'array', 'string'], 'bool|int[]|string'],
        ];

        foreach ($expectations as $name => [$typeNames, $annotation]) {
            $this->assertEqualsCanonicalizing($typeNames, $this->getReturnTypeNames($className, "get$name"));
            $this->assertSame($annotation, $this->getReturnTypeAnnotation($className, "get$name"));
            $this->assertSame($annotation, $this->getParameterTypeAnnotation($className, "set$name"));
        }
    }
}
