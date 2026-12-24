<?php

declare(strict_types=1);

namespace PHPModelGenerator\Draft\Producer;

use Exception;
use PHPModelGenerator\Attributes\JsonPointer;
use PHPModelGenerator\Draft\Modifier\ConstModifier;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\Attributes\PhpAttribute;
use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyProxy;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\AbstractComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\Factory\Any\EnumValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\AllOfValidatorFactory;
use PHPModelGenerator\PropertyProcessor\Decorator\SchemaNamespaceTransferDecorator;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;

/**
 * Resolves a $ref by looking it up in the definition dictionary and returning the referenced
 * property. The resolver only resolves: it holds no sibling policy (that is expressed per draft by
 * wrapping it in an {@see ExclusiveProducer} or not) and does not merge with other producers.
 */
class RefResolver implements PropertyProducerInterface
{
    /**
     * @throws SchemaException
     */
    public function produce(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        bool $required,
        bool $isArrayItem = false,
    ): PropertyInterface {
        $json = $propertySchema->getJson();

        if (isset($json['type']) && $json['type'] === 'base') {
            return $this->resolveBaseReference(
                $schemaProcessor,
                $schema,
                $propertyName,
                $propertySchema,
                $isArrayItem,
            );
        }

        return $this->resolveReference(
            $schemaProcessor,
            $schema,
            $propertyName,
            $propertySchema,
            $required,
            $isArrayItem,
        );
    }

    /**
     * Resolve a $ref reference by looking it up in the definition dictionary.
     *
     * @throws SchemaException
     */
    private function resolveReference(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        bool $required,
        bool $isArrayItem = false,
    ): PropertyInterface {
        $this->assertNoReferenceCycle($schemaProcessor, $schema, $propertyName, $propertySchema);

        $path       = [];
        $reference  = $propertySchema->getJson()['$ref'];
        $dictionary = $schema->getSchemaDictionary();

        try {
            $definition = $dictionary->getDefinition($reference, $schemaProcessor, $path, $propertySchema->getBaseId());

            if ($definition) {
                $definitionSchema = $definition->getSchema();

                if (
                    $schema->getClassPath() !== $definitionSchema->getClassPath() ||
                    $schema->getClassName() !== $definitionSchema->getClassName() ||
                    (
                        $schema->getClassName() === 'ExternalSchema' &&
                        $definitionSchema->getClassName() === 'ExternalSchema'
                    )
                ) {
                    $schema->addNamespaceTransferDecorator(
                        new SchemaNamespaceTransferDecorator($definitionSchema),
                    );

                    if ($definitionSchema->getClassName() !== 'ExternalSchema') {
                        $schema->addUsedClass(join('\\', array_filter([
                            $schemaProcessor->getGeneratorConfiguration()->getNamespacePrefix(),
                            $definitionSchema->getClassPath(),
                            $definitionSchema->getClassName(),
                        ])));
                    }
                }

                $property = $definition->resolveReference(
                    $propertyName,
                    $path,
                    $required,
                    $propertySchema->getJson()['_dependencies'] ?? null,
                    $isArrayItem,
                    $propertySchema->isObjectAssertedByContext(),
                );

                // Use the reference site's pointer (where $ref appears in the schema) rather
                // than the definition's pointer. This is always meaningful and consistent with
                // how inline properties work — both show WHERE IN THE SCHEMA the property is
                // defined, not where the resolved type lives.
                $property->overrideJsonPointer(new PhpAttribute(JsonPointer::class, [$propertySchema->getPointer()]));

                return $property;
            }
        } catch (Exception $exception) {
            throw $this->describeResolutionFailure($propertySchema, $exception);
        }

        throw new SchemaException("Unresolved Reference $reference in file {$propertySchema->getFile()}");
    }

    private function describeResolutionFailure(JsonSchema $propertySchema, Exception $exception): SchemaException
    {
        // A failure raised while eagerly generating the REFERENCED schema's own class already
        // names that schema and the real cause, so replacing it with "Unresolved Reference"
        // would blame the reference site for a fault in its target - the reference resolved
        // perfectly well. Only a genuine resolution failure (missing file, malformed JSON)
        // means the reference itself is broken, which is what the message below says.
        if ($exception instanceof SchemaException && $exception->isReferencedSchemaFailure()) {
            return $exception;
        }

        return new SchemaException(
            "Unresolved Reference {$propertySchema->getJson()['$ref']} in file {$propertySchema->getFile()}",
            null,
            0,
            $exception,
        );
    }

