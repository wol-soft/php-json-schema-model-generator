<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Draft;

use PHPModelGenerator\Exception\Arrays\AdditionalTupleItemsException;
use PHPModelGenerator\Exception\Arrays\InvalidTupleException;
use PHPModelGenerator\Exception\Arrays\UnevaluatedItemsException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;

/**
 * Exercises the default AutoDetectionDraft against schema documents with and without a `$schema`
 * URI at the document root: the detected draft governs the whole document, so keywords introduced
 * in 2019-09 must be applied to every subschema — property subschemas included — not only at the
 * root level, and a document without a `$schema` URI follows Draft 2020-12.
 *
 * This class deliberately carries no ApplicableDrafts attribute: without a registered draft
 * run, generateClassFromFile() keeps the GeneratorConfiguration's default draft
 * (AutoDetectionDraft) instead of injecting an explicit draft instance. The behaviour under
 * explicitly pinned drafts is covered by the draft-expanded test classes.
 */
class AutoDetectedDraftSubschemaTest extends AbstractPHPModelGeneratorTestCase
{
    protected const EXTERNAL_JSON_DIRECTORIES = ['../AutoDetectedDraftSubschemaTest_external'];

    /**
     * `unevaluatedProperties` declared on an object-typed property subschema must be applied
     * when the document root declares the 2019-09 `$schema` URI. The rejection surfaces
     * through the nested-object wrapping of the `child` property; the nested class name is
     * resolved from the generated files because the class-name generator appends a uniqid.
     */
    public function testDetectedDraftAppliesToNestedObjectSchemas(): void
    {
        $className = $this->generateClassFromFile('NestedObjectUnevaluatedProperties.json');
        $nestedClassName = $this->resolveNestedClassName($className);

        // Only the declared key is present — nothing is unevaluated inside `child`.
        $accepted = new $className(['child' => ['known' => 'a']]);
        $this->assertSame(['child' => ['known' => 'a']], $accepted->meta()->rawInput());

        // `extra` is claimed by nothing inside `child` and must be rejected.
        $this->expectException(NestedObjectException::class);
        $this->expectExceptionMessage(
            <<<MSG
            Invalid nested object for property 'child':
              - Provided JSON for '{$nestedClassName}' contains not allowed unevaluated properties ['extra']
            MSG,
        );

        new $className(['child' => ['known' => 'a', 'extra' => 1]]);
    }

    /**
     * `unevaluatedItems` on an array property subschema must be applied when the document root
     * declares the 2019-09 `$schema` URI. With no sibling applicator every element is
     * unevaluated — the same behaviour the explicitly-pinned-draft tests assert for this
     * schema shape.
     */
    public function testDetectedDraftAppliesToArrayPropertySubschemas(): void
    {
        $className = $this->generateClassFromFile('ArrayPropertyUnevaluatedItems.json');

        $accepted = new $className(['tags' => []]);
        $this->assertSame(['tags' => []], $accepted->meta()->rawInput());

        $this->expectException(UnevaluatedItemsException::class);
        $this->expectExceptionMessage("Provided JSON for 'tags' contains not allowed unevaluated items [#0]");

        new $className(['tags' => ['surplus']]);
    }

    /**
     * A document without a `$schema` URI follows Draft 2020-12, which has no tuple form of `items`: the tuple is
     * rejected instead of being generated with the meaning of Draft 2019-09.
     */
    public function testTupleFormIsRejectedForADocumentWithoutSchemaUri(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^The tuple form of 'items' of property 'pair' in file .*\.json doesn't exist in Draft 2020-12: use "
                . "'prefixItems' for the tuple or declare Draft 2019-09 or earlier in '\\\$schema' at line \d+, "
                . 'column \d+$/',
        );

