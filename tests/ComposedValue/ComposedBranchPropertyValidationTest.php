<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use DateTime;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The schema takes over the properties of the branches of its compositions. The branches validate the value, the
 * property of the schema doesn't: a value which another branch accepts isn't rejected by the declaration of a branch
 * which doesn't apply (array items, tuples, compositions and conditions on the property), and a branch which applies
 * hands over the value it produced.
 */
class ComposedBranchPropertyValidationTest extends AbstractPHPModelGeneratorTestCase
{
    #[DataProvider('validationMethodDataProvider')]
    public function testPropertyOfAOneOfBranchIsOnlyValidatedByTheBranch(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('OneOfBranchValidators.json', $configuration);

        // The second branch doesn't declare the properties, every value is valid
        $values = [
            'tags' => [1],
            'pair' => [1, 'a', 3],
            'choice' => 'ab',
            'conditional' => 'ab',
            'negated' => 1,
            'unique' => [1, 1],
            'containing' => ['x'],
        ];
        $object = new $className(['kind' => 'b'] + $values);
        $this->assertSame(
            $values,
            [
                'tags' => $object->getTags(),
                'pair' => $object->getPair(),
                'choice' => $object->getChoice(),
                'conditional' => $object->getConditional(),
                'negated' => $object->getNegated(),
                'unique' => $object->getUnique(),
                'containing' => $object->getContaining(),
            ],
        );

        // The first branch hands over the value it produced (the filtered items)
        $object = new $className([
            'kind' => 'a',
            'tags' => [' x '],
            'pair' => ['x', 1],
            'choice' => 5,
            'conditional' => 'abcde',
            'negated' => 'x',
            'unique' => [1, 2],
            'containing' => ['x', 1],
        ]);
        $this->assertSame(
            [
                'tags' => ['x'],
                'pair' => ['x', 1],
                'choice' => 5,
                'conditional' => 'abcde',
                'negated' => 'x',
                'unique' => [1, 2],
                'containing' => ['x', 1],
            ],
            [
                'tags' => $object->getTags(),
                'pair' => $object->getPair(),
                'choice' => $object->getChoice(),
                'conditional' => $object->getConditional(),
                'negated' => $object->getNegated(),
                'unique' => $object->getUnique(),
                'containing' => $object->getContaining(),
            ],
        );

        $rejection = $this->catchException(static fn() => new $className(['kind' => 'a', 'tags' => [1]]));
        $this->assertSame(
            <<<ERROR
            Invalid value for '$className' declined by composition constraint
              Requires to match one composition element but matched 0 elements
              - Composition element #1: Failed
                * Invalid items in array 'tags':
                  - invalid item #0
                    * Invalid type for 'tags': requires 'string', got 'integer'
              - Composition element #2: Failed
                * Value for 'kind' must be "b", got "a"
            ERROR,
            $rejection?->getMessage(),
        );

        // The first branch validates the uniqueItems and contains constraints of its properties
        $rejection = $this->catchException(
            static fn() => new $className(['kind' => 'a', 'unique' => [1, 1], 'containing' => ['x']]),
        );
        $this->assertSame(
            $configuration->collectErrors()
                ? <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Items of array 'unique' are not unique
                    * No item in array 'containing' matches the 'contains' constraint
                  - Composition element #2: Failed
                    * Value for 'kind' must be "b", got "a"
                ERROR
                : <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Items of array 'unique' are not unique
                  - Composition element #2: Failed
                    * Value for 'kind' must be "b", got "a"
                ERROR,
            $rejection?->getMessage(),
        );
    }

    /**
     * A property declared by the if schema only selects the branch: a value which doesn't satisfy the declaration
     * selects the else branch instead of being rejected.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testPropertyOfTheIfSchemaOnlySelectsTheBranch(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('ConditionalIfValidators.json', $configuration);

        $else = new $className(['tags' => [1], 'y' => 1]);
        $this->assertSame([1], $else->getTags());

        $then = new $className(['tags' => ['x'], 'x' => 1]);
        $this->assertSame(['x'], $then->getTags());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function scalarItemsSchemaProvider(): array
    {
        return [
            'oneOf' => ['OneOfScalarItems.json'],
            'anyOf' => ['AnyOfScalarItems.json'],
        ];
    }

    /**
     * Each branch validates the items of the array against its own item schema, so the items are of the type of the
     * branch which accepts the array. The annotation lists the items of every branch, not only the items of the first
     * branch, whose copy provides the type hint of the property.
     */
    #[DataProvider('scalarItemsSchemaProvider')]
    public function testArrayPropertyOfSeveralBranchesHoldsTheItemsOfEveryBranch(string $schemaFile): void
    {
        $className = $this->generateClassFromFile($schemaFile);

        $this->assertSame('string[]|int[]|null', $this->getReturnTypeAnnotation($className, 'getTags'));

        $this->assertSame(['a', 'b'], (new $className(['kind' => 'names', 'tags' => ['a', 'b']]))->getTags());
        $this->assertSame([1, 2], (new $className(['kind' => 'ids', 'tags' => [1, 2]]))->getTags());
    }

    /**
     * The items a branch transformed are serialized by the filters of the branch, the indices of the unevaluatedItems
     * included. While another branch applies, the items stay as provided and are serialized as provided: the schema
     * doesn't execute the filters of the branch, so a filter serializes only an item of its output type. Serializing
     * the indices the schema itself recorded for the unevaluatedItems was rejected: only the branch evaluates them.
     */
    public function testTransformedItemsOfAOneOfBranchAreSerializedByTheBranchWhichApplies(): void
    {
        $className = $this->generateClassFromFile(
            'OneOfTransformedItems.json',
            (new GeneratorConfiguration())->setSerialization(true),
        );
        $date = '2020-01-01T00:00:00+00:00';
        $serializedDate = '2020-01-01T00:00:00+0000';

        $transformed = new $className(
            ['a' => 1, 'list' => [$date], 'pair' => [$date, 'x'], 'evaluated' => ['x', $date]],
        );
        $this->assertInstanceOf(DateTime::class, $transformed->getList()[0]);
        $this->assertInstanceOf(DateTime::class, $transformed->getPair()[0]);
        $this->assertInstanceOf(DateTime::class, $transformed->getEvaluated()[1]);
        $this->assertSame(
            [
                'list' => [$serializedDate],
                'pair' => [$serializedDate, 'x'],
                'evaluated' => ['x', $serializedDate],
                'a' => 1,
                'b' => null,
            ],
            $transformed->toArray(),
        );

        $provided = new $className(['b' => 1, 'list' => ['x'], 'pair' => ['x', 'y'], 'evaluated' => ['x', 'y']]);
        $this->assertSame(['x'], $provided->getList());
        $this->assertSame(['x', 'y'], $provided->getPair());
        $this->assertSame(['x', 'y'], $provided->getEvaluated());
        $this->assertSame(
            ['list' => ['x'], 'pair' => ['x', 'y'], 'evaluated' => ['x', 'y'], 'a' => null, 'b' => 1],
            $provided->toArray(),
        );
    }
}
