<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Composition;

use Exception;
use PHPModelGenerator\Draft\Producer\ExclusiveProducer;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\SchemaDefinition\SchemaDefinitionDictionary;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;

/**
 * Finds a schema which requires itself for the very same value: a `$ref` or a branch of allOf, anyOf, oneOf, not and
 * if/then/else which leads back to a schema on the way without descending into the value (items, properties,
 * contains, ...). The generated validation of such a schema never terminates, every composition validates all of its
 * branches, and a cycle of definitions which are nothing but references never reaches a schema a property could be
 * created from. A reference which descends into the value validates a smaller value and is no cycle.
 *
 * The walk is static: it follows the raw JSON of the schema and peeks through references via the definition
 * dictionary, no property is created. A reference which can't be resolved is not followed, the reference resolution
 * which follows reports the failure with its own message.
 *
 * One detector serves a generation run (see SchemaProcessor::getCompositionCycleDetector()): the schemas behind a
 * reference which were found free of cycles stay known, every composition keyword of a property and every property
 * composing the same definitions stop at a definition which is already known. A schema behind a reference is the JSON
 * of the schema file, nothing which changes during the run. Discarding the findings after each walk was rejected: the
 * same definitions were walked again for each composition keyword of each property. Keeping the findings for the
 * schema a walk starts with was rejected as well: it may be a modified copy sharing the location of the original.
 */
final class CompositionCycleDetector
{
    private const array BRANCH_LIST_KEYWORDS = ['allOf', 'anyOf', 'oneOf'];
    private const array SINGLE_BRANCH_KEYWORDS = ['not', 'if', 'then', 'else'];

    /** @var array<string, true> The locations behind a reference from which no cycle is reachable */
    private array $acyclicLocations = [];

    public function __construct(private readonly SchemaProcessor $schemaProcessor)
    {
    }

    /**
     * @return string[] The schemas of the cycle which is reachable from the schema, starting with the first schema of
     *                  the cycle and ending with its repetition. The schemas are the provided schema and the targets
     *                  of references, the branches written inline between them are left out. A schema in the file of
     *                  the provided schema is noted as a pointer ('#/definitions/node'), others with their file.
     *                  Empty if no cycle is reachable.
     *
     * @throws SchemaException
     */
    public function findCycle(JsonSchema $schema, SchemaDefinitionDictionary $dictionary): array
    {
        $acyclicLocationsOfTheWalk = [];

        $namedEntries = array_filter(
            $this->walk($schema, $dictionary, [], true, false, $acyclicLocationsOfTheWalk),
            static fn(array $entry): bool => $entry['named'],
        );

        return array_map(
            static fn(array $entry): string => self::describeLocation($entry['file'], $entry['pointer'], $schema),
            array_values($namedEntries),
        );
    }

    /**
     * Finds a cycle of schemas which are nothing but a reference the `$ref` of the schema leads to.
     *
     * The chain ends at a schema with own keywords next to its reference: the reference resolution creates a property
     * from these keywords, also if the reference leads back to the schema. Rejecting these cycles as well was ruled
     * out: they can be generated (the own keywords are asserted). If such a schema in turn leads to a cycle of bare
     * references, the resolution of its own reference finds the cycle. A composition next to a reference is an own
     * keyword too: a cycle which passes it is found by findCycle() when the composition is processed.
     *
     * The provided schema is only part of the cycle if a reference leads back to it. Comparing the targets with the
     * provided schema as well was rejected: it may be a modified copy sharing the location of the original (see
     * walk()).
     *
     * @return string[] The schemas of the cycle, noted like the schemas of findCycle(). Empty if the references end
     *                  in a schema with own keywords.
     *
     * @throws SchemaException
     */
    public function findReferenceCycle(JsonSchema $schema, SchemaDefinitionDictionary $dictionary): array
    {
        $chain = [];
        $referencedSchema = $this->getReferencedSchema($schema, $dictionary);

        while ($referencedSchema !== null) {
            [$target, $targetDictionary] = $referencedSchema;
            $location = $target->getLocation();
            $description = self::describeLocation($target->getFile(), $target->getPointer(), $schema);

            if (isset($chain[$location])) {
                $cycle = array_slice($chain, array_search($location, array_keys($chain), true));

                return [...array_values($cycle), $description];
            }

            if (!$this->isBareReference($target)) {
                break;
            }

            $chain[$location] = $description;
            $referencedSchema = $this->getReferencedSchema($target, $targetDictionary);
        }

        return [];
    }

    /**
     * The lookup loads and processes a referenced file which isn't processed yet, before the reference resolution does.
     * A custom schema provider, for example, may fail with any exception, which is reported like the reference
     * resolution reports it.
     *
     * Treating the reference as unresolvable instead, to leave the report to the reference resolution, was rejected: a
     * file which failed while it was processed is registered as processed already, the failure would be lost.
     *
     * @return array{0: JsonSchema, 1: SchemaDefinitionDictionary}|null
     *
     * @throws SchemaException
     */
    private function getReferencedSchema(JsonSchema $schema, SchemaDefinitionDictionary $dictionary): ?array
    {
        try {
            return $dictionary->getReferencedSchema($schema, $this->schemaProcessor);
        } catch (SchemaException $exception) {
            throw $exception;
        } catch (Exception $exception) {
            throw new SchemaException(
                "Unresolved Reference {$schema->getJson()['$ref']} in file {$schema->getFile()}",
                null,
                0,
                $exception,
            );
        }
    }

