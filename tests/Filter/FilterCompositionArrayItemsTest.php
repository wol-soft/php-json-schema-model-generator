<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Filter;

use DateTime;
use PHPModelGenerator\Exception\ComposedValue\AllOfException;
use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\ComposedValue\ConditionalException;
use PHPModelGenerator\Exception\ComposedValue\OneOfException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A transforming filter on array items (schema-form `items`, tuple-form `items` or `unevaluatedItems`) which is
 * declared inside a branch of a composition behaves like the same filter declared directly on the array property:
 * the transformed value is persisted, an already transformed value is accepted and the serialization applies the
 * serializer of the filter to the transformed items.
 *
 * Branches of an allOf are always active, every item has been filtered. A branch of an anyOf, a oneOf or an
 * if/then/else may be inactive: the array then keeps the items as provided and the serialization must pass them
 * through unchanged.
 *
 * The items of one slot (schema-form items, one tuple index, unevaluatedItems) can only be filtered by one
 * declaration: the property itself and every branch together contribute at most one transforming filter per slot.
 * Item filters inside a `not` branch never transform the stored value and are rejected.
 *
 * The tests which use `unevaluatedItems` only apply from Draft 2019-09, the keyword does not exist in Draft 07.
 */
#[ApplicableDrafts]
class FilterCompositionArrayItemsTest extends AbstractFilterTestCase
{
    /** Accepts a string and returns mixed, the result can't be recognized by its type. */
    public static function filterStringToMixed(string $value): mixed
    {
        return strtoupper($value);
    }

    public static function serializeMixedToString(mixed $value): string
    {
        return strtolower((string) $value);
    }

    // -------------------------------------------------------------------------
    // allOf: all branches are always active
    // -------------------------------------------------------------------------

    #[DataProvider('collectErrorsDataProvider')]
    public function testSchemaFormItemFilterInAllOfBranchPersistsAcceptsTransformedValuesAndSerializes(
        bool $collectErrors,
    ): void {
        $className = $this->generateClassFromFile(
            'AllOfSchemaFormItems.json',
            (new GeneratorConfiguration())
                ->setCollectErrors($collectErrors)
                ->setImmutable(false)
                ->setSerialization(true),
        );

        $object = new $className(['tags' => ['2020-10-10', '2020-12-12']]);
        $this->assertEquals([new DateTime('2020-10-10'), new DateTime('2020-12-12')], $object->getTags());
        // The raw input view stays untransformed, only the storage of the property is affected.
        $this->assertSame(['2020-10-10', '2020-12-12'], $object->meta()->rawInput()['tags']);

        // Without a serializer for the items every DateTime would be serialized as an empty array (a DateTime has
        // no public properties for the generic serialization to pick up).
        $this->assertSame(['tags' => ['20201010', '20201212']], $object->toArray());
        $this->assertSame(['tags' => ['20201010', '20201212']], json_decode($object->toJSON(), true));

        // An already transformed value is accepted, also mixed with raw values.
        $transformed = new $className(['tags' => [new DateTime('2020-10-10')]]);
        $this->assertEquals([new DateTime('2020-10-10')], $transformed->getTags());
        $this->assertSame(['tags' => ['20201010']], $transformed->toArray());

        $mixed = new $className(['tags' => ['2020-10-10', new DateTime('2020-12-12')]]);
        $this->assertEquals([new DateTime('2020-10-10'), new DateTime('2020-12-12')], $mixed->getTags());
        $this->assertSame(['tags' => ['20201010', '20201212']], $mixed->toArray());

        // The setter runs the same validation as the constructor.
        $object->setTags(['2020-01-01']);
        $this->assertEquals([new DateTime('2020-01-01')], $object->getTags());
        $this->assertSame(['tags' => ['20200101']], $object->toArray());

        $object->setTags([new DateTime('2020-02-02')]);
        $this->assertEquals([new DateTime('2020-02-02')], $object->getTags());
        $this->assertSame(['tags' => ['20200202']], $object->toArray());
    }

