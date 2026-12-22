<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\CountingFormatValidator;
use PHPModelGenerator\Tests\Fixtures\RecordingLogger;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The values a schema lists itself (`const`, `enum`, `default`) are validated at generation time against the validators
 * of their property, the same validators the generated class runs. A value which can never be accepted is reported: an
 * enum value with a warning, a const, a default or an enum without any acceptable value with a SchemaException (a
 * warning inside a branch of an anyOf, oneOf, not, if, then or else, which only makes the branch dead).
 *
 * A property which can never be valid fails the generation whenever it is provided, also when it is optional: the
 * property of PropertyTemplate.json is optional, so every rejection pins that an optional property is no exception.
 *
 * The existing validators are executed instead of re-implementing the keywords: a re-implementation would drift from
 * the generated checks and miss the validators of custom drafts and formats. A validator which can't be executed on its
 * own (one rendered from a template, one referencing a generated class, everything after a filter) leaves the value
 * undecided, which is never reported.
 */
#[ApplicableDrafts]
class LiteralValueValidationTest extends AbstractPHPModelGeneratorTestCase
{
    private const string ENUM_VALUE_WARNING = "Enum value {value} of property '{property}' in file {file} violates"
        . ' {violation} and can never be accepted';

    private const string BRANCH_WARNING = "Composition branch at '{pointer}' of property '{property}' in file {file}"
        . ' can never be satisfied: {reason}';

    private const string NESTED_PROPERTY_WARNING = "Property '{property}' at '{pointer}' below the composition branch"
        . " at '{branch}' in file {file} can never be valid: {reason}";

    private const string NULL_DEFAULT_WARNING = "Null default of optional property '{property}' in file {file}"
        . ' violates {violation}: it is ignored, the property is null whenever it is not provided';

    private const string NESTED_DEFAULT_WARNING = "Invalid default value {value} for property '{property}' at"
        . " '{pointer}' below the composition branch at '{branch}' in file {file}: it violates {violation}";

    #[DataProvider('unacceptableValueDataProvider')]
    public function testValueWhichCanNeverBeAcceptedIsRejected(
        string $propertySchema,
        string $expectedMessage,
    ): void {
        $this->expectSchemaException($expectedMessage);

        $this->generateClassFromFileTemplate(
            'PropertyTemplate.json',
            [$propertySchema],
            escape: false,
        );
    }

