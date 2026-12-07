<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Exception\ComposedValue\InvalidComposedValueException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * The errors of an object which is an element of a collection (an array or tuple item, an additional, pattern or
 * unevaluated property value) are passed on to the collection's exception without a NestedObjectException in
 * between. Their instance pointer must contain both the position of the element and the error's own property name.
 */
class NestedObjectInCollectionInstancePointerTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * Each input contains a single invalid value, so both error modes report the same tree of exceptions.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testErrorsOfObjectsInsideCollectionsPointToTheirProperty(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('Collections.json', $configuration);

        $cases = [
            'array item' => [
                ['members' => [['age' => 1], ['age' => -1]]],
                ['InvalidItemException /members', 'MinimumException /members/1/age'],
            ],
            'nested object of an array item' => [
                ['members' => [['address' => ['city' => 1]]]],
                [
                    'InvalidItemException /members',
                    'NestedObjectException /members/0/address',
                    'InvalidTypeException /members/0/address/city',
                ],
            ],
            // The item's own validators raise their errors with a placeholder name which the index replaces
            'array item itself' => [
                ['members' => [['age' => 1], 5]],
                ['InvalidItemException /members', 'InvalidTypeException /members/1'],
            ],
            'tuple item' => [
                ['pair' => ['x', ['age' => -1]]],
                ['InvalidTupleException /pair', 'MinimumException /pair/1/age'],
            ],
            'additional tuple item' => [
                ['tail' => ['x', ['age' => 1], ['age' => -1]]],
                ['InvalidAdditionalTupleItemsException /tail', 'MinimumException /tail/2/age'],
            ],
            'unevaluated item' => [
                ['rest' => ['x', ['age' => -1]]],
                ['InvalidUnevaluatedItemsException /rest', 'MinimumException /rest/1/age'],
            ],
            'array of arrays' => [
                ['grid' => [[], [['age' => 1], ['age' => -1]]]],
                ['InvalidItemException /grid', 'InvalidItemException /grid/1', 'MinimumException /grid/1/1/age'],
            ],
            'array inside an object' => [
                ['family' => ['members' => [['age' => -1]]]],
                [
                    'NestedObjectException /family',
                    'InvalidItemException /family/members',
                    'MinimumException /family/members/0/age',
                ],
            ],
            'pattern property' => [
                ['contacts' => ['c_bob' => ['age' => -1]]],
                [
                    'NestedObjectException /contacts',
                    'InvalidPatternPropertiesException /contacts',
                    'MinimumException /contacts/c_bob/age',
                ],
            ],
            'additional property' => [
                ['contacts' => ['bob' => ['age' => -1]]],
                [
                    'NestedObjectException /contacts',
                    'InvalidAdditionalPropertiesException /contacts',
                    'MinimumException /contacts/bob/age',
                ],
            ],
            'unevaluated property' => [
                ['group' => ['name' => 'x', 'bob' => ['age' => -1]]],
                [
                    'NestedObjectException /group',
                    'InvalidUnevaluatedPropertiesException /group',
                    'MinimumException /group/bob/age',
                ],
            ],
            // The branches of a composition validate the item itself: they are linked without a position
            'composition of an array item' => [
                ['choices' => [['age' => -1]]],
                [
                    'InvalidItemException /choices',
                    'OneOfException /choices/0',
                    'MinimumException /choices/0/age',
                    'InvalidTypeException /choices/0',
                ],
            ],
        ];

        $this->assertErrorTrees($className, $cases);
    }

    /**
     * The errors of the validators of the element object's class itself (minProperties) are constructed with the
     * class name as a placeholder property name, which must not show up in the pointer. Requires the generated class
     * to mark these errors with withPlaceholderPropertyName().
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testObjectLevelErrorsOfObjectsInsideCollectionsPointToTheObject(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('Collections.json', $configuration);

        $cases = [
            'array item' => [
                ['members' => [['age' => 1], []]],
                ['InvalidItemException /members', 'MinPropertiesException /members/1'],
            ],
            'additional property' => [
                ['contacts' => ['bob' => []]],
                [
                    'NestedObjectException /contacts',
                    'InvalidAdditionalPropertiesException /contacts',
                    'MinPropertiesException /contacts/bob',
                ],
            ],
        ];

        $this->assertErrorTrees($className, $cases);
    }

    /**
     * Compare the error trees of all cases at once, so a failure shows every deviating case.
     *
     * @param array<string, array{array<string, mixed>, string[]}> $cases
     */
    private function assertErrorTrees(string $className, array $cases): void
    {
        $expectedErrorTrees = [];
        $actualErrorTrees = [];

        foreach ($cases as $case => [$input, $expectedErrorTree]) {
            $exception = $this->catchException(static fn() => new $className($input));

            $expectedErrorTrees[$case] = $expectedErrorTree;
            $actualErrorTrees[$case] = $exception ? $this->describeErrorTree($exception) : ['valid'];
        }

        $this->assertSame($expectedErrorTrees, $actualErrorTrees);
    }

    /**
     * Flatten an exception and the exceptions nested below it (depth first) into "<class> <instance pointer>" lines.
     * Error registries only group errors and are left out.
     *
     * @return string[]
     */
    private function describeErrorTree(Throwable $error): array
    {
        if ($error instanceof ErrorRegistryException) {
            return array_merge([], ...array_map($this->describeErrorTree(...), $error->getErrors()));
        }

        if (!$error instanceof ValidationException) {
            return [$error::class];
        }

        $shortClassName = substr(strrchr($error::class, '\\'), 1);
        $lines = ["$shortClassName {$error->getInstancePointer()->pointer}"];

        foreach ($this->getNestedErrors($error) as $nestedError) {
            array_push($lines, ...$this->describeErrorTree($nestedError));
        }

        return $lines;
    }

    /**
     * @return Throwable[]
     */
    private function getNestedErrors(ValidationException $error): array
    {
        $nestedErrors = match (true) {
            method_exists($error, 'getInvalidItems') => $error->getInvalidItems(),
            method_exists($error, 'getInvalidTuples') => $error->getInvalidTuples(),
            method_exists($error, 'getNestedExceptions') => $error->getNestedExceptions(),
            method_exists($error, 'getNestedException') => [[$error->getNestedException()]],
            $error instanceof InvalidComposedValueException => [$error->getCompositionErrorCollection()],
            default => [],
        };

        return array_merge([], ...array_values($nestedErrors));
    }
}
