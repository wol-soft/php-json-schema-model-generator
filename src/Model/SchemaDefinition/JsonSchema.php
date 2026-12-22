<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\SchemaDefinition;

use Closure;
use LogicException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Utils\ArrayHash;
use PHPModelGenerator\Utils\JsonSchema as JsonSchemaUtil;
use PHPModelGenerator\Utils\NumericLiteral;
use PHPModelGenerator\Utils\SchemaSignatureNormalizer;

class JsonSchema
{
    /**
     * The top-level keywords of a schema node which make the class generated for it differ. Two nodes whose
     * fields in this list are identical, and whose references point to the same schemas, are mapped to one class (see
     * SchemaProcessor::getDeduplicationKey()), so a keyword missing here is a keyword the deduplication is free to
     * ignore: the second of two nodes differing only in it silently receives the class of the first, losing or gaining
     * the keyword.
     *
     * A keyword belongs here when a validator factory, a modifier or a post processor reads it from the node's own
     * JSON and thereby changes the code of the class. Every other keyword was checked by generating the nested class
     * of a node with and without it and comparing the sources:
     *  - Not part of the class at all, because the validator sits on the property in the enclosing class: `enum`,
     *    `const`, `default`, `filter`. The enclosing class carries them whichever class the node is mapped to.
     *  - Without effect on an object class, whose instances are always objects: `items`, `prefixItems`,
     *    `additionalItems`, `contains`, `dependentSchemas` and `dependentRequired` (the last two are not implemented
     *    yet; whoever implements them adds them here).
     *  - Documentation only: `title` and `description`. `title` names the class of the first node, which is the
     *    purpose of the deduplication.
     *
     * `unevaluatedProperties` is validated by the class itself. `unevaluatedItems` has no validation effect on an
     * object class either, but the post processor activates the evaluation tracking of the class when it finds it, so
     * the generated code differs (the class gains the evaluation trait).
     *
     * A keyword added here only ever reduces the deduplication - one more identical class - while a keyword missing
     * here generates wrong code, see SchemaSignatureNormalizer. Whoever registers a keyword that changes the code of
     * a class adds it to this list as well.
     */
    private const array SCHEMA_SIGNATURE_RELEVANT_FIELDS = [
        'type',
        'properties',
        '$ref',
        'allOf',
        'anyOf',
        'oneOf',
        'not',
        'if',
        'then',
        'else',
        'additionalProperties',
        'required',
        'propertyNames',
        'minProperties',
        'maxProperties',
        'dependencies',
        'patternProperties',
        'unevaluatedProperties',
        'unevaluatedItems',
    ];

    /**
     * The keywords whose value is a non-negative integer, see normalizeCounts()
     */
    private const array COUNT_KEYWORDS = [
        'minLength',
        'maxLength',
        'minItems',
        'maxItems',
        'minContains',
        'maxContains',
        'minProperties',
        'maxProperties',
    ];

    protected array $json;

    /**
     * Set when the JsonSchema is a boolean schema (`true` accepts every value, `false` accepts none), which navigate()
     * returns for a boolean-valued target such as a definition `"yes": true`. A boolean is no decoded JSON object, so
     * $json stays empty for such a schema and getJson() refuses to hand it out: an empty array would turn `false` into
     * the schema which accepts everything.
     */
    private ?bool $booleanValue = null;

    /**
     * Set when an enclosing schema already asserts that the value of this schema is an object: the branches of a
     * composition of an object validate that very value, the schema of a dependency is only ever applied to the object
     * which holds the property, and the target of a class-defining reference is the object of the class. Nothing is
     * implied by a missing `type` there, so an object-describing schema doesn't need a warning, and the untyped
     * branches of its compositions get the object type handed down (see BranchTypeInheritance).
     *
     * It is carried by the schema instead of being derived from the JSON: the type which the generator hands to a
     * branch is lost next to a `$ref` in the drafts which ignore the siblings of a reference, and the definition behind
     * a reference is built without knowing the site which references it. A value below the schema (a property, an
     * item, ...) is no such site, navigate() resets the marker.
     */
    private bool $objectAssertedByContext = false;

    /**
     * Whether the schema was reached through a `$ref`: a definition which can never be valid is rejected wherever it is
     * referenced, so it is reported with its own pointer instead of the property referencing it. A value below the
     * schema isn't reached through the reference itself, navigate() resets the marker.
     */
    private bool $referenced = false;

    /**
     * The branches of the compositions of this schema which got the `type` of this schema handed down, as pointers
     * relative to this schema. navigate() hands the information over to the branch, see $typeInherited.
     *
     * @var string[]
     */
    private array $branchesInheritingTheType = [];

    /**
     * Whether the `type` in the JSON was handed down by the schema which owns the composition: the source doesn't
     * contain it, so no schema pointer may lead to it.
     */
    private bool $typeInherited = false;

