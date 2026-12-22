<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Composition\Type;

use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\TypeIntersection;

/**
 * Passes the `type` a schema declares down into the branches of its composition (`$key`: allOf, anyOf, oneOf, not or
 * if) which declare no type themselves: the branches validate the very value of the schema.
 *
 * A schema without a type whose context asserts an object (e.g. the definition referenced by the class of a model, or
 * next to `"type": "object"`) passes the object type down like a declared one. The branches then get classes of their
 * own, and a branch which is a composition itself (a reference to a composition definition or an inline allOf) reports
 * the properties its successful nested branches evaluate to an unevaluatedProperties of the model. Left untyped, the
 * branch was validated inline and credited only the properties it declares itself, so the properties evaluated behind
 * two chained references were rejected as unevaluated. Recording the nested compositions of an untyped branch at
 * runtime (as unevaluatedItems does with its slot keys) was rejected: it duplicates the evaluation tracking which the
 * branch classes already provide. Crediting the properties every nested branch declares was rejected as well: it
 * credits the properties of the failed branches of an anyOf or oneOf.
 */
class BranchTypeInheritance
{
    public function __construct(
        private readonly SchemaProcessor $schemaProcessor,
        private readonly Schema $schema,
        private readonly string $key,
    ) {}

    /**
     * Inherit a parent-level type into composition branches that declare no type.
     *
     * @return array{0: JsonSchema, 1: array<int, true>} The (possibly type-injected) schema, and
     *         the zero-based indices of branches whose 'type' this call injected rather than
     *         found already declared - consumed by the vacuous-branch check of
     *         AbstractCompositionValidatorFactory::getCompositionProperties(). Populated for 'not' too
     *         (index 0, once the caller wraps its single schema into an array). Always empty for 'if',
     *         which never reaches
     *         AbstractCompositionValidatorFactory::getCompositionProperties().
     */
    public function inherit(JsonSchema $propertySchema): array
    {
        $injectedTypeBranchIndices = [];

        $json = $propertySchema->getJson();
        $inheritedType = $json['type'] ?? ($propertySchema->isObjectAssertedByContext() ? 'object' : null);

        if ($inheritedType === null) {
            return [$propertySchema, $injectedTypeBranchIndices];
        }

        switch ($this->key) {
            case 'not':
                if (
                    !isset($json[$this->key]['type'])
                    && $this->canInheritPropertyType($propertySchema, $this->key, $inheritedType)
                ) {
                    $json[$this->key]['type'] = $inheritedType;
                    $injectedTypeBranchIndices[0] = true;
                }
                break;
            case 'if':
                return [
                    $this->inheritIfPropertyType($propertySchema->withJson($json), $inheritedType),
                    $injectedTypeBranchIndices,
                ];
            default:
                foreach ($json[$this->key] as $index => &$composedElement) {
                    if (
                        !is_bool($composedElement)
                        && !isset($composedElement['type'])
                        && $this->canInheritPropertyType($propertySchema, "$this->key/$index", $inheritedType)
                    ) {
                        $composedElement['type'] = $inheritedType;
                        $injectedTypeBranchIndices[$index] = true;
                    }
                }
        }

        return [
            $propertySchema->withJson($json)->withBranchesInheritingTheType(
                array_map(fn(int $index): string => "$this->key/$index", array_keys($injectedTypeBranchIndices)),
            ),
            $injectedTypeBranchIndices,
        ];
    }

    /**
     * Inherit the parent type into all branches of an if/then/else composition.
     */
    private function inheritIfPropertyType(JsonSchema $propertySchema, mixed $inheritedType): JsonSchema
    {
        $json = $propertySchema->getJson();
        $branchesInheritingTheType = [];

        foreach (['if', 'then', 'else'] as $keyword) {
            if (!isset($json[$keyword]) || is_bool($json[$keyword])) {
                continue;
            }

            if (
                !isset($json[$keyword]['type'])
                && $this->canInheritPropertyType($propertySchema, $keyword, $inheritedType)
            ) {
                $json[$keyword]['type'] = $inheritedType;
                $branchesInheritingTheType[] = $keyword;
            }
        }

        return $propertySchema->withJson($json)->withBranchesInheritingTheType($branchesInheritingTheType);
    }

    /**
     * Whether the type of $propertySchema ($inheritedType) may be passed down into the untyped branch at
     * $branchPointer. It may not for a `$ref` branch whose referenced definition declares a type
     * disjoint from the declared one: in the drafts which apply the siblings of a `$ref` the
     * passed down type would be merged with the referenced type and fail the generation with a
     * conflict between the reference and a sibling `type` the author never wrote. Left as
     * authored, the branch is dead and reported by BranchTypeConflictChecker like an
     * inline branch with a disjoint type (a warning for anyOf / oneOf, a conflict for allOf).
     *
     * Not passing the declared type into any `$ref` branch was rejected: a reference to an untyped
     * definition with type-specific keywords (e.g. `maxLength`) relies on the inherited type for
     * them to apply. A reference to a reference is followed down to the first definition which
     * declares a type, as the merge of the siblings conflicts with that type just the same. Every
     * reference of the chain is resolved against the base (the nearest enclosing $id) of the schema
     * it is written in. Resolving every reference against the base of the branch was rejected: a
     * relative reference below a definition with its own $id then named another file, so the chain
     * ended in the wrong type. The chain is followed within the document of the branch only: the
     * references written in another document would have to be resolved by the dictionary of that
     * document, so the chain ends after a reference into another document. Such a chain, a
     * reference which cannot be resolved yet (peekReferenceSchema() returns null) and a cyclic
     * chain keep the inherited type, as before.
     */
    private function canInheritPropertyType(
        JsonSchema $propertySchema,
        string $branchPointer,
        mixed $inheritedType,
    ): bool {
        $branchSchema = $propertySchema->navigate($branchPointer);
        $targetSchema = $branchSchema;
        $target = $branchSchema->getJson();
        $visitedReferences = [];

        while (!isset($target['type']) && is_string($target['$ref'] ?? null)) {
            // A reference is identified by the base it is resolved against: the same relative
            // reference below two different $id names two different schemas.
            $referenceKey = $targetSchema->getBaseId() . ' ' . $target['$ref'];

            if (
                $targetSchema->getFile() !== $branchSchema->getFile()
                || isset($visitedReferences[$referenceKey])
            ) {
                return true;
            }

            $visitedReferences[$referenceKey] = true;
            $targetSchema = $this->schema->getSchemaDictionary()->peekReferenceSchema(
                $target['$ref'],
                $this->schemaProcessor,
                $targetSchema->getBaseId(),
            );

            if ($targetSchema === null || $targetSchema->isBooleanSchema()) {
                return true;
            }

            $target = $targetSchema->getJson();
        }

        if ($visitedReferences === [] || !isset($target['type'])) {
            return true;
        }

        return TypeIntersection::compute(
            DeclaredTypeNames::normalize($target['type']),
            DeclaredTypeNames::normalize($inheritedType),
        ) !== [];
    }
}
