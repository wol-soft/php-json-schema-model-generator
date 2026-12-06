<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Draft;

use PHPModelGenerator\Draft\AutoDetectionDraft;
use PHPModelGenerator\Draft\Draft_07;
use PHPModelGenerator\Draft\Draft_2019_09;
use PHPModelGenerator\Draft\Draft_2020_12;
use PHPModelGenerator\Draft\DraftBuilder;
use PHPModelGenerator\Draft\DraftFactoryInterface;
use PHPModelGenerator\Draft\DraftInterface;
use PHPModelGenerator\Draft\Element\Type;
use PHPModelGenerator\Draft\Producer\PropertyProducerInterface;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Exception\String\MinLengthException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\Factory\SimplePropertyValidatorFactory;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DraftTest extends TestCase
{
    // --- Draft::getProducerForKeyword ---

    public function testGetProducerForKeywordReturnsRegisteredProducer(): void
    {
        $draft = (new Draft_07())->getDefinition()->build();

        $this->assertInstanceOf(PropertyProducerInterface::class, $draft->getProducerForKeyword('$ref'));
    }

    public function testGetProducerForKeywordReturnsNullForUnknownKeyword(): void
    {
        $draft = (new Draft_07())->getDefinition()->build();

        $this->assertNull($draft->getProducerForKeyword('nonexistent'));
    }

    // --- DraftBuilder::getType ---

    public function testDraftBuilderGetTypeReturnsExistingType(): void
    {
        $builder = (new Draft_07())->getDefinition();

        $type = $builder->getType('string');

        $this->assertInstanceOf(Type::class, $type);
        $this->assertSame('string', $type->getType());
    }

    public function testDraftBuilderGetTypeReturnsNullForUnknownType(): void
    {
        $builder = (new Draft_07())->getDefinition();

        $this->assertNull($builder->getType('nonexistent'));
    }

    // --- Draft::getTypes / Draft::hasType ---

    public function testDraftGetTypesReturnsAllRegisteredTypes(): void
    {
        $types = (new Draft_07())->getDefinition()->build()->getTypes();

        $this->assertArrayHasKey('string', $types);
        $this->assertArrayHasKey('integer', $types);
        $this->assertArrayHasKey('number', $types);
        $this->assertArrayHasKey('boolean', $types);
        $this->assertArrayHasKey('array', $types);
        $this->assertArrayHasKey('object', $types);
        $this->assertArrayHasKey('null', $types);
        $this->assertArrayHasKey('any', $types);
        $this->assertCount(8, $types);
    }

    public function testDraftHasTypeReturnsTrueForRegisteredType(): void
    {
        $draft = (new Draft_07())->getDefinition()->build();

        $this->assertTrue($draft->hasType('string'));
        $this->assertTrue($draft->hasType('integer'));
        $this->assertTrue($draft->hasType('any'));
    }

    public function testDraftHasTypeReturnsFalseForUnknownType(): void
    {
        $draft = (new Draft_07())->getDefinition()->build();

        $this->assertFalse($draft->hasType('nonexistent'));
        $this->assertFalse($draft->hasType('custom'));
    }

    // --- Draft / getCoveredTypes contract ---

    public function testGetCoveredTypesThrowsForUnknownType(): void
    {
        $this->expectException(SchemaException::class);

        (new Draft_07())->getDefinition()->build()->getCoveredTypes('nonexistent');
    }

    // --- Draft::getTypesForKeyword ---

    /** @return array<string, array{string, string[]}> */
    public static function keywordToExpectedTypesProvider(): array
    {
        return [
            // one representative per type-space so the registry wiring is exercised
            'string keyword (minLength)'     => ['minLength', ['string']],
            'numeric keyword (minimum)'      => ['minimum', ['integer', 'number']],
            'array keyword (minItems)'       => ['minItems', ['array']],
            'object keyword (minProperties)' => ['minProperties', ['object']],
            'any keyword (enum)'             => ['enum', ['any']],
            'any keyword (allOf)'            => ['allOf', ['any']],
            'unknown keyword'                => ['nonexistentKeyword', []],
            'metadata keyword ($schema)'     => ['$schema', []],
        ];
    }

    /**
     * @param string[] $expectedTypes
     */
    #[DataProvider('keywordToExpectedTypesProvider')]
    public function testGetTypesForKeywordReturnsRegisteredTypes(
        string $keyword,
        array $expectedTypes,
    ): void {
        $types = (new Draft_07())->getDefinition()->build()->getTypesForKeyword($keyword);

        foreach ($expectedTypes as $expected) {
            $this->assertContains($expected, $types);
        }

        $this->assertCount(count($expectedTypes), $types);
    }

    public function testGetTypesForKeywordReflectsCustomRegistration(): void
    {
        $customFactory = new class extends SimplePropertyValidatorFactory {
            protected function isValueValid(mixed $value): bool
            {
                return is_int($value) && $value >= 0;
            }

            protected function getValidator(
                PropertyInterface $property,
                mixed $value,
            ): PropertyValidatorInterface {
                return new PropertyValidator(
                    $property,
                    "is_string(\$value) && mb_strlen(\$value) < $value",
                    MinLengthException::class,
                    [$value],
                );
            }
        };

        $builder = (new Draft_07())->getDefinition();
        $builder->getType('string')->addValidator('customMin', $customFactory);
        $draft = $builder->build();

        $this->assertSame(['string'], $draft->getTypesForKeyword('customMin'));
    }

    // --- AutoDetectionDraft ---

    public function testAutoDetectionReturnsDraft07ForDraft07SchemaKeyword(): void
    {
        $jsonSchema = new JsonSchema('test.json', [
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ]);

        $this->assertInstanceOf(Draft_07::class, (new AutoDetectionDraft())->getDraftForSchema($jsonSchema));
    }

    public function testAutoDetectionFallsBackToDraft202012WhenSchemaKeywordAbsent(): void
    {
        $jsonSchema = new JsonSchema('test.json', ['type' => 'object']);

        $this->assertInstanceOf(Draft_2020_12::class, (new AutoDetectionDraft())->getDraftForSchema($jsonSchema));
    }

    public function testAutoDetectionFallsBackToDraft202012ForUnrecognisedSchemaKeyword(): void
    {
        $jsonSchema = new JsonSchema('test.json', ['$schema' => 'https://example.com/custom-schema']);

        $this->assertInstanceOf(Draft_2020_12::class, (new AutoDetectionDraft())->getDraftForSchema($jsonSchema));
    }

    /** @return array<string, array{string}> */
    public static function draft201909SchemaUriProvider(): array
    {
        return [
            'https without trailing hash' => ['https://json-schema.org/draft/2019-09/schema'],
            'https with trailing hash'    => ['https://json-schema.org/draft/2019-09/schema#'],
            'http without trailing hash'  => ['http://json-schema.org/draft/2019-09/schema'],
            'http with trailing hash'     => ['http://json-schema.org/draft/2019-09/schema#'],
        ];
    }

    #[DataProvider('draft201909SchemaUriProvider')]
    public function testAutoDetectionReturnsDraft201909ForDraft201909SchemaKeyword(string $schemaUri): void
    {
        $jsonSchema = new JsonSchema('test.json', ['$schema' => $schemaUri]);

        $this->assertInstanceOf(Draft_2019_09::class, (new AutoDetectionDraft())->getDraftForSchema($jsonSchema));
    }

    public function testAutoDetectionReusesCachedDraft07Instance(): void
    {
        $autoDetectionDraft = new AutoDetectionDraft();

        $firstSchema = new JsonSchema('first.json', ['$schema' => 'http://json-schema.org/draft-07/schema#']);
        $secondSchema = new JsonSchema('second.json', ['$schema' => 'https://json-schema.org/draft-07/schema']);

        $this->assertSame(
            $autoDetectionDraft->getDraftForSchema($firstSchema),
            $autoDetectionDraft->getDraftForSchema($secondSchema),
        );
    }

    /** @return array<string, array{string}> */
    public static function draft202012SchemaUriProvider(): array
    {
        return [
            'https without trailing hash' => ['https://json-schema.org/draft/2020-12/schema'],
            'https with trailing hash'    => ['https://json-schema.org/draft/2020-12/schema#'],
            'http without trailing hash'  => ['http://json-schema.org/draft/2020-12/schema'],
            'http with trailing hash'     => ['http://json-schema.org/draft/2020-12/schema#'],
        ];
    }

    #[DataProvider('draft202012SchemaUriProvider')]
    public function testAutoDetectionReturnsDraft202012ForDraft202012SchemaKeyword(string $schemaUri): void
    {
        $jsonSchema = new JsonSchema('test.json', ['$schema' => $schemaUri]);

        $this->assertInstanceOf(Draft_2020_12::class, (new AutoDetectionDraft())->getDraftForSchema($jsonSchema));
    }

    /**
     * The dialect declared at the document root governs every subschema of the same source file:
     * a subschema (queried after the root, and carrying no `$schema` of its own) resolves to the
     * draft the root declared rather than falling back to the default.
     */
    public function testAutoDetectionAppliesRootDialectToSubschemasOfTheSameFile(): void
    {
        $autoDetectionDraft = new AutoDetectionDraft();

        $rootSchema = new JsonSchema('document.json', [
            '$schema' => 'https://json-schema.org/draft/2019-09/schema',
            'type' => 'object',
        ]);
        $subSchema = new JsonSchema('document.json', ['type' => 'object'], '/properties/child');

        // Root is resolved first, seeding the per-file dialect.
        $this->assertInstanceOf(Draft_2019_09::class, $autoDetectionDraft->getDraftForSchema($rootSchema));
        $this->assertInstanceOf(Draft_2019_09::class, $autoDetectionDraft->getDraftForSchema($subSchema));
    }

    /**
     * A nested subschema that declares its own `$schema` resolves to that dialect for itself, but
     * must not overwrite the document dialect seeded by the root: a sibling subschema processed
     * afterwards still inherits the root's dialect, not the nested declaration's.
     */
    public function testNestedSchemaDeclarationDoesNotLeakIntoSiblingSubschemas(): void
    {
        $autoDetectionDraft = new AutoDetectionDraft();

        $rootSchema = new JsonSchema('document.json', [
            '$schema' => 'https://json-schema.org/draft/2019-09/schema',
            'type' => 'object',
        ]);
        $nestedResourceRoot = new JsonSchema(
            'document.json',
            ['$schema' => 'http://json-schema.org/draft-07/schema#', 'type' => 'object'],
            '/properties/child',
        );
        $sibling = new JsonSchema('document.json', ['type' => 'object'], '/properties/other');

        // Document root seeds the file dialect.
        $this->assertInstanceOf(Draft_2019_09::class, $autoDetectionDraft->getDraftForSchema($rootSchema));
        // The nested resource root resolves to its own declared dialect.
        $this->assertInstanceOf(Draft_07::class, $autoDetectionDraft->getDraftForSchema($nestedResourceRoot));
        // The sibling still inherits the root's dialect — the nested declaration did not leak.
        $this->assertInstanceOf(Draft_2019_09::class, $autoDetectionDraft->getDraftForSchema($sibling));
    }

    public function testAutoDetectionReusesCachedDraft201909Instance(): void
    {
        $autoDetectionDraft = new AutoDetectionDraft();

        $firstSchema = new JsonSchema('first.json', ['$schema' => 'https://json-schema.org/draft/2019-09/schema']);
        $secondSchema = new JsonSchema('second.json', ['$schema' => 'https://json-schema.org/draft/2019-09/schema#']);

        $this->assertSame(
            $autoDetectionDraft->getDraftForSchema($firstSchema),
            $autoDetectionDraft->getDraftForSchema($secondSchema),
        );
    }

    // --- GeneratorConfiguration ---

    public function testGeneratorConfigurationDefaultDraftIsAutoDetection(): void
    {
        $this->assertInstanceOf(AutoDetectionDraft::class, (new GeneratorConfiguration())->getDraft());
    }

    public function testGeneratorConfigurationAcceptsDraftInterface(): void
    {
        $draft = new Draft_07();
        $config = (new GeneratorConfiguration())->setDraft($draft);

        $this->assertSame($draft, $config->getDraft());
    }

    public function testGeneratorConfigurationAcceptsDraftFactoryInterface(): void
    {
        $factory = new AutoDetectionDraft();
        $config = (new GeneratorConfiguration())->setDraft($factory);

        $this->assertSame($factory, $config->getDraft());
    }

    public function testGeneratorConfigurationSetDraftReturnsSelf(): void
    {
        $config = new GeneratorConfiguration();

        $this->assertSame($config, $config->setDraft(new Draft_07()));
    }

    public function testGeneratorConfigurationSetDraftFactoryReturnsSelf(): void
    {
        $config = new GeneratorConfiguration();

        $this->assertSame($config, $config->setDraft(new AutoDetectionDraft()));
    }

    /**
     * Two instances of one draft class may define different drafts (e.g. a configurable draft, or a wrapper around
     * another draft). The built registry is cached per instance: caching it per class hands the registry built for
     * the first instance to every other instance of the class.
     */
    public function testBuiltDraftIsCachedPerDraftInstanceNotPerDraftClass(): void
    {
        $wrapDraft = static fn(DraftInterface $innerDraft): DraftInterface => new class ($innerDraft) implements
            DraftInterface
        {
            public function __construct(private readonly DraftInterface $innerDraft)
            {}

            public function getDefinition(): DraftBuilder
            {
                return $this->innerDraft->getDefinition();
            }
        };

        $draft07 = $wrapDraft(new Draft_07());
        $draft202012 = $wrapDraft(new Draft_2020_12());
        $this->assertSame($draft07::class, $draft202012::class);

        $configuration = (new GeneratorConfiguration())->setDraft(
            new class ($draft07, $draft202012) implements DraftFactoryInterface {
                public function __construct(
                    private readonly DraftInterface $draft07,
                    private readonly DraftInterface $draft202012,
                ) {}

                public function getDraftForSchema(JsonSchema $jsonSchema): DraftInterface
                {
                    return $jsonSchema->getFile() === 'Draft07.json' ? $this->draft07 : $this->draft202012;
                }
            },
        );

        $draft07Schema = new JsonSchema('Draft07.json', ['type' => 'object']);
        $draft202012Schema = new JsonSchema('Draft202012.json', ['type' => 'object']);

        // prefixItems is a keyword of Draft 2020-12 only
        $this->assertSame([], $configuration->getBuiltDraft($draft07Schema)->getTypesForKeyword('prefixItems'));
        $this->assertSame(
            ['array'],
            $configuration->getBuiltDraft($draft202012Schema)->getTypesForKeyword('prefixItems'),
        );

        // the registry of an instance is built once
        $this->assertSame(
            $configuration->getBuiltDraft($draft07Schema),
            $configuration->getBuiltDraft($draft07Schema),
        );
    }
}