    public static function unacceptableValueDataProvider(): array
    {
        $constViolation = "Property 'property' in file {file} can never be valid: its const %s violates %s";
        $defaultViolation = "Invalid default value %s for property 'property' in file {file}: it violates %s";
        $enumViolation = "Property 'property' in file {file} can never be valid: every enum value violates the schema"
            . ' of the property: %s';

        return [
            'const of another type' => [
                '{"type": "integer", "const": "a"}',
                sprintf($constViolation, '"a"', "'type' 'integer'"),
            ],
            'fractional const of an integer' => [
                '{"type": "integer", "const": 5.5}',
                sprintf($constViolation, '5.5', "'type' 'integer'"),
            ],
            'const too short' => [
                '{"type": "string", "const": "ab", "minLength": 3}',
                sprintf($constViolation, '"ab"', "'minLength' 3"),
            ],
            'const no multiple' => [
                '{"type": "integer", "const": 6, "multipleOf": 4}',
                sprintf($constViolation, '6', "'multipleOf' 4"),
            ],
            'const not matching the pattern' => [
                '{"type": "string", "const": "abc", "pattern": "^x"}',
                sprintf($constViolation, '"abc"', "'pattern' \"^x\""),
            ],
            'untyped const below the minimum' => [
                '{"const": 5, "minimum": 10}',
                sprintf($constViolation, '5', "'minimum' 10"),
            ],
            'const not listed by the enum' => [
                '{"const": 5, "enum": [1, 2]}',
                sprintf($constViolation, '5', "'enum' [1,2]"),
            ],
            'enum without a value of the type' => [
                '{"type": "integer", "enum": ["a", "b"]}',
                sprintf($enumViolation, "\"a\" ('type' 'integer'), \"b\" ('type' 'integer')"),
            ],
            // The numeric types: a number accepts no string, an integer no fractional float, a number retyped to
            // int | float by its anyOf (see NumericLiteralEqualityTest) neither.
            'number enum without a number' => [
                '{"type": "number", "enum": ["a", "b"]}',
                sprintf($enumViolation, "\"a\" ('type' 'number'), \"b\" ('type' 'number')"),
            ],
            'integer or number enum without a number' => [
                '{"type": ["integer", "number"], "enum": ["a", "b"]}',
                sprintf(
                    $enumViolation,
                    "\"a\" ('type' ['integer', 'number']), \"b\" ('type' ['integer', 'number'])",
                ),
            ],
            'retyped number enum without a number' => [
                '{"type": "number", "anyOf": [{"type": "integer"}, {"type": "number"}], "enum": ["a", "b"]}',
                sprintf(
                    $enumViolation,
                    "\"a\" ('type' ['integer', 'number']), \"b\" ('type' ['integer', 'number'])",
                ),
            ],
            'integer enum with only fractional floats' => [
                '{"type": "integer", "enum": [1.5, 2.5]}',
                sprintf($enumViolation, "1.5 ('type' 'integer'), 2.5 ('type' 'integer')"),
            ],
            'string const of a number' => [
                '{"type": "number", "const": "a"}',
                sprintf($constViolation, '"a"', "'type' 'number'"),
            ],
            'string const of an integer or number' => [
                '{"type": ["integer", "number"], "const": "a"}',
                sprintf($constViolation, '"a"', "'type' ['integer', 'number']"),
            ],
            'string const of a retyped number' => [
                '{"type": "number", "anyOf": [{"type": "integer"}, {"type": "number"}], "const": "a"}',
                sprintf($constViolation, '"a"', "'type' ['integer', 'number']"),
            ],
            'default too short' => [
                '{"type": "string", "minLength": 3, "default": "ab"}',
                sprintf($defaultViolation, '"ab"', "'minLength' 3"),
            ],
            // The int 11 is no string: the enum compares strictly.
            'default not listed by the enum' => [
                '{"enum": [10, "11"], "default": 11}',
                sprintf($defaultViolation, '11', "'enum' [10,\"11\"]"),
            ],
            // Every allOf branch has to hold, so a branch which can't be satisfied fails the property.
            'const in an allOf branch' => [
                '{"type": "string", "allOf": [{"const": "a", "minLength": 2}]}',
                "Composition branch at '/properties/property/allOf/0' of property 'property' in file {file} can"
                    . " never be satisfied: its const \"a\" violates 'minLength' 2",
            ],
            // Every anyOf / oneOf branch is dead, so no value can be valid, like when every branch type is disjoint
            // from the declared type. Reporting a warning per branch only was rejected: the class rejected every value.
            'every anyOf branch dead through its const' => [
                '{"type": "string", "anyOf": [{"const": 1}, {"const": 2}]}',
                "Property 'property' in file {file} can never be valid: no anyOf branch can be satisfied: #1 (its const"
                    . " 1 violates 'type' 'string'), #2 (its const 2 violates 'type' 'string')",
            ],
            'every oneOf branch dead through its enum' => [
                '{"type": "string", "oneOf": [{"enum": [1, 2]}, {"minLength": 2, "enum": ["a"]}]}',
                "Property 'property' in file {file} can never be valid: no oneOf branch can be satisfied: #1 (every"
                    . " enum value violates the schema of the property: 1 ('type' 'string'), 2 ('type' 'string')), #2"
                    . " (every enum value violates the schema of the property: \"a\" ('minLength' 2))",
            ],
            // A branch dead through its type counts like a branch dead through its value.
            'every oneOf branch dead through its type or its const' => [
                '{"type": "string", "oneOf": [{"type": "integer"}, {"const": 2}]}',
                "Property 'property' in file {file} can never be valid: no oneOf branch can be satisfied: #1 (its type"
                    . " 'integer' does not overlap the declared type 'string'), #2 (its const 2 violates 'type'"
                    . " 'string')",
            ],
            'then and else dead through their const' => [
                '{"type": "string", "if": {"minLength": 2}, "then": {"const": 1}, "else": {"const": 2}}',
                "Property 'property' in file {file} can never be valid: neither the then nor the else branch can be"
                    . " satisfied: then (its const 1 violates 'type' 'string'), else (its const 2 violates 'type'"
                    . " 'string')",
            ],
            // A false branch accepts no value, so it counts as dead like a branch dead through its values.
            'every anyOf branch dead through false or its const' => [
                '{"type": "string", "anyOf": [false, {"const": 1}]}',
                "Property 'property' in file {file} can never be valid: no anyOf branch can be satisfied: #1 (it is"
                    . " false and accepts no value), #2 (its const 1 violates 'type' 'string')",
            ],
            'then false and else dead through its const' => [
                '{"type": "string", "if": {"minLength": 2}, "then": false, "else": {"const": 1}}',
                "Property 'property' in file {file} can never be valid: neither the then nor the else branch can be"
                    . " satisfied: then (it is false and accepts no value), else (its const 1 violates 'type'"
                    . " 'string')",
            ],
            // A branch which is the not of a schema accepting every value accepts no value either.
            'every oneOf branch dead through a not of the empty schema or its enum' => [
                '{"type": "string", "oneOf": [{"not": {}}, {"enum": [1, 2]}]}',
                "Property 'property' in file {file} can never be valid: no oneOf branch can be satisfied: #1 (its not"
                    . " schema accepts every value), #2 (every enum value violates the schema of the property: 1"
                    . " ('type' 'string'), 2 ('type' 'string'))",
            ],
            'every anyOf branch dead through a not of true or its const' => [
                '{"type": "string", "anyOf": [{"not": true}, {"const": 1}]}',
                "Property 'property' in file {file} can never be valid: no anyOf branch can be satisfied: #1 (its not"
                    . " schema accepts every value), #2 (its const 1 violates 'type' 'string')",
            ],
            // A denial nested in a branch counts as well, once a branch is dead through a contradiction.
            'every anyOf branch dead through a nested denial or its const' => [
                '{"type": "string", "anyOf": [{"allOf": [false]}, {"const": 1}]}',
                "Property 'property' in file {file} can never be valid: no anyOf branch can be satisfied: #1 (allOf"
                    . " branch #1 can never be satisfied: it is false and accepts no value), #2 (its const 1 violates"
                    . " 'type' 'string')",
            ],
            // The composition of an object property belongs to the schema of the object, which is named like its
            // class, as by the check of the types of the branches.
            'every anyOf branch of an object property dead through its const' => [
                '{"type": "object", "anyOf": [{"const": 1}, {"const": 2}]}',
                "Property '{class}' in file {file} can never be valid: no anyOf branch can be satisfied: #1 (its const"
                    . " 1 violates 'type' 'object'), #2 (its const 2 violates 'type' 'object')",
            ],
        ];
    }

