<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\Arrays\InvalidItemException;
use PHPModelGenerator\Exception\Arrays\InvalidUnevaluatedItemsException;
use PHPModelGenerator\Exception\Arrays\MaxItemsException;
use PHPModelGenerator\Exception\Arrays\UnevaluatedItemsException;
use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\ComposedValue\NotException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An array definition with unevaluatedItems which is the only array of the model using the keyword: the class has to
 * provide the evaluation of the keyword however the definition is referenced.
 */
#[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
class UnevaluatedItemsOfAReferencedDefinitionTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * The keyword is not part of the JSON of the property or of the branch holding the reference. A class which
     * doesn't provide the evaluation ends in an error for every array; a value which is no array already creates
     * the field of the evaluation dynamically, which is deprecated.
     *
     * @param class-string $exceptionClass
     */
    #[DataProvider('referencesDataProvider')]
    public function testUnevaluatedItemsOfAReferencedDefinitionAreEvaluated(
        GeneratorConfiguration $configuration,
        string $propertySchema,
        array $validValues,
        mixed $invalidValue,
        string $exceptionClass,
        string $message,
    ): void {
        $className = $this->generateClassFromFileTemplate(
            'PropertyReferencingAnArrayDefinition.json',
            [$propertySchema],
            $configuration,
            false,
        );

        foreach ($validValues as $value) {
            $this->assertSame($value, (new $className(['tags' => $value]))->getTags());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => $invalidValue],
            $this->getExpectedExceptionClass($configuration, $exceptionClass),
            $message,
        );
    }

    public static function referencesDataProvider(): array
    {
        $tuple = '{"$ref": "#/definitions/tuple"}';
        $secondItemNotEvaluated = [
            ['a', 'b'],
            UnevaluatedItemsException::class,
            "Provided JSON for 'tags' contains not allowed unevaluated items [#1]",
        ];

        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'plain reference' => [$tuple, [[], ['a']], ...$secondItemNotEvaluated],
                'reference next to a type' => [
                    '{"$ref": "#/definitions/tuple", "type": "array"}',
                    [[], ['a']],
                    ...$secondItemNotEvaluated,
                ],
                'reference next to an array keyword' => [
                    '{"$ref": "#/definitions/tuple", "maxItems": 5}',
                    [[], ['a']],
                    ...$secondItemNotEvaluated,
                ],
                // The definition doesn't see the items evaluated by the keywords next to the reference
                'reference to a definition without a type next to a tuple' => [
                    '{"$ref": "#/definitions/withoutType", "prefixItems": [{"type": "string"}]}',
                    [[]],
                    ['a'],
                    UnevaluatedItemsException::class,
                    "Provided JSON for 'tags' contains not allowed unevaluated items [#0]",
                ],
                // The composition of the definition evaluates the first item, the copies of the keywords which are
                // merged into the property have to find the evaluated items
                'reference to a definition with a composition next to an array keyword' => [
                    '{"$ref": "#/definitions/composition", "maxItems": 5}',
                    [[], ['a']],
                    ...$secondItemNotEvaluated,
                ],
                // The definition is merged into the property of the definition referencing it before it is merged into
                // the property
                'reference to a chain of references to a definition with a composition' => [
                    '{"$ref": "#/definitions/compositionChain", "minItems": 0}',
                    [[], ['a']],
                    ...$secondItemNotEvaluated,
                ],
                // The definition doesn't see the items evaluated by a composition next to the reference, whether it
                // holds a composition itself or not
                'reference next to a composition' => [
                    '{"$ref": "#/definitions/tuple", "anyOf": [{"prefixItems": [true, true]}]}',
                    [[], ['a']],
                    ...$secondItemNotEvaluated,
                ],
                'reference to a definition with a composition next to a composition' => [
                    '{"$ref": "#/definitions/composition", "anyOf": [{"prefixItems": [true, true]}]}',
                    [[], ['a']],
                    ...$secondItemNotEvaluated,
                ],
                'reference to a chain of references next to a composition' => [
                    '{"$ref": "#/definitions/compositionChain", "anyOf": [{"prefixItems": [true, true]}]}',
                    [[], ['a']],
                    ...$secondItemNotEvaluated,
                ],
                'reference to a definition without a type next to a composition' => [
                    '{"$ref": "#/definitions/withoutType", "anyOf": [{"prefixItems": [true]}]}',
                    [[]],
                    ['a'],
                    UnevaluatedItemsException::class,
                    "Provided JSON for 'tags' contains not allowed unevaluated items [#0]",
                ],
                // The keyword sees the items evaluated by the definition its own schema references, also if the keyword
                // is merged into another property
                'reference to a definition closing a referenced tuple next to an annotation' => [
                    '{"$ref": "#/definitions/closedTuple", "description": "Closed tuple"}',
                    [[], ['a']],
                    ...$secondItemNotEvaluated,
                ],
                'reference to a definition closing a referenced composition next to an array keyword' => [
                    '{"$ref": "#/definitions/closedComposition", "maxItems": 5}',
                    [[], ['a']],
                    ...$secondItemNotEvaluated,
                ],
                'branch of a composition of an array referencing a definition closing a referenced tuple' => [
                    '{"type": "array", "anyOf": [{"$ref": "#/definitions/closedTuple"}]}',
                    [[], ['a']],
                    ['a', 'b'],
                    AnyOfException::class,
                    <<<'MSG'
                    Invalid value for 'tags' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Provided JSON for 'tags' contains not allowed unevaluated items [#1]
                    MSG,
                ],
                'not of an array referencing a definition closing a referenced tuple' => [
                    '{"type": "array", "not": {"$ref": "#/definitions/closedTuple"}}',
                    [['a', 'b'], [1]],
                    ['a'],
                    NotException::class,
                    <<<'MSG'
                    Invalid value for 'tags' declined by composition constraint
                      Requires to match none composition element but matched 1 element
                      - Composition element #1: Valid
                    MSG,
                ],
                // A definition with its own unevaluatedItems leaves no item unevaluated, whatever the value of the
                // keyword is: an array the definition accepts is accepted next to it as well
                'unevaluatedItems next to a reference to a definition without a type validating every item' => [
                    '{"$ref": "#/definitions/stringsWithoutType", "unevaluatedItems": false}',
                    [[], ['a', 'b']],
                    ['a', 1],
                    InvalidUnevaluatedItemsException::class,
                    <<<'MSG'
                    Invalid unevaluated items in array 'tags':
                      - invalid unevaluated item #1
                        * Invalid type for 'unevaluated item': requires 'string', got 'integer'
                    MSG,
                ],
                'unevaluatedItems of an array next to a reference to a definition without a type' => [
                    '{"type": "array", "$ref": "#/definitions/stringsWithoutType", "unevaluatedItems": false}',
                    [[], ['a', 'b']],
                    ['a', 1],
                    InvalidUnevaluatedItemsException::class,
                    <<<'MSG'
                    Invalid unevaluated items in array 'tags':
                      - invalid unevaluated item #1
                        * Invalid type for 'unevaluated item': requires 'string', got 'integer'
                    MSG,
                ],
                'unevaluatedItems next to a reference to a definition validating every item behind a tuple' => [
                    '{"$ref": "#/definitions/stringsBehindATuple", "unevaluatedItems": false}',
                    [[], [1], [1, 'a']],
                    [1, 2],
                    InvalidUnevaluatedItemsException::class,
                    <<<'MSG'
                    Invalid unevaluated items in array 'tags':
                      - invalid unevaluated item #1
                        * Invalid type for 'unevaluated item': requires 'string', got 'integer'
                    MSG,
                ],
                'unevaluatedItems next to a composition with a definition without a type validating every item' => [
                    '{"anyOf": [{"$ref": "#/definitions/stringsWithoutType"}, {"maxItems": 1}], '
                        . '"unevaluatedItems": false}',
                    [[], ['a', 'b']],
                    [1],
                    UnevaluatedItemsException::class,
                    "Provided JSON for 'tags' contains not allowed unevaluated items [#0]",
                ],
                'unevaluatedItems next to a reference to a definition denying every item' => [
                    '{"$ref": "#/definitions/withoutType", "unevaluatedItems": {"type": "string"}}',
                    [[]],
                    ['a'],
                    UnevaluatedItemsException::class,
                    "Provided JSON for 'tags' contains not allowed unevaluated items [#0]",
                ],
                // The other way round the keyword next to the reference sees the composition of every definition
                'keyword next to a reference to a chain with a composition' => [
                    '{"$ref": "#/definitions/openChain", "unevaluatedItems": false}',
                    [[], ['a']],
                    ...$secondItemNotEvaluated,
                ],
                'branch of a composition of an array referencing a definition with a composition' => [
                    '{"type": "array", "anyOf": [{"$ref": "#/definitions/composition"}]}',
                    [[], ['a']],
                    ['a', 'b'],
                    AnyOfException::class,
                    <<<'MSG'
                    Invalid value for 'tags' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Provided JSON for 'tags' contains not allowed unevaluated items [#1]
                    MSG,
                ],
                'items of an array referencing a definition with a composition next to an array keyword' => [
                    '{"type": "array", "items": {"$ref": "#/definitions/composition", "maxItems": 5}}',
                    [[], [[], ['a']]],
                    [['a'], ['a', 'b']],
                    InvalidItemException::class,
                    <<<'MSG'
                    Invalid items in array 'tags':
                      - invalid item #1
                        * Provided JSON for 'tags' contains not allowed unevaluated items [#1]
                    MSG,
                ],
                'branch of a composition of an array' => [
                    '{"type": "array", "anyOf": [' . $tuple . ']}',
                    [[], ['a']],
                    ['a', 'b'],
                    AnyOfException::class,
                    <<<'MSG'
                    Invalid value for 'tags' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Provided JSON for 'tags' contains not allowed unevaluated items [#1]
                    MSG,
                ],
                'branch next to a branch of another type' => [
                    '{"anyOf": [{"type": "string"}, ' . $tuple . ']}',
                    ['a', [], ['a']],
                    5,
                    AnyOfException::class,
                    <<<'MSG'
                    Invalid value for 'tags' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Invalid type for 'tags': requires 'string', got 'integer'
                      - Composition element #2: Failed
                        * Invalid type for 'tags': requires 'array', got 'integer'
                    MSG,
                ],
                'items of an array, branch next to a branch of another type' => [
                    '{"type": "array", "items": {"anyOf": [{"type": "string"}, ' . $tuple . ']}}',
                    [[], ['a'], ['a', [], ['b']]],
                    [['a'], ['a', 'b']],
                    InvalidItemException::class,
                    <<<'MSG'
                    Invalid items in array 'tags':
                      - invalid item #1
                        * Invalid value for 'tags' declined by composition constraint
                          Requires to match at least one composition element
                          - Composition element #1: Failed
                            * Invalid type for 'tags': requires 'string', got 'array'
                          - Composition element #2: Failed
                            * Provided JSON for 'tags' contains not allowed unevaluated items [#1]
                    MSG,
                ],
            ],
        );
    }

    /**
     * The properties of an object definition are merged with the properties next to the reference: the unevaluatedItems
     * of such a property sees the items evaluated by the definition the property of the object definition references.
     */
    public function testUnevaluatedItemsOfAPropertyMergedFromAnObjectDefinitionSeesTheReferencedTuple(): void
    {
        $className = $this->generateClassFromFile(
            'PropertyMergedFromAnObjectDefinition.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        foreach ([[], ['a']] as $value) {
            $object = new $className(['tags' => $value, 'nested' => ['tags' => $value]]);
            $this->assertSame($value, $object->getTags());
            $this->assertSame($value, $object->getNested()->getTags());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a', 'b']],
            UnevaluatedItemsException::class,
            "Provided JSON for 'tags' contains not allowed unevaluated items [#1]",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['nested' => ['tags' => ['a', 'b']]],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'nested':
              - Provided JSON for 'tags' contains not allowed unevaluated items [#1]
            MSG,
        );
    }

    /**
     * A definition with `unevaluatedItems: true` evaluates every item, so nothing is left for the keyword next to the
     * reference. The value creates no validator and is only visible in the JSON of the definition.
     */
    public function testDefinitionWithUnevaluatedItemsTrueEvaluatesEveryItem(): void
    {
        $className = $this->generateClassFromFile('DefinitionsEvaluatingEveryItem.json');

        foreach (['denied', 'deniedWithoutType', 'deniedChain', 'integers', 'deniedNextToABranch'] as $property) {
            foreach ([[], ['a', 1]] as $value) {
                $this->assertSame(
                    $value,
                    (new $className([$property => $value]))->{'get' . ucfirst($property)}(),
                    $property,
                );
            }
        }

        // The other keywords of the chain are applied
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['deniedChain' => [1, 2, 3]],
            MaxItemsException::class,
            "Array 'deniedChain' must not contain more than 2 items",
        );
    }

    /**
     * The unevaluatedItems of a definition only sees the items the definition evaluates, not the ones matched by a
     * contains next to the reference. The unevaluatedItems next to a reference sees both.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testDefinitionDoesNotSeeTheItemsOfAContainsNextToTheReference(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('ContainsNextToAReference.json', $configuration);

        $validValues = [
            'bothSides' => [1, 'a', 2, 'b'],
            'branch' => [],
        ];

        foreach ($validValues as $property => $value) {
            $this->assertSame($value, (new $className([$property => $value]))->{'get' . ucfirst($property)}());
        }

        $deniedValues = [
            // the tuple of the definition evaluates the first item only
            'contains' => [['a', 1, 'b'], '#1, #2'],
            // no contains matches the last item
            'bothSides' => [[1, 'a', true], '#2'],
            // the definition in the middle sees its own contains and the one of the definition it references
            'chain' => [['a', true, 1], '#2'],
        ];

        foreach ($deniedValues as $property => [$value, $unevaluatedItems]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => $value],
                $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
                "Provided JSON for '$property' contains not allowed unevaluated items [$unevaluatedItems]",
            );
        }

        // the integer matched by the contains is validated against the unevaluatedItems of the definition
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['schemaForm' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, InvalidUnevaluatedItemsException::class),
            <<<'MSG'
            Invalid unevaluated items in array 'schemaForm':
              - invalid unevaluated item #1
                * Invalid type for 'unevaluated item': requires 'string', got 'integer'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['branch' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, AnyOfException::class),
            <<<'MSG'
            Invalid value for 'branch' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Provided JSON for 'branch' contains not allowed unevaluated items [#1]
              - Composition element #2: Failed
                * Array 'branch' must not contain more than 0 items
            MSG,
        );
    }
}