    /**
     * Reject a reference which leads to a cycle of references: a definition which is nothing but a (chain of)
     * reference(s) to itself never provides a property the reference could be resolved to. The check runs before the
     * definition is resolved, as the resolution never returns for such a definition. The lookup processes a referenced
     * file which isn't processed yet, so a failure of the lookup is reported like a failure of the resolution.
     *
     * @throws SchemaException
     */
    private function assertNoReferenceCycle(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
    ): void {
        try {
            $cycle = $schemaProcessor->getCompositionCycleDetector()
                ->findReferenceCycle($propertySchema, $schema->getSchemaDictionary());
        } catch (Exception $exception) {
            throw $this->describeResolutionFailure($propertySchema, $exception);
        }

        if ($cycle === []) {
            return;
        }

        throw new SchemaException(
            sprintf(
                "Reference of property '%s' in file %s leads to a schema which references itself without descending"
                    . ' into the value: %s',
                $propertyName,
                $propertySchema->getFile(),
                implode(' -> ', array_map(static fn(string $location): string => "'$location'", $cycle)),
            ),
            $propertySchema,
        );
    }

    /**
     * Resolve a $ref on a base-level schema: set up definitions, delegate to resolveReference,
     * then copy the referenced schema's properties to the parent schema.
     *
     * @throws SchemaException
     */
    private function resolveBaseReference(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        bool $isArrayItem = false,
    ): PropertyInterface {
        $reference = $propertySchema->getJson()['$ref'];

        // '' and '#' both resolve (RFC 3986 §5.2.2: empty path/fragment) to the enclosing
        // document's own root. On base level that means the schema would be merged with itself -
        // there is no fixed point to compute, so PropertyProxy::getNestedSchema() below would
        // recurse into resolving the same schema forever instead of converging. Reject it
        // explicitly rather than looping until the interpreter's guard aborts the process.
        if ($reference === '' || $reference === '#') {
            throw new SchemaException(
                sprintf(
                    "A referenced schema on base level must not reference itself for property '%s' in file %s",
                    $propertyName,
                    $propertySchema->getFile(),
                ),
            );
        }

        $schema->getSchemaDictionary()->setUpDefinitionDictionary($schemaProcessor, $schema);

        // The referenced schema becomes (the base of) the class of this schema, so it describes an object. The object
        // is always provided, so the reference is resolved as required: as an optional property the compositions of the
        // definition looked for a key named like the class to find out whether there is a value to validate, a `not`
        // never rejected anything.
        $property = $this->resolveReference(
            $schemaProcessor,
            $schema,
            $propertyName,
            $propertySchema->withObjectAssertedByContext(),
            true,
            $isArrayItem,
        );

        if (!$property->getNestedSchema()) {
            // A referenced schema that is an anyOf/oneOf composition (or a non-object-asserting
            // allOf) deliberately has NO single nested schema, per
            // PropertyInterface::getNestedSchema(): its object values are represented by
            // branch-owned classes reachable through $property's own composed validator instead.
            // Transfer that composition to $schema exactly as a composition sitting directly on
            // this class would be - do NOT special-case this to the allOf shape below; the
            // mechanism is identical regardless of which composition keyword produced the
            // validator. Without this, a base-level $ref to such a schema is refused outright even
            // though the same composition written inline generates fine.
            if ($this->hasComposedPropertyValidator($property)) {
                $schemaProcessor->transferComposedPropertiesToSchema($property, $schema);
                $this->applyValueKeywordsToTheClass($schemaProcessor, $schema, $propertyName, $propertySchema);

                return $property;
            }

            throw new SchemaException(
                sprintf(
                    'A referenced schema on base level must provide an object definition for property %s in file %s',
                    $propertyName,
                    $propertySchema->getFile(),
                )
            );
        }

        $schema->takeOver(
            $property->getNestedSchema(),
            fn() => $this->transferReferencedSchema($schemaProcessor, $schema, $property->getNestedSchema()),
        );

        $this->applyValueKeywordsToTheClass($schemaProcessor, $schema, $propertyName, $propertySchema);

        return $property;
    }