    /**
     * The compositions of the schema itself are validated like the ones of a property: the class rejected every object
     * while only a warning per branch was reported. The schema is named like the class, as by the check of the types of
     * the branches.
     */
    #[DataProvider('unsatisfiableSchemaCompositionDataProvider')]
    public function testCompositionOfTheSchemaWithoutASatisfiableBranchIsRejected(
        string $composition,
        string $reason,
    ): void {
        $this->expectSchemaException("Property '{class}' in file {file} can never be valid: $reason");

        $this->generateClassFromFileTemplate('SchemaCompositionTemplate.json', [$composition], escape: false);
    }

    public static function unsatisfiableSchemaCompositionDataProvider(): array
    {
        return [
            'anyOf dead through its values' => [
                '"anyOf": [{"const": 1}, {"enum": [2, 3]}]',
                "no anyOf branch can be satisfied: #1 (its const 1 violates 'type' 'object'), #2 (every enum value"
                    . " violates the schema of the property: 2 ('type' 'object'), 3 ('type' 'object'))",
            ],
            'oneOf dead through false and its const' => [
                '"oneOf": [false, {"const": 1}]',
                "no oneOf branch can be satisfied: #1 (it is false and accepts no value), #2 (its const 1 violates"
                    . " 'type' 'object')",
            ],
            'then and else dead through their const' => [
                '"if": {"required": ["kind"]}, "then": {"const": 1}, "else": {"const": 2}',
                "neither the then nor the else branch can be satisfied: then (its const 1 violates 'type' 'object'),"
                    . " else (its const 2 violates 'type' 'object')",
            ],
        ];
    }

    /**
     * A schema accepting no value on its own (false, the not of a schema accepting every value, an allOf with a false
     * branch) is how a property is forbidden: it only makes a branch holding it dead, the property itself isn't
     * reported. Rejecting it was ruled out: `{"not": {}}` is the common way to deny a property. That an absent property
     * with a `not` is accepted is pinned by ComposedNotTest::testNotProvidedOptionalPropertyWithNotIsValid().
     */
    #[DataProvider('forbiddenPropertyDataProvider')]
    public function testForbiddenPropertyIsNotReported(string $propertySchema): void
    {
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFileTemplate(
            'PropertyTemplate.json',
            [$propertySchema],
            (new GeneratorConfiguration())->setLogger($recordingLogger)->setCollectErrors(false),
            escape: false,
        );

        $this->assertSame([], $this->collectWarnings($recordingLogger, self::BRANCH_WARNING, ['pointer']));

        $this->expectException(ValidationException::class);

        new $className(['property' => 'value']);
    }