    /**
     * Whether no keyword of the schema except the reference is applied
     */
    private function isBareReference(JsonSchema $schema): bool
    {
        $json = $schema->getJson();

        return isset($json['$ref']) && (count($json) === 1 || $this->isReferenceExclusive($schema));
    }

    /**
     * Draft 07 and earlier ignore every keyword next to a reference
     */
    private function isReferenceExclusive(JsonSchema $schema): bool
    {
        return $this->schemaProcessor
            ->getGeneratorConfiguration()
            ->getBuiltDraft($schema)
            ->getProducerForKeyword('$ref') instanceof ExclusiveProducer;
    }

    /**
     * A location in the file of the schema a walk starts with is noted as a pointer, others with their file
     */
    private static function describeLocation(string $file, string $pointer, JsonSchema $startSchema): string
    {
        return $file === $startSchema->getFile() ? "#$pointer" : "$file#$pointer";
    }

    /**
     * @param array<string, array{file: string, pointer: string, named: bool}> $path The schemas on the way, keyed by
     *                                                                               their location
     * @param bool $named Whether the schema is the start of the walk or the target of a reference, in contrast to a
     *                    branch written inline
     * @param bool $fromSource Whether the schema is the target of a reference or written inside of one: its JSON
     *                         is the JSON of the schema file. The schema a walk starts with may be a modified copy
     *                         which shares the location of the original (e.g. without the keywords of the outer
     *                         property), its findings are only kept for the walk ($acyclicLocationsOfTheWalk).
     * @param array<string, true> $acyclicLocationsOfTheWalk
     *
     * @return array<int, array{file: string, pointer: string, named: bool}>
     *
     * @throws SchemaException
     */
    private function walk(
        JsonSchema $schema,
        SchemaDefinitionDictionary $dictionary,
        array $path,
        bool $named,
        bool $fromSource,
        array &$acyclicLocationsOfTheWalk,
    ): array {
        $location = $schema->getFile() . '#' . $schema->getPointer();
        $acyclicLocations = $fromSource ? $this->acyclicLocations : $acyclicLocationsOfTheWalk;

        if (isset($acyclicLocations[$location])) {
            return [];
        }

        $entry = ['file' => $schema->getFile(), 'pointer' => $schema->getPointer(), 'named' => $named];

        if (isset($path[$location])) {
            $cycle = array_values(array_slice($path, array_search($location, array_keys($path), true)));
            // a reference may point at a branch which was passed inline before: the cycle starts at that schema
            $cycle[0]['named'] = true;

            return [...$cycle, $entry];
        }

        $path[$location] = $entry;

        foreach ($this->getSameInstanceSchemas($schema, $dictionary) as $sameInstanceSchema) {
            $cycle = $this->walk(
                $sameInstanceSchema['schema'],
                $sameInstanceSchema['dictionary'],
                $path,
                $sameInstanceSchema['isReference'],
                $fromSource || $sameInstanceSchema['isReference'],
                $acyclicLocationsOfTheWalk,
            );

            if ($cycle !== []) {
                return $cycle;
            }
        }

        if ($fromSource) {
            $this->acyclicLocations[$location] = true;
        } else {
            $acyclicLocationsOfTheWalk[$location] = true;
        }

        return [];
    }

    /**
     * The schemas which validate the same value as the provided schema: the target of its reference and its
     * composition branches. A schema which isn't an object (a boolean schema, a malformed branch) has none.
     *
     * @return array<int, array{schema: JsonSchema, dictionary: SchemaDefinitionDictionary, isReference: bool}>
     *         The dictionary is the one of the document the schema belongs to
     *
     * @throws SchemaException
     */
    private function getSameInstanceSchemas(JsonSchema $schema, SchemaDefinitionDictionary $dictionary): array
    {
        $json = $schema->getJson();
        $sameInstanceSchemas = [];

        if (is_string($json['$ref'] ?? null)) {
            $referencedSchema = $this->getReferencedSchema($schema, $dictionary);

            if ($referencedSchema !== null) {
                $sameInstanceSchemas[] = [
                    'schema' => $referencedSchema[0],
                    'dictionary' => $referencedSchema[1],
                    'isReference' => true,
                ];
            }

            if ($this->isReferenceExclusive($schema)) {
                return $sameInstanceSchemas;
            }
        }

        foreach (self::BRANCH_LIST_KEYWORDS as $keyword) {
            if (!is_array($json[$keyword] ?? null) || !array_is_list($json[$keyword])) {
                continue;
            }

            foreach ($json[$keyword] as $index => $branch) {
                if (is_array($branch)) {
                    $sameInstanceSchemas[] = [
                        'schema' => $schema->navigate("$keyword/$index"),
                        'dictionary' => $dictionary,
                        'isReference' => false,
                    ];
                }
            }
        }

        foreach (self::SINGLE_BRANCH_KEYWORDS as $keyword) {
            if (is_array($json[$keyword] ?? null)) {
                $sameInstanceSchemas[] = [
                    'schema' => $schema->navigate($keyword),
                    'dictionary' => $dictionary,
                    'isReference' => false,
                ];
            }
        }

        return $sameInstanceSchemas;
    }
}