    /**
     * Copy the properties and the object-level constraints of the schema a reference at the root of a class leads to
     *
     * @throws SchemaException
     */
    private function transferReferencedSchema(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        Schema $referencedSchema,
    ): void {
        // A referenced schema that is itself a composition (e.g. an allOf of further $refs, as
        // built by the object-shape re-routing) enforces requiredness and cross-branch constraints
        // via its OWN base validator, not via validators attached to the individual transferred
        // properties - those are merged/redirected and carry no validation of their own. The same
        // holds for object-level keywords (additionalProperties, minProperties, propertyNames),
        // which live on the referenced schema's base validators rather than on any property.
        // Without transferring them here, a base-level $ref silently drops every constraint that
        // is not attached to an individual property.
        foreach ($referencedSchema->getBaseValidators() as $baseValidator) {
            $schema->addBaseValidator($baseValidator);
        }

        foreach ($referencedSchema->getProperties() as $refProperty) {
            // Use allOf semantics when a sibling has already registered this property name so
            // that type-intersection narrowing and default-conflict detection apply, and pass
            // the ref property's own JsonSchema as the constraint-reapplication source (see
            // PropertyMerger::merge()) so narrowing doesn't silently drop the ref's type-specific
            // constraints (minimum, maximum, …). For properties that only the ref defines, plain
            // registration (null compositionProcessor) is correct — they become root-registered
            // with no merge needed. The class gets copies: the compositions next to the reference change the
            // properties they name afterwards (type, required, attributes), the class of the definition must not
            // change with them.
            $existingProperty     = $schema->getProperty($refProperty->getName());
            $compositionProcessor = $existingProperty !== null
                ? AllOfValidatorFactory::class
                : null;
            $schema->addProperty(
                PropertyProxy::copy($refProperty),
                $compositionProcessor,
                $refProperty->getJsonSchema(),
                $schemaProcessor,
            );
        }

        $schema->adoptEvaluatedPropertiesOfReferencedSchema($referencedSchema);
    }

    /**
     * The enum and the const of the definition a reference at the root of a class leads to (an object schema or a
     * composition) constrain the object of the class, exactly as written inline at the root: EnumValidatorFactory and
     * ConstModifier build them as validators of the object for the property of a class root. The property built for
     * the definition carries them as validators of a property, which the transfer of the properties, the object
     * keywords or the composition doesn't take over. Transferring those validators was rejected: they compare the
     * value of a property instead of the data of the object and wouldn't validate an update of the object. The
     * keywords of other types (minLength, ...) never apply to the object of a class.
     *
     * The keywords are read from every definition of a chain of references. Reading them from the JSON of the property
     * built for the definition was rejected: from Draft 2019-09 on the property of a definition which is a reference
     * next to other keywords is built from the keywords next to its reference, the enum and the const of the
     * definition it references were dropped. Draft 07 ignores the keywords next to a reference.
     *
     * @throws SchemaException
     */
    private function applyValueKeywordsToTheClass(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $referenceSchema,
    ): void {
        $configuration = $schemaProcessor->getGeneratorConfiguration();
        $referencedSchemas = $schema->getSchemaDictionary()->getReferencedSchemas($referenceSchema, $schemaProcessor);

        foreach ($referencedSchemas as $referencedSchema) {
            $builtDraft = $configuration->getBuiltDraft($referencedSchema);

            if (
                isset($referencedSchema->getJson()['$ref'])
                && $builtDraft->getProducerForKeyword('$ref') instanceof ExclusiveProducer
            ) {
                continue;
            }

            $rootProperty = new BaseProperty($propertyName, new PropertyType('object'), $referencedSchema);

            foreach ($builtDraft->getTypes()['any']->getModifiers() as $modifier) {
                if ($modifier instanceof EnumValidatorFactory || $modifier instanceof ConstModifier) {
                    $modifier->modify($schemaProcessor, $schema, $rootProperty, $referencedSchema);
                }
            }
        }
    }

    /**
     * Returns true when $property carries a composition validator (allOf/anyOf/oneOf/if-then-else)
     * among its own validators - the shape a base-level $ref to a disjunctive composition takes
     * (see PropertyInterface::getNestedSchema()).
     */
    private function hasComposedPropertyValidator(PropertyInterface $property): bool
    {
        foreach ($property->getValidators() as $validator) {
            if (is_a($validator->getValidator(), AbstractComposedPropertyValidator::class)) {
                return true;
            }
        }

        return false;
    }
}