    public static function forbiddenPropertyDataProvider(): array
    {
        return [
            'not of the empty schema' => ['{"not": {}}'],
            'not of true' => ['{"not": true}'],
            'allOf with a false branch' => ['{"allOf": [false]}'],
            // Every branch is a denial: the composition denies the property like false, which its factory warns about.
            'anyOf of denials only' => ['{"anyOf": [false, {"not": {}}, {"allOf": [false]}]}'],
        ];
    }

    /**
     * A required property is always provided, so its null default contradicts the schema like any other invalid
     * default, also with implicit null, which doesn't apply to a required property.
     */
    #[DataProvider('requiredNullDefaultDataProvider')]
    public function testNullDefaultOfARequiredPropertyRejectingNullIsRejected(
        string $propertySchema,
        string $violation,
    ): void {
        $this->expectSchemaException(
            "Invalid default value null for property 'property' in file {file}: it violates $violation",
        );

        $this->generateClassFromFileTemplate('RequiredPropertyTemplate.json', [$propertySchema], escape: false);
    }

    public static function requiredNullDefaultDataProvider(): array
    {
        return [
            'null default of a typed enum' => [
                '{"type": "string", "enum": ["a", "b"], "default": null}',
                "'type' 'string'",
            ],
            'null default of a string' => ['{"type": "string", "minLength": 2, "default": null}', "'type' 'string'"],
        ];
    }

    /**
     * Without implicit null an optional property rejects null, so its null default violates the schema. The generated
     * class doesn't assign a null default, a property which isn't provided is null anyway, so the default changes
     * nothing and is reported with a warning (typedEnum, untypedEnum, string). Failing the generation was rejected: a
     * null default is the common way to document "no value", and the class behaves exactly like the schema without it.
     * Treating a null default as "no default" (not reporting it) was rejected as well: the schema states a value the
     * property rejects.
     *
     * A null default isn't rendered, so it is carried by the property like every other default: the property of a
     * reference with sibling keywords (Draft 2019-09 on) is built from the siblings, which don't declare it, and the
     * null default of the definition is reported for the referencing property (reference).
     *
     * The null of the enum of an optional property is reported like the one of a required property (enumWithNull).
     */
    public function testNullLiteralsOfOptionalPropertiesRejectingNullAreReportedWithoutImplicitNull(): void
    {
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFile(
            'OptionalNullLiteralsWithoutImplicitNull.json',
            (new GeneratorConfiguration())->setLogger($recordingLogger),
            implicitNull: false,
        );

        $this->assertEqualsCanonicalizing(
            [
                ['typedEnum', "'type' 'string'"],
                ['untypedEnum', "'enum' [\"a\",\"b\"]"],
                ['string', "'type' 'string'"],
                ['reference', "'type' 'string'"],
            ],
            $this->collectWarnings($recordingLogger, self::NULL_DEFAULT_WARNING, ['property', 'violation']),
        );
        $this->assertSame(
            [['null', 'enumWithNull', "'type' 'string'"]],
            $this->collectWarnings($recordingLogger, self::ENUM_VALUE_WARNING, ['value', 'property', 'violation']),
        );

        $object = new $className([]);

        foreach (['getTypedEnum', 'getUntypedEnum', 'getString', 'getReference'] as $getter) {
            $this->assertNull($object->$getter(), $getter);
        }
    }

    /**
     * A definition which can never be valid is reported with its pointer, as it is rejected wherever it is referenced:
     * naming the referencing property instead was rejected, the property may still be satisfiable (through another
     * anyOf branch) and the message named whichever property referenced the definition first.
     */
    #[DataProvider('unacceptableLiteralOfADefinitionDataProvider')]
    public function testLiteralOfADefinitionWhichCanNeverBeAcceptedNamesTheDefinition(string $propertySchema): void
    {
        $this->expectSchemaException(
            "Definition at '/\$defs/definition' referenced by property 'property' in file {file} can never be valid:"
                . " its const \"a\" violates 'minLength' 2",
        );

        $this->generateClassFromFileTemplate(
            'ReferenceTemplate.json',
            ['{"type": "string", "const": "a", "minLength": 2}', $propertySchema],
            escape: false,
        );
    }