    /**
     * The nearest enclosing $id, normalized to always start with '#' (matching
     * SchemaDefinitionDictionary's dictionary key format). Defaults to the document root ('#')
     * and is updated by navigate() whenever it descends into a node carrying its own $id. Used to
     * resolve an empty/fragment-only $ref (RFC 3986 §5.2.2: "" and "#" both resolve to the
     * current base) against the correct scope instead of always the top-level document.
     */
    private string $baseId = '#';

    /**
     * The $schema URI in effect for this node: the current node's own $schema if it declares one,
     * otherwise inherited from the nearest ancestor that did. Per the JSON Schema core spec,
     * $schema SHOULD appear on the document root and MAY additionally appear on the root schema
     * object of an embedded schema resource (a subschema with its own $id, e.g. a $defs entry) to
     * declare a different dialect for that resource; it MUST NOT appear elsewhere. $schema is
     * therefore absent from most nodes, so without inheritance draft detection (see
     * AutoDetectionDraft) would only ever work for literal document-root-level properties.
     * navigate()/withJson() below both clone $this (which copies this property) and then
     * re-derive it via deriveSchemaUri(), so a local override on an embedded resource wins there
     * and continues to propagate to ITS descendants, while every other node keeps inheriting the
     * ancestor value undisturbed.
     */
    private ?string $schemaUri = null;

    /**
     * @param string $file the source file for the schema
     * @param array $json Decoded json schema
     * @param string $pointer The JSON pointer inside the $file leading to the schema provided in $json
     * @param string|null $rawSource The raw, undecoded text of $file, if the provider retained it. Populating this
     *                               enables SchemaException to report the line/column a validation error occurred
     *                               at; providers that don't have the raw text on hand may omit it.
     *
     * @throws SchemaException
     */
    public function __construct(
        private string $file,
        array $json,
        private string $pointer = '',
        private ?string $rawSource = null,
    ) {
        $json = $this->normalizeKeywords($json);

        $this->schemaUri = $this->deriveSchemaUri($json);
        $this->json = $json;

        $declaredId = self::extractId($json);

        if ($declaredId !== null) {
            $this->baseId = self::normalizeId($declaredId);
        }
    }

    /**
     * @throws SchemaException
     */
    private function normalizeKeywords(array $json): array
    {
        return $this->normalizeTypeDeclaration($this->normalizeCounts($json));
    }

    /**
     * JSON Schema decides by the value whether a number is an integer, so `"maxItems": 2.0` is the same limit as
     * `"maxItems": 2`. The limits are counts in the generated code and integers of the exceptions, thus the float is
     * replaced by the integer. Converting the value in the validator factories was rejected: post processors read the
     * limits as well. Any other value is kept, the factories reject it.
     *
     * Only the keywords of this node are normalized, for the reason given for the `type`: the same key inside of a
     * `const`, an `enum` or a `default` is data.
     */
    private function normalizeCounts(array $json): array
    {
        foreach (self::COUNT_KEYWORDS as $keyword) {
            if (is_float($json[$keyword] ?? null)) {
                $json[$keyword] = NumericLiteral::toInteger($json[$keyword]) ?? $json[$keyword];
            }
        }

        return $json;
    }

    /**
     * A `type` array is normalized to the equivalent form the rest of the pipeline understands:
     * duplicate entries are dropped and a list that then holds exactly one entry collapses to that
     * entry's scalar form, because `{"type": ["object"]}` and `{"type": "object"}` are the same
     * schema per JSON Schema. Doing this once, here, is what keeps the routing
     * (PropertyFactory::create() dispatching an array-valued type to the multi-type path),
     * the gate (SchemaProcessor::processSchema() comparing `type` against the string 'object') and
     * the classifier (ObjectShapeResolver, which normalizes on its own) agreeing by construction:
     * previously the classifier accepted `["object"]` as a definite object while the routing and
     * the gate refused it, producing either a misattributed "No nested schema for composed
     * property" error or a silently skipped file.
     *
     * Only this node's own `type` is normalized, not the whole subtree. Every schema node the
     * pipeline works with is wrapped in its own JsonSchema (via navigate() or withJson()) and is
     * therefore covered, whereas a recursive walk would have to know which sub-nodes are schemas at
     * all: rewriting every nested `type` blindly would corrupt schema-shaped data inside a
     * `default`, `const`, `enum` or `examples` payload, and descending only through applicator
     * keywords would mean hardcoding a draft's keyword set in a class that cannot consult the Draft
     * (draft detection reads `$schema` off a JsonSchema, so the dependency runs the other way).
     *
     * The same reasoning bounds the one case where this could misfire: navigating into a non-schema
     * node that happens to carry a `type` key of its own (a `default` value, say). No caller does
     * that today - navigate() is used for `$ref` targets, definitions and property subschemas, all
     * of which are schemas.
     *
     * @throws SchemaException
     */
    private function normalizeTypeDeclaration(array $json): array
    {
        if (!array_key_exists('type', $json) || !is_array($json['type'])) {
            return $json;
        }

        // SORT_REGULAR rather than the default SORT_STRING: a malformed schema may list a non-scalar
        // entry, which SORT_STRING would raise an "Array to string conversion" warning for before
        // the pipeline's own type check gets to reject it with a message naming the actual defect.
        $declaredTypes = array_values(array_unique($json['type'], SORT_REGULAR));

        if ($declaredTypes === []) {
            throw new SchemaException(
                sprintf("Empty 'type' array in file %s", $this->file),
                $this,
            );
        }

        $json['type'] = count($declaredTypes) === 1 ? $declaredTypes[0] : $declaredTypes;

        return $json;
    }

