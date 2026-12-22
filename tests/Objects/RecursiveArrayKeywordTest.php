<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Exception\Arrays\ContainsException;
use PHPModelGenerator\Exception\Arrays\InvalidAdditionalTupleItemsException;
use PHPModelGenerator\Exception\Arrays\InvalidItemException;
use PHPModelGenerator\Exception\Arrays\InvalidTupleException;
use PHPModelGenerator\Exception\Arrays\InvalidUnevaluatedItemsException;
use PHPModelGenerator\Exception\Arrays\UnevaluatedItemsException;
use PHPModelGenerator\Exception\ComposedValue\AllOfException;
use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\ComposedValue\ConditionalException;
use PHPModelGenerator\Exception\ComposedValue\NotException;
use PHPModelGenerator\Exception\ComposedValue\OneOfException;
use PHPModelGenerator\Exception\JSONModelValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An array keyword whose schema references the array owning the keyword (a tree, a nested list) validates every level
 * of the nesting. The keywords render the validators of their schema, the generator must terminate and the validation
 * of a level must call the validation of the next level.
 */
#[ApplicableDrafts]
class RecursiveArrayKeywordTest extends AbstractPHPModelGeneratorTestCase
{
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testAdditionalItemsSchemaWhichReferencesItselfIsValidatedOnEveryLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('AdditionalItems.json', $configuration);

