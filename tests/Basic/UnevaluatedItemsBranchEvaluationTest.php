<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\Arrays\InvalidUnevaluatedItemsException;
use PHPModelGenerator\Exception\Arrays\UnevaluatedItemsException;
use PHPModelGenerator\Exception\ComposedValue\AllOfException;
use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\ComposedValue\ConditionalException;
use PHPModelGenerator\Exception\ComposedValue\OneOfException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The `unevaluatedItems` keyword of a composition branch evaluates the items which are not evaluated by the
 * keywords of the branch itself: its items, additionalItems, contains and the compositions nested in the branch. It
 * doesn't see the keywords of the enclosing schema or of a sibling branch. A branch which fails evaluates nothing for
 * the enclosing array, a branch which succeeds hands the items it evaluated to the enclosing array.
 */
#[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
class UnevaluatedItemsBranchEvaluationTest extends AbstractPHPModelGeneratorTestCase
{
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsFalseOfAnAllOfBranchSeesTheContainsOfTheSameBranch(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('ContainsAndUnevaluatedItemsFalseInAllOfBranch.json', $configuration);

        // every item matches contains, nothing is left for unevaluatedItems
        foreach ([['a'], ['a', 'b']] as $tags) {
            $this->assertSame($tags, (new $className(['tags' => $tags]))->getTags());
        }

        // contains evaluates the matched item only
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, AllOfException::class),
            <<<'MSG'
            Invalid value for 'tags' declined by composition constraint
              Requires to match all composition elements but matched 0 elements
              - Composition element #1: Failed
                * Provided JSON for 'tags' contains not allowed unevaluated items [#1]
            MSG,
        );