    public static function unacceptableLiteralOfADefinitionDataProvider(): array
    {
        return [
            'referenced by the property' => ['{"$ref": "#/$defs/definition"}'],
            'referenced in an anyOf branch' => ['{"anyOf": [{"$ref": "#/$defs/definition"}, {"type": "integer"}]}'],
            'referenced in an allOf branch' => ['{"allOf": [{"$ref": "#/$defs/definition"}, {"type": "string"}]}'],
            'referenced by the items' => ['{"type": "array", "items": {"$ref": "#/$defs/definition"}}'],
        ];
    }

    /**
     * A definition referenced by an optional and by a required property becomes two properties with different
     * validators: with implicit null the optional one accepts the null of the enum, the required one accepts no value.
     * Each of them is validated, whichever is processed first. Validating a definition once per pointer was rejected:
     * when the optional reference came first, the required one was never validated and its class rejected every value.
     */
    #[DataProvider('definitionReferencedTwiceDataProvider')]
    public function testDefinitionReferencedInDifferentContextsIsValidatedInEachContext(
        string $firstProperty,
        string $secondProperty,
    ): void {
        $this->expectSchemaException(
            "Definition at '/\$defs/definition' referenced by property 'mandatory' in file {file} can never be valid:"
                . " every enum value violates the schema of the property: null ('type' 'string')",
        );

        $this->generateClassFromFileTemplate(
            'DefinitionReferencedTwiceTemplate.json',
            [$firstProperty, $secondProperty],
            escape: false,
        );
    }

    public static function definitionReferencedTwiceDataProvider(): array
    {
        return [
            'optional reference first' => ['optional', 'mandatory'],
            'required reference first' => ['mandatory', 'optional'],
        ];
    }

    /**
     * From Draft 2019-09 on, the keywords beside a `$ref` apply together with the referenced definition, so the
     * literals of the definition are checked against the keywords beside the reference and a literal beside the
     * reference against the keywords of the definition. A violated keyword of the definition is named with its value
     * from the definition, as the schema of the referencing property doesn't contain it.
     */
    #[DataProvider('unacceptableLiteralOfAReferenceDataProvider')]
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testLiteralOfAReferenceWhichCanNeverBeAcceptedIsRejected(
        string $definitionSchema,
        string $propertySchema,
        string $expectedMessage,
    ): void {
        $this->expectSchemaException($expectedMessage);

        $this->generateClassFromFileTemplate(
            'ReferenceTemplate.json',
            [$definitionSchema, $propertySchema],
            escape: false,
        );
    }

    public static function unacceptableLiteralOfAReferenceDataProvider(): array
    {
        return [
            'const of the definition violating a sibling keyword' => [
                '{"type": "string", "const": "a"}',
                '{"$ref": "#/$defs/definition", "minLength": 2}',
                "Property 'property' in file {file} can never be valid: its const \"a\" violates 'minLength' 2",
            ],
            'enum of the definition violating a sibling keyword' => [
                '{"type": "string", "enum": ["a", "b"]}',
                '{"$ref": "#/$defs/definition", "minLength": 2}',
                "Property 'property' in file {file} can never be valid: every enum value violates the schema of the"
                    . " property: \"a\" ('minLength' 2), \"b\" ('minLength' 2)",
            ],
            'sibling const violating a keyword of the definition' => [
                '{"type": "string", "minLength": 2}',
                '{"$ref": "#/$defs/definition", "const": "a"}',
                "Property 'property' in file {file} can never be valid: its const \"a\" violates 'minLength' 2",
            ],
            'sibling default violating a keyword of the definition' => [
                '{"type": "string", "minLength": 2}',
                '{"$ref": "#/$defs/definition", "default": "a"}',
                "Invalid default value \"a\" for property 'property' in file {file}: it violates 'minLength' 2",
            ],
        ];
    }