        foreach (
            [
                [],
                ['a'],
                ['a', []],
                ['a', ['b', ['c', ['d']]]],
                ['a', ['b'], ['c', ['d', []]], []],
            ] as $tree
        ) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
            $this->assertSame(['tree' => $tree], $object->meta()->rawInput());
        }

        // the property is optional
        $this->assertNull((new $className([]))->getTree());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            <<<'MSG'
            Tuple array 'tree' contains invalid additional items
              - invalid additional item '1'
                * Invalid type for 'additional item': requires 'array', got 'integer'
            MSG,
        );

        // the additional item of the nested array is invalid
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b', 1]]],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            <<<'MSG'
            Tuple array 'tree' contains invalid additional items
              - invalid additional item '1'
                * Tuple array 'additional item' contains invalid additional items
                  - invalid additional item '1'
                    * Invalid type for 'additional item': requires 'array', got 'integer'
            MSG,
        );

        // the tuple item of the array on the third level is invalid
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b', [2]]]],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            <<<'MSG'
            Tuple array 'tree' contains invalid additional items
              - invalid additional item '1'
                * Tuple array 'additional item' contains invalid additional items
                  - invalid additional item '1'
                    * Invalid tuple item in array 'additional item':
                      - invalid tuple #0
                        * Invalid type for 'tuple item #0 of array additional item': requires 'string', got 'integer'
            MSG,
        );

        // invalid additional items on several levels are all reported
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', 1, ['b', 2]]],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            <<<'MSG'
            Tuple array 'tree' contains invalid additional items
              - invalid additional item '1'
                * Invalid type for 'additional item': requires 'array', got 'integer'
              - invalid additional item '2'
                * Tuple array 'additional item' contains invalid additional items
                  - invalid additional item '1'
                    * Invalid type for 'additional item': requires 'array', got 'integer'
            MSG,
        );
    }

    /**
     * Two definitions reference each other: the cycle runs over two arrays which are validated by different tuples.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testAdditionalItemsSchemasWhichReferenceEachOtherAreValidatedOnEveryLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('MutualAdditionalItems.json', $configuration);

        foreach ([[], ['a'], ['a', [1]], ['a', [1, ['b', [2, ['c']]]], [3]]] as $chain) {
            $object = new $className(['chain' => $chain]);
            $this->assertSame($chain, $object->getChain());
        }

        // the first level requires strings, the second level integers
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['chain' => ['a', ['b']]],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            <<<'MSG'
            Tuple array 'chain' contains invalid additional items
              - invalid additional item '1'
                * Invalid tuple item in array 'additional item':
                  - invalid tuple #0
                    * Invalid type for 'tuple item #0 of array additional item': requires 'int', got 'string'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['chain' => ['a', [1, [2]]]],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            <<<'MSG'
            Tuple array 'chain' contains invalid additional items
              - invalid additional item '1'
                * Tuple array 'additional item' contains invalid additional items
                  - invalid additional item '1'
                    * Invalid tuple item in array 'additional item':
                      - invalid tuple #0
                        * Invalid type for 'tuple item #0 of array additional item': requires 'string', got 'integer'
            MSG,
        );
    }

    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsSchemaWhichReferencesItselfIsValidatedOnEveryLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('UnevaluatedItems.json', $configuration);

        foreach (
            [
                [],
                ['a'],
                ['a', []],
                ['a', ['b', ['c', ['d']]]],
                ['a', ['b'], ['c', ['d', []]], []],
            ] as $tree
        ) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
        }

        // the property is optional
        $this->assertNull((new $className([]))->getTree());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, InvalidUnevaluatedItemsException::class),
            <<<'MSG'
            Invalid unevaluated items in array 'tree':
              - invalid unevaluated item #1
                * Invalid type for 'unevaluated item': requires 'array', got 'integer'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b', 1]]],
            $this->getExpectedExceptionClass($configuration, InvalidUnevaluatedItemsException::class),
            <<<'MSG'
            Invalid unevaluated items in array 'tree':
              - invalid unevaluated item #1
                * Invalid unevaluated items in array 'unevaluated item':
                  - invalid unevaluated item #1
                    * Invalid type for 'unevaluated item': requires 'array', got 'integer'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b', [2]]]],
            $this->getExpectedExceptionClass($configuration, InvalidUnevaluatedItemsException::class),
            <<<'MSG'
            Invalid unevaluated items in array 'tree':
              - invalid unevaluated item #1
                * Invalid unevaluated items in array 'unevaluated item':
                  - invalid unevaluated item #1
                    * Invalid tuple item in array 'unevaluated item':
                      - invalid tuple #0
                        * Invalid type for 'tuple item #0 of array unevaluated item': requires 'string', got 'integer'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', 1, ['b', 2]]],
            $this->getExpectedExceptionClass($configuration, InvalidUnevaluatedItemsException::class),
            <<<'MSG'
            Invalid unevaluated items in array 'tree':
              - invalid unevaluated item #1
                * Invalid type for 'unevaluated item': requires 'array', got 'integer'
              - invalid unevaluated item #2
                * Invalid unevaluated items in array 'unevaluated item':
                  - invalid unevaluated item #1
                    * Invalid type for 'unevaluated item': requires 'array', got 'integer'
            MSG,
        );
    }

    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsSchemasWhichReferenceEachOtherAreValidatedOnEveryLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('MutualUnevaluatedItems.json', $configuration);

        foreach ([[], ['a'], ['a', [1]], ['a', [1, ['b', [2, ['c']]]], [3]]] as $chain) {
            $object = new $className(['chain' => $chain]);
            $this->assertSame($chain, $object->getChain());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['chain' => ['a', [1, ['b', ['c']]]]],
            $this->getExpectedExceptionClass($configuration, InvalidUnevaluatedItemsException::class),
            <<<'MSG'
            Invalid unevaluated items in array 'chain':
              - invalid unevaluated item #1
                * Invalid unevaluated items in array 'unevaluated item':
                  - invalid unevaluated item #1
                    * Invalid unevaluated items in array 'unevaluated item':
                      - invalid unevaluated item #1
                        * Invalid tuple item in array 'unevaluated item':
                          - invalid tuple #0
                            * Invalid type for 'tuple item #0 of array unevaluated item': requires 'int', got 'string'
            MSG,
        );
    }

    #[DataProvider('validationMethodDataProvider')]
    public function testContainsSchemaWhichReferencesItselfIsValidatedOnEveryLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('Contains.json', $configuration);

        foreach (
            [
                'a',
                ['a'],
                [1, 'a'],
                [['a']],
                [1, [2, ['x']]],
                [[[['a']]], 5],
            ] as $tree
        ) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
        }

        // the property is optional
        $this->assertNull((new $className([]))->getTree());

        // no item
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => []],
            $this->getExpectedExceptionClass($configuration, ContainsException::class),
            "No item in array 'tree' matches the 'contains' constraint",
        );

        // no item matches
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => [1, 2]],
            $this->getExpectedExceptionClass($configuration, ContainsException::class),
            "No item in array 'tree' matches the 'contains' constraint",
        );

        // the only array item contains no matching item: the check applies to every level
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => [1, [2, [3]]]],
            $this->getExpectedExceptionClass($configuration, ContainsException::class),
            "No item in array 'tree' matches the 'contains' constraint",
        );

        // the nodes of the array are validated by the items keyword, the contains keyword of each node is checked
        $object = new $className(['forest' => ['a', ['b'], [1, ['c']]]]);
        $this->assertSame(['a', ['b'], [1, ['c']]], $object->getForest());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['forest' => ['a', ['b'], [1, [2]]]],
            $this->getExpectedExceptionClass($configuration, InvalidItemException::class),
            <<<'MSG'
            Invalid items in array 'forest':
              - invalid item #2
                * No item in array 'forest' matches the 'contains' constraint
            MSG,
        );
    }

    /**
     * Two definitions reference each other: a level matches if it holds an item which matches the other definition.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testContainsSchemasWhichReferenceEachOtherAreValidatedOnEveryLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('MutualContains.json', $configuration);

        foreach (['a', [1], ['x', 2], [['a']], [[1, [2, ['b']]]]] as $chain) {
            $object = new $className(['chain' => $chain]);
            $this->assertSame($chain, $object->getChain());
        }

        // a string is no integer and no array
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['chain' => ['a']],
            $this->getExpectedExceptionClass($configuration, ContainsException::class),
            "No item in array 'chain' matches the 'contains' constraint",
        );

        // the array of the second level contains an integer, but not a string or an array
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['chain' => [[1]]],
            $this->getExpectedExceptionClass($configuration, ContainsException::class),
            "No item in array 'chain' matches the 'contains' constraint",
        );
    }

    /**
     * The cycle runs over the additional items of one definition and the contains keyword of the other definition.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testAdditionalItemsAndContainsSchemasWhichReferenceEachOtherAreValidatedOnEveryLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('MixedAdditionalItemsAndContains.json', $configuration);

        foreach (
            [
                ['a'],
                ['a', 'x'],
                ['a', [['b']]],
                ['a', 'x', [['b', 'y', [['c']]]]],
            ] as $chain
        ) {
            $object = new $className(['chain' => $chain]);
            $this->assertSame($chain, $object->getChain());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['chain' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            <<<'MSG'
            Tuple array 'chain' contains invalid additional items
              - invalid additional item '1'
                * Invalid type for 'additional item': requires ['string', 'array'], got 'integer'
            MSG,
        );

        // the array of the second level contains no list, the array of the third level is no list
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['chain' => ['a', 1, [['b', 1]]]],
            $this->getExpectedExceptionClass($configuration, InvalidAdditionalTupleItemsException::class),
            <<<'MSG'
            Tuple array 'chain' contains invalid additional items
              - invalid additional item '1'
                * Invalid type for 'additional item': requires ['string', 'array'], got 'integer'
              - invalid additional item '2'
                * No item in array 'additional item' matches the 'contains' constraint
            MSG,
        );
    }

    /**
     * The items matched by contains are evaluated, every other item is rejected by unevaluatedItems. The matched
     * indices of a level are credited to the level only: the validation of the items runs the same keywords for the
     * nested arrays.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testItemsMatchedByContainsOfEveryLevelAreEvaluatedForUnevaluatedItems(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('ContainsAndUnevaluatedItems.json', $configuration);

        foreach (['a', ['a'], [['a'], 'b'], [['a'], ['b', ['c']]]] as $tree) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tree' contains not allowed unevaluated items [#1]",
        );

        // the second item is no node: the array of the first level doesn't evaluate it
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => [['a'], ['b', 2]]],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tree' contains not allowed unevaluated items [#1]",
        );

        // the only item is no node, as it has an unevaluated item
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => [['a', 1]]],
            $this->getExpectedExceptionClass($configuration, ContainsException::class),
            $configuration->collectErrors()
                ? <<<'MSG'
                No item in array 'tree' matches the 'contains' constraint
                Provided JSON for 'tree' contains not allowed unevaluated items [#0]
                MSG
                : "No item in array 'tree' matches the 'contains' constraint",
        );
    }

    /**
     * A node evaluates the integers and the valid nodes its contains matches (Draft 2020-12, Draft 2019-09 gives
     * contains no annotation). The items a nested node evaluates belong to the nested node only: the indices the
     * contains of a nested node matched don't evaluate the items at the same indices of the enclosing node, also on
     * the levels which reference the definition while it is still being created (the third level and below). A nested
     * node which credited its own indices to the enclosing node would make the enclosing node accept the item 'x'
     * next to it.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testItemsMatchedByContainsOfANestedLevelOfARecursiveArrayAreCreditedToThatLevelOnly(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'RecursiveTupleWithContainsAndUnevaluatedItemsFalse.json',
            $configuration,
        );

        foreach ([[], [1], [[1]], [[1], 2], [[[1], 2], 3], [[[[1], 2], 3], 4]] as $tree) {
            $this->assertSame($tree, (new $className(['tree' => $tree]))->getTree());
        }

        // the nested node evaluates both of its items, the 'x' of the first level is evaluated by nobody
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => [[5, 1], 'x']],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tree' contains not allowed unevaluated items [#1]",
        );

        // the 'x' of the second (third) level isn't evaluated by the match of the third (fourth) level: the node
        // holding it isn't valid, so the contains of the first level doesn't match it
        foreach ([[[[5, 1], 'x']], [[[[5, 1], 'x']]]] as $tree) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['tree' => $tree],
                $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
                "Provided JSON for 'tree' contains not allowed unevaluated items [#0]",
            );
        }
    }

    /**
     * The branch which references the owning definition inside of its items is evaluated on every level: it is
     * rejected as a whole if an item isn't a valid node, and the contains and the compositions of the referenced node
     * evaluate the items of the node itself. A node is valid if it is a string or an array which contains 'k' and
     * holds only nodes in the items of the first branch (the second branch accepts every array, but evaluates no
     * item). The items of the nested nodes aren't evaluated by the enclosing level and vice versa.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsFalseOfANodeWithContainsAndAnyOfBranchEvaluatesEveryLevelOnItsOwn(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'ContainsAndAnyOfBranchWithItemsReferencingTheOwningDefinitionAndUnevaluatedItemsFalse.json',
            $configuration,
        );

        foreach (['k', ['k'], ['k', 'x'], ['k', ['k']], ['k', ['k', ['k']]], ['k', ['k'], 'x', ['x', 'k']]] as $tree) {
            $this->assertSame($tree, (new $className(['tree' => $tree]))->getTree());
        }

        // no item matches contains, the first branch is valid and evaluates the item: unevaluatedItems has nothing
        // to report
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a']],
            $this->getExpectedExceptionClass($configuration, ContainsException::class),
            "No item in array 'tree' matches the 'contains' constraint",
        );

        // the second item is no node (it doesn't contain 'k'): the first branch fails and the second branch
        // evaluates no item
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['k', ['a']]],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tree' contains not allowed unevaluated items [#1]",
        );

        // the same on the second level: the item of the nested node isn't a node
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['k', ['k', ['a']]]],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tree' contains not allowed unevaluated items [#1]",
        );
    }

    /**
     * The not branch validates the items against the definition which owns the not keyword. A level is valid unless
     * it holds items and every one of them is a valid level itself, so the result alternates with the depth of the
     * nesting: [] is valid, [[]] is not, [[[]]] is again.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testNotBranchWithItemsReferencingTheOwningDefinitionIsValidatedOnEveryLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'NotBranchWithItemsReferencingTheOwningDefinition.json',
            $configuration,
        );

        $this->assertNotBranchWithItemsReferencingTheOwningDefinitionIsValidatedOnEveryLevel(
            $configuration,
            $className,
        );
    }

    /**
     * The levels are validated like those of a required property, a property which isn't provided isn't validated.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testNotBranchWithItemsReferencingTheOwningDefinitionIsValidForAnOptionalProperty(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'NotBranchWithItemsReferencingTheOwningDefinitionOptional.json',
            $configuration,
        );

        $this->assertNull((new $className([]))->getTree());
        $this->assertSame(['array', 'null'], $this->getReturnTypeNames(new $className([]), 'getTree'));

        $this->assertNotBranchWithItemsReferencingTheOwningDefinitionIsValidatedOnEveryLevel(
            $configuration,
            $className,
        );
    }

    private function assertNotBranchWithItemsReferencingTheOwningDefinitionIsValidatedOnEveryLevel(
        GeneratorConfiguration $configuration,
        string $className,
    ): void {
        foreach ([[], [1], [[], 1], [[[]]], [[], [[]]], [[[1]]], [[[[]]], 'a'], [[[[]]], [[]]]] as $tree) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
        }

        // every item is a valid level
        foreach ([[[]], [[], []], [[1]], [[[[]]]], [[[[]]], [1]]] as $tree) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['tree' => $tree],
                $this->getExpectedExceptionClass($configuration, NotException::class),
                <<<'MSG'
                Invalid value for 'tree' declined by composition constraint
                  Requires to match none composition element but matched 1 element
                  - Composition element #1: Valid
                MSG,
            );
        }
    }

    /**
     * The condition validates the items against the definition which owns the if keyword: a level whose items are all
     * valid levels may hold two items at most.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testIfConditionWithItemsReferencingTheOwningDefinitionIsValidatedOnEveryLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'IfConditionWithItemsReferencingTheOwningDefinition.json',
            $configuration,
        );

        foreach (
            [
                [],
                [[], []],
                [1, 2, 3],
                [[[], [], []]],
                [[], [[], [], []], []],
                [[[], []], [[], []]],
            ] as $tree
        ) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
        }

        $this->assertNull((new $className([]))->getTree());

        // the condition matches, as all items are valid levels
        foreach ([[[], [], []], [[[], []], [[], []], [[], []]]] as $tree) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['tree' => $tree],
                $this->getExpectedExceptionClass($configuration, ConditionalException::class),
                <<<'MSG'
                Invalid value for 'tree' declined by conditional composition constraint
                  - Condition: Valid
                  - Conditional branch failed:
                    * Array 'tree' must not contain more than 2 items
                MSG,
            );
        }
    }

    /**
     * A branch of every kind of composition validates the items against the definition which owns the composition.
     * The nested levels run the composition again, the value is rejected if a level violates it.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testCompositionBranchWithItemsReferencingTheOwningDefinitionIsValidatedOnEveryLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'CompositionBranchesWithItemsReferencingTheOwningDefinition.json',
            $configuration,
        );

        $notProvided = new $className([]);

        // property => [valid trees, invalid trees, exception class, tree of the message, message]
        $compositions = [
            'allOfTree' => [
                [[], [[]], [[], []], [[[]], [[], []]]],
                [[[], [], []], [1], [[[], [], []]]],
                AllOfException::class,
                [[], [], []],
                <<<'MSG'
                Invalid value for 'allOfTree' declined by composition constraint
                  Requires to match all composition elements but matched 1 element
                  - Composition element #1: Valid
                  - Composition element #2: Failed
                    * Array 'allOfTree' must not contain more than 2 items
                MSG,
            ],
            'anyOfTree' => [
                [[], [[]], ['a'], [1, 'a'], [[], [[]], [[[]]]], [[1, 'a']]],
                [[1], [[1]], [[], [2]]],
                AnyOfException::class,
                [1],
                <<<'MSG'
                Invalid value for 'anyOfTree' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Invalid items in array 'anyOfTree':
                      - invalid item #0
                        * Invalid type for 'anyOfTree': requires 'array', got 'integer'
                  - Composition element #2: Failed
                    * No item in array 'anyOfTree' matches the 'contains' constraint
                MSG,
            ],
            'oneOfTree' => [
                [[], [[]], [1, 2, 3], [[], [1], []]],
                [[1], [[], [], []], [[1, 2]]],
                OneOfException::class,
                [[], [], []],
                <<<'MSG'
                Invalid value for 'oneOfTree' declined by composition constraint
                  Requires to match one composition element but matched 2 elements
                  - Composition element #1: Valid
                  - Composition element #2: Valid
                MSG,
            ],
            'thenTree' => [
                [[], [[]], [[], [[]]], [[[[]]]]],
                [[1], [[1]], ['a']],
                ConditionalException::class,
                [1],
                <<<'MSG'
                Invalid value for 'thenTree' declined by conditional composition constraint
                  - Condition: Valid
                  - Conditional branch failed:
                    * Invalid items in array 'thenTree':
                      - invalid item #0
                        * Invalid type for 'thenTree': requires 'array', got 'integer'
                MSG,
            ],
            'elseTree' => [
                [[], [1], [[1]], [[], []], [[], [1]], [[1], [2]]],
                [[1, 2], [[], [1, 2]], [[[1, 2]], [3, 4]]],
                ConditionalException::class,
                [1, 2],
                <<<'MSG'
                Invalid value for 'elseTree' declined by conditional composition constraint
                  - Condition: Failed
                    * Array 'elseTree' must not contain more than 1 items
                  - Conditional branch failed:
                    * Invalid items in array 'elseTree':
                      - invalid item #0
                        * Invalid type for 'elseTree': requires 'array', got 'integer'
                      - invalid item #1
                        * Invalid type for 'elseTree': requires 'array', got 'integer'
                MSG,
            ],
        ];

        foreach ($compositions as $property => [$validTrees, $invalidTrees, $exceptionClass, $messageTree, $message]) {
            $expectedException = $this->getExpectedExceptionClass($configuration, $exceptionClass);
            $this->assertNull($notProvided->{'get' . ucfirst($property)}());

            foreach ($validTrees as $tree) {
                $object = new $className([$property => $tree]);
                $this->assertSame($tree, $object->{'get' . ucfirst($property)}());
            }

            foreach ($invalidTrees as $tree) {
                try {
                    new $className([$property => $tree]);
                    $this->fail("Expected a violation of '$property' for " . json_encode($tree));
                } catch (JSONModelValidationException $exception) {
                    $this->assertInstanceOf($expectedException, $exception);
                }
            }

            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => $messageTree],
                $expectedException,
                $message,
            );
        }
    }

    /**
     * The tuple of every level refers to the array of the next level: each level evaluates the indices of its own tuple
     * only, every further item of a level is rejected by the unevaluatedItems of that level.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsFalseOfARecursiveTupleRejectsTheSurplusItemsOfEveryLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('UnevaluatedItemsFalseOnEveryLevel.json', $configuration);

        foreach ([[], ['a'], ['a', []], ['a', ['b']], ['a', ['b', ['c', []]]]] as $tree) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
        }

        $this->assertNull((new $className([]))->getTree());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', [], 'x']],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tree' contains not allowed unevaluated items [#2]",
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b', [], 'z']]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #1
                * Provided JSON for 'tuple item #1 of array tree' contains not allowed unevaluated items [#2]
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b', ['c', [], 9]]]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            <<<'MSG'
            Invalid tuple item in array 'tree':
              - invalid tuple #1
                * Invalid tuple item in array 'tuple item #1 of array tree':
                  - invalid tuple #1
                    * Provided JSON for 'tuple item #1 of array tuple item #1 of array tree' contains not allowed unevaluated items [#2]
            MSG,
        );

        // the tuple evaluates index 1 also if it is invalid, the surplus items are reported nevertheless
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', 5, 'x', 7]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            $configuration->collectErrors()
                ? <<<'MSG'
                Invalid tuple item in array 'tree':
                  - invalid tuple #1
                    * Invalid type for 'tuple item #1 of array tree': requires 'array', got 'integer'
                Provided JSON for 'tree' contains not allowed unevaluated items [#2, #3]
                MSG
                : <<<'MSG'
                Invalid tuple item in array 'tree':
                  - invalid tuple #1
                    * Invalid type for 'tuple item #1 of array tree': requires 'array', got 'integer'
                MSG,
        );
    }

    /**
     * The same recursive tuple inside a branch of every kind of composition which declares the tuple. The
     * unevaluatedItems of every level sees the indices the active branch of that level evaluated, the branches of the
     * levels above and below don't interfere.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testUnevaluatedItemsFalseRejectsTheSurplusItemsOfRecursiveTuplesInCompositionBranches(): void
    {
        $className = $this->generateClassFromFile(
            'UnevaluatedItemsFalseOnEveryLevelWithCompositionBranches.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // property => [exception class, message of the surplus item three levels deep]
        $compositions = [
            'allOfTree' => [
                AllOfException::class,
                <<<'MSG'
                Invalid value for 'allOfTree' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid tuple item in array 'allOfTree':
                      - invalid tuple #1
                        * Invalid value for 'tuple item #1 of array allOfTree' declined by composition constraint
                          Requires to match all composition elements but matched 0 elements
                          - Composition element #1: Failed
                            * Invalid tuple item in array 'tuple item #1 of array allOfTree':
                              - invalid tuple #1
                                * Provided JSON for 'tuple item #1 of array tuple item #1 of array allOfTree' contains not allowed unevaluated items [#2]
                MSG,
            ],
            'anyOfTree' => [
                AnyOfException::class,
                <<<'MSG'
                Invalid value for 'anyOfTree' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Invalid tuple item in array 'anyOfTree':
                      - invalid tuple #1
                        * Invalid value for 'tuple item #1 of array anyOfTree' declined by composition constraint
                          Requires to match at least one composition element
                          - Composition element #1: Failed
                            * Invalid tuple item in array 'tuple item #1 of array anyOfTree':
                              - invalid tuple #1
                                * Provided JSON for 'tuple item #1 of array tuple item #1 of array anyOfTree' contains not allowed unevaluated items [#2]
                          - Composition element #2: Failed
                            * Array 'tuple item #1 of array anyOfTree' must not contain more than 0 items
                  - Composition element #2: Failed
                    * Array 'anyOfTree' must not contain more than 0 items
                MSG,
            ],
            'oneOfTree' => [
                OneOfException::class,
                <<<'MSG'
                Invalid value for 'oneOfTree' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid tuple item in array 'oneOfTree':
                      - invalid tuple #1
                        * Invalid value for 'tuple item #1 of array oneOfTree' declined by composition constraint
                          Requires to match one composition element but matched 0 elements
                          - Composition element #1: Failed
                            * Invalid tuple item in array 'tuple item #1 of array oneOfTree':
                              - invalid tuple #1
                                * Provided JSON for 'tuple item #1 of array tuple item #1 of array oneOfTree' contains not allowed unevaluated items [#2]
                          - Composition element #2: Failed
                            * Array 'tuple item #1 of array oneOfTree' must not contain more than 0 items
                  - Composition element #2: Failed
                    * Array 'oneOfTree' must not contain more than 0 items
                MSG,
            ],
            'thenTree' => [
                ConditionalException::class,
                <<<'MSG'
                Invalid value for 'thenTree' declined by conditional composition constraint
                  - Condition: Valid
                  - Conditional branch failed:
                    * Invalid tuple item in array 'thenTree':
                      - invalid tuple #1
                        * Invalid value for 'tuple item #1 of array thenTree' declined by conditional composition constraint
                          - Condition: Valid
                          - Conditional branch failed:
                            * Invalid tuple item in array 'tuple item #1 of array thenTree':
                              - invalid tuple #1
                                * Provided JSON for 'tuple item #1 of array tuple item #1 of array thenTree' contains not allowed unevaluated items [#2]
                MSG,
            ],
            'elseTree' => [
                ConditionalException::class,
                <<<'MSG'
                Invalid value for 'elseTree' declined by conditional composition constraint
                  - Condition: Failed
                    * Array 'elseTree' must not contain more than 0 items
                  - Conditional branch failed:
                    * Invalid tuple item in array 'elseTree':
                      - invalid tuple #1
                        * Invalid value for 'tuple item #1 of array elseTree' declined by conditional composition constraint
                          - Condition: Failed
                            * Array 'tuple item #1 of array elseTree' must not contain more than 0 items
                          - Conditional branch failed:
                            * Invalid tuple item in array 'tuple item #1 of array elseTree':
                              - invalid tuple #1
                                * Provided JSON for 'tuple item #1 of array tuple item #1 of array elseTree' contains not allowed unevaluated items [#2]
                MSG,
            ],
        ];

        foreach ($compositions as $property => [$exceptionClass, $message]) {
            foreach ([[], ['a'], ['a', []], ['a', ['b']], ['a', ['b', ['c', []]]]] as $tree) {
                $object = new $className([$property => $tree]);
                $this->assertSame($tree, $object->{'get' . ucfirst($property)}());
            }

            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => ['a', [], 'x']],
                UnevaluatedItemsException::class,
                "Provided JSON for '$property' contains not allowed unevaluated items [#2]",
            );

            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => ['a', ['b', ['c', [], 9]]]],
                $exceptionClass,
                $message,
            );
        }
    }

    /**
     * The unevaluatedItems schema of every level validates the surplus items of that level, the tuple of the level
     * refers to the array of the next level.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsSchemaOfARecursiveTupleValidatesTheSurplusItemsOfEveryLevel(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('UnevaluatedItemsSchemaOnEveryLevel.json', $configuration);

        foreach (
            [
                [],
                ['a', [], 1, 2],
                ['a', ['b', [], 3], 4],
                ['a', ['b', ['c', [], 5, 6], 7], 8],
            ] as $tree
        ) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree, $object->getTree());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', [], 'x']],
            $this->getExpectedExceptionClass($configuration, InvalidUnevaluatedItemsException::class),
            <<<'MSG'
            Invalid unevaluated items in array 'tree':
              - invalid unevaluated item #2
                * Invalid type for 'unevaluated item': requires 'int', got 'string'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a', ['b', ['c', [], 'z'], 4, 'q']]],
            $this->getExpectedExceptionClass($configuration, InvalidTupleException::class),
            $configuration->collectErrors()
                ? <<<'MSG'
                Invalid tuple item in array 'tree':
                  - invalid tuple #1
                    * Invalid tuple item in array 'tuple item #1 of array tree':
                      - invalid tuple #1
                        * Invalid unevaluated items in array 'tuple item #1 of array tuple item #1 of array tree':
                          - invalid unevaluated item #2
                            * Invalid type for 'unevaluated item': requires 'int', got 'string'
                    * Invalid unevaluated items in array 'tuple item #1 of array tree':
                      - invalid unevaluated item #3
                        * Invalid type for 'unevaluated item': requires 'int', got 'string'
                MSG
                : <<<'MSG'
                Invalid tuple item in array 'tree':
                  - invalid tuple #1
                    * Invalid tuple item in array 'tuple item #1 of array tree':
                      - invalid tuple #1
                        * Invalid unevaluated items in array 'tuple item #1 of array tuple item #1 of array tree':
                          - invalid unevaluated item #2
                            * Invalid type for 'unevaluated item': requires 'int', got 'string'
                MSG,
        );
    }

    /**
     * A node with two compositions: the first one evaluates the leading items, the second one validates an item as a
     * node again. The nested node evaluates its own compositions between the two compositions of the enclosing node and
     * the unevaluatedItems reading what they evaluated. From the third level on the nested node is validated by the
     * very same composition as the enclosing one: what it evaluated must replace neither more nor fewer evaluated
     * items of the enclosing node.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testItemsEvaluatedByACompositionAreKeptIfASecondCompositionContainsANestedNode(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'ContainsInASecondCompositionReferencingTheOwningDefinition.json',
            $configuration,
        );

        $declined = [
            'anyOfTree' => [
                AnyOfException::class,
                <<<'MSG'
                Invalid value for 'anyOfTree' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * No item in array 'anyOfTree' matches the 'contains' constraint
                  - Composition element #2: Failed
                    * Array 'anyOfTree' must not contain more than 2 items
                MSG,
            ],
            'thenTree' => [
                ConditionalException::class,
                <<<'MSG'
                Invalid value for 'thenTree' declined by conditional composition constraint
                  - Condition: Valid
                  - Conditional branch failed:
                    * No item in array 'thenTree' matches the 'contains' constraint
                MSG,
            ],
        ];

        foreach ($declined as $property => [$exceptionClass, $message]) {
            // The innermost node evaluates one item, the node around it evaluates three
            foreach ([['a', 'b'], ['a', 'b', ['x']], ['a', 'b', ['a', 'b', ['x']]]] as $tree) {
                $this->assertSame($tree, (new $className([$property => $tree]))->{'get' . ucfirst($property)}());
            }

            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => ['a', 5]],
                $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
                "Provided JSON for '$property' contains not allowed unevaluated items [#1]",
            );

            // The innermost node evaluates two items, the node around it evaluates #0 and #2 only: it is no valid node
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => ['a', 'b', ['a', 5, ['x', 'y']]]],
                $this->getExpectedExceptionClass($configuration, $exceptionClass),
                $configuration->collectErrors()
                    ? <<<MSG
                    $message
                    Provided JSON for '$property' contains not allowed unevaluated items [#2]
                    MSG
                    : $message,
            );
        }
    }

    /**
     * The same for a tuple which references the owning definition inside of the second composition.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testItemsEvaluatedByACompositionAreKeptIfATupleOfASecondCompositionHoldsANestedNode(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'TupleInASecondCompositionReferencingTheOwningDefinition.json',
            $configuration,
        );

        $trees = [
            ['x', 'y'],
            // The nested node evaluates fewer items than the node around it
            [['x'], 'b', 'c'],
            [[['x'], 'b', 'c'], 'b'],
            [[['x'], 'b', 'c'], 'b', 'c'],
            // ... and as many
            [['x', 'y', 'z'], 'b', 'c'],
        ];

        foreach ($trees as $tree) {
            $this->assertSame($tree, (new $className(['tree' => $tree]))->getTree());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => [['x'], 5]],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tree' contains not allowed unevaluated items [#1]",
        );

        // The innermost node evaluates three items, the node around it only the first one
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => [[['x', 'y', 'z'], 5]]],
            $this->getExpectedExceptionClass($configuration, AnyOfException::class),
            <<<'MSG'
            Invalid value for 'tree' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Invalid tuple item in array 'tree':
                  - invalid tuple #0
                    * Provided JSON for 'tuple item #0 of array tree' contains not allowed unevaluated items [#1]
              - Composition element #2: Failed
                * Invalid tuple item in array 'tree':
                  - invalid tuple #0
                    * Invalid type for 'tuple item #0 of array tree': requires 'string', got 'array'
            MSG,
        );
    }

    /**
     * An expression grammar: the operators are tuples which reference the expression again, eight times in total. The
     * generator looks for the filters of the items on every level of the recursion. It has to visit each definition
     * once: following every path through the references takes minutes for this schema (the number of paths is the
     * factorial of the number of references), the bound is far above the fraction of a second the generation takes.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    public function testDefinitionWhichReferencesItselfManyTimesIsGeneratedWithoutFollowingEveryPath(): void
    {
        $start = hrtime(true);
        $className = $this->generateClassFromFile(
            'ExpressionWithManySelfReferences.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );
        $this->assertLessThan(30, (hrtime(true) - $start) / 1e9, 'The generation follows every path');

        $expressions = [
            1.5,
            'a',
            ['not', 'a'],
            ['+', 1.5, ['if', ['==', 'a', 1.5], ['not', 'b'], 2.5]],
        ];

        foreach ($expressions as $expression) {
            $this->assertSame($expression, (new $className(['expression' => $expression]))->getExpression());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['expression' => ['not', ['+', 1]]],
            AnyOfException::class,
            <<<'MSG'
            Invalid value for 'expression' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Invalid type for 'expression': requires 'float', got 'array'
              - Composition element #2: Failed
                * Invalid type for 'expression': requires 'string', got 'array'
              - Composition element #3: Failed
                * Array 'expression' must not contain less than 3 items
              - Composition element #4: Failed
                * Array 'expression' must not contain less than 4 items
              - Composition element #5: Failed
                * Array 'expression' must not contain less than 3 items
              - Composition element #6: Failed
                * Invalid tuple item in array 'expression':
                  - invalid tuple #1
                    * Invalid value for 'tuple item #1 of array expression' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Invalid type for 'tuple item #1 of array expression': requires 'float', got 'array'
                      - Composition element #2: Failed
                        * Invalid type for 'tuple item #1 of array expression': requires 'string', got 'array'
                      - Composition element #3: Failed
                        * Array 'tuple item #1 of array expression' must not contain less than 3 items
                      - Composition element #4: Failed
                        * Array 'tuple item #1 of array expression' must not contain less than 4 items
                      - Composition element #5: Failed
                        * Array 'tuple item #1 of array expression' must not contain less than 3 items
                      - Composition element #6: Failed
                        * Invalid tuple item in array 'tuple item #1 of array expression':
                          - invalid tuple #0
                            * Value for 'tuple item #0 of array tuple item #1 of array expression' must be "not", got "+"
            MSG,
        );
    }
}
