<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor;

use Closure;
use LogicException;
use PHPModelGenerator\Attributes\Deprecated;
use PHPModelGenerator\Attributes\JsonPointer;
use PHPModelGenerator\Attributes\JsonSchema as JsonSchemaAttribute;
use PHPModelGenerator\Attributes\ReadOnlyProperty;
use PHPModelGenerator\Attributes\Required;
use PHPModelGenerator\Attributes\SchemaName;
use PHPModelGenerator\Attributes\WriteOnlyProperty;
use PHPModelGenerator\Draft\Draft;
use PHPModelGenerator\Draft\Modifier\ModifierInterface;
use PHPModelGenerator\Draft\Modifier\ObjectType\ObjectModifier;
use PHPModelGenerator\Draft\Modifier\TypeCheckModifier;
use PHPModelGenerator\Draft\Producer\ExclusiveProducer;
use PHPModelGenerator\Draft\Producer\PropertyProducerInterface;
use PHPModelGenerator\Exception\Generic\DeniedPropertyException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\Attributes\PhpAttribute;
use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyProxy;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Model\Validator\AbstractComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\AbstractPropertyValidator;
use PHPModelGenerator\Model\Validator\ConstValidator;
use PHPModelGenerator\Model\Validator\EnumValidator;
use PHPModelGenerator\Model\Validator\Factory\AbstractValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\AbstractCompositionValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\AllOfValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\DeclaredTypeNames;
use PHPModelGenerator\Model\Validator\InstanceOfValidator;
use PHPModelGenerator\Model\Validator\MultiTypeCheckValidator;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\Model\Validator\TypeCheckInterface;
use PHPModelGenerator\Model\Validator\TypeCheckValidator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\ObjectInstantiationDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\PropertyDecoratorInterface;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\PropertyTransferDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\SchemaNamespaceTransferDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\TypeHintDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\UnionMemberTypeHintDecorator;
use PHPModelGenerator\PropertyProcessor\ObjectShape\ObjectShape;
use PHPModelGenerator\PropertyProcessor\ObjectShape\ObjectShapeResolver;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\CompositionBranchPosition;
use PHPModelGenerator\Utils\PropertyMerger;
use PHPModelGenerator\Utils\TypeConverter;
use PHPModelGenerator\Utils\TypeIntersection;
use PHPModelGenerator\Utils\TypeNameFormatter;

class PropertyFactory
{
    /**
     * The keywords of a schema which target the property that holds the value of the schema, not the class which is
     * generated for an object schema. The class of a nested object is shared by every schema with the same structure,
     * so these keywords must not become part of it.
     */
    public const array OUTER_PROPERTY_KEYWORDS = ['filter', 'enum', 'default', 'const'];

    /**
     * Create a property, applying all applicable Draft modifiers.
     *
     * @throws SchemaException
     */
    public function create(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        bool $required = false,
        bool $isArrayItem = false,
    ): PropertyInterface {
        if ($propertySchema->isBooleanSchema()) {
            return $this->createBooleanSchemaProperty(
                $schemaProcessor,
                $schema,
                $propertyName,
                $propertySchema,
                $required,
                $isArrayItem,
            );
        }

        $json      = $propertySchema->getJson();
        $producers = $schemaProcessor->getGeneratorConfiguration()
            ->getBuiltDraft($propertySchema)
            ->getProducersForSchema($json);

        if ($producers) {
            return $this->produceProperty(
                $schemaProcessor,
                $schema,
                $propertyName,
                $propertySchema,
                $required,
                $producers,
                $isArrayItem,
            );
        }

        $resolvedType = $json['type'] ?? 'any';

        if (is_array($resolvedType)) {
            return $this->createMultiTypeProperty(
                $schemaProcessor,
                $schema,
                $propertyName,
                $propertySchema,
                $resolvedType,
                $required,
                $isArrayItem,
            );
        }

        // Both re-routing checks below only apply to an untyped, non-filter schema, and both need
        // an ObjectShapeResolver to decide whether they apply. Testing the shared precondition
        // once here - rather than repeating it in each reroute - lets the resolver be built
        // lazily, at most once, only for the reroute (if either) whose own cheap keyword check
        // passes, instead of unconditionally on every property.
        if (!isset($json['type']) && !isset($json['filter'])) {
            $objectShapeResolver = null;
            $getObjectShapeResolver = function () use (
                &$objectShapeResolver,
                $schemaProcessor,
                $schema,
                $propertySchema,
            ): ObjectShapeResolver {
                return $objectShapeResolver ??= ObjectShapeResolver::forDictionary(
                    $schemaProcessor,
                    $schema->getSchemaDictionary(),
                    $schemaProcessor->getGeneratorConfiguration()->getBuiltDraft($propertySchema),
                );
            };

            $reroutedProperty = $this->rerouteAllOfObjectShape(
                $schemaProcessor,
                $schema,
                $propertyName,
                $propertySchema,
                $json,
                $required,
                $isArrayItem,
                $getObjectShapeResolver,
            ) ?? $this->rerouteBareObjectValidator(
                $schemaProcessor,
                $schema,
                $propertyName,
                $propertySchema,
                $json,
                $required,
                $isArrayItem,
                $getObjectShapeResolver,
            );

            if ($reroutedProperty !== null) {
                return $reroutedProperty;
            }
        }

        $this->checkType($resolvedType, $schema);

        return match ($resolvedType) {
            'object' => $this->createObjectProperty(
                $schemaProcessor,
                $schema,
                $propertyName,
                $propertySchema,
                $required,
                $isArrayItem,
            ),
            'base'   => $this->createRootProperty($schemaProcessor, $schema, $propertyName, $propertySchema),
            'any'    => $this->createUntypedProperty(
                $schemaProcessor,
                $schema,
                $propertyName,
                $propertySchema,
                $required,
                $isArrayItem,
            ),
            default  => $this->createTypedProperty(
                $schemaProcessor,
                $schema,
                $propertyName,
                $propertySchema,
                $resolvedType,
                $required,
                $isArrayItem,
            ),
        };
    }

