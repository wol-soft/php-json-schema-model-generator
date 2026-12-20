<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\RecordingLogger;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The `type` declared on a schema against the types of its composition branches: an allOf branch
 * which doesn't overlap the declared type is a contradiction, an anyOf / oneOf branch which doesn't
 * overlap it is dead, and the type of the property is narrowed to the overlap (including the
 * retyping of a number narrowed to int). A `$ref` branch, a `not` and an `if` / `then` / `else`
 * don't inherit a declared type which their definition contradicts. The check of a branch whose
 * `enum` / `const` can't satisfy the inherited type lives in InheritedTypeConflictTest.
 */
#[ApplicableDrafts]
class DeclaredTypeConflictTest extends AbstractPHPModelGeneratorTestCase
{
    protected const EXTERNAL_JSON_DIRECTORIES = ['../DeclaredTypeConflictTest_external'];

    private const string DEAD_BRANCH_WARNING = "{keyword} branch #{branch} at '{pointer}' for property '{property}'"
        . ' in file {file} declares the type {branchType} which does not overlap the declared type {declaredType} and'
        . ' can never be satisfied';

    private const string DEAD_CONDITIONAL_BRANCH_WARNING = "'{keyword}' branch at '{pointer}' for property"
        . " '{property}' in file {file} declares the type {branchType} which does not overlap the declared type"
        . ' {declaredType} and can never be satisfied';

    /**
     * The anyOf / oneOf keywords every keyword-dependent test runs for, with the header of their failure message when
     * no branch matches and the one when an int matches both an integer and a number branch (null for anyOf, which
     * accepts it through the first matching branch). The data providers below are derived from it, so a keyword is
     * added or its message changed in one place.
     */
    private const array COMPOSITION_KEYWORDS = [
        'anyOf' => ['Requires to match at least one composition element', null],
        'oneOf' => [
            'Requires to match one composition element but matched 0 elements',
            'Requires to match one composition element but matched 2 elements',
        ],
    ];

    /**
     * The declared type of the property takes part in the allOf conflict check: a branch type
     * which is disjoint from it can never be satisfied together with the property's own type
     * check, so the schema is rejected at generation time instead of producing a class which
     * rejects every value. The message names the declared type, and the first conflicting branch
     * with its position and type.
     */
    #[DataProvider('declaredTypeConflictDataProvider')]
    public function testPropertyTypeContradictedByTheTypeOfAnAllOfBranchIsRejected(
        string $schemaFile,
        string $quotedPropertyNamePattern,
        string $declaredType,
        string $branchType,
        int $branchNumber,
        bool $implicitNull,
    ): void {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            self::declaredTypeConflictMessagePattern(
                $quotedPropertyNamePattern,
                $declaredType,
                $branchType,
                $branchNumber,
            ),
        );

