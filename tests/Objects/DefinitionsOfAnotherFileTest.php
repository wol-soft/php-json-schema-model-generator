<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Exception\Arrays\ContainsException;
use PHPModelGenerator\Exception\Arrays\InvalidItemException;
use PHPModelGenerator\Exception\Arrays\InvalidTupleException;
use PHPModelGenerator\Exception\Arrays\MaxItemsException;
use PHPModelGenerator\Exception\Arrays\UnevaluatedItemsException;
use PHPModelGenerator\Exception\ComposedValue\AllOfException;
use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\ComposedValue\ConditionalException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Exception\RenderException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\AlwaysInvalidContentValidator;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;

/**
 * The validators of a definition of another file are created by the schema of that file, but rendered into the class
 * of the schema which references the definition. The validators which are rendered into a method of their own
 * (contains, a tuple, items, a composition) must add their methods to the class which renders them.
 */
class DefinitionsOfAnotherFileTest extends AbstractPHPModelGeneratorTestCase
{
    protected const EXTERNAL_JSON_DIRECTORIES = ['../DefinitionsOfAnotherFileTest_external'];

    /**
     * Two files may hold definitions with the very same JSON whose references resolve to different schemas: the
     * element of strings.json is a string, the element of integers.json an integer. The methods of such a definition
     * get the same name in both files, as the name derives from the name of the property and the JSON. The class
     * which renders both as the branches of one composition must keep a method for each of them.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testBranchesReferencingIdenticalDefinitionsOfDifferentFilesValidateByTheirOwnDefinition(): void
    {
        $className = $this->generateClassFromFile('IdenticalDefinitionBranches.json');

        // contains
        $this->assertSame(['a'], (new $className(['containing' => ['a']]))->getContaining());
        $this->assertSame([1], (new $className(['containing' => [1]]))->getContaining());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['containing' => [true]],
            AnyOfException::class,
            <<<'MSG'
            Invalid value for 'containing' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * No item in array 'containing' matches the 'contains' constraint
              - Composition element #2: Failed
                * No item in array 'containing' matches the 'contains' constraint
            MSG,
        );

        // prefixItems
        $this->assertSame(['a'], (new $className(['tuple' => ['a']]))->getTuple());
        $this->assertSame([1], (new $className(['tuple' => [1]]))->getTuple());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tuple' => [true]],
            AnyOfException::class,
            <<<'MSG'
            Invalid value for 'tuple' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Invalid tuple item in array 'tuple':
                  - invalid tuple #0
                    * Invalid type for 'tuple item #0 of array tuple': requires 'string', got 'boolean'
              - Composition element #2: Failed
                * Invalid tuple item in array 'tuple':
                  - invalid tuple #0
                    * Invalid type for 'tuple item #0 of array tuple': requires 'int', got 'boolean'
            MSG,
        );

        // items
        $this->assertSame(['a'], (new $className(['list' => ['a']]))->getList());
        $this->assertSame([1], (new $className(['list' => [1]]))->getList());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['list' => [true]],
            AnyOfException::class,
            <<<'MSG'
            Invalid value for 'list' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Invalid items in array 'list':
                  - invalid item #0
                    * Invalid type for 'list': requires 'string', got 'boolean'
              - Composition element #2: Failed
                * Invalid items in array 'list':
                  - invalid item #0
                    * Invalid type for 'list': requires 'int', got 'boolean'
            MSG,
        );

        // allOf
        $this->assertSame('a', (new $className(['composed' => 'a']))->getComposed());
        $this->assertSame(1, (new $className(['composed' => 1]))->getComposed());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['composed' => true],
            AnyOfException::class,
            <<<'MSG'
            Invalid value for 'composed' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Invalid value for 'composed' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid type for 'composed': requires 'string', got 'boolean'
              - Composition element #2: Failed
                * Invalid value for 'composed' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid type for 'composed': requires 'int', got 'boolean'
            MSG,
        );
    }

    /**
     * A composition of a definition of another file renders its branches when the class which references the
     * definition renders the method of the composition. The branches add their methods (the items, the contained
     * item) to that class, not to the class of the file which holds the definition: the call is rendered into the
     * referencing class.
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    public function testCompositionOfADefinitionOfAnotherFileAddsTheMethodsOfItsBranchesToTheReferencingClass(): void
    {
        $className = $this->generateClassFromFile('CompositionOfDefinition.json');

        // items in an allOf branch
        $this->assertSame(['a'], (new $className(['composedList' => ['a']]))->getComposedList());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['composedList' => [1]],
            AllOfException::class,
            <<<'MSG'
            Invalid value for 'composedList' declined by composition constraint
              Requires to match all composition elements but matched 0 elements
              - Composition element #1: Failed
                * Invalid items in array 'composedList':
                  - invalid item #0
                    * Invalid type for 'composedList': requires 'string', got 'integer'
            MSG,
        );

        // contains in an anyOf branch
        $this->assertSame(['a', 1], (new $className(['composedContaining' => ['a', 1]]))->getComposedContaining());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['composedContaining' => [1]],
            AnyOfException::class,
            <<<'MSG'
            Invalid value for 'composedContaining' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * No item in array 'composedContaining' matches the 'contains' constraint
            MSG,
        );

        // items in a then branch (rendered by the template of the conditional composition)
        $this->assertSame(['a'], (new $className(['conditionalList' => ['a']]))->getConditionalList());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['conditionalList' => [1]],
            ConditionalException::class,
            <<<'MSG'
            Invalid value for 'conditionalList' declined by conditional composition constraint
              - Condition: Valid
              - Conditional branch failed:
                * Invalid items in array 'conditionalList':
                  - invalid item #0
                    * Invalid type for 'conditionalList': requires 'string', got 'integer'
            MSG,
        );
    }

    /**
     * The keywords of an array definition are taken over by a property which has further keywords next to the
     * reference. A reference inside of the definition leads to a definition of the same file, here to a string. The
     * file holding the property declares a definition with the same name which is an integer.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    public function testReferencesInsideOfAnArrayDefinitionNextToAnotherKeywordAreResolvedInTheirOwnFile(): void
    {
        $className = $this->generateClassFromFile(
            'ArrayDefinitionsNextToAnotherKeyword.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        foreach (['list', 'containing', 'tuple', 'closedTuple'] as $property) {
            $this->assertSame(['a'], (new $className([$property => ['a']]))->{'get' . ucfirst($property)}(), $property);
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => ['a', 'b', 'c', 'd']],
                MaxItemsException::class,
                "Array '$property' must not contain more than 3 items",
            );
        }

        $this->assertSame(['a'], (new $className(['listed' => ['list' => ['a']]]))->getListed()->getList());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['list' => [1]],
            InvalidItemException::class,
            <<<'MSG'
            Invalid items in array 'list':
              - invalid item #0
                * Invalid type for 'list': requires 'string', got 'integer'
            MSG,
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['containing' => [1]],
            ContainsException::class,
            "No item in array 'containing' matches the 'contains' constraint",
        );

        foreach (['tuple', 'closedTuple'] as $property) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => [1]],
                InvalidTupleException::class,
                <<<MSG
                Invalid tuple item in array '$property':
                  - invalid tuple #0
                    * Invalid type for 'tuple item #0 of array $property': requires 'string', got 'integer'
                MSG,
            );
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['closedTuple' => ['a', 'b']],
            UnevaluatedItemsException::class,
            "Provided JSON for 'closedTuple' contains not allowed unevaluated items [#1]",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['listed' => ['list' => [1]]],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'listed':
              - Invalid items in array 'list':
                  - invalid item #0
                    * Invalid type for 'list': requires 'string', got 'integer'
            MSG,
        );
    }

    /**
     * A definition references the definition with the same name of another file and repeats its media type, so both
     * content validators carry the same pointer. They stem from different schemas, so each of them is applied. A
     * content validator is created together with the conversion of the media type and not by a keyword of its own, so
     * it doesn't know its schema and can't be told apart by the file.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testContentValidatorsOfEquallyNamedDefinitionsOfDifferentFilesAreBothApplied(): void
    {
        $className = $this->generateClassFromFile(
            'EquallyNamedDefinitionsWithAMediaType.json',
            (new GeneratorConfiguration())
                ->setCollectErrors(true)
                ->addContentValidator('text/plain', null, new AlwaysInvalidContentValidator()),
        );

        $this->assertNull((new $className(['text' => null]))->getText());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['text' => 'abc'],
            ErrorRegistryException::class,
            <<<'MSG'
            Value for 'text' does not match the expected content (mediaType 'text/plain')
            Value for 'text' does not match the expected content (mediaType 'text/plain')
            MSG,
        );
    }
}