    /**
     * Every enum value which can never be accepted is reported, the acceptable ones are not, and a value whose
     * validators can't all be executed is undecided and not reported:
     *
     * - integerEnumWithIntegralFloat: 1.0 is the JSON number 1, which the integer property accepts.
     * - optionalEnumWithNull: implicit null makes null valid for an optional property, not for requiredEnumWithNull.
     * - emailEnum: the format validator is executed like any other validator.
     * - filteredEnum: the minLength after the trim filter is not executed, so " ab " is undecided (trimmed it is too
     *   short); the type check before the filter rejects 5.
     * - objectEnum: an object value becomes an instance of a generated class, which doesn't exist yet: undecided.
     * - anyOfBranchConst: a branch which can't be satisfied is only dead, so it is reported with a warning.
     * - firstSharedEnum / secondSharedEnum: each name a definition is referenced by holds a property of its own (see
     *   SchemaDefinition::resolveReference()), so the enum value of the definition is reported for each of them.
     * - filteredDefault: like filteredEnum, the default is only checked up to the filter, so it is accepted.
     * - optionalNullDefault: the null default of an optional property is acceptable with implicit null (without
     *   implicit null it is reported, see
     *   testNullLiteralsOfOptionalPropertiesRejectingNullAreReportedWithoutImplicitNull).
     * - oneOfNullDefault, oneOfEnumWithNull, conditionalNullDefault: the anyOf / oneOf / if of an optional property
     *   with implicit null is skipped for null, so a null default or enum value is acceptable. Evaluating null through
     *   the branches was rejected: both oneOf branches accept the implicit null, so null "matched 2 branches", and the
     *   then branch rejected it, although the generated class never runs the composition for null.
     *
     * Compositions and array items are evaluated through their branch and item properties, combined like the keyword
     * combines them: a value violating an allOf branch (allOfViolated), matching no oneOf branch (oneOfNoMatch) or
     * failing the else branch selected by a failing if (elseViolated) is reported. A branch which can't be evaluated
     * (a `contains`, rendered from a template) leaves the value undecided, so an allOf, anyOf, oneOf, not, if or array
     * item depending on it reports nothing. A value which is no list is no business of `items` (untypedItems): only
     * the type check could reject it.
     */
    public function testEnumValuesWhichCanNeverBeAcceptedAreReported(): void
    {
        $recordingLogger = new RecordingLogger();

        $this->generateClassFromFile(
            'UnacceptableEnumValues.json',
            (new GeneratorConfiguration())->setLogger($recordingLogger),
        );

        $this->assertEqualsCanonicalizing(
            [
                ['"a"', 'integerEnumWithForeignValues', "'type' 'integer'"],
                ['1.5', 'integerEnumWithForeignValues', "'type' 'integer'"],
                ['"a"', 'stringEnumWithMinLength', "'minLength' 2"],
                ['1', 'numberEnumWithRange', "'minimum' 2"],
                ['3', 'numberEnumWithRange', "'maximum' 2.5"],
                ['null', 'requiredEnumWithNull', "'type' 'string'"],
                ['"x"', 'emailEnum', "'format' \"email\""],
                ['5', 'filteredEnum', "'type' 'string'"],
                ['"a"', 'anyOfEnum', "'anyOf' (no branch matches)"],
                ['"xbb"', 'oneOfEnum', "'oneOf' (2 branches match)"],
                ['"a"', 'notEnum', "'not'"],
                ['20', 'conditionalEnum', "'maximum' 15 in the then branch"],
                ['["a"]', 'arrayEnum', "'type' 'integer' of item #1"],
                ['5', 'multiTypeEnum', "'type' ['object', 'string']"],
                ['"a"', 'firstSharedEnum', "'type' 'integer'"],
                ['"a"', 'secondSharedEnum', "'type' 'integer'"],
                ['"a"', 'allOfViolated', "'minLength' 2 in allOf branch #1"],
                ['"a"', 'oneOfNoMatch', "'oneOf' (no branch matches)"],
                ['1', 'elseViolated', "'minimum' 5 in the else branch"],
            ],
            $this->collectWarnings($recordingLogger, self::ENUM_VALUE_WARNING, ['value', 'property', 'violation']),
        );

        $this->assertSame(
            [
                [
                    '/properties/anyOfBranchConst/anyOf/0',
                    'anyOfBranchConst',
                    "its const \"a\" violates 'minLength' 2",
                ],
            ],
            $this->collectWarnings($recordingLogger, self::BRANCH_WARNING, ['pointer', 'property', 'reason']),
        );
    }

