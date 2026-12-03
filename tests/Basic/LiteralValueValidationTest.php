<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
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

    #[DataProvider('unacceptableValueDataProvider')]
    public function testValueWhichCanNeverBeAcceptedIsRejected(
        string $propertySchema,
        string $expectedMessage,
        bool $implicitNull = true,
    ): void {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . str_replace(preg_quote('{file}', '/'), '\S+\.json', preg_quote($expectedMessage, '/'))
                . ' at line \d+, column \d+$/',
        );

        $this->generateClassFromFileTemplate(
            'PropertyTemplate.json',
            [$propertySchema],
            escape: false,
            implicitNull: $implicitNull,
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
            // An explicit null default is a value like any other: without implicit null the optional property
            // rejects null. Treating a null default as "no default" was rejected: it skipped exactly these checks.
            'null default of a typed enum' => [
                '{"type": "string", "enum": ["a", "b"], "default": null}',
                sprintf($defaultViolation, 'null', "'type' 'string'"),
                false,
            ],
            'null default of an untyped enum' => [
                '{"enum": ["a", "b"], "default": null}',
                sprintf($defaultViolation, 'null', "'enum' [\"a\",\"b\"]"),
                false,
            ],
            'null default of a string' => [
                '{"type": "string", "minLength": 2, "default": null}',
                sprintf($defaultViolation, 'null', "'type' 'string'"),
                false,
            ],
            // Every allOf branch has to hold, so a branch which can't be satisfied fails the property.
            'const in an allOf branch' => [
                '{"type": "string", "allOf": [{"const": "a", "minLength": 2}]}',
                "Composition branch at '/properties/property/allOf/0' of property 'property' in file {file} can"
                    . " never be satisfied: its const \"a\" violates 'minLength' 2",
            ],
            // Only the composition directly enclosing a schema absorbs its failure: a property of an object inside an
            // anyOf branch fails the generation like a top-level property, although the branch still matches every
            // object without the property. Warning instead was rejected: an impossible property is almost always an
            // authoring error, and the branch would silently be narrowed to the objects omitting it.
            'const on a property of an object inside an anyOf branch' => [
                '{"anyOf": [{"type": "object", "properties": {"kind": {"type": "string", "const": 5}}},'
                    . ' {"type": "string"}]}',
                "Property 'kind' in file {file} can never be valid: its const 5 violates 'type' 'string'",
            ],
        ];
    }

    /**
     * A definition which can never be valid is reported with its pointer, as it is rejected wherever it is referenced:
     * naming the referencing property instead was rejected, the property may still be satisfiable (through another
     * anyOf branch) and the message named whichever property referenced the definition first.
     */
    #[DataProvider('unacceptableLiteralOfADefinitionDataProvider')]
    public function testLiteralOfADefinitionWhichCanNeverBeAcceptedNamesTheDefinition(string $propertySchema): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . str_replace(
                preg_quote('{file}', '/'),
                '\S+\.json',
                preg_quote(
                    "Definition at '/\$defs/definition' referenced by property 'property' in file {file} can never be"
                        . " valid: its const \"a\" violates 'minLength' 2",
                    '/',
                ),
            ) . ' at line \d+, column \d+$/',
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
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . str_replace(
                preg_quote('{file}', '/'),
                '\S+\.json',
                preg_quote(
                    "Definition at '/\$defs/definition' referenced by property 'mandatory' in file {file} can never"
                        . " be valid: every enum value violates the schema of the property: null ('type' 'string')",
                    '/',
                ),
            ) . ' at line \d+, column \d+$/',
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
        bool $implicitNull = true,
    ): void {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . str_replace(preg_quote('{file}', '/'), '\S+\.json', preg_quote($expectedMessage, '/'))
                . ' at line \d+, column \d+$/',
        );

        $this->generateClassFromFileTemplate(
            'ReferenceTemplate.json',
            [$definitionSchema, $propertySchema],
            escape: false,
            implicitNull: $implicitNull,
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
            // A null default isn't rendered, so it is carried by the property like every other default: the
            // property of a reference with sibling keywords is built from the siblings, which don't declare it.
            'null default of the definition violating its type' => [
                '{"type": "string", "default": null}',
                '{"$ref": "#/$defs/definition", "minLength": 1}',
                "Invalid default value null for property 'property' in file {file}: it violates 'type' 'string'",
                false,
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
     * - firstSharedEnum / secondSharedEnum: a definition referenced twice is reported once.
     * - filteredDefault: like filteredEnum, the default is only checked up to the filter, so it is accepted.
     * - optionalNullDefault: the null default of an optional property is acceptable with implicit null (without
     *   implicit null it is rejected, see unacceptableValueDataProvider).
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
     * Without implicit null the type check of an optional property rejects null as well, so the null of its enum is
     * reported like the one of a required property.
     */
    public function testNullEnumValueOfAnOptionalPropertyIsReportedWithoutImplicitNull(): void
    {
        $recordingLogger = new RecordingLogger();

        $this->generateClassFromFileTemplate(
            'PropertyTemplate.json',
            ['{"type": "string", "enum": ["a", null]}'],
            (new GeneratorConfiguration())->setLogger($recordingLogger),
            escape: false,
            implicitNull: false,
        );

        $this->assertSame(
            [['null', 'property', "'type' 'string'"]],
            $this->collectWarnings($recordingLogger, self::ENUM_VALUE_WARNING, ['value', 'property', 'violation']),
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
