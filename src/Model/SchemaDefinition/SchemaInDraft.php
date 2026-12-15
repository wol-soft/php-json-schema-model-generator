<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\SchemaDefinition;

use PHPModelGenerator\Draft\Draft;

/**
 * The JSON of a schema object and the draft its keywords are written in. A `$ref` may lead to a file or to an embedded
 * schema resource which declares another draft than the schema holding the reference. Reading a definition with the
 * draft of the reference was rejected: the `prefixItems` of a Draft 2020-12 definition evaluated no item for a Draft
 * 2019-09 schema, while the unknown `prefixItems` of a Draft 2019-09 definition did for a Draft 2020-12 schema.
 */
final readonly class SchemaInDraft
{
    /**
     * @param array<string, mixed> $json
     * @param string $location See JsonSchema::getLocation()
     */
    public function __construct(
        public array $json,
        public Draft $draft,
        public string $location,
    ) {}
}
