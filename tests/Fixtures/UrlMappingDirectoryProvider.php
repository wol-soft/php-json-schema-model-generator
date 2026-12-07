<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Fixtures;

use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\SchemaProvider\RecursiveDirectoryProvider;

/**
 * Serves the files below a base URL from a local directory instead of the network, so a test can reference files
 * relative to a URL $id which exist in the working copy only. Every other reference is resolved as usual.
 */
class UrlMappingDirectoryProvider extends RecursiveDirectoryProvider
{
    public function __construct(
        string $sourceDirectory,
        private readonly string $baseUrl,
        private readonly string $urlDirectory,
    ) {
        parent::__construct($sourceDirectory);
    }

    public function getRef(string $currentFile, ?string $id, string $ref): JsonSchema
    {
        if ($id === null || !str_starts_with($id, $this->baseUrl)) {
            return parent::getRef($currentFile, $id, $ref);
        }

        $url = dirname($id) . '/' . $ref;

        return new JsonSchema(
            $url,
            json_decode(file_get_contents($this->urlDirectory . '/' . substr($url, strlen($this->baseUrl))), true),
        );
    }
}