        $this->generateClassFromFile('TupleWithoutDialect.json');
    }

    /**
     * Declaring Draft 2019-09 in `$schema` keeps the tuple form and `additionalItems`, the way the rejection of the
     * tuple form and the warning about `additionalItems` in Draft 2020-12 point to.
     */
    public function testDeclaredDraft2019KeepsTheTupleForm(): void
    {
        $className = $this->generateClassFromFile('TupleWithDraft2019Dialect.json');

        $this->assertSame(['a', 1], (new $className(['pair' => ['a', 1]]))->getPair());

        $this->expectException(AdditionalTupleItemsException::class);
        $this->expectExceptionMessage(
            "Tuple array 'pair' contains not allowed additional items: expected 2 items, got 3",
        );

        new $className(['pair' => ['a', 1, 'b']]);
    }

    /**
     * The keywords of a referenced definition mean what the draft of the referenced file says, not what they mean in
     * the draft of the reference: `prefixItems` is a tuple in Draft 2020-12 only.
     */
    public function testItemsEvaluatedByADefinitionOfANewerDraftAreCredited(): void
    {
        $className = $this->generateClassFromFile('Draft2019ReferencingArraysOfDraft2020.json');

        foreach (['sibling', 'branch', 'condition'] as $reference) {
            $this->assertOnlyTheFirstItemIsEvaluated($className, "{$reference}PrefixItems");

            $property = "{$reference}PrefixItemsWithTail";
            $this->assertSame(['a'], (new $className([$property => ['a']]))->{'get' . ucfirst($property)}());
        }
    }

    /**
     * See testItemsEvaluatedByADefinitionOfANewerDraftAreCredited(): `prefixItems` is an unknown keyword in Draft
     * 2019-09 which evaluates nothing, the list form of `items` is a tuple.
     */
    public function testItemsEvaluatedByADefinitionOfAnOlderDraftAreCredited(): void
    {
        $className = $this->generateClassFromFile('Draft2020ReferencingArraysOfDraft2019.json');

        foreach (['sibling', 'branch', 'condition'] as $reference) {
            $this->assertOnlyTheFirstItemIsEvaluated($className, "{$reference}Tuple");

            $property = "{$reference}PrefixItems";
            $this->assertSame([], (new $className([$property => []]))->{'get' . ucfirst($property)}());
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => ['a']],
                UnevaluatedItemsException::class,
                "Provided JSON for '$property' contains not allowed unevaluated items [#0]",
            );
        }
    }

    /**
     * The property of a Draft 2019-09 object references a Draft 2020-12 tuple and is merged with a property of the
     * schema referencing the object: the keywords of each definition are applied, also the ones the draft of the
     * object doesn't know.
     */
    public function testKeywordsOfADefinitionOfANewerDraftAreKeptIfItsPropertyIsMerged(): void
    {
        $className = $this->generateClassFromFile('ObjectOfDraft2019WithArraysOfDraft2020.json');

        $this->assertOnlyTheFirstItemIsEvaluated($className, 'tags');
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => [1]],
            InvalidTupleException::class,
            <<<'MSG'
            Invalid tuple item in array 'tags':
              - invalid tuple #0
                * Invalid type for 'tuple item #0 of array tags': requires 'string', got 'integer'
            MSG,
        );
    }

    /**
     * Draft 7 doesn't know `unevaluatedItems`: the value `true` evaluates every item from Draft 2019-09 on only.
     */
    public function testUnevaluatedItemsOfADefinitionOfDraft7EvaluatesNoItem(): void
    {
        $className = $this->generateClassFromFile('Draft2020ReferencingArraysOfDraft7.json');

        foreach (['sibling', 'branch', 'condition'] as $property) {
            $this->assertSame([], (new $className([$property => []]))->{'get' . ucfirst($property)}());
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => ['a']],
                UnevaluatedItemsException::class,
                "Provided JSON for '$property' contains not allowed unevaluated items [#0]",
            );
        }
    }

    private function assertOnlyTheFirstItemIsEvaluated(string $className, string $property): void
    {
        $this->assertSame(['a'], (new $className([$property => ['a']]))->{'get' . ucfirst($property)}());
        $this->assertInstantiationFailsWithMessage(
            $className,
            [$property => ['a', 'b']],
            UnevaluatedItemsException::class,
            "Provided JSON for '$property' contains not allowed unevaluated items [#1]",
        );
    }
}