        // contains doesn't match: the item is evaluated by nobody
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => [1]],
            $this->getExpectedExceptionClass($configuration, AllOfException::class),
            $configuration->collectErrors()
                ? <<<'MSG'
                Invalid value for 'tags' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * No item in array 'tags' matches the 'contains' constraint
                    * Provided JSON for 'tags' contains not allowed unevaluated items [#0]
                MSG
                : <<<'MSG'
                Invalid value for 'tags' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * No item in array 'tags' matches the 'contains' constraint
                MSG,
        );
    }

    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsFalseOfAnAnyOfBranchSeesTheContainsOfTheSameBranch(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('ContainsAndUnevaluatedItemsFalseInAnyOfBranch.json', $configuration);

        // the first branch succeeds (contains evaluates every item) / the second branch succeeds (no items)
        foreach ([['a'], ['a', 'b'], []] as $tags) {
            $this->assertSame($tags, (new $className(['tags' => $tags]))->getTags());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, AnyOfException::class),
            <<<'MSG'
            Invalid value for 'tags' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Provided JSON for 'tags' contains not allowed unevaluated items [#1]
              - Composition element #2: Failed
                * Array 'tags' must not contain more than 0 items
            MSG,
        );
    }

    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsSchemaOfAnAllOfBranchSeesTheContainsOfTheSameBranch(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'ContainsAndUnevaluatedItemsSchemaInAllOfBranch.json',
            $configuration,
        );

        // the strings are matched by contains, the integers are validated by unevaluatedItems
        foreach ([['a'], ['a', 'b'], ['a', 1], [1, 'a', 2]] as $tags) {
            $this->assertSame($tags, (new $className(['tags' => $tags]))->getTags());
        }

        // the boolean is neither matched by contains nor an integer
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a', true]],
            $this->getExpectedExceptionClass($configuration, AllOfException::class),
            <<<'MSG'
            Invalid value for 'tags' declined by composition constraint
              Requires to match all composition elements but matched 0 elements
              - Composition element #1: Failed
                * Invalid unevaluated items in array 'tags':
                  - invalid unevaluated item #1
                    * Invalid type for 'unevaluated item': requires 'int', got 'boolean'
            MSG,
        );
    }

    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsFalseOfABranchSeesTheCompositionNestedInTheSameBranch(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('AnyOfNestedInBranchWithUnevaluatedItemsFalse.json', $configuration);

        // the tuple of the nested anyOf evaluates the first item / the second branch of the anyOf accepts no items
        foreach ([['a'], []] as $tags) {
            $this->assertSame($tags, (new $className(['tags' => $tags]))->getTags());
        }

        // the tuple evaluates the first item only
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, AllOfException::class),
            <<<'MSG'
            Invalid value for 'tags' declined by composition constraint
              Requires to match all composition elements but matched 0 elements
              - Composition element #1: Failed
                * Provided JSON for 'tags' contains not allowed unevaluated items [#1]
            MSG,
        );
    }

    /**
     * The contains of a branch evaluates its matched items for the unevaluatedItems of the enclosing array also if
     * the branch is a reference to a definition. Both properties reference the same definition: the first reference
     * creates the property of the definition, the second one is a proxy of it.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testContainsOfAReferencedBranchEvaluatesItemsForTheUnevaluatedItemsOutsideOfTheBranch(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'ContainsInAReferencedBranchWithUnevaluatedItemsFalseOutsideOfTheBranch.json',
            $configuration,
        );

        foreach (['tags', 'labels'] as $propertyName) {
            foreach ([['a'], ['a', 'b']] as $items) {
                $this->assertSame(
                    $items,
                    (new $className([$propertyName => $items]))->{'get' . ucfirst($propertyName)}(),
                );
            }

            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => ['a', 1]],
                $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
                "Provided JSON for '$propertyName' contains not allowed unevaluated items [#1]",
            );
        }
    }

    /**
     * Two branches of a property reference the same definition, which holds a composition: the branches share the
     * composition validator of the definition, which is activated for each of them. The properties declare no type, a
     * declared type would be passed into the branches and turn each reference into a property of its own.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testCompositionOfADefinitionReferencedByTwoBranchesEvaluatesItemsForTheUnevaluatedItems(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'CompositionOfADefinitionReferencedByTwoBranches.json',
            $configuration,
        );

        foreach (['twoReferences', 'twoReferencesInAllOf', 'nestedReferences'] as $propertyName) {
            // the items keyword of the first branch of the definition evaluates every item
            foreach ([[], ['a'], ['a', 'b']] as $items) {
                $this->assertSame(
                    $items,
                    (new $className([$propertyName => $items]))->{'get' . ucfirst($propertyName)}(),
                );
            }

            // the items keyword of the first branch rejects the integer, the minItems of the second branch evaluates
            // no item
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => ['a', 1]],
                $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
                "Provided JSON for '$propertyName' contains not allowed unevaluated items [#0, #1]",
            );
        }
    }

    /**
     * The items a branch evaluates are only credited for an array: a string is accepted by the items keyword of the
     * branch (the keyword applies to arrays only) and has no items to credit.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testValueWhichIsNoArrayIsNotCreditedByTheArrayBranchesOfAnUntypedProperty(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'ArrayBranchOfAnUntypedPropertyWithUnevaluatedItemsFalse.json',
            $configuration,
        );

        foreach (['ab', 'abcdefg', ['a'], []] as $tags) {
            $this->assertSame($tags, (new $className(['tags' => $tags]))->getTags());
        }

        // the items keyword of the first branch rejects the integer, the second branch evaluates no item
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tags' contains not allowed unevaluated items [#0, #1]",
        );
    }

    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsFalseOfAThenBranchSeesTheContainsOfTheSameBranch(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('ContainsAndUnevaluatedItemsFalseInThenBranch.json', $configuration);

        // no items: the condition fails and there is no else branch / contains matches every item
        foreach ([[], ['a'], ['a', 'b']] as $tags) {
            $this->assertSame($tags, (new $className(['tags' => $tags]))->getTags());
        }

        // contains evaluates the matched item only
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, ConditionalException::class),
            <<<'MSG'
            Invalid value for 'tags' declined by conditional composition constraint
              - Condition: Valid
              - Conditional branch failed:
                * Provided JSON for 'tags' contains not allowed unevaluated items [#1]
            MSG,
        );
    }

    /**
     * The condition evaluates the items of its own contains for its own unevaluatedItems: ['a'] satisfies the
     * condition and takes the then branch, [1] and ['a', 1] fail the condition and take the else branch.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsFalseOfAnIfConditionSeesTheContainsOfTheSameCondition(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('ContainsAndUnevaluatedItemsFalseInIfCondition.json', $configuration);

        foreach ([['a'], ['a', 'b', 'c'], [1, 2, 3], ['a', 1, 2]] as $tags) {
            $this->assertSame($tags, (new $className(['tags' => $tags]))->getTags());
        }

        // the condition fails (contains matches the first item only, the second item is unevaluated) and the else
        // branch requires three items
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, ConditionalException::class),
            <<<'MSG'
            Invalid value for 'tags' declined by conditional composition constraint
              - Condition: Failed
                * Provided JSON for 'tags' contains not allowed unevaluated items [#1]
              - Conditional branch failed:
                * Array 'tags' must not contain less than 3 items
            MSG,
        );
    }

    /**
     * A condition which fails evaluates nothing for the enclosing array, also if its contains matched an item
     * before another keyword of the condition rejected the value. Crediting the item would accept ['a']: the
     * condition fails on minItems, the else branch evaluates no item.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testFailedIfConditionCreditsNothingToTheUnevaluatedItemsOfTheEnclosingArray(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'OuterUnevaluatedItemsFalseWithIfConditionWhichHasContainsAndUnevaluatedItemsFalse.json',
            $configuration,
        );

        // the condition succeeds and evaluates both items
        $this->assertSame(['a', 'b'], (new $className(['tags' => ['a', 'b']]))->getTags());

        // the condition fails on minItems after its contains matched the item
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a']],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tags' contains not allowed unevaluated items [#0]",
        );

        // the condition fails on its unevaluatedItems
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tags' contains not allowed unevaluated items [#0, #1]",
        );
    }

    /**
     * A then or else branch which fails evaluates nothing for the enclosing array. The failing conditional is
     * reported, the unevaluatedItems of the enclosing array still validates the value if the errors are collected:
     * the items matched by the contains of the failed branch are reported as unevaluated.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    public function testFailedThenAndElseBranchesCreditNothingToTheUnevaluatedItemsOfTheEnclosingArray(): void
    {
        $schemaFile = 'OuterUnevaluatedItemsFalseWithConditionalBranchesWhichHaveContainsAndUnevaluatedItemsFalse.json';

        // the unevaluatedItems of the enclosing array is only validated after the failed conditional if the errors
        // are collected
        $className = $this->generateClassFromFile($schemaFile, new GeneratorConfiguration());
        $directClassName = $this->generateClassFromFile(
            $schemaFile,
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // the then branch matches all items and evaluates them
        $this->assertSame(['a', 'b', 'c'], (new $className(['thenTags' => ['a', 'b', 'c']]))->getThenTags());
        // the condition fails and the else branch matches both items and evaluates them
        $this->assertSame([1, 2], (new $className(['elseTags' => [1, 2]]))->getElseTags());

        // the then branch fails on maxItems after its contains matched every item
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['thenTags' => ['a', 'b', 'c', 'd']],
            ErrorRegistryException::class,
            <<<'MSG'
            Invalid value for 'thenTags' declined by conditional composition constraint
              - Condition: Valid
              - Conditional branch failed:
                * Array 'thenTags' must not contain more than 3 items
            Provided JSON for 'thenTags' contains not allowed unevaluated items [#0, #1, #2, #3]
            MSG,
        );
        $this->assertInstantiationFailsWithMessage(
            $directClassName,
            ['thenTags' => ['a', 'b', 'c', 'd']],
            ConditionalException::class,
            <<<'MSG'
            Invalid value for 'thenTags' declined by conditional composition constraint
              - Condition: Valid
              - Conditional branch failed:
                * Array 'thenTags' must not contain more than 3 items
            MSG,
        );

        // the else branch fails on minItems after its contains matched the item
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['elseTags' => [1]],
            ErrorRegistryException::class,
            <<<'MSG'
            Invalid value for 'elseTags' declined by conditional composition constraint
              - Condition: Failed
                * Array 'elseTags' must not contain less than 3 items
              - Conditional branch failed:
                * Array 'elseTags' must not contain less than 2 items
            Provided JSON for 'elseTags' contains not allowed unevaluated items [#0]
            MSG,
        );
        $this->assertInstantiationFailsWithMessage(
            $directClassName,
            ['elseTags' => [1]],
            ConditionalException::class,
            <<<'MSG'
            Invalid value for 'elseTags' declined by conditional composition constraint
              - Condition: Failed
                * Array 'elseTags' must not contain less than 3 items
              - Conditional branch failed:
                * Array 'elseTags' must not contain less than 2 items
            MSG,
        );
    }

    /**
     * The unevaluatedItems of a branch doesn't see the indices which a sibling branch evaluated: the first branch
     * validates (and evaluates) every item as an integer, the second branch evaluates nothing and rejects every item.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsFalseOfABranchDoesNotSeeTheItemsWhichASiblingBranchEvaluated(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'SiblingBranchesWithUnevaluatedItemsSchemaAndFalse.json',
            $configuration,
        );

        // no item is left for the second branch
        $this->assertSame([], (new $className(['tags' => []]))->getTags());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => [1, 2]],
            $this->getExpectedExceptionClass($configuration, AllOfException::class),
            <<<'MSG'
            Invalid value for 'tags' declined by composition constraint
              Requires to match all composition elements but matched 1 element
              - Composition element #1: Valid
              - Composition element #2: Failed
                * Provided JSON for 'tags' contains not allowed unevaluated items [#0, #1]
            MSG,
        );
    }

    /**
     * Known gap: the compositions of a property with more than one type are not credited to its unevaluatedItems (the
     * validator of the array part does not find the compositions of the multi type property). The first branch is
     * valid and evaluates every item, the value should be accepted like it is for the same property without a type.
     * The test pins the current behaviour; it must be updated together with the fix. A sibling contains and tuple
     * items of the same property are credited.
     */
    public function testKnownGapCompositionOfAMultiTypePropertyIsNotCreditedToTheUnevaluatedItems(): void
    {
        $className = $this->generateClassFromFile(
            'AnyOfOfAMultiTypePropertyWithUnevaluatedItemsFalse.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertSame('ab', (new $className(['tags' => 'ab']))->getTags());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a']],
            UnevaluatedItemsException::class,
            "Provided JSON for 'tags' contains not allowed unevaluated items [#0]",
        );
    }

    /**
     * A composition which fails inside of a branch evaluates nothing for the enclosing array, also if some of its
     * branches succeeded: the first allOf branch evaluates every integer, but the allOf fails on minItems; the
     * condition evaluates every string, but the conditional fails on its then branch. The branch of the anyOf holding
     * the composition fails, the anyOf succeeds by its second branch (evaluating no item). Crediting the items of the
     * succeeding branches would accept [1, 2] and ['a', 'b'] although no succeeding branch evaluates them.
     *
     * The composition of the property itself rejects the value. Its succeeding branches keep their annotations for
     * the unevaluatedItems next to it (the spec drops the annotations per failing schema object): with collected
     * errors only the failed composition is reported.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testItemsEvaluatedByAFailedCompositionAreNotCreditedToTheEnclosingArray(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'FailedCompositionsWithOuterUnevaluatedItemsFalse.json',
            $configuration,
        );

        $object = new $className([
            'integersInBranch' => [1, 2, 3],
            'stringsInBranch' => ['a'],
            'integers' => [1, 2, 3],
            'strings' => ['a'],
        ]);
        $this->assertSame([1, 2, 3], $object->getIntegersInBranch());
        $this->assertSame(['a'], $object->getStringsInBranch());
        $this->assertSame([1, 2, 3], $object->getIntegers());
        $this->assertSame(['a'], $object->getStrings());

        // the anyOf succeeds by its second branch, which evaluates no item
        $this->assertSame([], (new $className(['integersInBranch' => []]))->getIntegersInBranch());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['integersInBranch' => [1, 2]],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'integersInBranch' contains not allowed unevaluated items [#0, #1]",
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['stringsInBranch' => ['a', 'b']],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'stringsInBranch' contains not allowed unevaluated items [#0, #1]",
        );

        // with collected errors the unevaluatedItems of the property is validated after the failed composition as
        // well: the branches which succeeded evaluated every item
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['integers' => [1, 2]],
            $this->getExpectedExceptionClass($configuration, AllOfException::class),
            <<<'MSG'
            Invalid value for 'integers' declined by composition constraint
              Requires to match all composition elements but matched 1 element
              - Composition element #1: Valid
              - Composition element #2: Failed
                * Array 'integers' must not contain less than 3 items
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['strings' => ['a', 'b']],
            $this->getExpectedExceptionClass($configuration, ConditionalException::class),
            <<<'MSG'
            Invalid value for 'strings' declined by conditional composition constraint
              - Condition: Valid
              - Conditional branch failed:
                * Array 'strings' must not contain more than 1 items
            MSG,
        );
    }

    /**
     * A branch which references a definition evaluates the items its definition evaluates, also by a keyword which
     * accepts every item: `additionalItems: true` evaluates every item behind the tuple, `items: true` every item.
     * Written inline the same branches are credited from their own keywords.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testReferencedBranchWithBooleanItemsKeywordsEvaluatesTheItems(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'ReferencedBranchesWithBooleanItemsKeywordsAndOuterUnevaluatedItemsFalse.json',
            $configuration,
        );

        foreach ([[], ['a'], ['a', 1, [2]]] as $items) {
            $object = new $className(['openTuple' => $items, 'anyItems' => $items]);
            $this->assertSame($items, $object->getOpenTuple());
            $this->assertSame($items, $object->getAnyItems());
        }

        $this->assertSame([1, 'a'], (new $className(['anyItems' => [1, 'a']]))->getAnyItems());

        // the tuple of the definition rejects the first item: the branch fails and evaluates nothing, the
        // unevaluatedItems of the property is only validated after the failed anyOf if the errors are collected
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['openTuple' => [1, 'a']],
            $this->getExpectedExceptionClass($configuration, AnyOfException::class),
            $configuration->collectErrors()
                ? <<<'MSG'
                Invalid value for 'openTuple' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Invalid tuple item in array 'openTuple':
                      - invalid tuple #0
                        * Invalid type for 'tuple item #0 of array openTuple': requires 'string', got 'integer'
                Provided JSON for 'openTuple' contains not allowed unevaluated items [#0, #1]
                MSG
                : <<<'MSG'
                Invalid value for 'openTuple' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Invalid tuple item in array 'openTuple':
                      - invalid tuple #0
                        * Invalid type for 'tuple item #0 of array openTuple': requires 'string', got 'integer'
                MSG,
        );
    }

    /**
     * additionalItems evaluates the items behind the tuple of its own schema object only: without a tuple next to it
     * the keyword has no effect. A branch which references a definition consists of two schema objects (the branch
     * and the definition), the additionalItems of one of them doesn't extend the tuple of the other one. Pooling the
     * keywords of both objects was rejected: it accepted ['a', 1] for a tuple of one item next to a definition with
     * `additionalItems: true`, which evaluates nothing.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testAdditionalItemsOfABranchEvaluatesItemsOnlyBehindATupleOfTheSameSchemaObject(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'AdditionalItemsNextToATupleOfAnotherSchemaObject.json',
            $configuration,
        );

        $object = new $className([
            'referencedTupleWithSiblingAdditionalItems' => ['a', 'b'],
            'referencedAdditionalItemsWithSiblingTuple' => ['a'],
            'additionalItemsWithoutTuple' => ['foo', 'bar'],
            'tupleWithAdditionalItems' => ['a', 1, true],
        ]);
        $this->assertSame(['a', 'b'], $object->getReferencedTupleWithSiblingAdditionalItems());
        $this->assertSame(['a'], $object->getReferencedAdditionalItemsWithSiblingTuple());
        $this->assertSame(['foo', 'bar'], $object->getAdditionalItemsWithoutTuple());
        $this->assertSame(['a', 1, true], $object->getTupleWithAdditionalItems());

        // the tuple of the definition evaluates two items, the additionalItems next to the reference has no tuple
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['referencedTupleWithSiblingAdditionalItems' => ['a', 'b', 'c']],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'referencedTupleWithSiblingAdditionalItems' contains not allowed unevaluated items [#2]",
        );

        // the tuple next to the reference evaluates one item, the additionalItems of the definition has no tuple
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['referencedAdditionalItemsWithSiblingTuple' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'referencedAdditionalItemsWithSiblingTuple' contains not allowed unevaluated items [#1]",
        );

        // without a tuple the additionalItems of the branch evaluates nothing, unevaluatedItems validates every item
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['additionalItemsWithoutTuple' => ['foo', 1]],
            $this->getExpectedExceptionClass($configuration, InvalidUnevaluatedItemsException::class),
            <<<'MSG'
            Invalid unevaluated items in array 'additionalItemsWithoutTuple':
              - invalid unevaluated item #1
                * Invalid type for 'unevaluated item': requires 'string', got 'integer'
            MSG,
        );
    }

    /**
     * A branch which succeeds hands the items it evaluated (its contains matched every item, its own
     * unevaluatedItems evaluated the rest) to the unevaluatedItems of the enclosing array. A branch which fails
     * evaluates nothing for the enclosing array: the items matched by the contains of a failed branch stay
     * unevaluated. Crediting them would accept ['a'] although no succeeding branch evaluates the item.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testBranchWithItsOwnUnevaluatedItemsCreditsTheEnclosingArrayOnlyIfTheBranchSucceeds(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'OuterAndBranchUnevaluatedItemsFalseWithContainsInTheBranch.json',
            $configuration,
        );

        // the first branch succeeds and evaluates both items
        $this->assertSame(['a', 'b'], (new $className(['tags' => ['a', 'b']]))->getTags());

        // the first branch fails on minItems: the item matched by its contains isn't evaluated by anybody
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a']],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tags' contains not allowed unevaluated items [#0]",
        );

        // the first branch fails on its unevaluatedItems: neither the matched nor the unevaluated item is credited
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tags' contains not allowed unevaluated items [#0, #1]",
        );
    }

    /**
     * A composition nested in the condition, the then or the else branch of a conditional evaluates items for the
     * enclosing array like a composition nested in an allOf / anyOf / oneOf branch: the items count if the nested
     * composition and every schema around it up to the enclosing array succeed. A then / else branch with nothing but
     * a composition (or a condition with nothing but a composition) credited no item at all, so a nested `if` inside
     * a `then` (the official suite case "unevaluatedItems and contains interact to control item dependency
     * relationship") rejected the items its condition matched.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testCompositionNestedInAConditionalEvaluatesItemsForTheEnclosingArray(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'CompositionsNestedInConditionalsWithOuterUnevaluatedItemsFalse.json',
            $configuration,
        );

        $object = new $className([
            'allOfInThen' => ['a'],
            'anyOfInElse' => ['a'],
            'allOfInCondition' => ['a'],
            'ifInThen' => ['a', 'b', 'a'],
            'ifInElse' => ['b'],
            'allOfInFailingThen' => ['a'],
        ]);
        $this->assertSame(['a'], $object->getAllOfInThen());
        $this->assertSame(['a'], $object->getAnyOfInElse());
        $this->assertSame(['a'], $object->getAllOfInCondition());
        $this->assertSame(['a', 'b', 'a'], $object->getIfInThen());
        $this->assertSame(['b'], $object->getIfInElse());
        $this->assertSame(['a'], $object->getAllOfInFailingThen());

        // the condition passes in both cases, the else branch with the nested composition isn't applied
        $this->assertSame(['a'], (new $className(['ifInElse' => ['a']]))->getIfInElse());

        foreach (
            [
                // the tuple of the composition nested in the then branch evaluates the first item only
                ['allOfInThen', ['a', 'b'], '#1'],
                // the condition passes, the else branch isn't applied, minItems evaluates nothing
                ['anyOfInElse', ['a', 'b'], '#0, #1'],
                // the condition fails: the tuple of its nested composition evaluates nothing
                ['allOfInCondition', ['b'], '#0'],
                // the condition passes and evaluates the first item only
                ['allOfInCondition', ['a', 'b'], '#1'],
                // no item matches the condition of the nested if
                ['ifInThen', ['a', 'c'], '#1'],
                // the outer condition fails, there is no else branch
                ['ifInThen', ['b'], '#0'],
                // the outer condition passes and evaluates 'a', the else branch with the nested if isn't applied
                ['ifInElse', ['a', 'b'], '#1'],
                // the then branch fails on maxItems: the items its nested composition evaluated don't count, the
                // anyOf succeeds by its second branch which evaluates nothing
                ['allOfInFailingThen', ['a', 'b'], '#0, #1'],
            ] as [$property, $items, $unevaluatedItems]
        ) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => $items],
                $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
                "Provided JSON for '$property' contains not allowed unevaluated items [$unevaluatedItems]",
            );
        }
    }

    /**
     * The Draft 2019-09 counterpart of the composition nested in a then branch, evaluating its items by the tuple
     * form of `items`.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testTupleOfACompositionNestedInAThenBranchEvaluatesItemsForTheEnclosingArray(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'TupleInAllOfNestedInThenWithOuterUnevaluatedItemsFalse.json',
            $configuration,
        );

        foreach ([[], ['a']] as $tags) {
            $this->assertSame($tags, (new $className(['tags' => $tags]))->getTags());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a', 'b']],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tags' contains not allowed unevaluated items [#1]",
        );
    }

    /**
     * The unevaluatedItems of an untyped property is processed before its composition narrows the type of the property
     * to one which can't hold an array. The keyword ignores every other value, but its validator is rendered. Skipping
     * the properties without an array type when the evaluation is prepared crashed the validation of every value.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsOfAPropertyNarrowedToAnotherTypeIgnoresTheValue(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('PropertiesNarrowedToANonArrayType.json', $configuration);

        $object = new $className(['denied' => 'a', 'schema' => 1, 'branch' => 'ab']);
        $this->assertSame('a', $object->getDenied());
        $this->assertSame(1, $object->getSchema());
        $this->assertSame('ab', $object->getBranch());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['denied' => 1],
            $this->getExpectedExceptionClass($configuration, AnyOfException::class),
            <<<'MSG'
            Invalid value for 'denied' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Invalid type for 'denied': requires 'string', got 'integer'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['branch' => 'abc'],
            $this->getExpectedExceptionClass($configuration, AnyOfException::class),
            <<<'MSG'
            Invalid value for 'branch' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Invalid value for 'branch' declined by conditional composition constraint
                  - Condition: Valid
                  - Conditional branch failed:
                    * Invalid type for 'branch': requires 'array', got 'string'
            MSG,
        );
    }

    /**
     * The branch holds two `contains`: the one of the definition and the one next to the reference. Both hand the items
     * they matched to the enclosing unevaluatedItems, but each of them requires a match of its own: sharing the matches
     * let the second one pass if only the first one matched.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testEachContainsOfABranchRequiresAMatchOfItsOwn(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile(
            'BranchWithAContainsNextToAReferenceToAnotherContains.json',
            $configuration,
        );

        // the items matched by both keywords are evaluated / the second branch succeeds (no items)
        foreach ([['a', 1], [1, 'a', 2], []] as $value) {
            $this->assertSame($value, (new $className(['tags' => $value]))->getTags());
        }

        // only the contains of the definition / only the one next to the reference matches
        foreach ([['a'], [1]] as $value) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['tags' => $value],
                $this->getExpectedExceptionClass($configuration, AnyOfException::class),
                <<<'MSG'
                Invalid value for 'tags' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * No item in array 'tags' matches the 'contains' constraint
                  - Composition element #2: Failed
                    * Array 'tags' must not contain more than 0 items
                MSG . ($configuration->collectErrors()
                    // the failed composition evaluates no item
                    ? "\nProvided JSON for 'tags' contains not allowed unevaluated items [#0]"
                    : ''),
            );
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a', 1, true]],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tags' contains not allowed unevaluated items [#2]",
        );
    }

    /**
     * The contains in the composition of the definition is rendered for two compositions: the one of the property,
     * whose evaluated items nobody reads, and the one of the branch, whose unevaluatedItems reads them. Only the latter
     * prepares the list of the matched items: adding the matches to the missing list crashed the validation.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testContainsOfADefinitionReferencedWithAndWithoutUnevaluatedItems(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'ContainsOfADefinitionReferencedWithAndWithoutUnevaluatedItems.json',
            $configuration,
        );

        $this->assertSame([true, false], (new $className(['tags' => [true, false]]))->getTags());
    }

    /**
     * The composition of the definition is a part of the property and of the branch, which reference the same
     * definition. Only the unevaluatedItems of the branch reads the items evaluated by the composition of the branch:
     * rendering one method for both compositions lost them, the branch saw every item as unevaluated.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testBranchSeesTheCompositionOfADefinitionThePropertyReferencesAsWell(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'DefinitionWithACompositionReferencedByAPropertyAndItsBranch.json',
            $configuration,
        );

        $validValues = [
            // the definition evaluates every integer for the branch / for the branch and the property
            'branch' => [1, 2],
            'both' => [1, 2],
            // only the first / only the second branch matches
            'oneOf' => [1],
            // the condition holds / fails for the string, which is not evaluated
            'conditional' => [1],
        ];

        foreach ($validValues as $property => $value) {
            $this->assertSame($value, (new $className([$property => $value]))->{'get' . ucfirst($property)}());
        }

        $this->assertSame([1, 'a'], (new $className(['oneOf' => [1, 'a']]))->getOneOf());
        $this->assertSame([1, 'a'], (new $className(['conditional' => [1, 'a']]))->getConditional());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['branch' => [1, 'a']],
            $this->getExpectedExceptionClass($configuration, AnyOfException::class),
            <<<'MSG'
            Invalid value for 'branch' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Provided JSON for 'branch' contains not allowed unevaluated items [#1]
            MSG,
        );

        // both branches match
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['oneOf' => [1, 2]],
            $this->getExpectedExceptionClass($configuration, OneOfException::class),
            <<<'MSG'
            Invalid value for 'oneOf' declined by composition constraint
              Requires to match one composition element but matched 2 elements
              - Composition element #1: Valid
              - Composition element #2: Valid
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['conditional' => [1, 2]],
            $this->getExpectedExceptionClass($configuration, ConditionalException::class),
            <<<'MSG'
            Invalid value for 'conditional' declined by conditional composition constraint
              - Condition: Valid
              - Conditional branch failed:
                * Array 'conditional' must not contain more than 1 items
            MSG,
        );
    }
}
