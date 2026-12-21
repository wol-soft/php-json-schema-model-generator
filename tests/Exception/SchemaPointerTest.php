<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Exception;

use PHPModelGenerator\Exception\JSONModelValidationException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\ExceptionTree;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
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

    /**
     * A property is narrowed by a second declaration: an allOf branch or a pattern property. The model checks the
     * narrowed type itself, the check is located at the keyword of the declaration which declares the narrowed type.
     * Locating it at the `type` of the property itself was rejected: a property whose type is derived from an `enum`
     * declares none, and a `number` narrowed to an int by an `integer` branch pointed to the `number`, which 2.5
     * satisfies.
     */
    public function testTypeCheckOfANarrowedTypeIsLocatedAtTheDeclarationOfTheType(): void
    {
        $file = 'NarrowedType.json';
        $className = $this->generateClassFromFile($file, (new GeneratorConfiguration())->setCollectErrors(true));

        // The allOf branch declares the narrowed type
        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            AllOfException [/allOf]
              InvalidTypeException [/allOf/0/properties/composition/type]
            InvalidTypeException [/allOf/0/properties/composition/type]
            TREE,
            $this->getValidationException($className, ['composition' => 2.5]),
        );
        // The const of the allOf branch narrows the type, no declaration contains a `type`
        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            AllOfException [/allOf]
              InvalidConstException [/allOf/0/properties/constant/const]
            InvalidTypeException [/allOf/0/properties/constant/const]
            TREE,
            $this->getValidationException($className, ['constant' => 2.5]),
        );
        // Both declarations derive their type from a composition: no keyword declares the narrowed type directly, the
        // check is located at the schema of the property
        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            AllOfException [/allOf]
              AllOfException [/allOf/0/properties/compositions/allOf]
                InvalidTypeException [/allOf/0/properties/compositions/allOf/0/type]
            InvalidTypeException [/properties/compositions]
            TREE,
            $this->getValidationException($className, ['compositions' => 2.5]),
        );
        // The pattern property declares the narrowed type
        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            InvalidPatternPropertiesException [/patternProperties/^pattern]
              InvalidTypeException [/patternProperties/^pattern/type]
            InvalidTypeException [/patternProperties/^pattern/type]
            TREE,
            $this->getValidationException($className, ['patternMatch' => 2.5]),
        );
        // Both declarations declare a `type`, the one of the allOf branch is the narrowed type
        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            AllOfException [/allOf]
              InvalidTypeException [/allOf/0/properties/number/type]
            InvalidTypeException [/allOf/0/properties/number/type]
            TREE,
            $this->getValidationException($className, ['number' => 2.5]),
        );
        // Neither declaration declares the narrowed type alone (int is what `["string", "integer"]` and
        // `["integer", "boolean"]` have in common): the check is located at the `type` of the property itself
        $this->assertSchemaPointers(
            $file,
            <<<'TREE'
            AllOfException [/allOf]
              InvalidTypeException [/allOf/0/properties/typeLists/type]
            InvalidTypeException [/properties/typeLists/type]
            TREE,
            $this->getValidationException($className, ['typeLists' => 'x']),
        );
    }

    /**
     * The definition referenced next to the properties declares the type which narrows the property, see
     * testTypeCheckOfANarrowedTypeIsLocatedAtTheDeclarationOfTheType()
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testTypeCheckOfATypeNarrowedByAReferenceIsLocatedAtTheDefinition(): void
    {
        $file = 'NarrowedTypeOfAReference.json';
        $className = $this->generateClassFromFile($file);

        $this->assertSchemaPointers(
            $file,
            'InvalidTypeException [/$defs/declaration/properties/value/type]',
            $this->getValidationException($className, ['value' => 2.5]),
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