    /**
     * A schema below a branch of an anyOf, oneOf, not, if, then or else only makes that branch dead, also when it is a
     * property of an object (or the items of an array) inside the branch: the other branches still accept the value,
     * so it is reported with a warning naming the branch. Failing the generation was rejected: the property of a oneOf
     * variant (kind) was reported as "can never be valid", although the other variant accepts it.
     *
     * - objectInAnyOf / itemsInOneOf / root oneOf: a const, an enum of a property of the branch.
     * - defaultInAnyOf: an invalid default of a property of the branch.
     * - deadAnyOfInAnyOfBranch: an anyOf whose branches are all dead is reported for the branch enclosing it.
     */
    public function testValuesBelowANonAllOfBranchAreReportedWithAWarning(): void
    {
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFile(
            'ValuesBelowCompositionBranches.json',
            (new GeneratorConfiguration())->setLogger($recordingLogger),
        );

        $this->assertEqualsCanonicalizing(
            [
                [
                    'kind',
                    '/properties/objectInAnyOf/anyOf/0/properties/kind',
                    '/properties/objectInAnyOf/anyOf/0',
                    "its const 5 violates 'type' 'string'",
                ],
                [
                    'itemsInOneOf',
                    '/properties/itemsInOneOf/oneOf/0/items',
                    '/properties/itemsInOneOf/oneOf/0',
                    "every enum value violates the schema of the property: \"a\" ('type' 'integer'), \"b\" ('type'"
                        . " 'integer')",
                ],
                ['kind', '/oneOf/0/properties/kind', '/oneOf/0', "its const 1 violates 'type' 'string'"],
            ],
            $this->collectWarnings(
                $recordingLogger,
                self::NESTED_PROPERTY_WARNING,
                ['property', 'pointer', 'branch', 'reason'],
            ),
        );

        $this->assertSame(
            [
                [
                    '0',
                    'size',
                    '/properties/defaultInAnyOf/anyOf/0/properties/size',
                    '/properties/defaultInAnyOf/anyOf/0',
                    "'minimum' 1",
                ],
            ],
            $this->collectWarnings(
                $recordingLogger,
                self::NESTED_DEFAULT_WARNING,
                ['value', 'property', 'pointer', 'branch', 'violation'],
            ),
        );

        $this->assertEqualsCanonicalizing(
            [
                [
                    '/properties/deadAnyOfInAnyOfBranch/anyOf/0/anyOf/0',
                    'deadAnyOfInAnyOfBranch',
                    "its const 1 violates 'type' 'string'",
                ],
                [
                    '/properties/deadAnyOfInAnyOfBranch/anyOf/0/anyOf/1',
                    'deadAnyOfInAnyOfBranch',
                    "its const 2 violates 'type' 'string'",
                ],
                [
                    '/properties/deadAnyOfInAnyOfBranch/anyOf/0',
                    'deadAnyOfInAnyOfBranch',
                    "no anyOf branch can be satisfied: #1 (its const 1 violates 'type' 'string'), #2 (its const 2"
                        . " violates 'type' 'string')",
                ],
                [
                    '/properties/deadObjectAnyOfInAnyOfBranch/anyOf/0/anyOf/0',
                    'nested class',
                    "its const 1 violates 'type' 'object'",
                ],
                [
                    '/properties/deadObjectAnyOfInAnyOfBranch/anyOf/0/anyOf/1',
                    'nested class',
                    "its const 2 violates 'type' 'object'",
                ],
                [
                    '/properties/deadObjectAnyOfInAnyOfBranch/anyOf/0',
                    'nested class',
                    "no anyOf branch can be satisfied: #1 (its const 1 violates 'type' 'object'), #2 (its const 2"
                        . " violates 'type' 'object')",
                ],
            ],
            array_map(
                // The composition of an object belongs to the schema of the object, which is named like its class.
                function (array $warning): array {
                    if (str_starts_with($warning[0], '/properties/deadObjectAnyOfInAnyOfBranch/')) {
                        $this->assertMatchesRegularExpression('/^\w+_DeadObjectAnyOfInAnyOfBranch\w+$/', $warning[1]);
                        $warning[1] = 'nested class';
                    }

                    return $warning;
                },
                $this->collectWarnings($recordingLogger, self::BRANCH_WARNING, ['pointer', 'property', 'reason']),
            ),
        );

        // The other branches still accept their values.
        $object = new $className([
            'kind' => 'b',
            'objectInAnyOf' => 'text',
            'itemsInOneOf' => 'text',
            'defaultInAnyOf' => 'text',
            'deadAnyOfInAnyOfBranch' => 5,
            'deadObjectAnyOfInAnyOfBranch' => 7,
        ]);
        $this->assertSame('b', $object->getKind());
        $this->assertSame('text', $object->getObjectInAnyOf());
        $this->assertSame(5, $object->getDeadAnyOfInAnyOfBranch());
        $this->assertSame(7, $object->getDeadObjectAnyOfInAnyOfBranch());
    }