        $this->generateClassFromFile($schemaFile, implicitNull: $implicitNull);
    }

    public static function declaredTypeConflictDataProvider(): array
    {
        return [
            'scalar branch on a scalar property' => [
                'PropertyLevelAllOfBranchContradictsPropertyType.json',
                "'property'",
                "'string'",
                "'integer'",
                1,
                true,
            ],
            // The branch type validates the raw input, so a type-changing filter (string to
            // DateTime) does not exempt the property. Comparing the branch against the output type
            // of the filter was rejected: it would let a raw string pass a `type: integer` check
            // after the transformation.
            'scalar branch on a filtered property' => [
                'PropertyLevelAllOfBranchTypeConflictsWithFilteredPropertyType.json',
                "'property'",
                "'string'",
                "'integer'",
                1,
                true,
            ],
            'object branch on a string property' => [
                'PropertyLevelAllOfObjectBranchConflictsWithStringProperty.json',
                "'property'",
                "'string'",
                "'object'",
                1,
                true,
            ],
            'string branch on an object property' => [
                'PropertyLevelAllOfScalarBranchConflictsWithObjectProperty.json',
                // An object property is named after the class generated for it.
                "'[^']*'",
                "'object'",
                "'string'",
                1,
                true,
            ],
            // Without implicit null, `null` is a type like any other.
            'null branch without implicit null' => [
                'PropertyLevelAllOfNullBranchOptionalProperty.json',
                "'property'",
                "'string'",
                "'null'",
                1,
                false,
            ],
            // Implicit null doesn't apply to a required property (its type check rejects null),
            // so its declared type isn't widened. Widening on the configuration alone was
            // rejected: it would accept a schema whose branch can never be satisfied.
            'null branch on a required property with implicit null' => [
                'PropertyLevelAllOfNullBranchRequiredProperty.json',
                "'property'",
                "'string'",
                "'null'",
                1,
                true,
            ],
            // Reported with the conflict instead of the unrelated "No nested schema for composed
            // property" failure the schema root produced before.
            'scalar branch at the schema root' => [
                'RootLevelAllOfBranchTypeConflictsWithRootType.json',
                "'[^']*'",
                "'object'",
                "'integer'",
                1,
                true,
            ],
            // Reported with the conflict instead of a conflict between the reference and a sibling
            // `type` the author never wrote (the declared type is not passed down into it).
            'reference branch' => [
                'PropertyLevelAllOfReferenceBranchConflictsWithPropertyType.json',
                "'property'",
                "'string'",
                "'integer'",
                1,
                true,
            ],
            'reference branch referencing a reference' => [
                'PropertyLevelAllOfChainedReferenceBranchConflictsWithPropertyType.json',
                "'property'",
                "'string'",
                "'integer'",
                1,
                true,
            ],
            // Every type of both sides is named; the always-true branch ahead of the conflicting
            // one constrains no type and is skipped.
            'multi-type branch on a multi-type property' => [
                'PropertyLevelAllOfMultiTypeBranchConflictsWithMultiTypeProperty.json',
                "'property'",
                "['string', 'boolean']",
                "['integer', 'number']",
                2,
                true,
            ],
            // An allOf inside an allOf branch is as unsatisfiable as the outer allOf.
            'allOf inside an allOf branch' => [
                'DeclaredTypeConflictInsideAllOfBranch.json',
                "'property'",
                "'string'",
                "'integer'",
                1,
                true,
            ],
            // The pointer `/properties/anyOf` names a property, not a composition branch.
            'property named like a composition keyword' => [
                'PropertyNamedLikeCompositionKeywordConflictsWithAllOfBranch.json',
                "'anyOf'",
                "'string'",
                "'integer'",
                1,
                true,
            ],
            // A definition is checked on its own: it is rejected even if it is only referenced
            // inside an anyOf branch, which it would merely make dead. Judging it by its reference
            // sites was rejected: the context would have to be part of the cache of resolved
            // definitions, building a definition referenced in both contexts twice.
            'definition referenced inside an anyOf branch' => [
                'DefinitionConflictReferencedInsideAnyOfBranch.json',
                "'property'",
                "'string'",
                "'integer'",
                1,
                true,
            ],
            'property defined by a reference' => [
                'ReferencedPropertyAllOfBranchConflictsWithPropertyType.json',
                "'property'",
                "'string'",
                "'integer'",
                1,
                true,
            ],
        ];
    }

    /**
     * Branches which contradict each other are reported as such even if one of them contradicts
     * the declared type as well: the cause is the branches. Reporting the declared-type conflict
     * first was rejected, as it would blame the declared type for a schema whose allOf can't be
     * satisfied with any declared type.
     */
    public function testPropertyLevelAllOfBranchConflictTakesPrecedenceOverDeclaredTypeConflict(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'property' is defined with conflicting types in allOf composition branches"
                . ' \\(file \\S+\\): allOf requires all constraints to hold simultaneously, making this schema'
                . ' unsatisfiable at line \\d+, column \\d+$/',
        );

        $this->generateClassFromFile('PropertyLevelAllOfBranchesConflictWithEachOtherAndPropertyType.json');
    }

    /**
     * A property of an object inside an anyOf branch which can never be valid only makes that branch reject the
     * objects providing the property: the other branches still accept the value. So its conflict is reported with a
     * warning naming the dead branch, not with a SchemaException. Rejecting it like a property at the top level was
     * rejected: the schema stays satisfiable, and an anyOf variant may be tolerant on purpose.
     */
    public function testPropertyOfAnObjectInsideAnAnyOfBranchContradictingItsAllOfBranchIsReported(): void
    {
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFile(
            'PropertyOfObjectInsideAnyOfBranchContradictsItsAllOfBranch.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setLogger($recordingLogger),
        );

        $this->assertTrue(
            $this->hasLogEntry(
                $recordingLogger->getEntries(),
                'warning',
                self::DEAD_BRANCH_WARNING,
                [
                    'keyword' => 'allOf',
                    'branch' => 1,
                    'pointer' => '/properties/property/anyOf/0/properties/kind/allOf/0',
                    'property' => 'kind',
                    'branchType' => "'integer'",
                    'declaredType' => "'string'",
                ],
            ),
        );
        $this->assertDeadBranchWarningsNameTheSchemaFile($recordingLogger, 1);

        // The other branch and the objects without the property still match.
        $this->assertSame('text', (new $className(['property' => 'text']))->getProperty());
        $this->assertNotNull((new $className(['property' => []]))->getProperty());

        $this->expectException(ValidationException::class);
        new $className(['property' => ['kind' => 'text']]);
    }

    /**
     * A branch which can never match the declared type is dead, the schema stays satisfiable, so it is reported with a
     * warning instead of failing the generation:
     *
     * - A composition inside a branch of an anyOf, oneOf, not, if, then or else only makes that branch dead (or the
     *   not always hold), whether the type of the branch was written by the author or passed down. Failing the
     *   generation was rejected: `{"type": "string", "not": {"allOf": [{"type": "integer"}]}}` accepts every string.
     *   A dead `then` / `else` only rejects the values which select it (allOfInThen, allOfInElse).
     * - A `then` or `else` whose type does not overlap the declared type of the property is dead like a dead anyOf /
     *   oneOf branch: only the values which select it are rejected, the others stay valid (deadThen, deadElse), also
     *   without the other branch (loneDeadThen, loneDeadElse). Failing the generation for a single dead branch was
     *   rejected: the schema is satisfiable. Inside a branch of an anyOf (insideAnyOfBranch) even two dead branches
     *   only make that branch dead; at the property itself two dead branches fail the generation (see ComposedIfTest).
     * - A `not` or `then` schema which is a `$ref` to a definition with a type disjoint from the declared type does not
     *   inherit the declared type: it would conflict with the referenced type in the drafts which apply the siblings of
     *   a `$ref`. Such a `not` holds for every value of the declared type (notInteger), such a `then` rejects every
     *   value which meets the condition (conditional). A `$ref` to an untyped definition still inherits the declared
     *   type, so its string keywords apply (notShort).
     */
    public function testDeadBranchUnderTheDeclaredTypeIsReported(): void
    {
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFile(
            'DeadBranchesUnderDeclaredType.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false)->setLogger($recordingLogger),
        );

        // The pointer names the dead branch, so a dead branch deep inside another composition can be found.
        $expectedWarnings = [
            ['allOf', 1, 'inheritedTypeInAnyOfBranch', "'integer'", '/anyOf/0/allOf/0'],
            ['allOf', 1, 'authoredTypeInOneOfBranch', "'integer'", '/oneOf/0/allOf/0'],
            ['allOf', 1, 'allOfInNot', "'integer'", '/not/allOf/0'],
            ['anyOf', 1, 'deadAnyOfInAnyOfBranch', "'integer'", '/anyOf/0/anyOf/0'],
            ['anyOf', 2, 'deadAnyOfInAnyOfBranch', "'boolean'", '/anyOf/0/anyOf/1'],
            ['allOf', 1, 'allOfInThen', "'integer'", '/then/allOf/0'],
            ['allOf', 1, 'allOfInElse', "'integer'", '/else/allOf/0'],
        ];

        foreach ($expectedWarnings as [$keyword, $branchNumber, $propertyName, $branchType, $branchPointer]) {
            $this->assertTrue(
                $this->hasLogEntry(
                    $recordingLogger->getEntries(),
                    'warning',
                    self::DEAD_BRANCH_WARNING,
                    [
                        'keyword' => $keyword,
                        'branch' => $branchNumber,
                        'pointer' => "/properties/$propertyName$branchPointer",
                        'property' => $propertyName,
                        'branchType' => $branchType,
                        'declaredType' => "'string'",
                    ],
                ),
                "Expected a warning for $keyword branch #$branchNumber of $propertyName.",
            );
        }

        $this->assertDeadBranchWarningsNameTheSchemaFile($recordingLogger, count($expectedWarnings));

        $expectedConditionalWarnings = [
            ['then', 'deadThen', "'integer'", '/then'],
            ['else', 'deadElse', "'integer'", '/else'],
            ['then', 'loneDeadThen', "'integer'", '/then'],
            ['else', 'loneDeadElse', "'boolean'", '/else'],
            ['then', 'insideAnyOfBranch', "'integer'", '/anyOf/0/then'],
            ['else', 'insideAnyOfBranch', "'boolean'", '/anyOf/0/else'],
            // The then branch referencing an integer definition is dead like an inline integer branch, the pointer
            // names the branch, not the definition.
            ['then', 'conditional', "'integer'", '/then'],
        ];

        foreach ($expectedConditionalWarnings as [$keyword, $propertyName, $branchType, $branchPointer]) {
            $this->assertTrue(
                $this->hasLogEntry(
                    $recordingLogger->getEntries(),
                    'warning',
                    self::DEAD_CONDITIONAL_BRANCH_WARNING,
                    [
                        'keyword' => $keyword,
                        'pointer' => "/properties/$propertyName$branchPointer",
                        'property' => $propertyName,
                        'branchType' => $branchType,
                        'declaredType' => "'string'",
                    ],
                ),
                "Expected a warning for the dead $keyword branch of $propertyName.",
            );
        }

        $this->assertDeadBranchWarningsNameTheSchemaFile(
            $recordingLogger,
            count($expectedConditionalWarnings),
            self::DEAD_CONDITIONAL_BRANCH_WARNING,
        );

        // A `not` marks its property as required, so the properties with a `not` are always provided.
        $requiredInput = ['allOfInNot' => 'text', 'notInteger' => 'ab', 'notShort' => 'abcd'];

        $object = new $className([
            ...$requiredInput,
            'inheritedTypeInAnyOfBranch' => 'text',
            'authoredTypeInOneOfBranch' => 'text',
            'deadAnyOfInAnyOfBranch' => 'text',
            // A string shorter than 2 characters doesn't select a then branch, a longer one doesn't select an else
            // branch.
            'allOfInThen' => 'x',
            'allOfInElse' => 'text',
            'deadThen' => 'x',
            'deadElse' => 'ab',
            'loneDeadThen' => 'x',
            'loneDeadElse' => 'ab',
            'insideAnyOfBranch' => 'abc',
            'conditional' => 'a',
        ]);
        $this->assertSame('text', $object->getInheritedTypeInAnyOfBranch());
        $this->assertSame('text', $object->getAuthoredTypeInOneOfBranch());
        $this->assertSame('text', $object->getAllOfInNot());
        $this->assertSame('text', $object->getDeadAnyOfInAnyOfBranch());
        $this->assertSame('x', $object->getAllOfInThen());
        $this->assertSame('text', $object->getAllOfInElse());
        $this->assertSame('x', $object->getDeadThen());
        $this->assertSame('ab', $object->getDeadElse());
        $this->assertSame('x', $object->getLoneDeadThen());
        $this->assertSame('ab', $object->getLoneDeadElse());
        $this->assertSame('abc', $object->getInsideAnyOfBranch());
        $this->assertSame('ab', $object->getNotInteger());
        $this->assertSame('abcd', $object->getNotShort());
        $this->assertSame('a', $object->getConditional());

        $invalidInputs = [
            [
                ['allOfInThen' => 'text'],
                <<<ERROR
                Invalid value for 'allOfInThen' declined by conditional composition constraint
                  - Condition: Valid
                  - Conditional branch failed:
                    * Invalid value for 'allOfInThen' declined by composition constraint
                      Requires to match all composition elements but matched 0 elements
                      - Composition element #1: Failed
                        * Invalid type for 'allOfInThen': requires 'int', got 'string'
                ERROR,
            ],
            [
                ['allOfInElse' => 'x'],
                <<<ERROR
                Invalid value for 'allOfInElse' declined by conditional composition constraint
                  - Condition: Failed
                    * Value for 'allOfInElse' must not be shorter than 2
                  - Conditional branch failed:
                    * Invalid value for 'allOfInElse' declined by composition constraint
                      Requires to match all composition elements but matched 0 elements
                      - Composition element #1: Failed
                        * Invalid type for 'allOfInElse': requires 'int', got 'string'
                ERROR,
            ],
            [
                ['deadThen' => 'abc'],
                <<<ERROR
                Invalid value for 'deadThen' declined by conditional composition constraint
                  - Condition: Valid
                  - Conditional branch failed:
                    * Invalid type for 'deadThen': requires 'int', got 'string'
                ERROR,
            ],
            [
                ['deadElse' => 'x'],
                <<<ERROR
                Invalid value for 'deadElse' declined by conditional composition constraint
                  - Condition: Failed
                    * Value for 'deadElse' must not be shorter than 2
                  - Conditional branch failed:
                    * Invalid type for 'deadElse': requires 'int', got 'string'
                ERROR,
            ],
            [
                ['notShort' => 'abc'],
                <<<ERROR
                Invalid value for 'notShort' declined by composition constraint
                  Requires to match none composition element but matched 1 element
                  - Composition element #1: Valid
                ERROR,
            ],
            [
                ['conditional' => 'ab'],
                <<<ERROR
                Invalid value for 'conditional' declined by conditional composition constraint
                  - Condition: Valid
                  - Conditional branch failed:
                    * Invalid type for 'conditional': requires 'int', got 'string'
                ERROR,
            ],
        ];

        foreach ($invalidInputs as [$input, $expectedMessage]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [...$requiredInput, ...$input],
                ValidationException::class,
                $expectedMessage,
            );
        }
    }

    /**
     * An allOf branch narrows the declared type of the property to the overlap:
     *
     * - A branch type which overlaps the declared type is not a conflict: integer is a subtype of number in both
     *   directions, a multi-type declaration overlaps a branch naming one of its types, and untyped / `true` branches
     *   impose no type constraint. A number property narrowed to int by an integer branch checks for an int and no
     *   longer casts int input to float: floats and strings are rejected by the property itself with the narrowed
     *   type (narrowedToInteger, keptInteger, keptString, untypedBranch).
     * - A branch which allows null next to the declared type doesn't make a required property nullable: the
     *   property's own type check rejects null, so the getter returns `string` (requiredProperty). Taking the null of
     *   the branches into the type hint regardless of the declared type was rejected: it typed the getter `?string`
     *   for a value which is never null. An optional property stays nullable, as it is null whenever it is absent
     *   (optionalProperty).
     * - Narrowing a `number` to `int` retypes it to `integer`, so its keywords keep applying to the int value: the
     *   number type registers the range keywords behind an `is_float` guard, which never holds once the int-to-float
     *   cast is gone, and they are rebuilt for the integer type. This holds for the property itself
     *   (narrowedProperty), for a number branch of an integer property (narrowedBranch), and for the number of a
     *   multi-type declaration (nullableNumber, numberOrString): its int-to-float cast is dropped as well (otherwise 42
     *   reaches the integer branch as 42.0 and is rejected), and its type check accepts an int instead of a float next
     *   to the other declared types. A multi-type branch of an integer property is retyped the same way
     *   (multiTypeBranch).
     * - A `$ref` branch narrowed to int is retyped on a copy of the referenced definition: in the drafts which ignore
     *   the siblings of a `$ref`, the branch is the property of the definition itself, which every other reference to
     *   the definition shares. Retyping it in place turned the plain references (plain, plainMultiType) and the
     *   branches of other compositions (otherComposition) into int properties which rejected 4.5. A reference to a
     *   reference (narrowedAlias, plainAlias) is copied down to the definition at the end of the chain.
     * - A `$ref` branch to a number definition with a keyword, under a number property, inherits the declared type as
     *   a sibling of the reference. In the drafts which apply the siblings of a `$ref` the merge of the sibling with
     *   the definition ran the number modifiers twice, and the int-to-float cast was rendered nested into itself: the
     *   generated class didn't even parse (property). A `type` the author writes next to the reference
     *   (referenceWithType) took the same path.
     */
    public function testPropertyLevelAllOfBranchNarrowsTheDeclaredType(): void
    {
        $className = $this->generateClassFromFile(
            'PropertyLevelAllOfNarrowing.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $requiredInput = ['requiredProperty' => 'text'];

        // Branch types overlapping the declared type.
        $this->assertEqualsCanonicalizing(
            ['int', 'null'],
            $this->getReturnTypeNames($className, 'getNarrowedToInteger'),
        );
        $this->assertEqualsCanonicalizing(
            ['int', 'null'],
            $this->getReturnTypeNames($className, 'getKeptInteger'),
        );

        $object = new $className([
            ...$requiredInput,
            'narrowedToInteger' => 42,
            'keptInteger' => 7,
            'keptString' => 'text',
            'untypedBranch' => 'ab',
        ]);

        $this->assertSame(42, $object->getNarrowedToInteger());
        $this->assertSame(7, $object->getKeptInteger());
        $this->assertSame('text', $object->getKeptString());
        $this->assertSame('ab', $object->getUntypedBranch());

        // Nullable branches.
        $this->assertEqualsCanonicalizing(['string'], $this->getReturnTypeNames($className, 'getRequiredProperty'));
        $this->assertEqualsCanonicalizing(
            ['string', 'null'],
            $this->getReturnTypeNames($className, 'getOptionalProperty'),
        );
        $this->assertSame('text', $object->getRequiredProperty());

        // A number narrowed to integer.
        $object = new $className([
            ...$requiredInput,
            'narrowedProperty' => 12,
            'narrowedBranch' => 15,
            'nullableNumber' => 42,
            'numberOrString' => 42,
            'fractionalMultipleOfProperty' => 3,
            'fractionalMultipleOfBranch' => -6,
            'multiTypeBranch' => 15,
        ]);
        // An integer default stays the int the schema declares (it was rendered as the float 5.0,
        // which the int check of the narrowed property rejected).
        $this->assertSame(5, (new $className($requiredInput))->getNarrowedWithDefault());
        $this->assertSame(12, $object->getNarrowedProperty());
        $this->assertSame(15, $object->getNarrowedBranch());
        $this->assertSame(42, $object->getNullableNumber());
        $this->assertSame(42, $object->getNumberOrString());
        $this->assertSame(3, $object->getFractionalMultipleOfProperty());
        $this->assertSame(-6, $object->getFractionalMultipleOfBranch());
        $this->assertSame(15, $object->getMultiTypeBranch());
        $this->assertNull((new $className([...$requiredInput, 'nullableNumber' => null]))->getNullableNumber());

        // Reference branches.
        $object = new $className([
            ...$requiredInput,
            'narrowed' => 3,
            'narrowedMultiType' => 3,
            'plain' => 4.5,
            'plainMultiType' => 4.5,
            'otherComposition' => 4.5,
            'narrowedAlias' => 3,
            'plainAlias' => 4.5,
            'property' => 5,
            'referenceWithType' => 5,
        ]);
        $this->assertSame(3, $object->getNarrowedMultiType());
        $this->assertSame(3, $object->getNarrowed());
        $this->assertSame(4.5, $object->getPlain());
        $this->assertSame(4.5, $object->getPlainMultiType());
        $this->assertSame(4.5, $object->getOtherComposition());
        $this->assertSame(3, $object->getNarrowedAlias());
        $this->assertSame(4.5, $object->getPlainAlias());
        $this->assertSame(5.0, $object->getProperty());
        $this->assertSame(5.0, $object->getReferenceWithType());

        $invalidInputs = [
            [['narrowedProperty' => 4], "Value for 'narrowedProperty' must not be smaller than 10"],
            [['narrowedProperty' => 22], "Value for 'narrowedProperty' must not be larger than 20"],
            [['narrowedProperty' => 11], "Value for 'narrowedProperty' must be a multiple of 2"],
            [
                ['narrowedBranch' => 5],
                <<<ERROR
                Invalid value for 'narrowedBranch' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Value for 'narrowedBranch' must not be smaller than 10
                ERROR,
            ],
            [
                ['narrowedBranch' => 20],
                <<<ERROR
                Invalid value for 'narrowedBranch' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Value for 'narrowedBranch' must be smaller than 20
                ERROR,
            ],
            [['nullableNumber' => 5], "Value for 'nullableNumber' must not be smaller than 10"],
            [
                ['multiTypeBranch' => 5],
                <<<ERROR
                Invalid value for 'multiTypeBranch' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Value for 'multiTypeBranch' must not be smaller than 10
                ERROR,
            ],
            [
                ['fractionalMultipleOfProperty' => 4],
                "Value for 'fractionalMultipleOfProperty' must be a multiple of 1.5",
            ],
            [
                ['fractionalMultipleOfBranch' => 4],
                <<<ERROR
                Invalid value for 'fractionalMultipleOfBranch' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Value for 'fractionalMultipleOfBranch' must be a multiple of 1.5
                ERROR,
            ],
            [
                ['nullableNumber' => 4.5],
                "Invalid type for 'nullableNumber': requires ['int', 'null'], got 'double'",
            ],
            [
                ['numberOrString' => 'text'],
                <<<ERROR
                Invalid value for 'numberOrString' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid type for 'numberOrString': requires 'int', got 'string'
                ERROR,
            ],
            [
                ['property' => 0.5],
                <<<ERROR
                Invalid value for 'property' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Value for 'property' must not be smaller than 1
                ERROR,
            ],
        ];

        foreach ([[4.5, 'double'], ['text', 'string']] as [$invalidValue, $providedType]) {
            $invalidInputs[] = [
                ['narrowedToInteger' => $invalidValue],
                "Invalid type for 'narrowedToInteger': requires 'int', got '$providedType'",
            ];
        }

        // The narrowed reference branches keep the range keywords of the definition.
        foreach (['narrowed', 'narrowedMultiType', 'narrowedAlias'] as $propertyName) {
            $invalidInputs[] = [
                [$propertyName => 0],
                <<<ERROR
                Invalid value for '$propertyName' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Value for '$propertyName' must not be smaller than 1
                ERROR,
            ];
        }

        foreach ($invalidInputs as [$input, $expectedMessage]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [...$requiredInput, ...$input],
                ValidationException::class,
                $expectedMessage,
            );
        }
    }

    /**
     * A composition which narrows the property to null only types the getter and the setter `null`, like a `null`
     * property, wherever the narrowing comes from: an allOf null branch under a declared type allowing null
     * (requiredAllOf), an anyOf / oneOf whose only branch overlapping the declared type is null (requiredAnyOf, whose
     * integer branch is dead, requiredOneOf), an untyped allOf / anyOf with a null branch only (requiredUntypedAllOf,
     * optionalUntypedAllOf, optionalUntypedAnyOf) and nullable allOf branches without a common non-null type
     * (optionalDisjointNullableAllOf, whose branches both allow null, so the schema is no contradiction). Keeping the
     * declared type in the type hint was rejected: `?string` claimed a string which the null branch rejects. Typing the
     * untyped properties `mixed` was rejected as well: they accept null only, like a `null` property.
     *
     * Implicit null widens the declared type of an optional property (optionalAllOf): its own type check accepts null,
     * so a `null` branch under a declared string can be satisfied and the schema is not a contradiction. Only null
     * satisfies both, so it is typed `null` as well.
     */
    public function testCompositionNarrowingThePropertyToNullOnlyIsTypedNull(): void
    {
        $className = $this->generateClassFromFile(
            'NullOnlyNarrowing.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
            implicitNull: true,
        );

        $requiredInput = [
            'requiredAllOf' => null,
            'requiredAnyOf' => null,
            'requiredOneOf' => null,
            'requiredUntypedAllOf' => null,
        ];

        $object = new $className($requiredInput);

        $nullOnlyProperties = [
            'RequiredAllOf',
            'RequiredAnyOf',
            'RequiredOneOf',
            'RequiredUntypedAllOf',
            'OptionalAllOf',
            'OptionalUntypedAllOf',
            'OptionalDisjointNullableAllOf',
            'OptionalUntypedAnyOf',
        ];

        foreach ($nullOnlyProperties as $name) {
            $this->assertSame(['null'], $this->getReturnTypeNames($className, "get$name"), "Getter of $name");
            $this->assertSame(['null'], $this->getParameterTypeNames($className, "set$name"), "Setter of $name");
            $this->assertNull($object->{"get$name"}());
            $this->assertNull($object->{"set$name"}(null)->{"get$name"}());
        }

        $this->assertNull((new $className([...$requiredInput, 'optionalAllOf' => null]))->getOptionalAllOf());

        $invalidInputs = [
            [
                ['requiredAllOf' => 'text'],
                <<<ERROR
                Invalid value for 'requiredAllOf' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid type for 'requiredAllOf': requires 'null', got 'string'
                ERROR,
            ],
            [
                ['optionalAllOf' => 'text'],
                <<<ERROR
                Invalid value for 'optionalAllOf' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid type for 'optionalAllOf': requires 'null', got 'string'
                ERROR,
            ],
            [
                ['optionalDisjointNullableAllOf' => 1],
                <<<ERROR
                Invalid value for 'optionalDisjointNullableAllOf' declined by composition constraint
                  Requires to match all composition elements but matched 1 element
                  - Composition element #1: Failed
                    * Invalid type for 'optionalDisjointNullableAllOf': requires ['string', 'null'], got 'integer'
                  - Composition element #2: Valid
                ERROR,
            ],
        ];

        foreach ($invalidInputs as [$input, $expectedMessage]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [...$requiredInput, ...$input],
                ValidationException::class,
                $expectedMessage,
            );
        }
    }

    /**
     * Known bug, deferred: the docblock of a property whose native type a composition narrows still lists the type of
     * every branch, the excluded ones included. The annotation is assembled from the type hints of the branches, while
     * the native type is the narrowed one. The assertions pin the current, wrong annotations next to the correct native
     * types; once the annotation follows the narrowed type, they turn into `string` and `int`.
     */
    public function testDocblockOfACompositionNarrowedPropertyStillListsTheExcludedBranchTypes(): void
    {
        $className = $this->generateClassFromFile('NarrowedCompositionDocblock.json');

        $this->assertSame(['string'], $this->getReturnTypeNames($className, 'getNarrowedAnyOf'));
        $this->assertSame('string|int', $this->getReturnTypeAnnotation($className, 'getNarrowedAnyOf'));

        $this->assertSame(['int'], $this->getReturnTypeNames($className, 'getNarrowedAllOf'));
        $this->assertSame('string|int|bool', $this->getReturnTypeAnnotation($className, 'getNarrowedAllOf'));
    }

    /**
     * Every dead branch warning names the schema file the branch is written in, so the warning can be
     * located in a project with many schema files.
     */
    private function assertDeadBranchWarningsNameTheSchemaFile(
        RecordingLogger $recordingLogger,
        int $expectedWarningCount,
        string $warningTemplate = self::DEAD_BRANCH_WARNING,
    ): void {
        $deadBranchWarnings = array_filter(
            $recordingLogger->getEntries(),
            static fn(array $entry): bool => $entry['level'] === 'warning'
                && $entry['message'] === $warningTemplate,
        );

        $this->assertCount($expectedWarningCount, $deadBranchWarnings);

        foreach ($deadBranchWarnings as $deadBranchWarning) {
            $this->assertSchemaFileOfThisTest($deadBranchWarning['context']['file'] ?? null);
        }
    }

    private static function declaredTypeConflictMessagePattern(
        string $quotedPropertyNamePattern,
        string $declaredType,
        string $branchType,
        int $branchNumber,
    ): string {
        return '/^Property ' . $quotedPropertyNamePattern
            . ' is declared with type ' . preg_quote($declaredType, '/') . ' which conflicts with the type '
            . preg_quote($branchType, '/') . " of allOf branch #$branchNumber \(file .+\): allOf requires all"
            . ' constraints to hold simultaneously, making this schema unsatisfiable at line \d+, column \d+$/';
    }

    public static function compositionKeywordDataProvider(): array
    {
        $dataSets = [];
        foreach (array_keys(self::COMPOSITION_KEYWORDS) as $keyword) {
            $dataSets[$keyword] = [$keyword];
        }

        return $dataSets;
    }

    /**
     * The keyword together with the header of its failure message when no branch matches.
     */
    public static function compositionFailureDataProvider(): array
    {
        $dataSets = [];
        foreach (self::COMPOSITION_KEYWORDS as $keyword => [$failureHeader]) {
            $dataSets[$keyword] = [$keyword, $failureHeader];
        }

        return $dataSets;
    }

    /**
     * The keyword with both of its failure headers: the integer branch of an anyOf matches an int first, so the int is
     * stored, while oneOf rejects an int matching both branches.
     */
    public static function branchesUnderDeclaredTypeDataProvider(): array
    {
        $dataSets = [];
        foreach (self::COMPOSITION_KEYWORDS as $keyword => $headers) {
            $dataSets[$keyword] = [$keyword, ...$headers];
        }

        return $dataSets;
    }

    /**
     * The branches of an anyOf / oneOf under a declared type:
     *
     * - A branch whose type does not overlap the declared type of the property can never match. It is reported with
     *   a warning, and the property type is narrowed to the overlap of the declared type and the branch types instead
     *   of being replaced by the branch types: the declared number overlaps the integer branch (integer is a subtype
     *   of number), the string branch is dead (deadStringBranch). The narrowed property checks for an int itself, so a
     *   float or a string is rejected by its own type check. Dropping that check was rejected: the string would no
     *   longer meet the declared number and would be accepted by the string branch. The types of a multi-type
     *   declaration and of a multi-type branch are all named in the warning (deadMultiTypeBranch).
     * - An integer and a number branch under a declared number: the narrowed type is int | float, as every branch is
     *   intersected with the declared type on its own before the union is built (intOrFloat). The property doesn't
     *   cast an int to float before the composition, so the integer branch sees the int: casting first was rejected,
     *   it made the integer branch reject every int (`{"type": "number", "anyOf": [{"type": "integer", "maximum": 3},
     *   ...]}` rejected 2) and oneOf accept an int which matches both branches. The stored value is the one of the
     *   first matching branch. The range keywords of the property apply to an int as well (rangedProperty). When every
     *   branch is an integer branch the narrowed type is int only (integerBranchesOnly). An enum of the property
     *   compares the uncast int (enumProperty): `enum: [1, 2.5]` used to reject 1, as it compared the cast 1.0. The
     *   number branches are typed int | float as well, so an int stays an int whichever branch matches and in
     *   whichever order the branches are written (numberBranchFirst), also for a branch which only inherits the number
     *   type (inheritedNumberBranch). Keeping their cast was rejected: the stored value depended on the order of the
     *   branches (`[number, integer]` stored 5.0, `[integer, number]` stored 5).
     *   A `true` branch accepts every number like an untyped branch which inherits the number type, so both are typed
     *   int | float alike (trueBranch, emptyBranch). Leaving the property of a `true` branch untouched was rejected: it
     *   kept its int-to-float cast, so the integer branch never matched and oneOf accepted (and stored as 5.0) an int
     *   which matches both branches.
     * - A number branch of an integer property is narrowed to int together with the property, and its range keywords
     *   are rebuilt for the integer type (integerWithNumberBranch): the number type registers them behind an
     *   `is_float` guard, which never holds once the int-to-float cast of the branch is gone. A multi-type declaration
     *   containing `number` is narrowed to int by an integer branch the same way (multiTypeNarrowedToInteger): the
     *   number variant's int-to-float cast is dropped (otherwise 42 reaches the integer branch as 42.0 and only a
     *   string could match), the type check accepts an int instead of a float next to the string, and the number range
     *   keywords keep applying to the int value.
     * - A `$ref` branch whose definition declares a type disjoint from the declared type of the property is dead like
     *   an inline branch (deadReferenceBranch): it is reported with a warning instead of failing the generation with a
     *   conflict between the reference and a sibling `type` the author never wrote. The declared type is not passed
     *   down into such a branch; a reference to a reference (deadAliasReferenceBranch) is followed down to the type of
     *   the definition at its end. A `$ref` branch to an untyped definition still inherits the declared type, so its
     *   string keywords apply, and so does one to a boolean schema (booleanReferenceProperty).
     */
    #[DataProvider('branchesUnderDeclaredTypeDataProvider')]
    public function testBranchesAreNarrowedToTheDeclaredType(
        string $keyword,
        string $failureHeader,
        ?string $integerMatchingBothBranchesHeader,
    ): void {
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFileTemplate(
            'BranchesUnderDeclaredType.json',
            [$keyword],
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false)->setLogger($recordingLogger),
            false,
        );

        $deadBranches = [
            ['deadStringBranch', 2, "'string'", "'number'"],
            ['deadMultiTypeBranch', 1, "['integer', 'number']", "['string', 'boolean']"],
            ['integerWithNumberBranch', 2, "'string'", "'integer'"],
            ['deadReferenceBranch', 1, "'integer'", "'string'"],
            ['deadAliasReferenceBranch', 1, "'integer'", "'string'"],
            ['booleanReferenceProperty', 2, "'integer'", "'string'"],
        ];

        foreach ($deadBranches as [$propertyName, $branchNumber, $branchType, $declaredType]) {
            $this->assertTrue(
                $this->hasLogEntry(
                    $recordingLogger->getEntries(),
                    'warning',
                    self::DEAD_BRANCH_WARNING,
                    [
                        'keyword' => $keyword,
                        'branch' => $branchNumber,
                        'property' => $propertyName,
                        'branchType' => $branchType,
                        'declaredType' => $declaredType,
                    ],
                ),
                "Expected a warning for the dead $keyword branch of $propertyName.",
            );
        }

        $this->assertDeadBranchWarningsNameTheSchemaFile($recordingLogger, count($deadBranches));

        // Dead branches narrow the property to the overlap of the declared type and the live branches.
        $this->assertEqualsCanonicalizing(
            ['int', 'null'],
            $this->getReturnTypeNames($className, 'getDeadStringBranch'),
        );
        $this->assertEqualsCanonicalizing(
            ['int', 'null'],
            $this->getParameterTypeNames($className, 'setDeadStringBranch'),
        );
        $this->assertEqualsCanonicalizing(
            ['string', 'null'],
            $this->getReturnTypeNames($className, 'getDeadMultiTypeBranch'),
        );
        $this->assertSame(5, (new $className(['deadStringBranch' => 5]))->getDeadStringBranch());
        $this->assertSame('text', (new $className(['deadMultiTypeBranch' => 'text']))->getDeadMultiTypeBranch());

        // Integer and number branches under a declared number.
        $intOrFloatGetters = [
            'getIntOrFloat',
            'getRangedProperty',
            'getIntOrFloatMultiType',
            'getTrueBranch',
            'getEmptyBranch',
        ];

        foreach ($intOrFloatGetters as $getter) {
            $this->assertEqualsCanonicalizing(['int', 'float', 'null'], $this->getReturnTypeNames($className, $getter));
        }

        $this->assertSame(5.5, (new $className(['intOrFloat' => 5.5]))->getIntOrFloat());
        $this->assertSame(2.5, (new $className(['enumProperty' => 2.5]))->getEnumProperty());
        $this->assertSame(12, (new $className(['inheritedNumberBranch' => 12]))->getInheritedNumberBranch());
        $this->assertSame(12.5, (new $className(['inheritedNumberBranch' => 12.5]))->getInheritedNumberBranch());
        $this->assertSame(5.5, (new $className(['numberBranchFirst' => 5.5]))->getNumberBranchFirst());
        $this->assertSame(5.5, (new $className(['intOrFloatMultiType' => 5.5]))->getIntOrFloatMultiType());
        $this->assertSame(5.5, (new $className(['trueBranch' => 5.5]))->getTrueBranch());
        $this->assertSame(5.5, (new $className(['emptyBranch' => 5.5]))->getEmptyBranch());
        $this->assertNull((new $className(['intOrFloat' => null]))->getIntOrFloat());
        $this->assertSame(2, (new $className(['rangedProperty' => 2]))->getRangedProperty());
        $this->assertSame(12, (new $className(['rangedProperty' => 12]))->getRangedProperty());
        $this->assertSame(12.5, (new $className(['rangedProperty' => 12.5]))->getRangedProperty());

        $this->assertEqualsCanonicalizing(
            ['int', 'null'],
            $this->getReturnTypeNames($className, 'getIntegerBranchesOnly'),
        );
        $this->assertSame(2, (new $className(['integerBranchesOnly' => 2]))->getIntegerBranchesOnly());
        $this->assertSame(6, (new $className(['integerBranchesOnly' => 6]))->getIntegerBranchesOnly());

        // A number narrowed to integer by the branches.
        $this->assertSame(15, (new $className(['integerWithNumberBranch' => 15]))->getIntegerWithNumberBranch());
        $this->assertSame(
            42,
            (new $className(['multiTypeNarrowedToInteger' => 42]))->getMultiTypeNarrowedToInteger(),
        );
        $this->assertSame(
            'ab',
            (new $className(['multiTypeNarrowedToInteger' => 'ab']))->getMultiTypeNarrowedToInteger(),
        );

        // Reference branches.
        $this->assertSame(
            'text',
            (new $className(['deadAliasReferenceBranch' => 'text']))->getDeadAliasReferenceBranch(),
        );
        $this->assertSame(
            'text',
            (new $className(['booleanReferenceProperty' => 'text']))->getBooleanReferenceProperty(),
        );
        $this->assertSame('abc', (new $className(['deadReferenceBranch' => 'abc']))->getDeadReferenceBranch());

        $invalidInputs = [
            [['deadStringBranch' => 4.5], "Invalid type for 'deadStringBranch': requires 'int', got 'double'"],
            [['deadStringBranch' => '5'], "Invalid type for 'deadStringBranch': requires 'int', got 'string'"],
            [
                ['rangedProperty' => 5],
                <<<ERROR
                Invalid value for 'rangedProperty' declined by composition constraint
                  $failureHeader
                  - Composition element #1: Failed
                    * Value for 'rangedProperty' must not be larger than 3
                  - Composition element #2: Failed
                    * Value for 'rangedProperty' must not be smaller than 10
                ERROR,
            ],
            [['rangedProperty' => 0], "Value for 'rangedProperty' must not be smaller than 1"],
            [['rangedProperty' => 0.5], "Value for 'rangedProperty' must not be smaller than 1"],
            [
                ['integerBranchesOnly' => 4.5],
                "Invalid type for 'integerBranchesOnly': requires 'int', got 'double'",
            ],
            // Implicit null lets an optional enum property accept null as well.
            [['enumProperty' => 2], "Value for 'enumProperty' must be one of [1,2.5,null], got 2"],
            [
                ['inheritedNumberBranch' => 5],
                <<<ERROR
                Invalid value for 'inheritedNumberBranch' declined by composition constraint
                  $failureHeader
                  - Composition element #1: Failed
                    * Value for 'inheritedNumberBranch' must not be larger than 3
                  - Composition element #2: Failed
                    * Value for 'inheritedNumberBranch' must not be smaller than 10
                ERROR,
            ],
            [
                ['integerWithNumberBranch' => 5],
                <<<ERROR
                Invalid value for 'integerWithNumberBranch' declined by composition constraint
                  $failureHeader
                  - Composition element #1: Failed
                    * Value for 'integerWithNumberBranch' must not be smaller than 10
                  - Composition element #2: Failed
                    * Invalid type for 'integerWithNumberBranch': requires 'string', got 'integer'
                ERROR,
            ],
            [
                ['multiTypeNarrowedToInteger' => 5],
                "Value for 'multiTypeNarrowedToInteger' must not be smaller than 10",
            ],
            [
                ['multiTypeNarrowedToInteger' => 4.5],
                "Invalid type for 'multiTypeNarrowedToInteger': requires ['int', 'string'], got 'double'",
            ],
            [
                ['deadReferenceBranch' => 'abcd'],
                <<<ERROR
                Invalid value for 'deadReferenceBranch' declined by composition constraint
                  $failureHeader
                  - Composition element #1: Failed
                    * Invalid type for 'deadReferenceBranch': requires 'int', got 'string'
                  - Composition element #2: Failed
                    * Value for 'deadReferenceBranch' must not be longer than 3
                ERROR,
            ],
        ];

        $integersMatchingBothBranches = [
            'intOrFloat' => 5,
            'intOrFloatMultiType' => 5,
            'enumProperty' => 1,
            'numberBranchFirst' => 5,
            'trueBranch' => 5,
            'emptyBranch' => 5,
        ];

        foreach ($integersMatchingBothBranches as $propertyName => $integer) {
            if ($integerMatchingBothBranchesHeader === null) {
                $this->assertSame(
                    $integer,
                    (new $className([$propertyName => $integer]))->{'get' . ucfirst($propertyName)}(),
                );

                continue;
            }

            $invalidInputs[] = [
                [$propertyName => $integer],
                <<<ERROR
                Invalid value for '$propertyName' declined by composition constraint
                  $integerMatchingBothBranchesHeader
                  - Composition element #1: Valid
                  - Composition element #2: Valid
                ERROR,
            ];
        }

        foreach ($invalidInputs as [$input, $expectedMessage]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                $input,
                ValidationException::class,
                $expectedMessage,
            );
        }
    }

    public static function allBranchesDisjointDataProvider(): array
    {
        $locations = [
            'property' => ['AllBranchesDead.json', "'property'", "'string'", "'integer', 'boolean'"],
            // The schema root is an object, as every schema which becomes a class, and is named
            // after its class.
            'schema root' => ['RootLevelAllBranchesDead.json', "'[^']*'", "'object'", "'string', 'integer'"],
        ];

        $dataSets = [];
        foreach (array_keys(self::COMPOSITION_KEYWORDS) as $keyword) {
            foreach ($locations as $location => $locationData) {
                $dataSets["$keyword, $location"] = [$keyword, ...$locationData];
            }
        }

        return $dataSets;
    }

    /**
     * When no branch can match the declared type, no value can be valid: the schema is rejected at
     * generation time, like contradicting allOf branches are. At the schema root this replaces an
     * unrelated "No nested schema" error which the scalar branches caused later.
     */
    #[DataProvider('allBranchesDisjointDataProvider')]
    public function testAllBranchesDisjointFromDeclaredTypeThrowSchemaException(
        string $keyword,
        string $schemaFile,
        string $quotedPropertyNamePattern,
        string $declaredType,
        string $branchTypes,
    ): void {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property $quotedPropertyNamePattern is declared with type $declaredType which conflicts with the types"
                . " $branchTypes of all $keyword branches \\(file .+\\): $keyword requires at least one branch to be"
                . ' satisfied, making this schema unsatisfiable at line \d+, column \d+$/',
        );

        $this->generateClassFromFileTemplate($schemaFile, [$keyword], escape: false);
    }

    /**
     * The conditional counterpart: a property-level if/then/else where the property declares type:string but both then
     * and else declare types incompatible with string. No value can satisfy the declared type together with whichever
     * branch its condition selects, so the schema is unsatisfiable. A single dead then or else only rejects the values
     * selecting it and is reported with a warning (see testDeadBranchUnderTheDeclaredTypeIsReported).
     */
    public function testThenAndElseDisjointFromDeclaredTypeThrowSchemaException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'property' is declared with type 'string' which conflicts with the type 'integer' of the"
                . " then branch and the type 'boolean' of the else branch \\(file .+\\.json\\): every value fails the"
                . ' branch its condition selects, making this schema unsatisfiable at line \d+, column \d+$/',
        );

        $this->generateClassFromFile('PropertyLevelIfThenElseConflictingTypes.json');
    }

    /**
     * Without implicit null a `null` branch is dead for a declared string property and is
     * reported. Implicit null widens the declared type of an optional property to "string | null",
     * so the same branch can match and nothing is reported for it. A required property is not
     * widened: its own type check rejects null, so its `null` branch stays dead with implicit null.
     *
     * A dead `null` branch doesn't make the type hint nullable: the required property can never
     * hold null, so its getter returns `string`. Counting the branch like any other `null` branch
     * was rejected: it typed the getter `?string` for a value which is never null. The optional
     * property is nullable in both configurations, as it is null whenever it is absent.
     *
     * A `then` declaring `null` follows the same rule (conditionalProperty, requiredConditionalProperty): it is only
     * dead where the declared type of the property can't hold null. It used to fail the generation regardless of
     * implicit null, although the generated class accepts null for the optional property.
     */
    #[DataProvider('compositionKeywordDataProvider')]
    public function testNullBranchIsReportedOnlyWhenImplicitNullDoesNotApply(string $keyword): void
    {
        $expectedWarnings = [
            'implicit null disabled' => [
                false,
                ['property' => true, 'requiredProperty' => true],
                ['conditionalProperty' => true, 'requiredConditionalProperty' => true],
            ],
            'implicit null enabled' => [
                true,
                ['property' => false, 'requiredProperty' => true],
                ['conditionalProperty' => false, 'requiredConditionalProperty' => true],
            ],
        ];

        foreach ($expectedWarnings as $label => [$implicitNull, $warnedProperties, $warnedConditionalProperties]) {
            $recordingLogger = new RecordingLogger();
            $className = $this->generateClassFromFileTemplate(
                'NullBranch.json',
                [$keyword],
                (new GeneratorConfiguration())->setLogger($recordingLogger),
                false,
                $implicitNull,
            );

            foreach ($warnedProperties as $propertyName => $expectWarning) {
                $this->assertSame(
                    $expectWarning,
                    $this->hasLogEntry(
                        $recordingLogger->getEntries(),
                        'warning',
                        self::DEAD_BRANCH_WARNING,
                        [
                            'keyword' => $keyword,
                            'branch' => 2,
                            'property' => $propertyName,
                            'branchType' => "'null'",
                            'declaredType' => "'string'",
                        ],
                    ),
                    "Unexpected dead branch warning state for $propertyName with $label.",
                );
            }

            foreach ($warnedConditionalProperties as $propertyName => $expectWarning) {
                $this->assertSame(
                    $expectWarning,
                    $this->hasLogEntry(
                        $recordingLogger->getEntries(),
                        'warning',
                        self::DEAD_CONDITIONAL_BRANCH_WARNING,
                        [
                            'keyword' => 'then',
                            'property' => $propertyName,
                            'branchType' => "'null'",
                            'declaredType' => "'string'",
                        ],
                    ),
                    "Unexpected dead then branch warning state for $propertyName with $label.",
                );
            }

            $this->assertEqualsCanonicalizing(
                ['string', 'null'],
                $this->getReturnTypeNames($className, 'getProperty'),
                "Unexpected type hint of property with $label.",
            );
            $this->assertEqualsCanonicalizing(
                ['string'],
                $this->getReturnTypeNames($className, 'getRequiredProperty'),
                "Unexpected type hint of requiredProperty with $label.",
            );
        }
    }

    /**
     * A scalar branch next to an object branch at the schema root can never match an object: it is
     * reported, and the object branch alone decides whether the object is valid. A scalar `then` at
     * the schema root is reported the same way: it rejects every object which meets the condition.
     */
    #[DataProvider('compositionFailureDataProvider')]
    public function testRootLevelScalarBranchNextToObjectBranchIsReported(string $keyword, string $failureHeader): void
    {
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFileTemplate(
            'RootLevelPartiallyDeadBranch.json',
            [$keyword],
            (new GeneratorConfiguration())->setCollectErrors(false)->setLogger($recordingLogger),
            false,
        );

        $this->assertTrue(
            $this->hasLogEntry(
                $recordingLogger->getEntries(),
                'warning',
                self::DEAD_BRANCH_WARNING,
                ['keyword' => $keyword, 'branch' => 2, 'branchType' => "'string'", 'declaredType' => "'object'"],
            ),
            'Expected a warning for the dead scalar branch at the schema root.',
        );
        $this->assertTrue(
            $this->hasLogEntry(
                $recordingLogger->getEntries(),
                'warning',
                self::DEAD_CONDITIONAL_BRANCH_WARNING,
                ['keyword' => 'then', 'branchType' => "'string'", 'declaredType' => "'object'"],
            ),
            'Expected a warning for the dead then branch at the schema root.',
        );

        $this->assertSame('Hannes', (new $className(['name' => 'Hannes', 'age' => 42]))->getName());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['age' => 42, 'nickname' => 'Hanni'],
            ValidationException::class,
            <<<ERROR
            Invalid value for '%class%' declined by conditional composition constraint
              - Condition: Valid
              - Conditional branch failed:
                * Invalid type for '%class%': requires 'string', got 'object'
            ERROR,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['name' => 'Hannes'],
            ValidationException::class,
            <<<ERROR
            Invalid value for '%class%' declined by composition constraint
              $failureHeader
              - Composition element #1: Failed
                * Missing required value for 'age'
              - Composition element #2: Failed
                * Invalid type for '%class%': requires 'string', got 'object'
            ERROR,
        );
    }

    /**
     * A reference chain is followed with the base of every hop: the branch references a definition
     * with its own $id, whose relative reference resolves against that $id to an integer schema.
     * The integer doesn't overlap the declared string, so the declared type is not passed down
     * into the branch, and the string branch alone decides. Resolving every hop against the base of
     * the branch was rejected: the relative reference then named a file next to the document,
     * which doesn't exist, so the declared string was passed down and merged with the referenced
     * integer, failing the generation with "$ref resolves to type 'integer' but sibling 'type'
     * declares 'string'". The $id is a file://localhost URL, which resolves like a network $id
     * without leaving the machine. Only the drafts which apply the siblings of a `$ref` merge a
     * passed down type into the branch.
     *
     * Known gap: the integer at the end of the chain lives in another file, and the type of a
     * branch whose reference chain ends in another file is not seen, so the dead branch is not
     * reported yet. The test ends incomplete after its other assertions until it is.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testAnyOfReferenceChainThroughIdScopeIsFollowedWithTheBaseOfEveryHop(): void
    {
        $recordingLogger = new RecordingLogger();
        $idScopeDirectory = dirname(TEST_BASE_DIR) . '/DeclaredTypeConflictTest_external/idScope/scope';

        $className = $this->generateClassFromFileTemplate(
            'PropertyLevelAnyOfReferenceChainThroughIdScope.json',
            ["file://localhost$idScopeDirectory/anchor.json"],
            (new GeneratorConfiguration())->setCollectErrors(false)->setLogger($recordingLogger),
        );

        $this->assertSame('a long string', (new $className(['property' => 'a long string']))->getProperty());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['property' => 'short'],
            ValidationException::class,
            <<<ERROR
            Invalid value for 'property' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Invalid type for 'property': requires 'int', got 'string'
              - Composition element #2: Failed
                * Value for 'property' must not be shorter than 10
            ERROR,
        );

        $deadBranchReported = $this->hasLogEntry(
            $recordingLogger->getEntries(),
            'warning',
            self::DEAD_BRANCH_WARNING,
            [
                'keyword' => 'anyOf',
                'branch' => 1,
                'property' => 'property',
                'branchType' => "'integer'",
                'declaredType' => "'string'",
            ],
        );

        if (!$deadBranchReported) {
            $this->markTestIncomplete('Known gap: a reference chain across files is not followed.');
        }
    }

    /**
     * A reference chain which leaves the file of the branch is not followed beyond the other file,
     * and the declared type is passed down into the branch as for any other reference. This is
     * correct as long as the type at the end of the chain overlaps the declared type: the branch
     * validates like an inline integer branch. A disjoint type is the known gap below.
     */
    public function testAnyOfReferenceBranchChainedAcrossFilesToACompatibleTypeIsAccepted(): void
    {
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFile(
            'PropertyLevelAnyOfCompatibleExternalReferenceChainBranch.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setLogger($recordingLogger),
        );

        $this->assertFalse(
            $this->hasLogEntry($recordingLogger->getEntries(), 'warning', self::DEAD_BRANCH_WARNING),
            'Expected no dead branch warning for a compatible reference chain.',
        );
        $this->assertSame(5, (new $className(['property' => 5]))->getProperty());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['property' => 'text'],
            ValidationException::class,
            "Invalid type for 'property': requires 'int', got 'string'",
        );
    }

    /**
     * A reference into another file whose root is a reference to a definition of that file is
     * followed only up to the other file: its own references would be resolved against the file
     * of the branch. The type of the definition is therefore not known, and the declared type is
     * passed down into the branch. In Draft 07 the passed down type is ignored next to the `$ref`
     * and the dead branch is reported; the drafts which apply the siblings of a `$ref` merge it
     * with the referenced integer and fail with "$ref resolves to type 'integer' but sibling 'type'
     * declares 'string'". Only that error ends the test incomplete: catching every schema error
     * hid a reference which couldn't be resolved at all.
     *
     * Known gap: the test turns green by itself as soon as the chain is followed across files.
     */
    public function testAnyOfReferenceBranchChainedAcrossFilesIsReported(): void
    {
        $recordingLogger = new RecordingLogger();

        try {
            $this->generateClassFromFile(
                'PropertyLevelAnyOfDeadExternalReferenceChainBranch.json',
                (new GeneratorConfiguration())->setLogger($recordingLogger),
            );
        } catch (SchemaException $exception) {
            $knownGapMessage = "\$ref resolves to type 'integer' but sibling 'type' declares 'string'";

            if (!str_contains($exception->getMessage(), $knownGapMessage)) {
                throw $exception;
            }

            $this->markTestIncomplete('Known gap: a reference chain across files is not followed.');
        }

        $this->assertTrue(
            $this->hasLogEntry(
                $recordingLogger->getEntries(),
                'warning',
                self::DEAD_BRANCH_WARNING,
                ['keyword' => 'anyOf', 'branch' => 1, 'property' => 'property', 'branchType' => "'integer'"],
            ),
            'Expected a warning for the dead branch at the end of the reference chain.',
        );
    }

    /**
     * A number property whose `if`, `then`, `else` or `not` schema declares `integer` is typed
     * int | float and doesn't cast an int to float before the conditional runs, like a number with
     * an integer and a number anyOf branch: the generated `integer` type check accepts an int only,
     * so after the cast `{"then": {"type": "integer"}}` rejected 5 and `{"not": {"type": "integer"}}`
     * accepted it. This holds for an integer `if` (ifInteger), `then` (thenInteger), `else`
     * (elseInteger) and `not` (notInteger), for a multi-type number (multiTypeThenInteger), and
     * next to an anyOf which narrows to int | float itself (anyOfAndNotInteger). The range keywords
     * of the property apply to an int as well. A conditional which only inherits the number type
     * (plainConditional) keeps the float property.
     *
     * A `not` whose schema accepts every int (notInteger, anyOfAndNotInteger) rejects every int, so
     * the getter returns a float only, while the setter keeps accepting an int: typing the setter
     * float was rejected, a caller without strict types would pass 5 as 5.0, which the `not` lets
     * through. A `not` whose schema rejects some ints (notRangedInteger: below the minimum) keeps
     * the int | float getter.
     */
    public function testNumberPropertyWithIntegerConditionalOrNotIsTypedIntOrFloat(): void
    {
        $className = $this->generateClassFromFile(
            'NumberWithIntegerConditionalOrNot.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $intOrFloatGetters = [
            'getThenInteger',
            'getRangedThenInteger',
            'getElseInteger',
            'getIfInteger',
            'getMultiTypeThenInteger',
        ];
        foreach ($intOrFloatGetters as $getter) {
            $this->assertEqualsCanonicalizing(['int', 'float', 'null'], $this->getReturnTypeNames($className, $getter));
        }
        // Without null: whether the getter of a property with a `not` is nullable is pinned by
        // ComposedNotTest::testNotProvidedOptionalPropertyWithNotIsValid.
        $notGetterTypes = [
            'NotInteger' => ['float'],
            'AnyOfAndNotInteger' => ['float'],
            'NotRangedInteger' => ['int', 'float'],
        ];

        foreach ($notGetterTypes as $name => $getterTypes) {
            $this->assertEqualsCanonicalizing(
                $getterTypes,
                array_values(array_diff($this->getReturnTypeNames($className, "get$name"), ['null'])),
            );
            $this->assertEqualsCanonicalizing(
                ['int', 'float'],
                array_values(array_diff($this->getParameterTypeNames($className, "set$name"), ['null'])),
            );
        }
        $this->assertEqualsCanonicalizing(
            ['float', 'null'],
            $this->getReturnTypeNames($className, 'getPlainConditional'),
        );

        // The properties with a `not` are always provided: a `not` marks its property as required.
        $requiredInput = ['notInteger' => 5.5, 'anyOfAndNotInteger' => 5.5, 'notRangedInteger' => 5.5];

        $object = new $className([
            ...$requiredInput,
            'thenInteger' => 5,
            'rangedThenInteger' => 3,
            'elseInteger' => -3,
            'ifInteger' => 3,
            'multiTypeThenInteger' => 5,
            'plainConditional' => 5,
        ]);
        $this->assertSame(5, $object->getThenInteger());
        $this->assertSame(3, $object->getRangedThenInteger());
        $this->assertSame(-3, $object->getElseInteger());
        // The schemas which only inherit the number type don't cast the int either.
        $this->assertSame(3, $object->getIfInteger());
        $this->assertSame(5, (new $className([...$requiredInput, 'elseInteger' => 5]))->getElseInteger());
        $this->assertSame(5, $object->getDefaultWithIntegerThen());
        $this->assertSame(5, $object->getMultiTypeThenInteger());
        $this->assertSame(5.5, $object->getNotInteger());
        $this->assertSame(5.5, $object->getAnyOfAndNotInteger());
        $this->assertSame(5.5, $object->getNotRangedInteger());
        $this->assertSame(3, (new $className([...$requiredInput, 'notRangedInteger' => 3]))->getNotRangedInteger());
        $this->assertSame(5.0, $object->getPlainConditional());

        $object = new $className([
            ...$requiredInput,
            'thenInteger' => -1.5,
            'ifInteger' => -1.5,
            'multiTypeThenInteger' => -1.5,
        ]);
        $this->assertSame(-1.5, $object->getThenInteger());
        $this->assertSame(-1.5, $object->getIfInteger());
        $this->assertSame(-1.5, $object->getMultiTypeThenInteger());

        $invalidInputs = [
            [
                ['thenInteger' => 5.5],
                <<<ERROR
                Invalid value for 'thenInteger' declined by conditional composition constraint
                  - Condition: Valid
                  - Conditional branch failed:
                    * Invalid type for 'thenInteger': requires 'int', got 'double'
                ERROR,
            ],
            [
                ['elseInteger' => -3.5],
                <<<ERROR
                Invalid value for 'elseInteger' declined by conditional composition constraint
                  - Condition: Failed
                    * Value for 'elseInteger' must not be smaller than 0
                  - Conditional branch failed:
                    * Invalid type for 'elseInteger': requires 'int', got 'double'
                ERROR,
            ],
            [
                ['ifInteger' => -1],
                <<<ERROR
                Invalid value for 'ifInteger' declined by conditional composition constraint
                  - Condition: Valid
                  - Conditional branch failed:
                    * Value for 'ifInteger' must not be smaller than 0
                ERROR,
            ],
            [
                ['multiTypeThenInteger' => 5.5],
                <<<ERROR
                Invalid value for 'multiTypeThenInteger' declined by conditional composition constraint
                  - Condition: Valid
                  - Conditional branch failed:
                    * Invalid type for 'multiTypeThenInteger': requires 'int', got 'double'
                ERROR,
            ],
            [['rangedThenInteger' => 0], "Value for 'rangedThenInteger' must not be smaller than 1"],
            [['rangedThenInteger' => 0.5], "Value for 'rangedThenInteger' must not be smaller than 1"],
            [
                ['notInteger' => 5],
                <<<ERROR
                Invalid value for 'notInteger' declined by composition constraint
                  Requires to match none composition element but matched 1 element
                  - Composition element #1: Valid
                ERROR,
            ],
            [
                ['notRangedInteger' => 5],
                <<<ERROR
                Invalid value for 'notRangedInteger' declined by composition constraint
                  Requires to match none composition element but matched 1 element
                  - Composition element #1: Valid
                ERROR,
            ],
            [
                ['anyOfAndNotInteger' => 5],
                <<<ERROR
                Invalid value for 'anyOfAndNotInteger' declined by composition constraint
                  Requires to match none composition element but matched 1 element
                  - Composition element #1: Valid
                ERROR,
            ],
        ];

        foreach ($invalidInputs as [$input, $expectedMessage]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [...$requiredInput, ...$input],
                ValidationException::class,
                $expectedMessage,
            );
        }
    }

    public static function nestedTypeConflictProvider(): iterable
    {
        $string = ['type' => 'string'];
        $conflict = ['allOf' => [['type' => 'number'], ['type' => 'array']]];

        $requirements = [
            'anyOf' => 'at least one composition element',
            'oneOf' => 'one composition element but matched 0 elements',
        ];
        foreach ($requirements as $keyword => $requirement) {
            yield $keyword => [
                [$keyword => [$string, $conflict]],
                ['text'],
                1,
                <<<MSG
                Invalid value for 'value' declined by composition constraint
                  Requires to match $requirement
                  - Composition element #1: Failed
                    * Invalid type for 'value': requires 'string', got 'integer'
                  - Composition element #2: Failed
                    * Invalid value for 'value' declined by composition constraint
                      Requires to match all composition elements but matched 1 element
                      - Composition element #1: Valid
                      - Composition element #2: Failed
                        * Invalid type for 'value': requires 'array', got 'integer'
                MSG,
            ];
        }

        yield 'not' => [['not' => $conflict], ['text', 1, []]];
        yield 'if' => [['if' => $conflict, 'then' => $string], [1, []]];
        yield 'then' => [
            ['if' => $string, 'then' => $conflict],
            [1],
            'text',
            <<<'MSG'
            Invalid value for 'value' declined by conditional composition constraint
              - Condition: Valid
              - Conditional branch failed:
                * Invalid value for 'value' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid type for 'value': requires 'float', got 'string'
                  - Composition element #2: Failed
                    * Invalid type for 'value': requires 'array', got 'string'
            MSG,
        ];
        yield 'else' => [
            ['if' => $string, 'else' => $conflict],
            ['text'],
            [],
            <<<'MSG'
            Invalid value for 'value' declined by conditional composition constraint
              - Condition: Failed
                * Invalid type for 'value': requires 'string', got 'array'
              - Conditional branch failed:
                * Invalid value for 'value' declined by composition constraint
                  Requires to match all composition elements but matched 1 element
                  - Composition element #1: Failed
                    * Invalid type for 'value': requires 'float', got 'array'
                  - Composition element #2: Valid
            MSG,
        ];
        yield 'object and array' => [
            ['oneOf' => [$string, ['type' => 'object', 'allOf' => [['type' => 'array']]]]],
            ['text'],
            [],
            <<<'MSG'
            Invalid value for 'value' declined by composition constraint
              Requires to match one composition element but matched 0 elements
              - Composition element #1: Failed
                * Invalid type for 'value': requires 'string', got 'array'
              - Composition element #2: Failed
                * Value for '%class%' is not allowed
            MSG,
        ];
    }

    #[DataProvider('nestedTypeConflictProvider')]
    public function testNestedTypeConflictOnlyRejectsTheContradictoryBranch(
        array $schema,
        array $accepted,
        mixed $rejected = null,
        ?string $message = null,
    ): void {
        $logger = new RecordingLogger();
        $className = $this->generateClass(
            json_encode(['type' => 'object', 'properties' => ['value' => $schema]], JSON_THROW_ON_ERROR),
            (new GeneratorConfiguration())->setCollectErrors(false)->setLogger($logger),
        );

        foreach ($accepted as $value) {
            $input = ['value' => $value];
            $this->assertSame($input, (new $className($input))->meta()->rawInput());
        }
        if ($message !== null) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['value' => $rejected],
                ValidationException::class,
                $message,
            );
        }
        $this->assertContains('warning', array_column($logger->getEntries(), 'level'));
    }

    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testNestedTypeConflictWithReferenceSibling(): void
    {
        $logger = new RecordingLogger();
        $className = $this->generateClassFromFile(
            'NestedReferenceTypeConflict.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setLogger($logger),
        );

        $input = ['value' => 'text', 'disjoint' => 'text', 'compatible' => [1]];
        $this->assertSame($input, (new $className($input))->meta()->rawInput());
        $this->assertContains('warning', array_column($logger->getEntries(), 'level'));
        foreach (['value', 'disjoint'] as $name) {
            foreach ([true, [1]] as $value) {
                $type = gettype($value);
                $this->assertInstantiationFailsWithMessage(
                    $className,
                    [$name => $value],
                    ValidationException::class,
                    <<<MSG
                    Invalid value for '$name' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Value for '$name' is not allowed
                      - Composition element #2: Failed
                        * Invalid type for '$name': requires 'string', got '$type'
                    MSG,
                );
            }
        }
    }

    public function testNestedTypeConflictAcrossOptionalPropertyDeclarations(): void
    {
        $logger = new RecordingLogger();
        $className = $this->generateClassFromFile(
            'NestedPropertyTypeConflict.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setLogger($logger),
        );

        foreach ([[], ['b' => 1, 'c' => true], ['b' => 'text', 'c' => true]] as $input) {
            $this->assertSame($input, (new $className($input))->meta()->rawInput());
        }
        $this->assertContains('warning', array_column($logger->getEntries(), 'level'));
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['b' => 1],
            ValidationException::class,
            <<<'MSG'
            Invalid value for '%class%' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Invalid value for '%class%' declined by composition constraint
                  Requires to match all composition elements but matched 1 element
                  - Composition element #1: Valid
                  - Composition element #2: Failed
                    * Invalid type for 'b': requires 'string', got 'integer'
              - Composition element #2: Failed
                * Missing required value for 'c'
            MSG,
        );
    }
}