    /**
     * Create the property of a boolean schema, which arrives here from a `$ref` to a boolean-valued definition (the
     * keyword which holds an inline boolean interprets it itself, before a property is requested for it).
     *
     * `true` is the empty schema. `false` is the empty schema plus a validator which rejects every value. Like the type
     * check, the validator spares the null which implicit null treats as an absent value: the validators of an optional
     * property run for it as well, and an absent property must not be rejected. The DeniedPropertyException is the one
     * the inline `false` of a composition branch and of a `properties` entry throws as well.
     *
     * Building `false` as the schema {"not": true} was rejected: the not composition guards its check with the presence
     * of the property in the model data, which is wrong for a property that is shared by every site referencing the
     * definition. As the branch of a composition of the schema root that check looks for a key named like the class and
     * the branch would never reject.
     *
     * @throws SchemaException
     */
    private function createBooleanSchemaProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        bool $required,
        bool $isArrayItem,
    ): PropertyInterface {
        $property = $this->create(
            $schemaProcessor,
            $schema,
            $propertyName,
            $propertySchema->withJson([]),
            $required,
            $isArrayItem,
        );

        if (!$propertySchema->getBooleanValue()) {
            $allowImplicitNull = $schemaProcessor->getGeneratorConfiguration()->isImplicitNullAllowed()
                && !$property->isRequired();

            $property->addValidator(
                (new PropertyValidator(
                    $property,
                    $allowImplicitNull ? '$value !== null' : 'true',
                    DeniedPropertyException::class,
                ))->withJsonPointer($propertySchema->getPointer()),
            );
        }

        return $property;
    }

    /**
     * Re-route a composition-only schema that the composition itself guarantees to be an
     * object (e.g. an allOf of object branches, possibly multiple $ref levels deep)
     * through the object path, so it becomes a genuine nested class with instantiation and
     * instanceof validation instead of a bare composed validator. Gated on allOf as the
     * outer keyword: anyOf/oneOf deliberately keep their per-matched-branch runtime value
     * identity and are fixed instead at the branch level (a branch that is itself an
     * object-asserting composition re-routes here when it is created). Injecting an
     * explicit type: object makes the implied object-ness explicit so the existing object
     * path (which processSchema forces to a type: base nested class handling the
     * composition internally) applies unchanged.
     *
     * Returns null (declining to reroute) when the guard does not apply, in which case
     * create() falls through to its other reroute / the regular type dispatch.
     *
     * @throws SchemaException
     */
    private function rerouteAllOfObjectShape(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        array $json,
        bool $required,
        bool $isArrayItem,
        callable $getObjectShapeResolver,
    ): ?PropertyInterface {
        if (!isset($json['allOf']) || $getObjectShapeResolver()->resolve($json) !== ObjectShape::ObjectAsserting) {
            return null;
        }

        $objectJson = $json;
        $objectJson['type'] = 'object';

        $property = $this->createObjectProperty(
            $schemaProcessor,
            $schema,
            $propertyName,
            $propertySchema->withJson($objectJson),
            $required,
            $isArrayItem,
        );

        // The schema contains no `type`, the type checks are located at the `type` which asserts the object instead
        $assertionPointer = $getObjectShapeResolver()->locateObjectAssertion($propertySchema);

        if ($assertionPointer !== null) {
            $this->locateTypeChecksAt($property, $assertionPointer);
        }

        return $property;
    }

    /**
     * A bare object-validator schema (object-constraining keywords, no type and no
     * composition) is object-describing: it constrains object values but is vacuously
     * satisfied by non-objects per strict spec. Give it a guarded representation class -
     * instantiated for object values, with non-objects passing through unchanged - so its
     * constraints actually run (they are registered on the object Type and would otherwise
     * never execute on an untyped property). No asserting object type check is added,
     * preserving the strict-spec pass-through of non-object values (this is why it is NOT
     * the ObjectAsserting path handled by rerouteAllOfObjectShape()).
     *
     * Declines to reroute when the schema also carries a keyword that constrains some
     * concrete non-object type (e.g. minLength on a string): forcing type: object here would
     * hand the whole schema to createObjectProperty(), whose nested class only wires up
     * object-type modifiers - a sibling minLength would be silently dropped instead of
     * self-gating on string values the way createUntypedProperty()'s scalar applicators do.
     * Falling through lets create() route it through createUntypedProperty() instead, which
     * wires the identical object-describing self-gating via hasObjectApplicator() /
     * wireUntypedObjectClass() while also applying every other type's self-gating applicators.
     *
     * Returns null (declining to reroute) when the guard does not apply, in which case
     * create() falls through to the regular type dispatch.
     *
     * @throws SchemaException
     */
    private function rerouteBareObjectValidator(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        array $json,
        bool $required,
        bool $isArrayItem,
        callable $getObjectShapeResolver,
    ): ?PropertyInterface {
        if (
            array_intersect(array_keys($json), ['allOf', 'anyOf', 'oneOf', 'if', 'not', '$ref'])
            || $getObjectShapeResolver()->resolve($json) !== ObjectShape::ObjectDescribing
            || $this->hasNonObjectTypeApplicator(
                $schemaProcessor->getGeneratorConfiguration()->getBuiltDraft($propertySchema),
                $json,
            )
        ) {
            return null;
        }

        $this->warnAboutObjectKeywordsWithoutType($schemaProcessor, $propertyName, $propertySchema);

        $objectJson = $json;
        $objectJson['type'] = 'object';

        return $this->createObjectProperty(
            $schemaProcessor,
            $schema,
            $propertyName,
            $propertySchema->withJson($objectJson),
            $required,
            $isArrayItem,
            guarded: true,
        );
    }

    /**
     * Object keywords without a type describe the object values of the property and let every other value pass, which
     * may not be what the author meant. Nothing is implied where an enclosing schema asserts the object, see
     * JsonSchema::isObjectAssertedByContext(): the schema is represented the same way, but there is no non-object value
     * which could pass unnoticed.
     */
    private function warnAboutObjectKeywordsWithoutType(
        SchemaProcessor $schemaProcessor,
        string $propertyName,
        JsonSchema $propertySchema,
    ): void {
        if ($propertySchema->isObjectAssertedByContext()) {
            return;
        }

        $schemaProcessor->getGeneratorConfiguration()->getLogger()->warning(
            "Property '{property}' at '{pointer}' in file {file} carries object-constraining keywords"
                . " (eg. 'properties', 'required') without a 'type' declaration and does not constrain"
                . ' non-object values',
            [
                'property' => $propertyName,
                'pointer' => $propertySchema->getPointer(),
                'file' => $propertySchema->getFile(),
            ],
        );
    }

    /**
     * Resolve every producer keyword present on the schema (today only $ref) and combine their
     * output.
     *
     * An exclusive producer (Draft-07's $ref) suppresses every other keyword on this schema node
     * -- both sibling modifiers and any other present producer -- so only its own output is used
     * and no other producer is even invoked.
     *
     * Otherwise, producers are independent: each resolves on its own with no incoming
     * property. Today only one producer is ever registered per keyword, so $produced always has
     * exactly one element and no combination is needed; a second co-occurring producer (e.g. a
     * future $dynamicRef) will need to merge its output here via the allOf path.
     *
     * Sibling keywords are not applied here: the produced property may be shared across multiple
     * reference sites (SchemaDefinition caches by path/required/dependencies and hands out a
     * PropertyProxy onto the same underlying property for every site after the first), so adding
     * site-specific sibling validators directly to it would leak them into unrelated sites. Safe
     * sibling application needs a non-mutating merge and is wired in alongside that merge.
     *
     * @param array<string, PropertyProducerInterface> $producers Keyed by keyword
     *
     * @throws SchemaException
     */
    private function produceProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        bool $required,
        array $producers,
        bool $isArrayItem = false,
    ): PropertyInterface {
        $exclusiveKeywords = array_keys(array_filter(
            $producers,
            static fn(PropertyProducerInterface $producer): bool => $producer instanceof ExclusiveProducer,
        ));

        if (count($exclusiveKeywords) > 1) {
            throw new SchemaException(
                sprintf(
                    "Mutually exclusive keywords '%s' cannot be combined on property '%s' in file %s",
                    implode("', '", $exclusiveKeywords),
                    $propertyName,
                    $propertySchema->getFile(),
                ),
            );
        }

        if ($exclusiveKeywords) {
            $exclusiveProducer = $producers[$exclusiveKeywords[0]];

            return $exclusiveProducer->produce(
                $schemaProcessor,
                $schema,
                $propertyName,
                $propertySchema,
                $required,
                $isArrayItem,
            );
        }

        // For non-exclusive producers, strip producer keywords so only sibling keywords remain.
        $json        = $propertySchema->getJson();
        $siblingJson = array_diff_key($json, $producers);
        $baseProperty = null;

        if (isset($json['type']) && $json['type'] === 'base') {
            // Base level: process sibling content first so that sibling properties are
            // root-registered before the producer contributes its properties. Producer
            // properties that collide with already-registered sibling names are then merged
            // with allOf semantics (type intersection, default-conflict detection) by the
            // producer. The compositions of the siblings contribute their properties last, see
            // createBaseProperty(). The base-level marker 'type':'base' counts as one entry, so we
            // only create a base property when additional sibling keywords are present (count > 1).
            if (count($siblingJson) > 1) {
                $baseProperty = $this->createBaseProperty(
                    $schemaProcessor,
                    $schema,
                    $propertyName,
                    $propertySchema->withJson($siblingJson),
                );
            }
        } elseif (!empty($siblingJson)) {
            // Property level: there are sibling keywords alongside the producer (e.g. $ref).
            // Draft 2019-09+ applies all siblings simultaneously with the $ref; earlier drafts
            // suppress them via ExclusiveProducer, so this branch is only reached for 2019-09+.
            return $this->mergeProducedPropertyWithSiblings(
                $schemaProcessor,
                $schema,
                $propertyName,
                $propertySchema,
                $required,
                $producers,
                $siblingJson,
                $isArrayItem,
            );
        }

        $produced = array_map(
            static fn(PropertyProducerInterface $producer): PropertyInterface => $producer->produce(
                $schemaProcessor,
                $schema,
                $propertyName,
                $propertySchema,
                $required,
                $isArrayItem,
            ),
            $producers,
        );

        if ($baseProperty !== null) {
            $schema->afterTakeOver(
                static fn() => $schemaProcessor->transferComposedPropertiesToSchema($baseProperty, $schema),
            );
        }

        return array_values($produced)[0];
    }

    /**
     * Produce the property from the producer keyword ($ref), then merge it with any sibling
     * keywords present on the same schema node.
     *
     * Builds an untyped placeholder property to return immediately (required for recursive
     * $ref support, where the backing property is not yet available when produce() returns).
     * The actual type and validators are wired in the onResolve callback once the ref
     * property has resolved.
     *
     * Three distinct merge paths, chosen before produce() is called:
     *
     * 1. Object×object (structural sibling keywords + ref→object): a merged Schema is
     *    pre-created and sibling properties are processed into it synchronously; once the
     *    ref resolves, ref properties are transferred into the merged Schema with allOf
     *    semantics (type intersection, default-conflict detection) for name collisions.
     *
     * 2. Object with non-structural siblings (ref→object + default/enum/const/…): the ref's
     *    nested Schema is wired directly; non-structural siblings are applied as any-type
     *    modifiers on the outer property.
     *
     *    Both object paths transfer the enum and the const validators of the ref's outer property
     *    to the outer property.
     *
     * 3. Scalar/array merge (ref→non-object): a fresh property is built from the sibling
     *    schema and the ref's type and validators are merged into it non-mutably.
     *
     * A ref to a definition without a type takes neither path 1 nor a type intersection: the
     * siblings apply like the keywords of a property without the reference, the pre-created
     * merged Schema holds structural siblings (see applyObjectSiblingsNextToAnUntypedReference()
     * and applySiblingKeywordsNextToAnUntypedReference()). The composition of such a definition
     * next to the object type belongs to the class of the property, which references the
     * definition itself (see applyObjectTypeNextToAReferenceToAComposition()). Structural siblings
     * next to a ref to a definition of another type are rejected.
     *
     * @param array<string, PropertyProducerInterface> $producers
     *
     * @throws SchemaException
     */
    private function mergeProducedPropertyWithSiblings(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        bool $required,
        array $producers,
        array $siblingJson,
        bool $isArrayItem = false,
    ): PropertyInterface {
        $siblingSchema = $propertySchema->withJson($siblingJson);
        $targetProperty = $this->buildProperty(
            $schemaProcessor,
            $propertyName,
            null,
            $siblingSchema,
            $required,
            $isArrayItem,
        );

        // Detect object structural siblings before producing the ref so the merged Schema can
        // be created synchronously (avoiding processSchema() inside an onResolve callback).
        // The structural keyword list is derived from the draft's own 'object' validator
        // registrations rather than hardcoded, so it stays in sync as drafts add keywords.
        $objectStructuralKeywords = $schemaProcessor->getGeneratorConfiguration()
            ->getBuiltDraft($propertySchema)
            ->getKeywordsForType('object');

        $hasObjectStructuralSiblings = !empty(array_intersect(array_keys($siblingJson), $objectStructuralKeywords));

        // Pre-create the merged Schema when siblings contain structural object keywords.
        // Sibling content is processed into the Schema now; ref properties are added later
        // inside onResolve via allOf semantics.
        $mergedSchema = $hasObjectStructuralSiblings
            ? $schemaProcessor->createObjectRefSiblingMergedSchema(
                $schema,
                $propertyName,
                $propertySchema,
                $siblingJson,
            )
            : null;

        // The siblings apply to the value of the reference here, so a sibling which declares the object type asserts an
        // object for the definition behind the reference as well. Draft 07 ignores the siblings and never gets here.
        $refProperty = array_values($producers)[0]->produce(
            $schemaProcessor,
            $schema,
            $propertyName,
            $siblingSchema->assertsObject() ? $propertySchema->withObjectAssertedByContext() : $propertySchema,
            $required,
            $isArrayItem,
        );

        $refProperty->onResolve(function () use (
            $targetProperty,
            $refProperty,
            $siblingSchema,
            $propertySchema,
            $schemaProcessor,
            $schema,
            $propertyName,
            $mergedSchema,
        ): void {
            $typesOfTypeList = $this->intersectTypeLists($refProperty, $siblingSchema, $propertyName);

            // A definition with a type list containing object holds its class in the object variant, which is the only
            // variant left if the siblings allow no other type of the list.
            $objectProperty = $typesOfTypeList === ['object']
                ? $this->getObjectVariant($refProperty) ?? $refProperty
                : $refProperty;

            if ($objectProperty->getNestedSchema() !== null) {
                // A definition without a type describes its object values only: a type next to the reference which
                // excludes objects leaves nothing for its class, the keywords apply like the ones next to a reference
                // to a definition without object keywords. Wiring the class was rejected: an object value was
                // instantiated before the type check rejected it, which reported the violations of the class instead
                // of the type.
                if (
                    $objectProperty === $refProperty
                    && !$this->assertsType($refProperty)
                    && self::excludesObjects($siblingSchema)
                ) {
                    $this->applySiblingKeywordsNextToAnUntypedReference(
                        $targetProperty,
                        $siblingSchema,
                        $propertySchema->getJson()['$ref'] ?? null,
                        $schemaProcessor,
                        $schema,
                        $propertyName,
                    );
                    $this->applyUntypedReference($targetProperty, $refProperty, $schemaProcessor);

                    return;
                }

                // A definition of the object type next to a type which excludes objects accepts no value, like a
                // definition of another scalar type (see applyScalarSiblingMerge()). The object type of the definition
                // replaces the type next to the reference below, which accepted every object. A type list next to the
                // reference is intersected with the type of the definition already (see intersectTypeLists()).
                if ($objectProperty === $refProperty && $this->assertsType($refProperty)) {
                    $this->assertSiblingTypeCompatibleWithRef(['object'], $siblingSchema, $propertyName);
                }

                // A composition next to the reference validates the data of the object, which only a class sees: the
                // property holds the model. The class of the definition is shared by every reference to it, so the
                // siblings get a class of their own like object keywords next to the reference (path 1). Creating it
                // before the reference resolves was rejected: next to a reference to a definition of another type
                // the composition doesn't describe an object (`{"$ref": <string>, "not": {"maxLength": 2}}`), its
                // branches would contradict the object type of the class.
                if (
                    $mergedSchema === null
                    && $this->hasComposition(
                        $schemaProcessor->getGeneratorConfiguration()->getBuiltDraft($siblingSchema),
                        $siblingSchema->getJson(),
                    )
                ) {
                    $mergedSchema = $schemaProcessor->createObjectRefSiblingMergedSchema(
                        $schema,
                        $propertyName,
                        $propertySchema,
                        $siblingSchema->getJson(),
                    );
                }

                if ($mergedSchema !== null) {
                    // Object×object merge path (path 1)
                    $schemaProcessor->completeObjectRefSiblingMergedSchema(
                        $mergedSchema,
                        fn() => $mergedSchema->takeOver(
                            $objectProperty->getNestedSchema(),
                            fn() => $this->transferReferencedObjectToMergedSchema(
                                $objectProperty->getNestedSchema(),
                                $mergedSchema,
                                $schemaProcessor,
                            ),
                        ),
                    );

                    $targetProperty->setNestedSchema($mergedSchema);
                } else {
                    // Object with non-structural siblings (path 2): wire ref's nested Schema
                    // directly; non-structural siblings are applied as any-type modifiers.
                    $targetProperty->setNestedSchema($objectProperty->getNestedSchema());
                }

                // A definition without a type which only describes its object values (the object variant of a type
                // list asserts the object, see intersectTypeLists())
                if (
                    $objectProperty === $refProperty
                    && !$this->assertsType($refProperty)
                    && !$siblingSchema->assertsObject()
                ) {
                    $this->applySiblingsNextToAReferenceToAnObjectDescribingDefinition(
                        $targetProperty,
                        $refProperty,
                        $siblingSchema,
                        $propertySchema->getJson()['$ref'] ?? null,
                        $schemaProcessor,
                        $schema,
                    );

                    return;
                }

                $this->wireObjectProperty($schemaProcessor, $schema, $targetProperty, $siblingSchema);

                // The property holds the model of the class, like a property of the object type: the class validates
                // the compositions next to the reference, the composition factories leave them out on the property.
                $this->applyModifiers(
                    $schemaProcessor,
                    $schema,
                    $targetProperty,
                    $siblingSchema->withJson(['type' => 'object'] + $siblingSchema->getJson()),
                    anyOnly: true,
                );

                // The enum and the const of the definition target the property which holds the object, not the
                // class of the definition (see OUTER_PROPERTY_KEYWORDS): taking over the class dropped them. Only
                // their validators are transferred, the class validates every other keyword of the definition.
                // Applying the keywords of the JSON of the definition once more was rejected: the definition may be
                // a reference next to other keywords itself, whose property holds the validators of the whole chain,
                // while its JSON holds the keywords next to the reference only.
                $this->transferProducedValidators(
                    $targetProperty,
                    $refProperty,
                    skipTypeCheck: true,
                    isTransferred: self::isValueKeywordValidator(...),
                );

                return;
            }

            if ($this->excludesTypeOfSiblings($refProperty, $siblingSchema, $propertyName)) {
                $this->applyReferenceExcludingTheTypeOfTheSiblings($targetProperty, $refProperty, $siblingSchema);

                return;
            }

            if (
                !$this->assertsType($refProperty)
                && ($siblingSchema->getJson()['type'] ?? null) === 'object'
                && $this->hasCompositionValidator($refProperty)
            ) {
                $this->applyObjectTypeNextToAReferenceToAComposition(
                    $targetProperty,
                    $refProperty,
                    $propertySchema,
                    $schemaProcessor,
                    $schema,
                    $propertyName,
                );

                return;
            }

            if ($mergedSchema !== null && !$this->assertsType($refProperty)) {
                $this->applyObjectSiblingsNextToAnUntypedReference(
                    $targetProperty,
                    $refProperty,
                    $siblingSchema,
                    $mergedSchema,
                    $propertySchema->getJson()['$ref'] ?? null,
                    $schemaProcessor,
                    $schema,
                    $propertyName,
                );

                return;
            }

            if ($mergedSchema !== null) {
                // Structural object siblings were detected but the $ref resolved to a
                // non-object type — these are contradictory constraints.
                throw new SchemaException(sprintf(
                    "Property '%s' in file %s: sibling structural object keywords"
                        . " ('properties', 'required', …) require the \$ref to resolve to an object,"
                        . " but it resolved to a non-object type",
                    $propertyName,
                    $siblingSchema->getFile(),
                ));
            }

            // Scalar/array merge path (path 3).
            $this->applyScalarSiblingMerge(
                $targetProperty,
                $refProperty,
                $siblingSchema,
                $propertySchema->getJson()['$ref'] ?? null,
                $typesOfTypeList,
                $schemaProcessor,
                $schema,
                $propertyName,
            );
        });

        // registered last, so every path above has merged the definition
        $refProperty->onResolve(
            fn() => $this->locateTypeChecksAtTheDefinition($targetProperty, $refProperty, $siblingSchema),
        );

        // The property holds no type and no class before the definition is merged. A reference to this property took it
        // for a definition without a type and ignored everything the definition declares.
        $targetProperty->resolveAfter($refProperty);

        return $targetProperty;
    }

    /**
     * Transfer the base validators and the properties of a referenced object definition into the merged Schema of the
     * keywords next to the reference, as RefResolver does for a base-level $ref.
     *
     * The object-level keywords (patternProperties, additionalProperties, minProperties, propertyNames), the
     * compositions and the dependencies live on the referenced schema's base validators rather than on any property,
     * so transferring only the properties silently dropped every one of them. Transferring only the object-level
     * validators was rejected: it needs a keyword list the Draft registry already owns and would keep dropping the
     * referenced schema's compositions.
     *
     * @throws SchemaException
     */
    private function transferReferencedObjectToMergedSchema(
        Schema $referencedSchema,
        Schema $mergedSchema,
        SchemaProcessor $schemaProcessor,
    ): void {
        foreach ($referencedSchema->getBaseValidators() as $referencedBaseValidator) {
            $mergedSchema->addBaseValidator($referencedBaseValidator);
        }

        // Properties are transferred with allOf semantics for collisions. Pass the referenced property's own
        // JsonSchema as the constraint-reapplication source (see PropertyMerger::merge()) so a colliding property
        // that narrows type doesn't silently lose its type-specific constraints (minimum, maximum, …).
        // The merged class gets copies: its compositions change the properties they name afterwards (type, required,
        // attributes), the class of the definition must not change with them.
        foreach ($referencedSchema->getProperties() as $referencedProperty) {
            $compositionProcessor = $mergedSchema->getProperty($referencedProperty->getName()) !== null
                ? AllOfValidatorFactory::class
                : null;
            $mergedSchema->addProperty(
                PropertyProxy::copy($referencedProperty),
                $compositionProcessor,
                $referencedProperty->getJsonSchema(),
                $schemaProcessor,
            );
        }

        // The merged class's own unevaluatedProperties must credit what the reference evaluates alongside what the
        // sibling declares.
        $mergedSchema->adoptEvaluatedPropertiesOfReferencedSchema($referencedSchema);

        // Ensure the merged Schema's class can resolve all types used by the properties of the reference (e.g. when
        // those properties reference nested classes).
        $mergedSchema->addNamespaceTransferDecorator(new SchemaNamespaceTransferDecorator($referencedSchema));
    }

    /**
     * Merge sibling keywords onto a freshly built scalar/array property whose type was
     * determined by the producer ($ref).
     *
     * Steps:
     * 1. Populate $targetProperty (built as a blank placeholder by the caller — see
     *    mergeProducedPropertyWithSiblings) with the sibling's own declared type, if it declares
     *    a single concrete one, and 'any' sibling modifiers (default, enum, const). PropertyMerger
     *    below merges two fully-built sides; without this step $targetProperty would still be the
     *    blank placeholder, and the merge would have nothing of the sibling's own to merge the
     *    ref's contribution into — including no default of its own to compare the ref's against,
     *    which would silently defeat PropertyMerger's default-conflict detection in step 3.
     * 2. Pre-validate the sibling's declared type (if any) against the ref's produced type,
     *    for a SchemaException naming both sides' declared JSON Schema type names.
     * 3. Delegate the actual type-intersection, type-specific-validator rebuild, and
     *    default-conflict reconciliation to PropertyMerger — the same mechanism the base-level
     *    and object×object property-level $ref+sibling merge paths use, so a colliding type or
     *    default doesn't silently drop the ref's constraints in this path specifically.
     * 4. Re-apply the sibling's own type-specific modifiers (minLength, pattern, …) against the
     *    merged effective type, so a sibling that never declared "type" itself still gets them.
     * 5. Transfer non-TypeCheck validators from the ref property that PropertyMerger didn't
     *    already cover (e.g. enum, const, or filter validators on the referenced definition).
     *
     * A definition without a type has nothing to intersect with: see
     * applySiblingKeywordsNextToAnUntypedReference(). A type list on one of the sides leaves the types both
     * sides allow: see applySiblingKeywordsNextToAReferenceToATypeList().
     *
     * The type-specific sibling modifiers see the `$ref` next to the siblings (see
     * withReference()), the `$ref` itself is never produced again here.
     *
     * @param string[]|null $typesOfTypeList See intersectTypeLists()
     *
     * @throws SchemaException
     */
    private function applyScalarSiblingMerge(
        PropertyInterface $targetProperty,
        PropertyInterface $refProperty,
        JsonSchema $siblingSchema,
        ?string $reference,
        ?array $typesOfTypeList,
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
    ): void {
        if (!$this->assertsType($refProperty)) {
            $this->applySiblingKeywordsNextToAnUntypedReference(
                $targetProperty,
                $siblingSchema,
                $reference,
                $schemaProcessor,
                $schema,
                $propertyName,
                $this->hasCompositionValidator($refProperty),
            );

            $this->applyUntypedReference($targetProperty, $refProperty, $schemaProcessor);
            $this->leaveObjectsToTheClassOfTheObjectVariant($targetProperty);

            return;
        }

        if ($typesOfTypeList !== null) {
            $this->applySiblingKeywordsNextToAReferenceToATypeList(
                $targetProperty,
                $refProperty,
                $siblingSchema,
                $reference,
                $typesOfTypeList,
                $schemaProcessor,
                $schema,
                $propertyName,
            );

            return;
        }

        $siblingJson = $siblingSchema->getJson();
        $siblingType = $siblingJson['type'] ?? null;

        if (is_string($siblingType)) {
            // Sibling declares a concrete type: assign it directly (mirrors
            // createTypedProperty()). PropertyMerger below then narrows it to the intersection
            // with the ref's type.
            $siblingPhpType = new PropertyType(TypeConverter::jsonSchemaToPHP($siblingType));
            $targetProperty->setType($siblingPhpType, $siblingPhpType);
        } else {
            // No sibling type. There is nothing of the sibling's own to narrow against, so start
            // from the ref's own type instead of leaving $targetProperty genuinely untyped:
            // PropertyMerger's existing-has-no-type handling treats a genuinely-untyped existing
            // as intentionally unbounded ("any") and deliberately leaves it untouched, which is
            // wrong here — $targetProperty is a blank placeholder, not a schema that actually
            // declares no type constraint.
            $targetProperty->setType($refProperty->getType(true), $refProperty->getType(true));
        }

        // Apply any-type sibling keywords (default, enum, const) before merging: PropertyMerger's
        // default-conflict reconciliation compares $existing's (this property's) own default
        // against the ref's, so $existing needs its default set from the sibling's JSON first —
        // applying it after the merge instead would silently overwrite whatever the merge
        // resolved rather than ever being compared against it.
        $this->applyModifiers($schemaProcessor, $schema, $targetProperty, $siblingSchema, anyOnly: true);

        $this->assertSiblingTypeCompatibleWithRef(
            $refProperty->getType(true)->getNames(),
            $siblingSchema,
            $propertyName,
        );

        (new PropertyMerger($schemaProcessor->getGeneratorConfiguration()))->merge(
            $targetProperty,
            $refProperty,
            true,
            false,
            $refProperty->getJsonSchema(),
            $schemaProcessor,
            $schema,
        );

        // Re-apply the sibling's own type-specific constraints (minLength, pattern, additional
        // range bounds, …) against the merged effective type. Needed even for a sibling that
        // never declared "type" itself (only, say, "minLength"): applyModifiers() dispatches by
        // the JSON's own "type" keyword, so without this override a type-less sibling's range
        // keywords are never interpreted as belonging to any type and silently do nothing -
        // mirrors PropertyMerger's own reapply step, which does the equivalent for the ref side.
        $effectiveType = $targetProperty->getType(true);

        if ($effectiveType !== null && count($effectiveType->getNames()) === 1) {
            $effectiveTypeJsonSchemaName = TypeConverter::phpToJsonSchema($effectiveType->getNames()[0]);
            $this->applyModifiers(
                $schemaProcessor,
                $schema,
                $targetProperty,
                $this->withReference($siblingSchema, $reference, ['type' => $effectiveTypeJsonSchemaName]),
                typeOnly: true,
            );
        }

        // Transfer any validators from the $ref'd definition that PropertyMerger's constraint
        // reapplication didn't already cover (e.g. enum, const, or filter validators on the
        // referenced definition). TypeCheck validators are skipped (PropertyMerger already added
        // one with the effective type), and so are the validators PropertyMerger already rebuilt
        // from the definition (see transferProducedValidators()).
        // Decorators are intentionally NOT transferred: the target property carries its own
        // decorators, built for its own type (e.g. the numeric cast decides by the effective type).
        $this->transferProducedValidators($targetProperty, $refProperty, skipTypeCheck: true);
    }

    /**
     * The JSON Schema types which both the definition and the keywords next to the reference allow if at least one of
     * the sides declares a type list. Null if each side declares at most one type (PropertyMerger intersects them), or
     * if the definition accepts the output of a transforming filter, which is no JSON Schema type.
     *
     * @return string[]|null
     *
     * @throws SchemaException if no type is left
     */
    private function intersectTypeLists(
        PropertyInterface $refProperty,
        JsonSchema $siblingSchema,
        string $propertyName,
    ): ?array {
        $referencedTypes = null;

        foreach ($refProperty->getValidators() as $validator) {
            $validator = $validator->getValidator();

            // The type check tells null apart from the null an optional property accepts implicitly, the type of the
            // property doesn't
            if ($validator instanceof TypeCheckValidator || $validator instanceof MultiTypeCheckValidator) {
                $referencedTypes = $validator->getTypes();
            }
        }

        $siblingTypes = DeclaredTypeNames::normalize($siblingSchema->getJson()['type'] ?? null);

        if ($referencedTypes === null || (count($referencedTypes) < 2 && count($siblingTypes ?? []) < 2)) {
            return null;
        }

        if ($siblingTypes !== null) {
            $this->assertSiblingTypeCompatibleWithRef($referencedTypes, $siblingSchema, $propertyName);

            $referencedTypes = TypeIntersection::compute($siblingTypes, $referencedTypes);
        }

        return array_map(TypeConverter::phpToJsonSchema(...), $referencedTypes);
    }

    /**
     * Apply the keywords next to a `$ref` if the definition or the siblings declare a type list: the property is built
     * like a property which declares the types which are left itself (a multi type property for several types), the
     * definition adds its default and its validators, which gate themselves on the type of the value. An object value
     * is validated and instantiated by the class of the definition.
     *
     * Narrowing the types by PropertyMerger and applying the keywords to the result, like for a single type, was
     * rejected: the type check and the type-specific keywords are built per type, the property accepted values of every
     * type and ignored the keywords next to the reference. A single type which is left was narrowed after a composition
     * next to the reference changed it to the type of its branches: `{"type": "null", "anyOf": [{"type": "string"},
     * ...]}` next to a nullable string accepted strings and rejected null.
     *
     * The property declares the types which are left, so a composition next to the reference narrows them like the ones
     * of any other type list. Intersecting the type of the property with the definition afterwards was rejected: the
     * composition derived the type from the keywords next to the reference only, so the intersection changed it once
     * more and dropped the type check (`anyOf` with a `boolean` branch accepted true next to a string or integer).
     *
     * @param string[] $types
     *
     * @throws SchemaException
     */
    private function applySiblingKeywordsNextToAReferenceToATypeList(
        PropertyInterface $targetProperty,
        PropertyInterface $refProperty,
        JsonSchema $siblingSchema,
        ?string $reference,
        array $types,
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
    ): void {
        $siblingSchema = $siblingSchema->withJson(array_merge($siblingSchema->getJson(), ['type' => $types]));
        $targetProperty->setJsonSchema($siblingSchema);

        if (count($types) === 1) {
            $this->applySiblingKeywordsNextToAnUntypedReference(
                $targetProperty,
                $siblingSchema,
                $reference,
                $schemaProcessor,
                $schema,
                $propertyName,
            );
        } else {
            $this->populateMultiTypeProperty(
                $schemaProcessor,
                $schema,
                $targetProperty,
                $propertyName,
                $this->withReference($siblingSchema, $reference),
                $types,
                $this->getObjectVariant($refProperty),
            );
        }

        (new PropertyMerger($schemaProcessor->getGeneratorConfiguration()))
            ->reconcileAllOfDefaults($targetProperty, $refProperty);

        $this->transferProducedValidators($targetProperty, $refProperty, skipTypeCheck: true);
    }

    /**
     * The variant of a multi type property which holds the class of an object value, null without an object variant.
     */
    private function getObjectVariant(PropertyInterface $property): ?PropertyInterface
    {
        foreach ($property->getDecorators() as $decorator) {
            if (
                $decorator instanceof PropertyTransferDecorator
                && $decorator->getProperty()->getNestedSchema() !== null
            ) {
                return $decorator->getProperty();
            }
        }

        return null;
    }

    /**
     * Add a referenced definition without a type to the property the keywords next to the reference built: the
     * definition adds no type to intersect with, it adds its default and its validators.
     *
     * The default of the definition is reconciled with the one of the siblings, like in the typed path (a property
     * holding the model of a nested class keeps its default, PropertyMerger leaves nested objects to the merged
     * property system). The validators of the definition need no rebuild for the type of the siblings: built without
     * a type, they gate themselves on the type of the value, so they are transferred as they are. Decorators are not
     * transferred, for the same reason as in the typed path.
     *
     * @throws SchemaException
     */
    private function applyUntypedReference(
        PropertyInterface $targetProperty,
        PropertyInterface $refProperty,
        SchemaProcessor $schemaProcessor,
    ): void {
        if ($targetProperty->getNestedSchema() === null) {
            if ($targetProperty->getType(true) === null && $refProperty->getType(true) !== null) {
                $targetProperty->setType($refProperty->getType(), $refProperty->getType(true));
            }

            (new PropertyMerger($schemaProcessor->getGeneratorConfiguration()))
                ->reconcileAllOfDefaults($targetProperty, $refProperty);
        }

        $this->transferProducedValidators($targetProperty, $refProperty, skipTypeCheck: false);
    }

    /**
     * Apply object keywords (`properties`, `required`, ...) next to a `$ref` to a definition which declares no type (an
     * empty definition, `true`, a definition with keywords of other types): the merged class built from the keywords
     * next to the reference describes the object values, the definition adds its validators. The object type next to
     * the reference makes the property hold the model of the class; without a type the class validates the object
     * values and every other value passes, like the same keywords without the reference. Another type next to the
     * reference excludes objects, the object keywords never apply and the merged class stays unused.
     *
     * Without a type the compositions of the definition are compositions of the class as well, which validates them on
     * the provided data. On the property they validate the values which aren't objects only. Transferring them to the
     * property only was rejected: the property holds the model of the class for an object value, which the composition
     * of the data of an object can't validate (a TypeError for every object).
     *
     * Rejecting the schema was rejected: a definition without a type doesn't exclude objects, the schema is valid. A
     * reference to a definition of another type keeps the rejection (see mergeProducedPropertyWithSiblings()).
     *
     * @throws SchemaException
     */
    private function applyObjectSiblingsNextToAnUntypedReference(
        PropertyInterface $targetProperty,
        PropertyInterface $refProperty,
        JsonSchema $siblingSchema,
        Schema $mergedSchema,
        ?string $reference,
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
    ): void {
        $siblingType = $siblingSchema->getJson()['type'] ?? null;
        $builtDraft = $schemaProcessor->getGeneratorConfiguration()->getBuiltDraft($siblingSchema);

        if ($siblingType === 'object') {
            $targetProperty->setNestedSchema($mergedSchema);
            // the validators of the definition are validators of the property here, the class has nothing to take over
            $schemaProcessor->completeObjectRefSiblingMergedSchema($mergedSchema);

            $this->wireObjectProperty($schemaProcessor, $schema, $targetProperty, $siblingSchema);
            $this->applyModifiers($schemaProcessor, $schema, $targetProperty, $siblingSchema, anyOnly: true);
        } elseif ($siblingType === null) {
            if (!$this->hasNonObjectTypeApplicator($builtDraft, $siblingSchema->getJson())) {
                $this->warnAboutObjectKeywordsWithoutType($schemaProcessor, $propertyName, $siblingSchema);
            }

            // The class validates the object values against the definition as well: its compositions become
            // compositions of the class, like the ones of a definition referenced at the root of a schema.
            $schemaProcessor->completeObjectRefSiblingMergedSchema(
                $mergedSchema,
                static fn() => $schemaProcessor->transferComposedPropertiesToSchema($refProperty, $mergedSchema),
            );

            $this->wireGuardedObjectClass($schemaProcessor, $schema, $targetProperty, $siblingSchema, $mergedSchema);
            $this->applyModifiers($schemaProcessor, $schema, $targetProperty, $siblingSchema, anyOnly: true);
            $this->applyUntypedScalarModifiers(
                $schemaProcessor,
                $schema,
                $targetProperty,
                $this->withReference($siblingSchema, $reference),
                $builtDraft,
            );
        } else {
            $this->applySiblingKeywordsNextToAnUntypedReference(
                $targetProperty,
                $siblingSchema,
                $reference,
                $schemaProcessor,
                $schema,
                $propertyName,
                $this->hasCompositionValidator($refProperty),
            );
        }

        $this->applyUntypedReference($targetProperty, $refProperty, $schemaProcessor);

        if (is_array($siblingType)) {
            $this->leaveObjectsToTheClassOfTheObjectVariant($targetProperty);
        }

        // The compositions next to the reference and the ones of the definition are compositions of the class as well
        if ($siblingType === null) {
            $this->leaveObjectsToTheNestedClass($targetProperty, $mergedSchema);
        }
    }

    /**
     * Apply the keywords next to a `$ref` to a definition without a type whose object keywords describe its object
     * values (`{"properties": {...}}`), without an object type next to the reference: the class of the property (the
     * one of the definition, or the merged class of the object keywords next to the reference) validates the object
     * values, every other value passes, like the same keywords without the reference. The keywords of other types next
     * to the reference apply to the other values, the validators of the definition (its keywords of other types, its
     * compositions) gate themselves on the type of the value and are transferred, except its check of the instance,
     * which names the class of the definition.
     *
     * Wiring the class as the model of an object property (the path of a definition which declares the object type)
     * was rejected: it added a type check neither the definition nor the keywords next to the reference declare, a
     * `description` next to the reference rejected every value which isn't an object.
     *
     * A type list with object next to the reference is checked: the class holds the object values, the check accepts
     * the model of the class as an object. A type without object never gets here, see excludesObjects().
     *
     * @throws SchemaException
     */
    private function applySiblingsNextToAReferenceToAnObjectDescribingDefinition(
        PropertyInterface $targetProperty,
        PropertyInterface $refProperty,
        JsonSchema $siblingSchema,
        ?string $reference,
        SchemaProcessor $schemaProcessor,
        Schema $schema,
    ): void {
        $this->wireGuardedObjectClass(
            $schemaProcessor,
            $schema,
            $targetProperty,
            $siblingSchema,
            $targetProperty->getNestedSchema(),
        );

        $siblingTypes = DeclaredTypeNames::normalize($siblingSchema->getJson()['type'] ?? null);

        if ($siblingTypes !== null) {
            $targetProperty->addValidator(
                (new MultiTypeCheckValidator(
                    $siblingTypes,
                    $targetProperty,
                    $schemaProcessor->getGeneratorConfiguration()->isImplicitNullAllowed()
                        && !$targetProperty->isRequired(),
                ))->withJsonPointer($siblingSchema->getPointer() . '/type'),
                2,
            );
        }
        $this->applyModifiers($schemaProcessor, $schema, $targetProperty, $siblingSchema, anyOnly: true);
        $this->applyUntypedScalarModifiers(
            $schemaProcessor,
            $schema,
            $targetProperty,
            $this->withReference($siblingSchema, $reference),
            $schemaProcessor->getGeneratorConfiguration()->getBuiltDraft($siblingSchema),
        );

        $this->transferProducedValidators(
            $targetProperty,
            $refProperty,
            skipTypeCheck: true,
            isTransferred: static fn(PropertyValidatorInterface $validator): bool =>
                !$validator instanceof InstanceOfValidator,
        );

        // The compositions next to the reference and the ones of the definition are compositions of the class as well
        $this->leaveObjectsToTheNestedClass($targetProperty, $targetProperty->getNestedSchema());
    }

    /**
     * Apply the object type next to a `$ref` to a definition without a type which holds a composition (`{"anyOf":
     * [...]}`): the property holds the model of a class, and the class references the definition, like a schema file
     * with a reference next to other keywords at its root. The composition becomes a composition of the class, which
     * validates the enum and the const of the definition as well. The other keywords of the definition (a filter)
     * target the property.
     *
     * Transferring the composition to the property was rejected: the property holds the model when its validators are
     * executed, a composition which describes an object takes the provided data. Every value ended in a TypeError or
     * was rejected, as no branch matches a model of another class.
     *
     * @throws SchemaException
     */
    private function applyObjectTypeNextToAReferenceToAComposition(
        PropertyInterface $targetProperty,
        PropertyInterface $refProperty,
        JsonSchema $propertySchema,
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
    ): void {
        $this->populateObjectProperty(
            $schemaProcessor,
            $schema,
            $targetProperty,
            $propertyName,
            $propertySchema,
        );

        $this->transferProducedValidators(
            $targetProperty,
            $refProperty,
            skipTypeCheck: false,
            isTransferred: static fn(PropertyValidatorInterface $validator): bool =>
                !$validator instanceof AbstractComposedPropertyValidator && !self::isValueKeywordValidator($validator),
        );
    }

    /**
     * Whether the composition of a definition which declares no type (`{"allOf": [{"type": "integer"}]}`) accepts no
     * value of the type next to the reference. The schema can't be satisfied then, which fails the generation like a
     * composition next to the type itself, unless it belongs to a branch of an anyOf, oneOf, not, if, then or else:
     * the branch is dead only, e.g. `{"type": "string", "not": {"$ref": <definition>}}` accepts every string.
     *
     * The type an enum or a const derives isn't compared: an object of an enum is an array in PHP. The literal value
     * validation reports an enum without a value of the type, see assertsType().
     *
     * @throws SchemaException
     */
    private function excludesTypeOfSiblings(
        PropertyInterface $refProperty,
        JsonSchema $siblingSchema,
        string $propertyName,
    ): bool {
        $derivedType = $refProperty->getType(true);
        $siblingTypes = DeclaredTypeNames::normalize($siblingSchema->getJson()['type'] ?? null);

        if (
            $derivedType === null
            || $siblingTypes === null
            || $this->assertsType($refProperty)
            || !$this->hasCompositionValidator($refProperty)
            || self::hasValidator($refProperty, self::isValueKeywordValidator(...))
        ) {
            return false;
        }

        $acceptedTypes = [...$derivedType->getNames(), ...($derivedType->isNullable() === true ? ['null'] : [])];

        if (TypeIntersection::compute($siblingTypes, $acceptedTypes) !== []) {
            return false;
        }

        if (!CompositionBranchPosition::isInsideNonAllOfBranch($siblingSchema->getPointer())) {
            // without the null, which may be the implicit null of an optional property
            $this->assertSiblingTypeCompatibleWithRef($derivedType->getNames(), $siblingSchema, $propertyName);
        }

        return true;
    }

    /**
     * The property accepts no value: it checks the type next to the reference and validates the definition, which
     * excludes it. The other keywords next to the reference have nothing to add. Building the model of an object type
     * was rejected: the class can't hold a composition without any object, and the branch would accept the model.
     */
    private function applyReferenceExcludingTheTypeOfTheSiblings(
        PropertyInterface $targetProperty,
        PropertyInterface $refProperty,
        JsonSchema $siblingSchema,
    ): void {
        $targetProperty->addValidator(
            (new MultiTypeCheckValidator(
                DeclaredTypeNames::normalize($siblingSchema->getJson()['type']),
                $targetProperty,
                allowImplicitNull: false,
                treatObjectAsUninstantiatedShape: true,
            ))->withJsonPointer($siblingSchema->getPointer() . '/type'),
            2,
        );

        $this->transferProducedValidators($targetProperty, $refProperty, skipTypeCheck: false);
    }

    private function hasCompositionValidator(PropertyInterface $property): bool
    {
        return self::hasValidator(
            $property,
            static fn(PropertyValidatorInterface $validator): bool =>
                $validator instanceof AbstractComposedPropertyValidator,
        );
    }

    /**
     * @param Closure(PropertyValidatorInterface): bool $condition
     */
    private static function hasValidator(PropertyInterface $property, Closure $condition): bool
    {
        foreach ($property->getValidators() as $validator) {
            if ($condition($validator->getValidator())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the definition asserts a type: its property checks the type of the value. The type of the property alone
     * says nothing about it: an enum, a const or the branches of a composition derive a type for the declarations of
     * the property (`{"enum": ["on", null]}` holds a nullable string), which the enum or the composition validates.
     *
     * Intersecting the derived type with the type next to the reference was rejected: it added a type check the
     * definition doesn't assert, which rejected the null of the enum, and an enum of objects was intersected as an
     * array (the PHP type of the value). A type a branch inherits (see BranchTypeInheritance) failed the generation
     * for a value the enum excludes anyway. A contradiction of the values with the type next to the reference is
     * reported like the one of an enum without a reference, see LiteralValueValidationPostProcessor.
     */
    private function assertsType(PropertyInterface $property): bool
    {
        return self::hasValidator(
            $property,
            static fn(PropertyValidatorInterface $validator): bool => $validator instanceof TypeCheckInterface,
        );
    }

    /**
     * Whether the keywords next to a reference declare a type which excludes objects
     */
    private static function excludesObjects(JsonSchema $siblingSchema): bool
    {
        $siblingTypes = DeclaredTypeNames::normalize($siblingSchema->getJson()['type'] ?? null);

        return $siblingTypes !== null && !in_array('object', $siblingTypes, true);
    }

    private static function isValueKeywordValidator(PropertyValidatorInterface $validator): bool
    {
        return $validator instanceof EnumValidator || $validator instanceof ConstValidator;
    }

    /**
     * Apply the keywords next to a `$ref` to a definition which declares no type (`{"minItems": 1}`): there is no
     * type to intersect with, the siblings apply like the keywords of a property without the reference - typed by the
     * type of the siblings, a type list like a multi type property, self-gating per type without a type. The
     * validators of the definition are added by the caller.
     *
     * Transferring the validators of the definition only (and dropping the siblings) was rejected: from Draft 2019-09
     * on the siblings apply alongside the reference, `{"type": "array", "$ref": <untyped>, "maxItems": 1}` accepted
     * every value.
     *
     * @throws SchemaException
     */
    private function applySiblingKeywordsNextToAnUntypedReference(
        PropertyInterface $targetProperty,
        JsonSchema $siblingSchema,
        ?string $reference,
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        bool $objectClassReferencesTheDefinition = false,
    ): void {
        $siblingType = $siblingSchema->getJson()['type'] ?? null;
        $siblingSchemaWithReference = $this->withReference($siblingSchema, $reference);

        if (is_array($siblingType)) {
            $this->populateMultiTypeProperty(
                $schemaProcessor,
                $schema,
                $targetProperty,
                $propertyName,
                $siblingSchemaWithReference,
                $siblingType,
                objectClassReferencesTheDefinition: $objectClassReferencesTheDefinition,
            );

            return;
        }

        if ($siblingType === 'object') {
            // An object property holds the model of a nested class (empty here: structural object keywords next to
            // the reference take the merged-schema path), the keywords of the definition validate the provided data
            $this->populateObjectProperty($schemaProcessor, $schema, $targetProperty, $propertyName, $siblingSchema);

            return;
        }

        if (is_string($siblingType)) {
            $this->checkType($siblingType, $schema);

            $type = new PropertyType(TypeConverter::jsonSchemaToPHP($siblingType));
            $targetProperty->setType($type, $type);

            $this->applyModifiers($schemaProcessor, $schema, $targetProperty, $siblingSchema, anyOnly: true);
            $this->applyModifiers(
                $schemaProcessor,
                $schema,
                $targetProperty,
                $siblingSchemaWithReference,
                typeOnly: true,
            );

            return;
        }

        $this->applyModifiers($schemaProcessor, $schema, $targetProperty, $siblingSchema, anyOnly: true);
        $this->applyUntypedScalarModifiers(
            $schemaProcessor,
            $schema,
            $targetProperty,
            $siblingSchemaWithReference,
            $schemaProcessor->getGeneratorConfiguration()->getBuiltDraft($siblingSchema),
        );
    }

    /**
     * The schema of the keywords next to a `$ref`, with the reference: the unevaluatedItems of the siblings evaluates
     * the items of the referenced definitions as well (see UnevaluatedItemsValidatorFactory). Only the modifiers of
     * the types see the schema, the producer which resolves the `$ref` doesn't run again: the object variant of a type
     * list, a class of its own, gets the schema without the reference (see populateMultiTypeProperty()).
     *
     * @param array<string, mixed> $additionalJson
     */
    private function withReference(
        JsonSchema $siblingSchema,
        ?string $reference,
        array $additionalJson = [],
    ): JsonSchema {
        $json = array_merge($siblingSchema->getJson(), $additionalJson);

        if ($reference !== null) {
            $json['$ref'] = $reference;
        }

        return $siblingSchema->withJson($json);
    }

    /**
     * The type checks of the merged property are built from the keywords next to the reference. Without a `type` among
     * them the definition (or a definition it references itself) declares the type, so the checks take over the schema
     * pointer of its type check: the pointer of the keywords next to the reference led to a `type` which doesn't exist.
     * A type a composition branch inherits isn't declared next to the reference either. A value it excludes is rejected
     * by the owner of the composition already, so the branch fails for the type of the definition.
     */
    private function locateTypeChecksAtTheDefinition(
        PropertyInterface $targetProperty,
        PropertyInterface $refProperty,
        JsonSchema $siblingSchema,
    ): void {
        if ($siblingSchema->declaresType()) {
            return;
        }

        $typeCheckOfDefinition = array_values(
            array_filter($refProperty->getValidators(), self::isTypeCheck(...)),
        )[0] ?? null;

        if ($typeCheckOfDefinition !== null) {
            $this->locateTypeChecksAt($targetProperty, $typeCheckOfDefinition->getValidator()->getJsonPointer());
        }
    }

    /**
     * Replaces the schema pointer of the type checks of $property by $pointer
     */
    private function locateTypeChecksAt(PropertyInterface $property, string $pointer): void
    {
        $typeChecks = array_filter($property->getValidators(), self::isTypeCheck(...));
        $property->filterValidators(static fn(Validator $validator): bool => !self::isTypeCheck($validator));

        foreach ($typeChecks as $typeCheck) {
            $property->addValidator(
                $typeCheck->getValidator()->withJsonPointer($pointer),
                $typeCheck->getPriority(),
                $typeCheck->getSourceKey(),
            );
        }
    }

    private static function isTypeCheck(Validator $validator): bool
    {
        return $validator->getValidator() instanceof TypeCheckInterface
            || $validator->getValidator() instanceof InstanceOfValidator;
    }

    /**
     * Pre-validate a property-level sibling merge's declared type against the ref's produced
     * type, before PropertyMerger performs the actual (equivalent) intersection check. This
     * exists only to name both sides' declared JSON Schema type names in the exception message —
     * PropertyMerger's own conflict message is generic and has no access to the sibling's raw
     * JSON Schema type keyword.
     *
     * If the sibling specifies no 'type' keyword there is nothing to pre-validate.
     *
     * @param string[] $producedPhpTypeNames
     *
     * @throws SchemaException
     */
    private function assertSiblingTypeCompatibleWithRef(
        array $producedPhpTypeNames,
        JsonSchema $siblingSchema,
        string $propertyName,
    ): void {
        $siblingJson = $siblingSchema->getJson();
        $siblingPhpTypeNames = DeclaredTypeNames::normalize($siblingJson['type'] ?? null);

        if ($siblingPhpTypeNames === null) {
            return;
        }

        if (empty(TypeIntersection::compute($siblingPhpTypeNames, $producedPhpTypeNames))) {
            throw new SchemaException(sprintf(
                "Property '%s' in file %s: \$ref resolves to type %s but sibling 'type' "
                    . 'declares %s; the types are incompatible',
                $propertyName,
                $siblingSchema->getFile(),
                TypeNameFormatter::fromPhpTypes($producedPhpTypeNames),
                TypeNameFormatter::fromJsonTypes($siblingJson['type']),
            ));
        }
    }

    /**
     * Transfer validators (but NOT decorators) from a $ref property to a target property.
     *
     * When $skipTypeCheck is true, TypeCheckInterface validators are excluded (they were
     * already added to the target property with the resolved effective type). When false,
     * all validators including TypeCheck are transferred (used for truly-untyped ref
     * properties where no separate type resolution step ran).
     *
     * $isTransferred limits the validators for a target property which holds the model of a class:
     * the class validates the other keywords of the definition. Transferring every validator was
     * rejected: a definition without a type keeps its compositions on its property as well (they
     * validate a value which isn't an object), the transferred compositions received the model and
     * every value ended in a TypeError.
     *
     * Decorators are deliberately excluded here: the decorators of the ref property were built
     * for the produced type, the target property carries its own.
     *
     * A validator the target property already holds for the same keyword of the same schema is
     * skipped: PropertyMerger reapplies the type-specific constraints of the definition, so both
     * would validate the value (also every item of an array) and report every violation twice.
     *
     * The validators are bound to $targetProperty, like a PropertyProxy binds the validators of
     * the definition to itself. Transferring them as they are was rejected: the property of a
     * definition is shared by every reference to it, so a violation named the first property
     * referencing the definition instead of the validated one.
     *
     * @param Closure(PropertyValidatorInterface): bool|null $isTransferred
     */
    private function transferProducedValidators(
        PropertyInterface $targetProperty,
        PropertyInterface $refProperty,
        bool $skipTypeCheck,
        ?Closure $isTransferred = null,
    ): void {
        foreach ($refProperty->getValidators() as $validatorWrapper) {
            $validator = $validatorWrapper->getValidator();

            if ($skipTypeCheck && $validator instanceof TypeCheckInterface) {
                continue;
            }

            if ($isTransferred !== null && !$isTransferred($validator)) {
                continue;
            }

            $validator = $validator->withProperty($targetProperty);

            if ($validator instanceof AbstractPropertyValidator && $validator->isDuplicateIn($targetProperty)) {
                continue;
            }

            $targetProperty->addValidator(
                $validator,
                $validatorWrapper->getPriority(),
                $validatorWrapper->getSourceKey(),
            );
        }
    }

    /**
     * Handle a nested object property: generate the nested class, wire the outer property,
     * then apply universal modifiers (filter, enum, default, const) on the outer property.
     *
     * @param bool $applyUniversalModifiers False for the object variant of a multi type property: the universal
     *                                      modifiers are applied once to the multi type property itself, applying them
     *                                      to the variant as well would validate e.g. an enum twice.
     *
     * @throws SchemaException
     */
    private function createObjectProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        bool $required,
        bool $isArrayItem = false,
        bool $guarded = false,
        bool $applyUniversalModifiers = true,
    ): PropertyInterface {
        $property = $this->buildProperty(
            $schemaProcessor,
            $propertyName,
            null,
            $propertySchema,
            $required,
            $isArrayItem,
        );

        $this->populateObjectProperty(
            $schemaProcessor,
            $schema,
            $property,
            $propertyName,
            $propertySchema,
            $guarded,
            $applyUniversalModifiers,
        );

        return $property;
    }

    /**
     * Generate the nested class of an object property and wire it onto the given property. Also used for the keywords
     * next to a `$ref` to a definition without a type, which declare the type object.
     *
     * @throws SchemaException
     */
    private function populateObjectProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        string $propertyName,
        JsonSchema $propertySchema,
        bool $guarded = false,
        bool $applyUniversalModifiers = true,
    ): void {
        $json = $propertySchema->getJson();

        $className = $schemaProcessor->getGeneratorConfiguration()->getClassNameGenerator()->getClassName(
            $propertyName,
            $propertySchema,
            false,
            $schemaProcessor->getCurrentClassName(),
        );

        // Strip property-level keywords before passing the schema to processSchema: these keywords
        // target the outer property and are handled by the universal modifiers below.
        $nestedJson = array_diff_key($json, array_flip(self::OUTER_PROPERTY_KEYWORDS));

        $nestedSchema = $schemaProcessor->processSchema(
            $propertySchema->withJson($nestedJson),
            $schemaProcessor->getCurrentClassPath(),
            $className,
            $schema->getSchemaDictionary(),
        );

        if ($nestedSchema !== null) {
            $property->setNestedSchema($nestedSchema);

            if ($guarded) {
                // Attach the instantiation linkage but NOT the asserting object type check: the
                // instantiation decorator only instantiates genuine JSON-object values
                // (`is_array($value) && !array_is_list($value)`, with an empty-array carve-out so
                // `{}` still instantiates), so a non-object value - including a JSON array, which
                // `json_decode(..., true)` would otherwise make indistinguishable from an object -
                // passes through unchanged and vacuously satisfies the schema per strict JSON
                // Schema semantics, while an object value is instantiated and validated against
                // the representation class.
                (new ObjectModifier(asserting: false))->modify($schemaProcessor, $schema, $property, $propertySchema);
            } else {
                $this->wireObjectProperty($schemaProcessor, $schema, $property, $propertySchema);
            }
        }

        // Universal modifiers (filter, enum, default, const) run on the outer property.
        if ($applyUniversalModifiers) {
            $this->applyModifiers($schemaProcessor, $schema, $property, $propertySchema, anyOnly: true);
        }
    }

    /**
     * Handle a root-level schema (type=base) without a reference: the properties of the schema itself are followed by
     * the ones of its compositions.
     *
     * @throws SchemaException
     */
    private function createRootProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
    ): PropertyInterface {
        $property = $this->createBaseProperty($schemaProcessor, $schema, $propertyName, $propertySchema);

        $schemaProcessor->transferComposedPropertiesToSchema($property, $schema);

        return $property;
    }

    /**
     * Set up the definitions of a root-level schema and run all Draft modifiers. The schema doesn't hold the properties
     * of its compositions afterwards: the caller transfers them (SchemaProcessor::transferComposedPropertiesToSchema())
     * once every property the schema declares itself is registered, which includes the ones of a definition referenced
     * next to the compositions.
     *
     * Transferring them before the definition was rejected: the property of a branch carries no checks, as the
     * composition validates its branches. Merging the property of the definition into it dropped the checks of the
     * definition, `{"$ref": <name is a string>, "allOf": [{"properties": {"name": {"maxLength": 3}}}]}` accepted
     * every name.
     *
     * @throws SchemaException
     */
    public function createBaseProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
    ): PropertyInterface {
        $schema->getSchemaDictionary()->setUpDefinitionDictionary($schemaProcessor, $schema);
        $property = new BaseProperty($propertyName, new PropertyType('object'), $propertySchema);

        $objectJson         = $propertySchema->getJson();
        $objectJson['type'] = 'object';
        $this->applyModifiers($schemaProcessor, $schema, $property, $propertySchema->withJson($objectJson));

        return $property;
    }

    /**
     * Handle a scalar or array property: construct directly and run all Draft modifiers. Untyped
     * ('any') properties are routed to createUntypedProperty instead, so $type is always a concrete
     * JSON Schema type here.
     *
     * @throws SchemaException
     */
    private function createTypedProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        string $type,
        bool $required,
        bool $isArrayItem = false,
    ): PropertyInterface {
        $property = $this->buildProperty(
            $schemaProcessor,
            $propertyName,
            new PropertyType(TypeConverter::jsonSchemaToPHP($type)),
            $propertySchema,
            $required,
            $isArrayItem,
        );

        $this->applyModifiers($schemaProcessor, $schema, $property, $propertySchema);

        return $property;
    }

    /**
     * Handle an untyped property (`type` absent → resolves to 'any'). JSON Schema applicators are
     * not gated on a type declaration, so a subschema declaring object/scalar/array applicators
     * must apply them whenever the instance is of the relevant type while still accepting values
     * of every other type — an untyped schema imposes no type constraint.
     *
     * Three layers are wired onto a single, permissive (nullable/mixed) property:
     *  - object applicators (properties, patternProperties, unevaluatedProperties, …) generate a
     *    nested class and attach gated instantiation + instanceof, WITHOUT stamping the nested type;
     *  - the universal 'any' modifiers (enum, const, composition, if, not, filter, default) run once;
     *  - scalar/array applicators (minLength, minItems, …) attach their self-gating validators.
     *
     * A bare `{}` (or a schema carrying only universal keywords) activates neither the object nor
     * the scalar layer and behaves exactly like the previous untyped handling.
     *
     * @throws SchemaException
     */
    private function createUntypedProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        bool $required,
        bool $isArrayItem = false,
    ): PropertyInterface {
        $property = $this->buildProperty(
            $schemaProcessor,
            $propertyName,
            null,
            $propertySchema,
            $required,
            $isArrayItem,
        );

        $this->populateUntypedProperty($schemaProcessor, $schema, $property, $propertySchema, $propertyName);

        return $property;
    }

    /**
     * Wire the keywords of an untyped schema onto $property, a property built without a type (see
     * createUntypedProperty()).
     *
     * @throws SchemaException
     */
    private function populateUntypedProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
        string $propertyName,
    ): void {
        $builtDraft = $schemaProcessor->getGeneratorConfiguration()->getBuiltDraft($propertySchema);

        $hasObjectClass = $this->hasObjectApplicator($builtDraft, $propertySchema->getJson());

        // Object applicators first so the instantiation decorator is registered before any filter
        // decorators the universal modifiers add — mirrors the createObjectProperty ordering.
        if ($hasObjectClass) {
            $this->wireUntypedObjectClass($schemaProcessor, $schema, $property, $propertySchema, $propertyName);
        }

        // Universal 'any' modifiers on the outer property.
        $this->applyModifiers($schemaProcessor, $schema, $property, $propertySchema, anyOnly: true);

        // The class built from the schema holds its compositions as well
        if ($hasObjectClass) {
            $this->leaveObjectsToTheNestedClass($property, $property->getNestedSchema());
        }

        // Scalar/array applicators (self-guarding on keyword presence, self-gating on runtime type).
        $this->applyUntypedScalarModifiers($schemaProcessor, $schema, $property, $propertySchema, $builtDraft);
    }

    /**
     * The compositions of a property without a type whose nested class describes its object values validate the values
     * which aren't objects only (see AbstractComposedPropertyValidator::leaveObjectsToTheNestedClass()), the class
     * holds the compositions as well and validates them on the provided data. Removing the compositions from the
     * property was rejected: a value which isn't an object is validated by them as well (`"not": {"required": ["a"]}`
     * rejects every value which isn't an object). Removing them from the class was rejected: the class validates them
     * on an update of its model, and an unevaluatedProperties of the class reads the properties their branches
     * evaluate.
     */
    private function leaveObjectsToTheNestedClass(PropertyInterface $property, Schema $nestedSchema): void
    {
        foreach ($property->getValidators() as $validator) {
            if ($validator->getValidator() instanceof AbstractComposedPropertyValidator) {
                $validator->getValidator()->leaveObjectsToTheNestedClass($nestedSchema->getClassName());
            }
        }
    }

    /**
     * A type list with object next to a reference to a definition without a type: the object variant holds the model of
     * its class for an object value, which the compositions of the definition, built for the provided data, can't
     * validate (a TypeError for every object). The class of the object variant references a definition with a
     * composition (see populateMultiTypeProperty()) and validates it, the compositions of the property validate the
     * values which aren't objects only.
     */
    private function leaveObjectsToTheClassOfTheObjectVariant(PropertyInterface $targetProperty): void
    {
        $objectVariant = $this->getObjectVariant($targetProperty);

        if ($objectVariant !== null) {
            $this->leaveObjectsToTheNestedClass($targetProperty, $objectVariant->getNestedSchema());
        }
    }

    /**
     * Whether the given untyped schema carries at least one applicator keyword registered on the
     * object type (properties, patternProperties, additionalProperties, unevaluatedProperties,
     * minProperties, maxProperties, propertyNames, …). Only then is the nested-object class worth
     * generating — a bare `{}` must not produce an empty class.
     */
    private function hasObjectApplicator(Draft $builtDraft, array $json): bool
    {
        foreach (array_keys($json) as $keyword) {
            if (in_array('object', $builtDraft->getTypesForKeyword($keyword), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the schema holds a composition (allOf, anyOf, oneOf, not, if), by the composition factories the draft
     * registers.
     */
    private function hasComposition(Draft $builtDraft, array $json): bool
    {
        foreach ($builtDraft->getTypes()['any']->getModifiers() as $modifier) {
            if ($modifier instanceof AbstractCompositionValidatorFactory && isset($json[$modifier->getKey()])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the given schema carries a keyword registered on some concrete type other than
     * object (minLength, minItems, pattern, …). A keyword registered only on 'any' (enum, const,
     * …) does not count: those need no per-type self-gating, so they are not a reason to prefer
     * createUntypedProperty()'s self-gating dispatch over a plain object-describing reroute.
     */
    private function hasNonObjectTypeApplicator(Draft $builtDraft, array $json): bool
    {
        foreach (array_keys($json) as $keyword) {
            if (array_diff($builtDraft->getTypesForKeyword($keyword), ['any', 'object'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Generate the nested object class for an untyped property that carries object applicators and
     * wire gated instantiation onto the outer property, keeping the outer property permissive.
     *
     * @throws SchemaException
     */
    private function wireUntypedObjectClass(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
        string $propertyName,
    ): void {
        $className = $schemaProcessor->getGeneratorConfiguration()->getClassNameGenerator()->getClassName(
            $propertyName,
            $propertySchema,
            false,
            $schemaProcessor->getCurrentClassName(),
        );

        // Force `type: object` on the copy handed to processSchema so the nested class is generated;
        // the outer property stays untyped. Property-level universal keywords target the outer
        // property (handled by applyModifiers) and are stripped here, mirroring createObjectProperty.
        $nestedJson = array_diff_key($propertySchema->getJson(), array_flip(self::OUTER_PROPERTY_KEYWORDS));
        $nestedJson['type'] = 'object';

        $nestedSchema = $schemaProcessor->processSchema(
            $propertySchema->withJson($nestedJson),
            $schemaProcessor->getCurrentClassPath(),
            $className,
            $schema->getSchemaDictionary(),
        );

        // Injecting `type: object` guarantees processSchema generates a class — its skip path only
        // triggers for a non-object, non-composition, non-$ref root — so $nestedSchema is never null
        // here. Returning without the nested class (as createObjectProperty does for a schema which
        // may legitimately be skipped) was rejected: the property would silently accept any object.
        if ($nestedSchema === null) {
            // @codeCoverageIgnoreStart
            throw new LogicException("No nested class was generated for the untyped object property '$propertyName'");
            // @codeCoverageIgnoreEnd
        }

        $this->wireGuardedObjectClass($schemaProcessor, $schema, $property, $propertySchema, $nestedSchema);
    }

    /**
     * Let the class of the object keywords of an untyped property validate the object values of the property, every
     * other value passes untouched.
     *
     * @throws SchemaException
     */
    private function wireGuardedObjectClass(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
        Schema $nestedSchema,
    ): void {
        $property->setNestedSchema($nestedSchema);

        // ObjectModifier attaches the array→Nested instantiation decorator and the instanceof guard;
        // both self-gate at runtime (is_array / is_object) so a non-object value passes through
        // untouched. It also stamps the nested-class type — required so InstanceOfValidator can name
        // the class — which is immediately reset below to keep the getter permissive: the value may
        // be the nested object OR any other type the untyped schema accepts, so the property is
        // typed `Nested | mixed`, not `Nested`. TypeCheckModifier(object) is deliberately NOT wired:
        // it would hard-reject non-object values and defeat "an untyped schema constrains nothing".
        (new ObjectModifier())->modify($schemaProcessor, $schema, $property, $propertySchema);

        $property
            ->setType(null)
            ->addTypeHintDecorator(new TypeHintDecorator([$nestedSchema->getClassName(), 'mixed']));
    }

    /**
     * Apply the concrete-type validator factories to an untyped property. Each factory self-guards
     * on keyword presence and each emitted validator self-gates on the runtime type
     * (e.g. `is_string($value) && …`), so running every concrete type's factories against an
     * untyped value contributes a validator only for a keyword that is actually present and never
     * constrains the value's type.
     *
     * The object type is skipped — its applicators are owned by the nested class wired in
     * wireUntypedObjectClass — and so is 'any', whose modifiers already ran via applyModifiers.
     *
     * @throws SchemaException
     */
    private function applyUntypedScalarModifiers(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
        Draft $builtDraft,
    ): void {
        foreach ($builtDraft->getTypes() as $typeName => $type) {
            if ($typeName === 'any' || $typeName === 'object') {
                continue;
            }

            foreach ($type->getModifiers() as $modifier) {
                // Only the keyword-keyed validator factories are safe to run untyped. The remaining
                // modifiers are type-shaping and NOT keyword-gated: TypeCheckModifier would impose a
                // type constraint, NullModifier would force null — none may run on a property that
                // accepts any type.
                if (!$modifier instanceof AbstractValidatorFactory) {
                    continue;
                }

                $this->runModifier($modifier, $schemaProcessor, $schema, $property, $propertySchema);
            }
        }
    }

    /**
     * Construct a Property with the common required/readOnly/writeOnly setup.
     *
     * @throws SchemaException
     */
    private function buildProperty(
        SchemaProcessor $schemaProcessor,
        string $propertyName,
        ?PropertyType $type,
        JsonSchema $propertySchema,
        bool $required,
        bool $isArrayItem = false,
    ): Property {
        $json = $propertySchema->getJson();

        $isSchemaReadOnly = isset($json['readOnly']) && $json['readOnly'] === true;
        $isWriteOnly = isset($json['writeOnly']) && $json['writeOnly'] === true;

        if ($isSchemaReadOnly && $isWriteOnly) {
            throw new SchemaException(
                sprintf(
                    "Property '%s' in file %s cannot be both readOnly and writeOnly",
                    $propertyName,
                    $propertySchema->getFile(),
                ),
                $propertySchema,
            );
        }

        $property = (new Property($propertyName, $type, $propertySchema, $json['description'] ?? ''))
            ->setRequired($required)
            ->setArrayItem($isArrayItem)
            ->setReadOnly($isSchemaReadOnly || $schemaProcessor->getGeneratorConfiguration()->isImmutable())
            ->setWriteOnly($isWriteOnly);

        if (isset($json['$comment'])) {
            $property->setComment($json['$comment']);
        }

        if (isset($json['examples']) && is_array($json['examples'])) {
            $property->setExamples($json['examples']);
        }

        $configuration = $schemaProcessor->getGeneratorConfiguration();

        $property
            ->addAttribute(
                new PhpAttribute(JsonPointer::class, [$propertySchema->getPointer()]),
                $configuration,
                PhpAttribute::JSON_POINTER,
            )
            ->addAttribute(
                new PhpAttribute(SchemaName::class, [$propertyName]),
                $configuration,
                PhpAttribute::SCHEMA_NAME,
            )
            ->addAttribute(
                new PhpAttribute(
                    JsonSchemaAttribute::class,
                    [empty($propertySchema->getJson()) ? '{}' : json_encode($propertySchema->getJson())],
                ),
                $configuration,
                PhpAttribute::JSON_SCHEMA,
            );

        if ($required) {
            $property->addAttribute(new PhpAttribute(Required::class), $configuration, PhpAttribute::REQUIRED);
        }

        if (isset($json['readOnly']) && $json['readOnly'] === true) {
            $property->addAttribute(
                new PhpAttribute(ReadOnlyProperty::class),
                $configuration,
                PhpAttribute::READ_WRITE_ONLY,
            );
        }

        if (isset($json['writeOnly']) && $json['writeOnly'] === true) {
            $property->addAttribute(
                new PhpAttribute(WriteOnlyProperty::class),
                $configuration,
                PhpAttribute::READ_WRITE_ONLY,
            );
        }

        if (isset($json['deprecated']) && $json['deprecated'] === true) {
            $property->addAttribute(new PhpAttribute(Deprecated::class), $configuration, PhpAttribute::DEPRECATED);
        }

        return $property;
    }

    /**
     * Handle "type": [...] properties by processing each type through its Draft modifiers,
     * merging validators and decorators onto a single property, then consolidating type checks.
     *
     * @param string[] $types
     *
     * @throws SchemaException
     */
    private function createMultiTypeProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        array $types,
        bool $required,
        bool $isArrayItem = false,
    ): PropertyInterface {
        $property = $this->buildProperty(
            $schemaProcessor,
            $propertyName,
            null,
            $propertySchema,
            $required,
            $isArrayItem,
        );

        $this->populateMultiTypeProperty($schemaProcessor, $schema, $property, $propertyName, $propertySchema, $types);

        return $property;
    }

    /**
     * Wire the types of a multi type property onto $property, a property built without a type: a sub property per
     * type, whose validators are collected into the property, and the type check of all types once every sub property
     * resolved. Also used for the keywords next to a `$ref` to a definition without a type, which declare a type list,
     * and for the types left next to a `$ref` to a definition with a type list.
     *
     * @param string[]               $types
     * @param PropertyInterface|null $objectVariant The object variant of the referenced definition, null to build one
     *                                              from $propertySchema
     * @param bool $objectClassReferencesTheDefinition The class of the object variant keeps the `$ref` of
     *                                                 $propertySchema to a definition without a type which holds a
     *                                                 composition
     *
     * @throws SchemaException
     */
    private function populateMultiTypeProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        string $propertyName,
        JsonSchema $propertySchema,
        array $types,
        ?PropertyInterface $objectVariant = null,
        bool $objectClassReferencesTheDefinition = false,
    ): void {
        $json             = $propertySchema->getJson();
        $required         = $property->isRequired();
        $isArrayItem      = $property->isArrayItem();
        $collectedTypes   = [];
        $memberProperties = [];
        $resolvedSubCount = 0;
        $totalSubCount    = count($types);

        // Strip the default from sub-schemas so that default handling runs only once via the
        // universal DefaultValueModifier below, which already handles the multi-type case.
        $subJson = $json;
        unset($subJson['default']);

        // When the multi-type property itself carries schema-root composition, the object
        // variant's sub-schema re-processes that same composition a second time as its own
        // nested class's schema-root composition - duplicating the composition already attached
        // once, correctly, to $property itself (finalizeMultiTypeProperty()). That one correct
        // copy needs the raw, not-yet-instantiated value to do its own branch matching, so below
        // we drop the object variant's own ObjectInstantiationDecorator and tell
        // MultiTypeCheckValidator to recognize an un-instantiated JSON-object-shaped array too.
        $hasSchemaLevelComposition = isset($json['oneOf'])
            || isset($json['anyOf'])
            || isset($json['allOf'])
            || isset($json['if'])
            // The composition of a referenced definition instantiates the object value as well
            || ($objectVariant !== null && !ObjectInstantiationDecorator::isAppliedTo($objectVariant));

        foreach ($types as $type) {
            $this->checkType($type, $schema);

            $subJson['type'] = $type;
            $subSchema       = $propertySchema->withJson($subJson);

            // For type=object, delegate to the same object path (processSchema + wireObjectProperty).
            // - The object variant is a class of its own: a `$ref` handed in for the type modifiers (the keywords next
            //   to a reference to a definition without a type, see withReference()) must not become the reference of
            //   the class root, which resolves it as the whole class and rejects a definition without an object.
            //   Keeping it was rejected for that reason; the validators of the definition are transferred to the
            //   property by the caller. A definition which holds a composition is the exception: the class keeps the
            //   reference and validates the composition on the data of the object, like the class of the object type
            //   next to the reference (see applyObjectTypeNextToAReferenceToAComposition()). Transferring the
            //   composition to the class of the object variant was rejected: the class is shared by every type list
            //   with the same keywords (it is built without the reference), each definition added its composition.
            // - The universal modifiers run once on the multi-type property (finalizeMultiTypeProperty()), like for
            //   the other variants: applying them to the object variant too was rejected, its validators are taken
            //   over by the multi-type property, so an enum or const violation was reported twice.
            // - The object variant of a referenced definition is copied: its decorators may be changed below, the
            //   definition is shared by every reference to it.
            $subProperty = match (true) {
                $type !== 'object' => $this->createSubTypeProperty(
                    $schemaProcessor,
                    $schema,
                    $propertyName,
                    $subSchema,
                    $type,
                    $required,
                    $isArrayItem,
                ),
                $objectVariant !== null => clone $objectVariant,
                default => $this->createObjectProperty(
                    $schemaProcessor,
                    $schema,
                    $propertyName,
                    $propertySchema->withJson(
                        $objectClassReferencesTheDefinition ? $subJson : array_diff_key($subJson, ['$ref' => true]),
                    ),
                    $required,
                    $isArrayItem,
                    applyUniversalModifiers: false,
                ),
            };

            $subProperty->onResolve(function () use (
                $property,
                $subProperty,
                $schemaProcessor,
                $schema,
                $propertySchema,
                $totalSubCount,
                $type,
                $hasSchemaLevelComposition,
                &$collectedTypes,
                &$memberProperties,
                &$resolvedSubCount,
            ): void {
                foreach ($subProperty->getValidators() as $validatorContainer) {
                    $validator = $validatorContainer->getValidator();

                    if ($validator instanceof TypeCheckInterface) {
                        array_push($collectedTypes, ...$validator->getTypes());
                        continue;
                    }

                    // `integer` and `number` register the same range keywords
                    if ($validator instanceof PropertyValidator && $validator->isDuplicateIn($property)) {
                        continue;
                    }

                    $property->addValidator(
                        $validator,
                        $validatorContainer->getPriority(),
                        $validatorContainer->getSourceKey(),
                    );
                }

                if ($type === 'object' && $hasSchemaLevelComposition) {
                    // Without this, $property would pre-instantiate the raw value via this
                    // variant's decorator before its own composition validator's instanceof
                    // checks ever run - see the $hasSchemaLevelComposition comment above.
                    $subProperty->filterDecorators(
                        static fn(PropertyDecoratorInterface $decorator): bool =>
                            !($decorator instanceof ObjectInstantiationDecorator),
                    );
                }

                // The object variant is transferred without decorators as well, a reference to the property looks it up
                // (see getObjectVariant())
                if ($subProperty->getDecorators() || $subProperty->getNestedSchema() !== null) {
                    $property->addDecorator(new PropertyTransferDecorator($subProperty));
                }

                $memberProperties[TypeConverter::jsonSchemaToPHP($type)] = $subProperty;

                if (++$resolvedSubCount < $totalSubCount || empty($collectedTypes)) {
                    return;
                }

                $this->finalizeMultiTypeProperty(
                    $property,
                    array_unique($collectedTypes),
                    $memberProperties,
                    $schemaProcessor,
                    $schema,
                    $propertySchema,
                    $hasSchemaLevelComposition,
                );
            });
        }
    }

    /**
     * Build a non-object sub-property for a multi-type array, applying only type-specific
     * modifiers (no universal 'any' modifiers — those run once on the parent after finalization).
     *
     * @throws SchemaException
     */
    private function createSubTypeProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        string $propertyName,
        JsonSchema $propertySchema,
        string $type,
        bool $required,
        bool $isArrayItem = false,
    ): Property {
        $subProperty = $this->buildProperty(
            $schemaProcessor,
            $propertyName,
            new PropertyType(TypeConverter::jsonSchemaToPHP($type)),
            $propertySchema,
            $required,
            $isArrayItem,
        );

        $this->applyModifiers($schemaProcessor, $schema, $subProperty, $propertySchema, anyOnly: false, typeOnly: true);

        return $subProperty;
    }

    /**
     * Called once all sub-properties of a multi-type property have resolved.
     * Adds the consolidated MultiTypeCheckValidator, sets the union PropertyType,
     * attaches the type-hint decorator, and runs universal modifiers.
     *
     * @param string[]                         $collectedTypes
     * @param array<string, PropertyInterface> $memberProperties          PHP type => the sub-property declaring it
     * @param bool                             $hasSchemaLevelComposition True when this property's own JSON carries
     *                                                                    oneOf/anyOf/allOf/if - see the matching flag
     *                                                                    in createMultiTypeProperty().
     *
     * @throws SchemaException
     */
    private function finalizeMultiTypeProperty(
        PropertyInterface $property,
        array $collectedTypes,
        array $memberProperties,
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        JsonSchema $propertySchema,
        bool $hasSchemaLevelComposition = false,
    ): void {
        $hasNull      = in_array('null', $collectedTypes, true);
        $nonNullTypes = array_values(array_filter(
            $collectedTypes,
            static fn(string $type): bool => $type !== 'null',
        ));

        $allowImplicitNull = $schemaProcessor->getGeneratorConfiguration()->isImplicitNullAllowed()
            && !$property->isRequired();

        $property->addValidator(
            (new MultiTypeCheckValidator(
                $collectedTypes,
                $property,
                $allowImplicitNull,
                $hasSchemaLevelComposition,
            ))->withJsonPointer($propertySchema->getPointer() . '/type'),
            2,
        );

        if ($nonNullTypes) {
            $property->setType(
                new PropertyType($nonNullTypes, $hasNull ? true : null),
                new PropertyType($nonNullTypes, $hasNull ? true : null),
            );
        }

        // The sub-properties annotate the members of the union they declare, e.g. an array by its items. The members
        // are taken from the type when the hint is rendered, so a later change of the type (a filter's output type,
        // a narrowed number, the type of another composition branch) is annotated as well. Rejected: adding the hints
        // of the sub-properties to the type names announced the plain array next to its items ("array|string[]");
        // replacing the type names by the hints the sub-properties had at this point dropped the later changes.
        $property->addTypeHintDecorator(new UnionMemberTypeHintDecorator($property, $memberProperties));

        $this->applyModifiers($schemaProcessor, $schema, $property, $propertySchema, true);
    }

    /**
     * Wire the outer property for a nested object: add the type-check validator and instantiation
     * linkage. Schema-targeting modifiers are intentionally NOT run here because processSchema
     * already applied them to the nested schema.
     *
     * @throws SchemaException
     */
    private function wireObjectProperty(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        (new TypeCheckModifier(TypeConverter::jsonSchemaToPHP('object')))->modify(
            $schemaProcessor,
            $schema,
            $property,
            $propertySchema,
        );

        (new ObjectModifier())->modify($schemaProcessor, $schema, $property, $propertySchema);
    }

    /**
     * Run Draft modifiers for the given property.
     *
     * By default all covered types (type-specific + 'any') run. Pass $anyOnly=true to run
     * only the 'any' entry (used for object outer-property universal keywords), or $typeOnly=true
     * to run only type-specific entries (used for multi-type sub-properties).
     *
     * @throws SchemaException
     */
    private function applyModifiers(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
        bool $anyOnly = false,
        bool $typeOnly = false,
    ): void {
        $type       = $propertySchema->getJson()['type'] ?? 'any';
        $builtDraft = $schemaProcessor->getGeneratorConfiguration()->getBuiltDraft($propertySchema);

        // For untyped properties ('any'), only run the 'any' entry — getCoveredTypes('any')
        // returns all types, which would incorrectly apply type-specific modifiers.
        $coveredTypes = $type === 'any'
            ? array_filter(
                $builtDraft->getCoveredTypes('any'),
                static fn($draftType) => $draftType->getType() === 'any',
            )
            : $builtDraft->getCoveredTypes($type);

        foreach ($coveredTypes as $coveredType) {
            $isAnyEntry = $coveredType->getType() === 'any';

            if ($anyOnly && !$isAnyEntry) {
                continue;
            }

            if ($typeOnly && $isAnyEntry) {
                continue;
            }

            foreach ($coveredType->getModifiers() as $modifier) {
                $this->runModifier($modifier, $schemaProcessor, $schema, $property, $propertySchema);
            }
        }
    }

    /**
     * Run a single Draft modifier and tag every validator it just added with its schema keyword so
     * FilterProcessor can later classify each validator as input-space or output-space relative to
     * a transforming filter. This must cover all Draft-registered validators — not only those known
     * to interact with filters today — because a custom Draft may register any validator factory
     * under any type, and the classification must work without enumerating individual keywords.
     *
     * @throws SchemaException
     */
    private function runModifier(
        ModifierInterface $modifier,
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        $countBefore = count($property->getValidators());
        $modifier->modify($schemaProcessor, $schema, $property, $propertySchema);

        if ($modifier instanceof AbstractValidatorFactory && ($modifierKey = $modifier->getKey()) !== null) {
            foreach (array_slice($property->getValidators(), $countBefore) as $validatorWrapper) {
                $validatorWrapper->setSource($modifierKey, $propertySchema);
            }
        }
    }

    /**
     * @throws SchemaException
     */
    private function checkType(mixed $type, Schema $schema): void
    {
        if (is_string($type)) {
            return;
        }

        throw new SchemaException(
            sprintf(
                'Invalid property type %s in file %s',
                $type,
                $schema->getJsonSchema()->getFile(),
            ),
            $schema->getJsonSchema(),
        );
    }
}