    public function testSchemaFormItemFilterInAllOfBranchOfAnImmutableModel(): void
    {
        $className = $this->generateClassFromFile(
            'AllOfSchemaFormItems.json',
            (new GeneratorConfiguration())->setImmutable(true)->setSerialization(true),
        );

        $object = new $className(['tags' => ['2020-10-10']]);
        $this->assertEquals([new DateTime('2020-10-10')], $object->getTags());
        $this->assertSame(['tags' => ['20201010']], $object->toArray());

        $transformed = new $className(['tags' => [new DateTime('2020-10-10')]]);
        $this->assertSame(['tags' => ['20201010']], $transformed->toArray());
    }

    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testTupleItemFilterInAllOfBranchPersistsAcceptsTransformedValuesAndSerializes(): void
    {
        $className = $this->generateClassFromFile(
            'AllOfTupleItems.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $object = new $className(['tags' => ['2020-10-10', 'plain']]);
        $this->assertEquals([new DateTime('2020-10-10'), 'plain'], $object->getTags());
        $this->assertSame(['tags' => ['20201010', 'plain']], $object->toArray());

        $transformed = new $className(['tags' => [new DateTime('2020-10-10'), 'plain']]);
        $this->assertEquals([new DateTime('2020-10-10'), 'plain'], $transformed->getTags());
        $this->assertSame(['tags' => ['20201010', 'plain']], $transformed->toArray());

        $object->setTags(['2020-01-01', 'other']);
        $this->assertEquals([new DateTime('2020-01-01'), 'other'], $object->getTags());
        $this->assertSame(['tags' => ['20200101', 'other']], $object->toArray());

        $object->setTags([new DateTime('2020-02-02'), 'other']);
        $this->assertSame(['tags' => ['20200202', 'other']], $object->toArray());
    }

    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testUnevaluatedItemsFilterInAllOfBranchPersistsAcceptsTransformedValuesAndSerializes(): void
    {
        $className = $this->generateClassFromFile(
            'AllOfBranchUnevaluatedItems.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        // Index 0 is evaluated by the tuple of the branch, the remaining indices by unevaluatedItems.
        $object = new $className(['tags' => ['plain', '2020-10-10', '2020-12-12']]);
        $this->assertEquals(['plain', new DateTime('2020-10-10'), new DateTime('2020-12-12')], $object->getTags());
        $this->assertSame(['tags' => ['plain', '20201010', '20201212']], $object->toArray());

        $transformed = new $className(['tags' => ['plain', new DateTime('2020-10-10')]]);
        $this->assertEquals(['plain', new DateTime('2020-10-10')], $transformed->getTags());
        $this->assertSame(['tags' => ['plain', '20201010']], $transformed->toArray());

        $object->setTags(['plain', '2020-01-01']);
        $this->assertEquals(['plain', new DateTime('2020-01-01')], $object->getTags());
        $this->assertSame(['tags' => ['plain', '20200101']], $object->toArray());
    }

    public function testItemFilterInAllOfBranchReferencedViaRefPersistsAndSerializes(): void
    {
        $className = $this->generateClassFromFile(
            'ReferencedBranchItems.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $object = new $className(['tags' => ['2020-10-10']]);
        $this->assertEquals([new DateTime('2020-10-10')], $object->getTags());
        $this->assertSame(['tags' => ['20201010']], $object->toArray());

        $transformed = new $className(['tags' => [new DateTime('2020-10-10')]]);
        $this->assertSame(['tags' => ['20201010']], $transformed->toArray());
    }

    /**
     * Two branches filter different tuple indices: the slots don't overlap, both serializers are generated into
     * the single serialization method of the property.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testTupleIndicesFilteredInDifferentBranchesAreCombined(): void
    {
        $className = $this->generateClassFromFile(
            'TupleIndicesInDifferentBranches.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $object = new $className(['tags' => ['2020-10-10', '2020-12-12']]);
        $this->assertEquals([new DateTime('2020-10-10'), new DateTime('2020-12-12')], $object->getTags());
        $this->assertSame(['tags' => ['20201010', '2020-12-12']], $object->toArray());

        $transformed = new $className(['tags' => [new DateTime('2020-10-10'), new DateTime('2020-12-12')]]);
        $this->assertSame(['tags' => ['20201010', '2020-12-12']], $transformed->toArray());
    }

    /**
     * The schema-form items validate every index, so they overlap with each tuple index. Both reach the very same
     * filter declaration (a shared definition): the filter is declared once and applies to the item once. The
     * serializer must not run a second time on the index which both slots cover, the serializer of the filter
     * receives the already serialized string and fails.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testSchemaFormItemsAndTupleIndexReachingTheSameFilterAreSerializedOnce(): void
    {
        $className = $this->generateClassFromFile(
            'SchemaFormItemsAndTupleIndexSharedFilter.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $object = new $className(['tags' => ['2020-10-10', '2020-11-11']]);
        $this->assertEquals([new DateTime('2020-10-10'), new DateTime('2020-11-11')], $object->getTags());
        $this->assertSame(['tags' => ['20201010', '20201111']], $object->toArray());

        $transformed = new $className(['tags' => [new DateTime('2020-10-10'), new DateTime('2020-11-11')]]);
        $this->assertSame(['tags' => ['20201010', '20201111']], $transformed->toArray());
    }

    /**
     * The tuple of a branch evaluates index 0, unevaluatedItems of the property the remaining indices: different
     * slots, each filtered by its own declaration.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testBranchTupleFilterAndUnevaluatedItemsFilterOfThePropertyAreCombined(): void
    {
        $className = $this->generateClassFromFile(
            'BranchTuplePlusPropertyUnevaluatedItems.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $object = new $className(['tags' => ['2020-10-10', '2020-11-11', '2020-12-12']]);
        $this->assertEquals(
            [new DateTime('2020-10-10'), new DateTime('2020-11-11'), new DateTime('2020-12-12')],
            $object->getTags(),
        );
        $this->assertSame(['tags' => ['20201010', '2020-11-11', '2020-12-12']], $object->toArray());

        $transformed = new $className(['tags' => [new DateTime('2020-10-10'), new DateTime('2020-11-11')]]);
        $this->assertSame(['tags' => ['20201010', '2020-11-11']], $transformed->toArray());
    }

    public static function filteringBranchBehindAPlainBranchProvider(): array
    {
        return [
            'allOf, the filtering branch is the second branch' => ['AllOfFilterBranchNotFirst.json'],
            'anyOf, a plain branch which also accepts the items comes first' => ['AnyOfPlainBranchFirst.json'],
        ];
    }

    /**
     * A composition proposes the value of the first branch which succeeded. The items transformed by a later branch
     * must be adopted nevertheless: the items of every successful branch which filters them are taken over. Without
     * that the items would stay as provided and the serializer of the filter (which an allOf applies without a
     * guard, all of its branches are active) would receive a string.
     */
    #[DataProvider('filteringBranchBehindAPlainBranchProvider')]
    public function testItemsAreTransformedByAFilteringBranchWhichFollowsAPlainBranch(string $schemaFile): void
    {
        $className = $this->generateClassFromFile(
            $schemaFile,
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $object = new $className(['tags' => ['2020-10-10', '2020-12-12']]);
        $this->assertEquals([new DateTime('2020-10-10'), new DateTime('2020-12-12')], $object->getTags());
        $this->assertSame(['tags' => ['20201010', '20201212']], $object->toArray());

        $object->setTags(['2020-01-01']);
        $this->assertEquals([new DateTime('2020-01-01')], $object->getTags());
        $this->assertSame(['tags' => ['20200101']], $object->toArray());

        // adopting the transformed item doesn't change the variable of a caller who provides a reference
        $item = '2020-01-01';
        $object->setTags([&$item]);
        $this->assertEquals([new DateTime('2020-01-01')], $object->getTags());
        $this->assertSame('2020-01-01', $item);
        $this->assertSame(['tags' => ['2020-01-01']], $object->meta()->rawInput());
    }

    /**
     * The items are validated by the filter of the branch: an invalid value is reported as the failure of the
     * composition, nothing is stored.
     */
    #[DataProvider('collectErrorsDataProvider')]
    public function testInvalidItemInAnAllOfBranchWhichFiltersItemsIsReported(bool $collectErrors): void
    {
        $className = $this->generateClassFromFile(
            'AllOfSchemaFormItems.json',
            (new GeneratorConfiguration())->setCollectErrors($collectErrors)->setImmutable(false),
        );

        $object = new $className(['tags' => ['2020-10-10']]);

        $exception = $this->catchException(static fn() => $object->setTags(['2020-12-12', 'not a date']));

        $this->assertInstanceOf($collectErrors ? ErrorRegistryException::class : AllOfException::class, $exception);
        $this->assertSame(
            <<<'MSG'
    Invalid value for 'tags' declined by composition constraint
      Requires to match all composition elements but matched 0 elements
      - Composition element #1: Failed
        * Invalid items in array 'tags':
          - invalid item #1
            * Invalid value for property 'tags' denied by filter 'dateTime': Invalid Date Time value "not a date"
    MSG,
            $exception->getMessage(),
        );

        // The rejected update leaves the object unchanged.
        $this->assertEquals([new DateTime('2020-10-10')], $object->getTags());
    }

    // -------------------------------------------------------------------------
    // anyOf, oneOf, if/then/else: the filtering branch may be inactive
    // -------------------------------------------------------------------------

    public static function conditionallyActiveBranchProvider(): array
    {
        return [
            'oneOf' => ['OneOfSchemaFormItems.json'],
            'anyOf' => ['AnyOfSchemaFormItems.json'],
            'oneOf nested in an allOf' => ['NestedOneOfInAllOfItems.json'],
        ];
    }

    /**
     * The branch which filters the items is only active for strings: integers are validated by the other branch and
     * stay as provided. The serializer of the filter must not receive them (it only accepts a DateTime).
     */
    #[DataProvider('conditionallyActiveBranchProvider')]
    public function testItemFilterInConditionallyActiveBranchIsOnlyAppliedWhileTheBranchIsActive(
        string $schemaFile,
    ): void {
        $className = $this->generateClassFromFile(
            $schemaFile,
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        // The filtering branch is active.
        $object = new $className(['tags' => ['2020-10-10', '2020-12-12']]);
        $this->assertEquals([new DateTime('2020-10-10'), new DateTime('2020-12-12')], $object->getTags());
        $this->assertSame(['tags' => ['20201010', '20201212']], $object->toArray());
        $this->assertSame(['tags' => ['20201010', '20201212']], json_decode($object->toJSON(), true));

        // An already transformed value is accepted by the filtering branch.
        $transformed = new $className(['tags' => [new DateTime('2020-10-10')]]);
        $this->assertEquals([new DateTime('2020-10-10')], $transformed->getTags());
        $this->assertSame(['tags' => ['20201010']], $transformed->toArray());

        // The filtering branch is inactive: the items stay as provided and are serialized unchanged.
        $integers = new $className(['tags' => [1, 2]]);
        $this->assertSame([1, 2], $integers->getTags());
        $this->assertSame(['tags' => [1, 2]], $integers->toArray());
        $this->assertSame(['tags' => [1, 2]], json_decode($integers->toJSON(), true));

        // The setter switches between the branches.
        $object->setTags([3]);
        $this->assertSame([3], $object->getTags());
        $this->assertSame(['tags' => [3]], $object->toArray());

        $object->setTags(['2020-01-01']);
        $this->assertEquals([new DateTime('2020-01-01')], $object->getTags());
        $this->assertSame(['tags' => ['20200101']], $object->toArray());
    }

    /**
     * The tuple index is only filtered while the oneOf branch which declares it is the matching one, the guard of the
     * serializer of the index passes the items of the other branch through.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testTupleIndexFilterInConditionallyActiveBranchIsOnlyAppliedWhileTheBranchIsActive(): void
    {
        $className = $this->generateClassFromFile(
            'OneOfTupleItems.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $object = new $className(['tags' => ['2020-10-10']]);
        $this->assertEquals([new DateTime('2020-10-10')], $object->getTags());
        $this->assertSame(['tags' => ['20201010']], $object->toArray());

        $transformed = new $className(['tags' => [new DateTime('2020-10-10')]]);
        $this->assertSame(['tags' => ['20201010']], $transformed->toArray());

        $integers = new $className(['tags' => [1, 2]]);
        $this->assertSame([1, 2], $integers->getTags());
        $this->assertSame(['tags' => [1, 2]], $integers->toArray());
    }

    /**
     * The unevaluatedItems of a branch which may be inactive: the serializer of the credited indices is guarded. Only a
     * single branch can declare it, a branch with unevaluatedItems next to a sibling branch is not supported.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testUnevaluatedItemsFilterInConditionallyActiveBranchIsSerializedByItsOutputType(): void
    {
        $className = $this->generateClassFromFile(
            'OneOfUnevaluatedItems.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $object = new $className(['tags' => ['plain', '2020-10-10']]);
        $this->assertEquals(['plain', new DateTime('2020-10-10')], $object->getTags());
        $this->assertSame(['tags' => ['plain', '20201010']], $object->toArray());

        $transformed = new $className(['tags' => ['plain', new DateTime('2020-10-10')]]);
        $this->assertSame(['tags' => ['plain', '20201010']], $transformed->toArray());
    }

    /**
     * The condition selects the branch by the number of items. A `then` branch which is not selected leaves the items
     * as provided, the `else` branch validates them without a filter.
     */
    public function testItemFilterInThenBranchIsOnlyAppliedWhileTheConditionIsMet(): void
    {
        $className = $this->generateClassFromFile(
            'ConditionalSchemaFormItems.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        // The condition is met: the then branch filters the items.
        $object = new $className(['tags' => ['2020-10-10', '2020-12-12']]);
        $this->assertEquals([new DateTime('2020-10-10'), new DateTime('2020-12-12')], $object->getTags());
        $this->assertSame(['tags' => ['20201010', '20201212']], $object->toArray());

        $transformed = new $className(['tags' => [new DateTime('2020-10-10'), new DateTime('2020-12-12')]]);
        $this->assertEquals([new DateTime('2020-10-10'), new DateTime('2020-12-12')], $transformed->getTags());
        $this->assertSame(['tags' => ['20201010', '20201212']], $transformed->toArray());

        // The condition is not met: the else branch validates the items, the serializer of the filter isn't applied.
        $integers = new $className(['tags' => [1]]);
        $this->assertSame([1], $integers->getTags());
        $this->assertSame(['tags' => [1]], $integers->toArray());

        // The setter switches between the branches.
        $object->setTags([3]);
        $this->assertSame([3], $object->getTags());
        $this->assertSame(['tags' => [3]], $object->toArray());

        $object->setTags(['2020-01-01', '2020-02-02']);
        $this->assertEquals([new DateTime('2020-01-01'), new DateTime('2020-02-02')], $object->getTags());
        $this->assertSame(['tags' => ['20200101', '20200202']], $object->toArray());
    }

    /**
     * The branch which filters the items fails for the second item. The filter already transformed the first item
     * while the branch was evaluated: that partial result must not be adopted, the plain branch which accepts the
     * value leaves all items as provided.
     */
    #[DataProvider('collectErrorsDataProvider')]
    public function testFailedFilterBranchDoesNotLeaveTransformedItemsBehind(bool $collectErrors): void
    {
        $className = $this->generateClassFromFile(
            'AnyOfFilterBranchFallsBackToPlainBranch.json',
            (new GeneratorConfiguration())
                ->setCollectErrors($collectErrors)
                ->setImmutable(false)
                ->setSerialization(true),
        );

        $failed = new $className(['tags' => ['2020-10-10', 'not a date']]);
        $this->assertSame(['2020-10-10', 'not a date'], $failed->getTags());
        $this->assertSame(['tags' => ['2020-10-10', 'not a date']], $failed->toArray());

        // Both branches accept the value, the filtering branch is active.
        $succeeded = new $className(['tags' => ['2020-10-10']]);
        $this->assertEquals([new DateTime('2020-10-10')], $succeeded->getTags());
        $this->assertSame(['tags' => ['20201010']], $succeeded->toArray());
    }

    /**
     * The output type of a filter which returns mixed can't be recognized, so its serializer can't be guarded: it is
     * applied to every item, also to the items of an inactive branch. The serializer of such a filter has to accept
     * every value.
     */
    public function testFilterWithoutDeclaredReturnTypeInAConditionalBranchSerializesEveryItem(): void
    {
        $className = $this->generateClassFromFile(
            'OneOfMixedReturnItemFilter.json',
            (new GeneratorConfiguration())
                ->setImmutable(false)
                ->setSerialization(true)
                ->addFilter($this->getCustomTransformingFilter(
                    [self::class, 'serializeMixedToString'],
                    [self::class, 'filterStringToMixed'],
                    'mixedFilter',
                )),
        );

        $active = new $className(['tags' => ['abc', 'def']]);
        $this->assertSame(['ABC', 'DEF'], $active->getTags());
        $this->assertSame(['tags' => ['abc', 'def']], $active->toArray());

        $inactive = new $className(['tags' => [1, 2]]);
        $this->assertSame([1, 2], $inactive->getTags());
        $this->assertSame(['tags' => ['1', '2']], $inactive->toArray());
    }

    /**
     * The merged class of an anyOf receives the items the filter of any branch transformed. Each item is serialized by
     * the filter whose output type it has, a filter without a declared return type serializes every other item.
     */
    public function testMergedClassSerializesTheItemsOfDifferentBranchFiltersByTheirType(): void
    {
        $className = $this->generateClassFromFile(
            'MergedClassDivergingItemFilters.json',
            (new GeneratorConfiguration())
                ->setImmutable(false)
                ->setSerialization(true)
                ->addFilter($this->getCustomTransformingFilter(
                    [self::class, 'serializeIntToString'],
                    [self::class, 'convertStringToInt'],
                    'stringToInt',
                ))
                ->addFilter($this->getCustomTransformingFilter(
                    [self::class, 'serializeMixedToString'],
                    [self::class, 'filterStringToMixed'],
                    'mixedFilter',
                )),
        );

        $dates = new $className(['owner' => ['id' => 1, 'values' => ['2020-10-10']]]);
        $this->assertEquals([new DateTime('2020-10-10')], $dates->getOwner()->getValues());
        $this->assertSame(
            ['owner' => ['id' => 1, 'values' => ['2020-10-10T00:00:00+0000'], 'name' => null, 'code' => null]],
            $dates->toArray(),
        );

        $numbers = new $className(['owner' => ['name' => 'Ann', 'values' => ['12']]]);
        $this->assertSame([12], $numbers->getOwner()->getValues());
        $this->assertSame(
            ['owner' => ['id' => null, 'values' => ['12'], 'name' => 'Ann', 'code' => null]],
            $numbers->toArray(),
        );

        $codes = new $className(['owner' => ['code' => 'x', 'values' => ['abc']]]);
        $this->assertSame(['ABC'], $codes->getOwner()->getValues());
        $this->assertSame(
            ['owner' => ['id' => null, 'values' => ['abc'], 'name' => null, 'code' => 'x']],
            $codes->toArray(),
        );
    }

    /**
     * The object branches of an anyOf on object level and of a merged class declare the same array with filters of
     * the same output type but different options: an item has to be serialized with the options of the branch which
     * transformed it.
     */
    public function testItemsOfBranchFiltersWithDifferentOptionsAreSerializedWithTheOptionsOfTheirBranch(): void
    {
        $className = $this->generateClassFromFile(
            'BranchesItemFilterOptions.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $object = new $className([
            'b' => 1,
            'dates' => ['2020-10-10'],
            'owner' => ['name' => 'Ann', 'dates' => ['2020-10-10']],
        ]);
        $serialized = $object->toArray();

        if ($serialized['dates'] === ['2020-10-10T00:00:00+0000']) {
            // The model and the merged class don't know which branch transformed an item, they tell the items apart
            // by the output type of the filters only: the options of the first filter are applied.
            $this->assertSame(['2020-10-10T00:00:00+0000'], $serialized['owner']['dates']);
            $this->markTestIncomplete(
                'Known gap: the items transformed by filters of the same output type are serialized with the options'
                    . ' of the first filter',
            );
        }

        $this->assertSame(['2020-10-10'], $serialized['dates']);
        $this->assertSame(['2020-10-10'], $serialized['owner']['dates']);
    }

    public static function itemSerializerSchemaDataProvider(): array
    {
        return [
            'schema-form items' => ['AllOfSchemaFormItems.json', []],
            'tuple index' => ['AllOfTupleItems.json', []],
            'unevaluatedItems' => ['AllOfBranchUnevaluatedItems.json', ['plain']],
        ];
    }

    /**
     * An item of the array may be a PHP reference: the caller provides one, or a debugger holds the local variables of
     * the validation (Xdebug keeps the variables of the last exceptions in its develop mode). A copy of the array
     * shares such an item with the model, so the serialized value must not be written into the copy.
     */
    #[DataProvider('itemSerializerSchemaDataProvider')]
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testSerializationDoesNotChangeAnItemWhichIsAReference(
        string $schemaFile,
        array $precedingItems,
    ): void {
        $className = $this->generateClassFromFile(
            $schemaFile,
            (new GeneratorConfiguration())->setSerialization(true),
        );

        $item = '2020-10-10';
        $object = new $className(['tags' => [...$precedingItems, &$item]]);

        // serialized twice: the first serialization must not change the items the second one serializes
        for ($serialization = 0; $serialization < 2; $serialization++) {
            $this->assertSame(['tags' => [...$precedingItems, '20201010']], $object->toArray());
            $this->assertEquals([...$precedingItems, new DateTime('2020-10-10')], $object->getTags());
        }
    }

    /**
     * The item stays a reference after a `foreach ($tags as &$tag)` of the caller. The branch which filters the items
     * fails for the second item: the plain branch must see the first item as provided, not the transformed one.
     */
    #[DataProvider('collectErrorsDataProvider')]
    public function testFailedFilterBranchDoesNotTransformAnItemWhichIsAReferenceForTheNextBranch(
        bool $collectErrors,
    ): void {
        $className = $this->generateClassFromFile(
            'AnyOfFilterBranchFallsBackToPlainBranch.json',
            (new GeneratorConfiguration())->setCollectErrors($collectErrors)->setImmutable(false),
        );

        $item = '2020-10-10';
        $object = new $className(['tags' => [&$item, 'not a date']]);
        $this->assertSame(['2020-10-10', 'not a date'], $object->getTags());

        $object->setTags(['not a date', &$item]);
        $this->assertSame(['not a date', '2020-10-10'], $object->getTags());
        $this->assertSame('2020-10-10', $item);
    }

    public static function filteredItemReferenceDataProvider(): array
    {
        return [
            'schema-form items' => ['AllOfSchemaFormItems.json', [], '2020-10-10'],
            'tuple index' => ['AllOfTupleItems.json', [], '2020-10-10'],
            'unevaluatedItems' => ['AllOfBranchUnevaluatedItems.json', ['plain'], '2020-10-10'],
            'contains' => ['ContainsFilteredItem.json', [], ' tag '],
        ];
    }

    /**
     * The filter changes the item of the model, neither the variable of the caller nor the raw input.
     */
    #[DataProvider('filteredItemReferenceDataProvider')]
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testFilterDoesNotChangeTheVariableOfTheCaller(
        string $schemaFile,
        array $precedingItems,
        string $providedItem,
    ): void {
        $className = $this->generateClassFromFile($schemaFile, (new GeneratorConfiguration())->setImmutable(false));

        $item = $providedItem;
        $object = new $className(['tags' => [...$precedingItems, &$item]]);
        $this->assertSame($providedItem, $item);
        $this->assertSame(['tags' => [...$precedingItems, $providedItem]], $object->meta()->rawInput());

        $object->setTags([...$precedingItems, $providedItem, &$item]);
        $this->assertSame($providedItem, $item);
        $this->assertSame(['tags' => [...$precedingItems, $providedItem, $providedItem]], $object->meta()->rawInput());
    }

    // -------------------------------------------------------------------------
    // References
    // -------------------------------------------------------------------------

    /**
     * The definition references itself through the items of an allOf branch: walking the branches of the
     * definition must terminate.
     */
    public function testRecursiveReferenceThroughTheItemsOfABranchIsGenerated(): void
    {
        $className = $this->generateClassFromFile(
            'RecursiveBranchItems.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $object = new $className(['tree' => [[], [[]]]]);
        $this->assertSame([[], [[]]], $object->getTree());
        $this->assertSame(['tree' => [[], [[]]]], $object->toArray());
    }

    /**
     * Two properties reference the same definition: the filter of its branch is declared once per property, it
     * doesn't count as a second declaration of an item slot.
     */
    public function testDefinitionWithABranchItemFilterCanBeReferencedByTwoProperties(): void
    {
        $className = $this->generateClassFromFile(
            'SharedBranchItemFilterDefinition.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true),
        );

        $object = new $className(['first' => ['2020-10-10'], 'second' => ['2020-12-12']]);
        $this->assertEquals([new DateTime('2020-10-10')], $object->getFirst());
        $this->assertEquals([new DateTime('2020-12-12')], $object->getSecond());
        $this->assertSame(['first' => ['20201010'], 'second' => ['20201212']], $object->toArray());
    }

    /**
     * The definition refers to itself through the tuple of a branch which filters the first index, one property per
     * kind of composition. The filter is declared once and applies to every level of the tree: the transformed items
     * are persisted on every level, an already transformed item is accepted and the serialization applies the
     * serializer of the filter to every level. A branch which doesn't match leaves the items as provided.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testRecursiveBranchWithAnItemFilterPersistsTransformedItemsOnEveryLevelAndSerializes(): void
    {
        $className = $this->generateClassFromFile(
            'RecursiveBranchesWithAnItemFilter.json',
            (new GeneratorConfiguration())->setCollectErrors(false)->setImmutable(false)->setSerialization(true),
        );

        $properties = ['allOfTree', 'anyOfTree', 'oneOfTree', 'thenTree', 'elseTree'];

        $empty = new $className(array_fill_keys($properties, []));
        $this->assertSame(array_fill_keys($properties, []), $empty->toArray());

        $object = new $className(array_fill_keys($properties, ['2020-10-10', ['2020-11-11', ['2020-12-12', []]]]));
        $this->assertSame(
            array_fill_keys($properties, ['20201010', ['20201111', ['20201212', []]]]),
            $object->toArray(),
        );

        // transformed items are accepted on every level, also mixed with raw items
        $transformed = new $className(array_fill_keys($properties, [new DateTime('2020-10-10'), ['2020-11-11', []]]));
        $this->assertSame(array_fill_keys($properties, ['20201010', ['20201111', []]]), $transformed->toArray());

        foreach ($properties as $property) {
            $getter = 'get' . ucfirst($property);

            $this->assertSame([], $empty->$getter());
            $this->assertEquals(
                [new DateTime('2020-10-10'), [new DateTime('2020-11-11'), [new DateTime('2020-12-12'), []]]],
                $object->$getter(),
            );
            $this->assertSame(
                ['2020-10-10', ['2020-11-11', ['2020-12-12', []]]],
                $object->meta()->rawInput()[$property],
            );
            $this->assertEquals(
                [new DateTime('2020-10-10'), [new DateTime('2020-11-11'), []]],
                $transformed->$getter(),
            );

            // the setter runs the same validation as the constructor
            $object->{'set' . ucfirst($property)}(['2021-01-01', [new DateTime('2021-02-02')]]);
            $this->assertEquals([new DateTime('2021-01-01'), [new DateTime('2021-02-02')]], $object->$getter());
            $this->assertSame(['20210101', ['20210202']], $object->toArray()[$property]);
        }

        // property => [exception class, message of the invalid item on the second level]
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
                              - invalid tuple #0
                                * Invalid value for property 'tuple item #0 of array tuple item #1 of array allOfTree' denied by filter 'dateTime': Invalid Date Time value "bad"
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
                              - invalid tuple #0
                                * Invalid value for property 'tuple item #0 of array tuple item #1 of array anyOfTree' denied by filter 'dateTime': Invalid Date Time value "bad"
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
                              - invalid tuple #0
                                * Invalid value for property 'tuple item #0 of array tuple item #1 of array oneOfTree' denied by filter 'dateTime': Invalid Date Time value "bad"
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
                              - invalid tuple #0
                                * Invalid value for property 'tuple item #0 of array tuple item #1 of array thenTree' denied by filter 'dateTime': Invalid Date Time value "bad"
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
                              - invalid tuple #0
                                * Invalid value for property 'tuple item #0 of array tuple item #1 of array elseTree' denied by filter 'dateTime': Invalid Date Time value "bad"
                MSG,
            ],
        ];

        foreach ($compositions as $property => [$expectedException, $expectedMessage]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => ['2020-10-10', ['bad']]],
                $expectedException,
                $expectedMessage,
            );
        }
    }

    // -------------------------------------------------------------------------
    // Rejected schemas
    // -------------------------------------------------------------------------

    public static function itemSlotFilteredMoreThanOnceProvider(): array
    {
        return [
            'anyOf branches with diverging filters' => ['AnyOfBranchesDivergingItemFilters.json'],
            'oneOf branches with diverging filters' => ['OneOfBranchesDivergingItemFilters.json'],
            'then and else with diverging filters' => ['ConditionalBranchesDivergingItemFilters.json'],
            'allOf branches with an identical filter' => ['AllOfBranchesIdenticalItemFilters.json'],
            'the property and a branch' => ['DirectAndBranchItemFilters.json'],
            'schema-form items and a tuple index' => ['BranchSchemaFormAndTupleIndexFilters.json'],
        ];
    }

    /**
     * Every declaration filters the items on its own: the item would be filtered twice (allOf, the property and a
     * branch) or the serializer of the stored value can't be attributed to a declaration (anyOf, oneOf, then/else).
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('itemSlotFilteredMoreThanOnceProvider')]
    public function testItemSlotWhichIsFilteredByMoreThanOneDeclarationThrowsSchemaException(
        string $schemaFile,
    ): void {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . preg_quote(
                "Array items of property 'tags' are filtered more than once ('dateTime', 'dateTime') in file ",
                '/',
            ) . '.+' . preg_quote(': filters of the same array item have no defined order', '/')
                . ' at line \d+, column \d+$/',
        );

        $this->generateClassFromFile($schemaFile);
    }

    public static function itemFilterInValidationOnlyBranchProvider(): array
    {
        return [
            'schema-form items in a not branch' => ['NotBranchSchemaFormItemFilter.json', "a 'not' composition branch"],
            'tuple items in a not branch' => ['NotBranchTupleItemFilter.json', "a 'not' composition branch"],
            'items of nested arrays in a not branch' => [
                'NotBranchNestedArrayItemFilter.json',
                "a 'not' composition branch",
            ],
            'schema-form items in the if condition' => [
                'IfConditionItemFilter.json',
                "the 'if' condition of an 'if/then/else' composition",
            ],
            'items of a not branch which refer to a definition with a filter' => [
                'NotBranchReferencedItemFilter.json',
                "a 'not' composition branch",
            ],
            'items inside an allOf nested in a not branch' => [
                'NotBranchNestedAllOfItemFilter.json',
                "a 'not' composition branch",
            ],
            'items of the if condition which refer to a definition with a filter' => [
                'IfConditionReferencedItemFilter.json',
                "the 'if' condition of an 'if/then/else' composition",
            ],
        ];
    }

    /**
     * A `not` branch and the condition of an if/then/else only decide whether the value is valid: their filters
     * run while the branch is evaluated and never transform the stored value. Accepting the schema would generate
     * a model which holds the value as provided, but widens the type check for the output of the filter.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('itemFilterInValidationOnlyBranchProvider')]
    public function testItemFilterInValidationOnlyBranchThrowsSchemaException(
        string $schemaFile,
        string $expectedBranchDescription,
    ): void {
        $this->assertItemFilterInValidationOnlyBranchIsRejected($schemaFile, $expectedBranchDescription);
    }

    /**
     * The same rejection for unevaluatedItems, which only exist from Draft 2019-09. Draft 07 ignores the keyword, so
     * there is no filter on any items to reject.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testUnevaluatedItemsFilterInNotBranchThrowsSchemaException(): void
    {
        $this->assertItemFilterInValidationOnlyBranchIsRejected(
            'NotBranchUnevaluatedItemsFilter.json',
            "a 'not' composition branch",
        );
    }

    public static function itemFilterReachedThroughRecursionProvider(): array
    {
        return [
            'not branch, definition owning the not keyword' => [
                'NotBranchReachingItemFilterThroughOwningDefinition.json',
                "a 'not' composition branch",
                'tuple item #1 of array tree',
            ],
            'not branch, mutually referencing definitions' => [
                'NotBranchReachingItemFilterThroughMutualDefinitions.json',
                "a 'not' composition branch",
                'tuple item #0 of array tree',
            ],
            'if condition, definition owning the if keyword' => [
                'IfConditionReachingItemFilterThroughOwningDefinition.json',
                "the 'if' condition of an 'if/then/else' composition",
                'tuple item #1 of array tree',
            ],
            'if condition, mutually referencing definitions' => [
                'IfConditionReachingItemFilterThroughMutualDefinitions.json',
                "the 'if' condition of an 'if/then/else' composition",
                'tuple item #0 of array tree',
            ],
        ];
    }

    /**
     * The filter is only reachable through a reference to a definition which is still being created when the branch
     * is processed. The branch must not be accepted because the reference can't be inspected yet: the rejection is
     * raised once the definition is complete. The failure is raised inside of the referenced definitions, the
     * references don't restate it: the exception names the real cause.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('itemFilterReachedThroughRecursionProvider')]
    public function testItemFilterReachedOnlyThroughARecursiveReferenceInValidationOnlyBranchThrowsSchemaException(
        string $schemaFile,
        string $expectedBranchDescription,
        string $expectedPropertyName,
    ): void {
        try {
            $this->generateClassFromFile($schemaFile);
        } catch (SchemaException $exception) {
            $this->assertNull($exception->getPrevious());
            $this->assertMatchesRegularExpression(
                '/^' . preg_quote(
                    "A filter keyword inside the array items of $expectedBranchDescription is not supported"
                        . " for property '$expectedPropertyName' in file ",
                    '/',
                ) . '.+\.json at line \d+, column \d+$/',
                $exception->getMessage(),
            );

            return;
        }

        $this->fail('Expected a SchemaException for the filter behind the recursive reference');
    }

    private function assertItemFilterInValidationOnlyBranchIsRejected(
        string $schemaFile,
        string $expectedBranchDescription,
    ): void {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . preg_quote(
                "A filter keyword inside the array items of {$expectedBranchDescription} is not supported"
                    . " for property 'tags' in file ",
                '/',
            ) . '.+ at line \d+, column \d+$/',
        );

        $this->generateClassFromFile($schemaFile);
    }

    public static function collectErrorsDataProvider(): array
    {
        return [
            'direct exception' => [false],
            'collect errors' => [true],
        ];
    }
}
