<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Exception;

use PHPModelGenerator\Exception\JSONModelValidationException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\ExceptionTree;
use PHPModelGenerator\Utils\Json\JsonPointerLocator;

/**
 * The schema pointer of an exception (ValidationException::getJsonPointer()) leads to the keyword of the schema which
 * rejected the value. The tests render the complete tree of the exceptions of a failed validation with their schema
 * pointers (see ExceptionTree) and compare it with the expected tree. Every pointer of the tree has to lead to a value
 * of the schema file: an empty pointer, or one which names a keyword the schema doesn't contain, locates nothing.
 */
#[ApplicableDrafts]
class SchemaPointerTest extends AbstractPHPModelGeneratorTestCase
{
    use ExceptionTree;

    /**
     * Keywords which are validated without a subschema of their own: uniqueItems, and a `false` branch of a
     * composition, which denies every value by itself. Their exceptions are located at the keyword and at the branch.
     * The `else` of the condition `false` is validated like the `then` of a condition which always holds, its
     * exceptions are located at the `else` all the same.
     */
    public function testKeywordsWithoutASubschemaAreLocatedAtTheKeyword(): void
    {
        $file = 'KeywordsWithoutASubschema.json';
        $className = $this->generateClassFromFile($file);

        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            UniqueItemsException [/properties/list/uniqueItems]
            TREE,
            $this->getValidationException($className, ['list' => [1, 1]]),
        );
        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            InvalidItemException [/properties/matrix/items]
              UniqueItemsException [/properties/matrix/items/uniqueItems]
            TREE,
            $this->getValidationException($className, ['matrix' => [[1, 1]]]),
        );
        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            AllOfException [/properties/allOfFalse/allOf]
              DeniedPropertyException [/properties/allOfFalse/allOf/1]
            TREE,
            $this->getValidationException($className, ['allOfFalse' => 1]),
        );
        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            AnyOfException [/properties/anyOfFalse/anyOf]
              DeniedPropertyException [/properties/anyOfFalse/anyOf/0]
              InvalidTypeException [/properties/anyOfFalse/anyOf/1/type]
            TREE,
            $this->getValidationException($className, ['anyOfFalse' => 1]),
        );
        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            OneOfException [/properties/oneOfFalse/oneOf]
              InvalidTypeException [/properties/oneOfFalse/oneOf/0/type]
              DeniedPropertyException [/properties/oneOfFalse/oneOf/1]
            TREE,
            $this->getValidationException($className, ['oneOfFalse' => 1]),
        );
        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            ConditionalException [/properties/thenFalse/if]
              DeniedPropertyException [/properties/thenFalse/then]
            TREE,
            $this->getValidationException($className, ['thenFalse' => 1]),
        );
        // The condition `false` selects the `else` for every value
        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            ConditionalException [/properties/elseFalse/if]
              DeniedPropertyException [/properties/elseFalse/else]
            TREE,
            $this->getValidationException($className, ['elseFalse' => 1]),
        );
        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            ConditionalException [/properties/elseOfFalseCondition/if]
              InvalidTypeException [/properties/elseOfFalseCondition/else/type]
            TREE,
            $this->getValidationException($className, ['elseOfFalseCondition' => 1]),
        );
    }

    /**
     * An allOf which asserts an object makes the generator handle its property like one which declares the object
     * type: the type check of the property rejects every other value. The schema of the property contains no `type`,
     * the type error is located at the type which asserts the object: in a branch, in a nested composition, behind a
     * reference. If several branches declare the type the first one is chosen, a value which is no object violates
     * each of them.
     */
    public function testTypeErrorOfAnAllOfAssertingAnObjectIsLocatedAtTheTypeOfTheBranch(): void
    {
        $file = 'AllOfAssertingAnObject.json';
        $className = $this->generateClassFromFile($file);

        $expectedPointers = [
            'node' => '/properties/node/allOf/0/type',
            'secondBranch' => '/properties/secondBranch/allOf/1/type',
            'severalBranches' => '/properties/severalBranches/allOf/0/type',
            'nestedAllOf' => '/properties/nestedAllOf/allOf/0/allOf/0/type',
            'nestedAnyOf' => '/properties/nestedAnyOf/allOf/0/anyOf/0/type',
            'nestedConditional' => '/properties/nestedConditional/allOf/0/then/type',
            'reference' => '/definitions/node/type',
        ];

        foreach ($expectedPointers as $propertyName => $expectedPointer) {
            $this->assertSchemaPointers(
                $file,
                "InvalidTypeException [$expectedPointer]",
                $this->getValidationException($className, [$propertyName => 1]),
            );
        }

        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            InvalidItemException [/properties/items/items]
              InvalidTypeException [/properties/items/items/allOf/0/type]
            TREE,
            $this->getValidationException($className, ['items' => [1]]),
        );
    }

    private function getValidationException(string $className, array $input): JSONModelValidationException
    {
        try {
            new $className($input);
        } catch (JSONModelValidationException $exception) {
            return $exception;
        }

        $this->fail('Expected a validation exception for ' . json_encode($input));
    }

    private function assertSchemaPointers(
        string $file,
        string $expectedTree,
        JSONModelValidationException $exception,
    ): void {
        $this->assertSame(
            $expectedTree,
            implode(
                "\n",
                $this->renderExceptionTree(
                    $exception,
                    static fn(ValidationException $exception): string => $exception->getJsonPointer()->pointer,
                ),
            ),
        );

        $schemaSource = file_get_contents($this->getSchemaFilePath($file));

        foreach ($this->getExceptionsOfTheTree($exception) as $treeException) {
            $pointer = $treeException->getJsonPointer()->pointer;

            $this->assertTrue(
                $pointer !== '' && JsonPointerLocator::locate($schemaSource, $pointer) !== null,
                sprintf("The pointer '%s' of %s leads to no value of the schema", $pointer, $treeException::class),
            );
        }
    }
}
