<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Exception\String\MinLengthException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A chain of schemas which are nothing but a reference and lead back to one of the schemas (without a composition on
 * the way, see CompositionCycleTest) never reaches a schema which describes the value. Such a schema is rejected when
 * the model is generated.
 */
#[ApplicableDrafts]
class ReferenceCycleTest extends AbstractPHPModelGeneratorTestCase
{
    protected const EXTERNAL_JSON_DIRECTORIES = ['../ReferenceCycleTest_external'];

    #[DataProvider('cycleProvider')]
    public function testReferenceWhichLeadsBackToItselfIsRejected(
        string $schemaFile,
        string $propertyNamePattern,
        string $cyclePattern,
    ): void {
        $this->assertReferenceCycleIsRejected($schemaFile, $propertyNamePattern, $cyclePattern);
    }

    public static function cycleProvider(): array
    {
        $node = preg_quote("'#/definitions/node' -> '#/definitions/node'", '/');

        return [
            'definition referencing itself' => ['DefinitionReferencingItself.json', 'value', $node],
            'definitions referencing each other' => [
                'DefinitionsReferencingEachOther.json',
                'value',
                preg_quote("'#/definitions/first' -> '#/definitions/second' -> '#/definitions/first'", '/'),
            ],
            'only the schemas of the cycle are named' => ['ReferenceLeadingToACycle.json', 'value', $node],
            'property referencing itself' => [
                'PropertyReferencingItself.json',
                'value',
                preg_quote("'#/properties/value' -> '#/properties/value'", '/'),
            ],
            'items of an array' => ['ArrayItemsLeadingToACycle.json', 'value', $node],
            'cycle behind a definition with own keywords' => [
                'DefinitionWithKeywordsLeadingToACycle.json',
                'value',
                $node,
            ],
            'reference on base level' => ['RootReferenceLeadingToACycle.json', '[0-9a-zA-Z_]+', $node],
            'definitions of external files' => [
                'ExternalSchemasReferencingEachOther.json',
                'value',
                "'.+First\.json#\/definitions\/first' -> '.+Second\.json#\/definitions\/second'"
                    . " -> '.+First\.json#\/definitions\/first'",
            ],
        ];
    }

    /**
     * The keywords next to a reference are ignored, the definition is nothing but a reference to itself
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testDefinitionReferencingItselfNextToIgnoredKeywordsIsRejected(): void
    {
        $this->assertReferenceCycleIsRejected(
            'DefinitionReferencingItselfNextToKeywords.json',
            'value',
            preg_quote("'#/definitions/node' -> '#/definitions/node'", '/'),
        );
    }

    /**
     * The keywords next to a reference are applied, so the definition describes the value. Rejecting each reference
     * which leads back to its definition would reject a schema which can be generated.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testDefinitionReferencingItselfNextToAppliedKeywordsIsAccepted(): void
    {
        $className = $this->generateClassFromFile(
            'DefinitionReferencingItselfNextToKeywords.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertSame('a', (new $className(['value' => 'a']))->getValue());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['value' => ''],
            MinLengthException::class,
            "Value for 'value' must not be shorter than 1",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['value' => 1],
            InvalidTypeException::class,
            "Invalid type for 'value': requires 'string', got 'integer'",
        );
    }

    /**
     * A chain of references which ends in a schema describing the value, a definition referenced several times and a
     * recursion which descends into the value (also by a chain of references) are no cycles.
     */
    public function testReferencesWithoutACycleAreAccepted(): void
    {
        $className = $this->generateClassFromFile(
            'ReferencesWithoutCycle.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className([
            'text' => 'ab',
            'sameText' => 'cd',
            'tree' => ['child' => ['child' => []]],
            'list' => [[], [[]]],
        ]);

        $this->assertSame('ab', $object->getText());
        $this->assertSame('cd', $object->getSameText());
        $this->assertNull($object->getTree()->getChild()->getChild()->getChild());
        $this->assertSame([[], [[]]], $object->getList());

        // the schema at the end of the chain validates the value
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['text' => 'a'],
            MinLengthException::class,
            "Value for 'text' must not be shorter than 2",
        );
    }

    private function assertReferenceCycleIsRejected(
        string $schemaFile,
        string $propertyNamePattern,
        string $cyclePattern,
    ): void {
        try {
            $this->generateClassFromFile($schemaFile);
        } catch (SchemaException $exception) {
            $this->assertNull($exception->getPrevious());
            $this->assertMatchesRegularExpression(
                "/^Reference of property '$propertyNamePattern' in file .+\.json leads to a schema which references "
                    . "itself without descending into the value: $cyclePattern at line \d+, column \d+$/",
                $exception->getMessage(),
            );

            return;
        }

        $this->fail('Expected a SchemaException for a reference which leads back to itself');
    }
}