    /**
     * The validators of the property run at generation time, so a custom format validator is called with the values of
     * the schema and an enum value it rejects is reported. The validation is enabled by default.
     */
    public function testCustomFormatValidatorIsCalledWithTheValuesOfTheSchemaAtGenerationTime(): void
    {
        $this->assertTrue((new GeneratorConfiguration())->isGenerationTimeValueValidationEnabled());

        CountingFormatValidator::reset();
        $recordingLogger = new RecordingLogger();

        $this->generateClassFromFile(
            'CustomFormatEnum.json',
            (new GeneratorConfiguration())
                ->setLogger($recordingLogger)
                ->addFormat('counted', new CountingFormatValidator()),
        );

        $this->assertEqualsCanonicalizing(['valid', 'invalid'], CountingFormatValidator::getValidatedValues());
        $this->assertSame(
            [['"invalid"', 'countedFormat', "'format' \"counted\""]],
            $this->collectWarnings($recordingLogger, self::ENUM_VALUE_WARNING, ['value', 'property', 'violation']),
        );
    }

    /**
     * With the generation-time value validation disabled no validator code runs during the generation: values which can
     * never be accepted are neither reported with a warning nor rejected with a SchemaException, and a custom format
     * validator isn't called. The generated class still rejects the values at runtime.
     */
    public function testValuesAreNotValidatedWithTheGenerationTimeValueValidationDisabled(): void
    {
        CountingFormatValidator::reset();
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFile(
            'ValuesNotValidatedAtGenerationTime.json',
            (new GeneratorConfiguration())
                ->setLogger($recordingLogger)
                ->addFormat('counted', new CountingFormatValidator())
                ->setGenerationTimeValueValidation(false),
        );

        $this->assertSame(
            [],
            array_filter(
                $recordingLogger->getEntries(),
                static fn(array $entry): bool => $entry['level'] === 'warning',
            ),
        );
        $this->assertSame([], CountingFormatValidator::getValidatedValues());

        $object = new $className(['defaultOfAnotherType' => 1, 'defaultTooShort' => 'abc']);
        $this->assertSame(1, $object->getDefaultOfAnotherType());
        $this->assertSame('abc', $object->getDefaultTooShort());
        $this->assertSame([], CountingFormatValidator::getValidatedValues());

        // Not provided, the invalid defaults are validated like provided values and rejected.
        try {
            new $className([]);
            $this->fail('The invalid defaults were not rejected');
        } catch (ErrorRegistryException $exception) {
            $this->assertSame(
                <<<'MSG'
                Invalid type for 'defaultOfAnotherType': requires 'int', got 'string'
                Value for 'defaultTooShort' must not be shorter than 3
                MSG,
                $exception->getMessage(),
            );
        }

        $this->expectException(ErrorRegistryException::class);
        $this->expectExceptionMessage("Value for 'countedFormat' must match the format 'counted'");

        new $className(['defaultOfAnotherType' => 1, 'defaultTooShort' => 'abc', 'countedFormat' => 'invalid']);
    }

    /**
     * Only the values of the schema are left unchecked: the type conflicts of a composition are detected from the
     * declared types without running validator code, so they are rejected with the value validation disabled as well.
     */
    public function testDeclaredTypeConflictIsRejectedWithTheGenerationTimeValueValidationDisabled(): void
    {
        $this->expectSchemaException(
            "Property 'property' is declared with type 'string' which conflicts with the type 'integer' of allOf branch"
                . ' #1 (file {file}): allOf requires all constraints to hold simultaneously, making this schema'
                . ' unsatisfiable',
        );

        $this->generateClassFromFileTemplate(
            'PropertyTemplate.json',
            ['{"type": "string", "allOf": [{"type": "integer"}]}'],
            (new GeneratorConfiguration())->setGenerationTimeValueValidation(false),
            escape: false,
        );
    }

    /**
     * Expects the SchemaException with the complete $expectedMessage, in which {file} stands for the path of the schema
     * file and {class} for a generated class name, followed by the position the exception appends.
     */
    private function expectSchemaException(string $expectedMessage): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . str_replace(
                [preg_quote('{file}', '/'), preg_quote('{class}', '/')],
                ['\S+\.json', '\w+'],
                preg_quote($expectedMessage, '/'),
            ) . ' at line \d+, column \d+$/',
        );
    }

    /**
     * @param string[] $contextKeys
     *
     * @return array<int, string[]> the given context values of every warning with the message template, after asserting
     *                              that each names the schema file of the test
     */
    private function collectWarnings(RecordingLogger $recordingLogger, string $message, array $contextKeys): array
    {
        $warnings = [];

        foreach ($recordingLogger->getEntries() as $entry) {
            if ($entry['level'] !== 'warning' || $entry['message'] !== $message) {
                continue;
            }

            $this->assertSchemaFileOfThisTest($entry['context']['file'] ?? null);
            $warnings[] = array_map(
                static fn(string $contextKey): mixed => $entry['context'][$contextKey] ?? null,
                $contextKeys,
            );
        }

        return $warnings;
    }
}