    /**
     * @throws LogicException for a boolean schema, see isBooleanSchema()
     */
    public function getJson(): array
    {
        if ($this->booleanValue !== null) {
            throw new LogicException(
                sprintf(
                    "The boolean schema at '%s' in file %s has no JSON object, check isBooleanSchema() before"
                        . ' reading it',
                    $this->pointer,
                    $this->file,
                ),
            );
        }

        return $this->json;
    }

    public function isBooleanSchema(): bool
    {
        return $this->booleanValue !== null;
    }

    /**
     * @throws LogicException if the schema is no boolean schema
     */
    public function getBooleanValue(): bool
    {
        return $this->booleanValue
            ?? throw new LogicException(
                sprintf("The schema at '%s' in file %s is not a boolean schema", $this->pointer, $this->file),
            );
    }

    public function isObjectAssertedByContext(): bool
    {
        return $this->objectAssertedByContext;
    }

    public function withObjectAssertedByContext(bool $objectAsserted = true): JsonSchema
    {
        $jsonSchema = clone $this;
        $jsonSchema->objectAssertedByContext = $objectAsserted;

        return $jsonSchema;
    }

    public function isReferenced(): bool
    {
        return $this->referenced;
    }

    public function withReferenced(): JsonSchema
    {
        $jsonSchema = clone $this;
        $jsonSchema->referenced = true;

        return $jsonSchema;
    }

    /**
     * @param string[] $branchPointers
     */
    public function withBranchesInheritingTheType(array $branchPointers): JsonSchema
    {
        $jsonSchema = clone $this;
        $jsonSchema->branchesInheritingTheType = $branchPointers;

        return $jsonSchema;
    }

    /**
     * Whether the schema itself declares a `type`, rather than none or one the owner of the composition handed down
     */
    public function declaresType(): bool
    {
        return isset($this->json['type']) && !$this->typeInherited;
    }

    /**
     * Whether every value this schema is applied to is known to be an object: the schema declares the object type
     * itself (a list holding only "object" is the same declaration), or an enclosing schema asserts it.
     */
    public function assertsObject(): bool
    {
        return $this->objectAssertedByContext || (array) ($this->json['type'] ?? []) === ['object'];
    }

    /**
     * The $schema URI in effect for this node — see the $schemaUri property doc.
     */
    public function getSchemaUri(): ?string
    {
        return $this->schemaUri;
    }

    /**
     * The node's own $schema if declared, otherwise whatever this instance already inherited.
     * $json is mixed (not array) because navigate() can land on a non-object JSON value (e.g. a
     * "dependencies" entry that is a plain list of property names rather than a schema object).
     */
    private function deriveSchemaUri(mixed $json): ?string
    {
        return self::extractStringKeyword($json, '$schema') ?? $this->schemaUri;
    }

    /**
     * The $id declared by the given node, or null if the node doesn't declare one.
     */
    public static function extractId(mixed $json): ?string
    {
        return self::extractStringKeyword($json, '$id');
    }

    /**
     * Only a string value counts as the keyword. The node handed in is not necessarily a schema:
     * navigating lands on keyword maps such as "properties" or "definitions", whose keys are
     * user-chosen names, so a property named "$schema" or "$id" holds a property definition (an
     * array) under that key. Checking only for the key's presence would misread that definition
     * as the keyword, and tracking which keywords introduce a map instead would need a keyword
     * table kept in sync with every draft.
     */
    private static function extractStringKeyword(mixed $json, string $keyword): ?string
    {
        return is_array($json) && is_string($json[$keyword] ?? null) ? $json[$keyword] : null;
    }

    /**
     * The signature of all fields which change the generated class (see SCHEMA_SIGNATURE_RELEVANT_FIELDS). A reference
     * enters the signature by the location of the schema it points to, which $locateReference determines from the
     * reference and the base $id it is resolved against. Comparing the text of a reference was rejected: the same text
     * points to another schema in another file, so the identical nested objects of two files were mapped to one class,
     * which resolved every reference against the file of the first one.
     *
     * @param Closure(string, string): string $locateReference
     */
    public function getSignature(Closure $locateReference): string
    {
        return ArrayHash::hash(
            SchemaSignatureNormalizer::normalize(
                array_intersect_key($this->json, array_flip(self::SCHEMA_SIGNATURE_RELEVANT_FIELDS)),
                $locateReference,
                $this->baseId,
            ),
            [],
            false,
        );
    }

    /**
     * @throws SchemaException
     */
    public function withJson(array $json): JsonSchema
    {
        $jsonSchema = clone $this;
        $jsonSchema->json = $jsonSchema->normalizeKeywords($json);
        $jsonSchema->booleanValue = null;
        $jsonSchema->schemaUri = $jsonSchema->deriveSchemaUri($json);

        return $jsonSchema;
    }

    /**
     * Identifies the schema object: the file and the JSON pointer inside of the file
     */
    public function getLocation(): string
    {
        return $this->file . '#' . $this->pointer;
    }

    /**
     * Creates a clone of this JsonSchema with a different pointer, without navigating the JSON content.
     * Use when the target pointer path cannot be traversed via navigate() (e.g. the schema value is `true`).
     */
    public function withPointer(string $pointer): JsonSchema
    {
        $jsonSchema = clone $this;
        $jsonSchema->pointer = $pointer;

        return $jsonSchema;
    }

    /**
     * Creates a clone of the JsonSchema object with a subschema,
     * navigated to the provided $pointer from the current schema.
     *
     * A boolean-valued target yields a boolean schema, which can't be navigated into any further. A scalar or null
     * isn't a schema at all and is rejected. The subschema is no more asserted to be an object by the context than any
     * other value below this schema; a caller which navigates to a branch of a composition of an object passes the
     * assertion on explicitly.
     *
     * A string pointer is trimmed of its surrounding slashes, so the empty string and a lone slash both stay at this
     * schema. A list of reference tokens is walked as it is instead: an empty token selects the member with the empty
     * key (RFC 6901), so `['$defs', '']` leads to the schema below the empty key of `$defs`. A caller which holds the
     * tokens of a pointer (a `$ref` split at its slashes, the key of a member) must pass the list: joining the tokens
     * into a string would lose every empty token at the start or the end of the pointer.
     *
     * @param string | int | string[] $pointer a string pointer or a list of encoded reference tokens
     *
     * @throws SchemaException
     */
    public function navigate(string | int | array $pointer): JsonSchema
    {
        if (is_array($pointer)) {
            $pathSegments = $pointer;
        } else {
            $trimmed = trim((string) $pointer, '/');
            $pathSegments = $trimmed === '' ? [] : explode('/', $trimmed);
        }

        if ($pathSegments === []) {
            return $this;
        }

        $jsonSchema = clone $this;
        $jsonSchema->objectAssertedByContext = false;
        $jsonSchema->referenced = false;
        $jsonSchema->typeInherited = in_array(implode('/', $pathSegments), $this->branchesInheritingTheType, true);
        $jsonSchema->branchesInheritingTheType = [];

        foreach ($pathSegments as $pathSegment) {
            $jsonSchema->pointer .= "/$pathSegment";
            $decodedPathSegment = JsonSchemaUtil::decodePointer($pathSegment);

            if (!array_key_exists($decodedPathSegment, $jsonSchema->json)) {
                throw new SchemaException("Unresolved path segment $pathSegment in file $this->file", $jsonSchema);
            }

            $target = $jsonSchema->json[$decodedPathSegment];

            if (is_bool($target)) {
                $jsonSchema->json = [];
                $jsonSchema->booleanValue = $target;

                continue;
            }

            if (!is_array($target)) {
                throw new SchemaException(
                    sprintf(
                        "The value at '%s' in file %s is not a schema, got %s",
                        $jsonSchema->pointer,
                        $this->file,
                        gettype($target),
                    ),
                    $jsonSchema,
                );
            }

            $jsonSchema->json = $target;

            $declaredId = self::extractId($jsonSchema->json);

            if ($declaredId !== null) {
                $jsonSchema->baseId = self::normalizeId($declaredId);
            }
        }

        $jsonSchema->json = $jsonSchema->normalizeKeywords($jsonSchema->json);
        $jsonSchema->schemaUri = $jsonSchema->deriveSchemaUri($jsonSchema->json);

        return $jsonSchema;
    }

    public function getBaseId(): string
    {
        return $this->baseId;
    }

    public static function normalizeId(string $id): string
    {
        return str_starts_with($id, '#') ? $id : "#$id";
    }

    public function getFile(): string
    {
        return $this->file;
    }

    public function getRawSource(): ?string
    {
        return $this->rawSource;
    }

    public function getPointer(): string
    {
        return $this->pointer;
    }
}
