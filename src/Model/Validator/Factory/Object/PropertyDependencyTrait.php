<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Object;

use LogicException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyProxy;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\AbstractComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\DeniedPropertyValidator;
use PHPModelGenerator\Model\Validator\DependencyPropertyConversionValidator;
use PHPModelGenerator\Model\Validator\PropertyDependencyValidator;
use PHPModelGenerator\Model\Validator\SchemaDependencyValidator;
use PHPModelGenerator\PropertyProcessor\Decorator\SchemaNamespaceTransferDecorator;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;

/**
 * Attaches a property or schema dependency (the 'dependencies' keyword) to a property.
 * Shared by PropertiesValidatorFactory and RequiredValidatorFactory, as a property's
 * 'dependencies' entry applies regardless of whether the property was declared in 'properties'
 * or only exists because it is listed in 'required'.
 */
trait PropertyDependencyTrait
{
    /**
     * @throws SchemaException
     */
    private function addDependencyValidator(
        PropertyInterface $property,
        JsonSchema $dependencyJsonSchema,
        SchemaProcessor $schemaProcessor,
        Schema $schema,
    ): void {
        if ($dependencyJsonSchema->isBooleanSchema()) {
            $this->addBooleanDependencyValidator($property, $dependencyJsonSchema, $schema);

            return;
        }

        $propertyDependency = true;

        foreach ($dependencyJsonSchema->getJson() as $index => $dependency) {
            if (!is_int($index) || !is_string($dependency)) {
                $propertyDependency = false;
                break;
            }
        }

        $dependencyPointer = $dependencyJsonSchema->getPointer();

        if ($propertyDependency) {
            $property->addValidator(
                (new PropertyDependencyValidator($property, $dependencyJsonSchema->getJson()))
                    ->withJsonPointer($dependencyPointer),
            );

            return;
        }

        // The dependency schema is validated against the object which holds the property, so an untyped dependency is
        // an object schema, and a type list which includes "object" is narrowed to "object": the other members of the
        // list can never apply. Rejecting such a type list was considered and dropped, as it refuses a valid schema
        // which behaves exactly like the narrowed one.
        $json = $dependencyJsonSchema->getJson();
        $declaredType = $json['type'] ?? null;
        if ($declaredType === null || (is_array($declaredType) && in_array('object', $declaredType, true))) {
            $dependencyJsonSchema = $dependencyJsonSchema->withJson(['type' => 'object'] + $json);
        }

        // The property name becomes part of a PHP class name, so every character PHP doesn't allow in an identifier
        // is dropped (credit-card => creditcard). Normalising the name like the property accessors (CreditCard) was
        // rejected: it would also rename the dependency classes of names which are valid identifiers already
        // (credit_card), whereas dropping the invalid characters only changes names which can't be rendered today.
        $dependencySchema = $schemaProcessor->processSchema(
            $dependencyJsonSchema,
            $schema->getClassPath(),
            sprintf(
                '%s_%s_Dependency',
                $schema->getClassName(),
                preg_replace('/[^a-zA-Z0-9_\x80-\xff]/', '', $property->getName()),
            ),
            $schema->getSchemaDictionary(),
        );

        // processSchema() skips a schema which neither declares "type": "object" nor carries a composition or a
        // reference, so only a dependency whose declared type excludes "object" ends up here. Such a schema is valid
        // JSON Schema: no object satisfies it, so it forbids the property. The generator doesn't map it onto the
        // denial of a `false` dependency, as a type which can never apply is far more likely a mistake than a way to
        // forbid the property, so it is rejected as unsupported, pointing at `false` as the explicit spelling.
        if ($dependencySchema === null) {
            throw new SchemaException(
                sprintf(
                    "Schema dependency of property '%s' in file %s declares %s, which the object holding the property"
                        . ' can never satisfy: a schema dependency which only forbids the property is not supported,'
                        . ' declare the dependency as false instead',
                    $property->getName(),
                    $dependencyJsonSchema->getFile(),
                    $this->formatDeclaredTypes($dependencyJsonSchema->getJson()['type']),
                ),
                $dependencyJsonSchema,
            );
        }

        $property->addValidator(
            (new SchemaDependencyValidator($schemaProcessor, $property, $dependencySchema))
                ->withJsonPointer($dependencyPointer),
        );
        $schema->addNamespaceTransferDecorator(new SchemaNamespaceTransferDecorator($dependencySchema));

        $this->transferDependentPropertiesToBaseSchema(
            $dependencySchema,
            $schema,
            $schemaProcessor,
            $property->getName(),
        );

        // The dependent subschema is a positive applicator at the same instance location as the
        // schema that declares it, so whatever it evaluates is evaluated there too and a sibling
        // `unevaluatedProperties` must credit it — while the trigger property is present.
        $schema->addDependentEvaluatedProperties(
            $property->getName(),
            array_map(strval(...), array_keys($json['properties'] ?? [])),
            isset($json['additionalProperties']) && $json['additionalProperties'] !== false,
        );

        $this->recordDependentContributionShortfall($schema, $property, $json);
    }

    /**
     * The names a dependent subschema contributes are read from its own `properties`, which is
     * every name it declares directly but nothing it reaches through a composition or a reference,
     * and nothing its `patternProperties` match — a pattern match is only credited through the
     * enclosing class's own `_patternProperties` record, which the dependent subschema's pattern
     * validator never writes (see Schema::addDependentEvaluatedProperties()).
     *
     * The reach-through gap cannot be closed the way the enclosing schema's own compositions are,
     * by reading their outcome back at runtime: the dependency validator runs during the trigger
     * property's validation pass, which is *after* the post-composition phase where
     * unevaluatedProperties evaluates, so no dependency result exists yet when the accumulator is
     * built. Harvesting the nested names statically instead is only sound for a conjunctive
     * `allOf`; for `anyOf`, `oneOf` and `if`/`then`/`else` it would credit branches that never
     * ran — the exact over-crediting the branch classes' runtime slots exist to avoid. So the
     * shortfall is reported rather than papered over: the effect is over-rejection of a spec-valid
     * instance, which is loud at runtime, and the warning names where it comes from.
     *
     * Only recorded here. Whether an accumulator consults this schema is not known yet — a
     * composition branch gets its accumulator from the schema it belongs to, and the draft decides
     * whether `unevaluatedProperties` exists at all — so UnevaluatedPropertiesPostProcessor reports
     * it once it does. Deciding by the schema's own `unevaluatedProperties` key at this point missed
     * every branch and warned on drafts which ignore the keyword.
     *
     * @param array<string, mixed> $dependentJson The dependent subschema as written
     */
    private function recordDependentContributionShortfall(
        Schema $schema,
        PropertyInterface $property,
        array $dependentJson,
    ): void {
        $uncreditedKeywords = array_values(array_filter(
            ['allOf', 'anyOf', 'oneOf', 'if', '$ref'],
            static fn(string $keyword): bool => array_key_exists($keyword, $dependentJson),
        ));

        // Declared directly, so not a reach-through, but uncredited all the same. An empty list
        // evaluates nothing and is not worth a warning.
        if (($dependentJson['patternProperties'] ?? []) !== []) {
            $uncreditedKeywords[] = 'patternProperties';
        }

        if ($uncreditedKeywords !== []) {
            $schema->addDependentContributionShortfall($property->getName(), $uncreditedKeywords);
        }
    }

    /**
     * A dependency which is `true` imposes nothing. A dependency which is `false` can't be satisfied by any object that
     * contains the property, so the property must not be provided at all: the presence of the key in the model data is
     * denied exactly like the `false` entry of `properties` does, which doesn't depend on the value (also not on a null
     * which implicit null treats as absent). A required property would never be valid, which is rejected like the
     * required property of a `false` entry in `properties`.
     *
     * @throws SchemaException
     */
    private function addBooleanDependencyValidator(
        PropertyInterface $property,
        JsonSchema $dependencyJsonSchema,
        Schema $schema,
    ): void {
        if ($dependencyJsonSchema->getBooleanValue()) {
            return;
        }

        if ($property->isRequired()) {
            throw new SchemaException(
                sprintf(
                    "Property '%s' has the dependency false and must not be provided, but is also listed as required"
                        . " in file %s",
                    $property->getName(),
                    $dependencyJsonSchema->getFile(),
                ),
                $dependencyJsonSchema,
            );
        }

        $schema->addBaseValidator(
            (new DeniedPropertyValidator(
                new Property($property->getName(), null, $dependencyJsonSchema->withJson([])),
            ))->withJsonPointer($dependencyJsonSchema->getPointer()),
        );
    }

    private function formatDeclaredTypes(mixed $declaredType): string
    {
        $types = array_map(
            static fn(mixed $type): string => is_string($type) ? $type : (string) json_encode($type),
            (array) $declaredType,
        );

        return sprintf("the %s '%s'", count($types) === 1 ? 'type' : 'types', implode("', '", $types));
    }

    /**
     * The transferred properties never validate: the dependency schema validates the data if its trigger is present.
     * Their value is converted by a DependencyPropertyConversionValidator instead, like the dependency schema declares
     * the property, whenever the declaration holds - also without the trigger: a value which is valid for the
     * declaration is exactly the value a property of the base schema with that declaration would hold. Keeping the
     * decorators of the declaration on the transferred property was rejected: they convert without validating, so an
     * object was instantiated (and rejected with an error) although the dependency doesn't apply, and an invalid
     * value of an active dependency was reported twice.
     *
     * A property which is declared by the base schema keeps the declaration of the base schema, independent of the
     * order of the properties. A property declared by several dependency schemas is transferred once, the conversion
     * knows every declaring dependency.
     *
     * A property referencing a definition is detached from the definition first: the transferred property is changed
     * and a change of the shared property would show up in every property referencing the definition. The reference
     * may belong to a definition which is still being created (the dependency schema refers to the definition owning
     * the dependency): the transferred property is registered at once and changed as soon as the reference is
     * resolved. Registering the transferred property when the reference is resolved was rejected: the property would
     * be missing from the schema until then.
     *
     * @throws SchemaException
     */
    private function transferDependentPropertiesToBaseSchema(
        Schema $dependencySchema,
        Schema $schema,
        SchemaProcessor $schemaProcessor,
        string $trigger,
    ): void {
        $conversions = [];

        foreach ($dependencySchema->getProperties() as $dependencyProperty) {
            $propertyName = $dependencyProperty->getName();
            $conversion = DependencyPropertyConversionValidator::of($schema, $propertyName);

            if ($conversion === null) {
                // A property registered already (by the base schema or by a composition) keeps its declaration, the
                // transferred property only merges into it: only a new property is converted.
                $isNewProperty = $schema->getProperty($propertyName) === null;

                $transferredProperty = $dependencyProperty instanceof PropertyProxy
                    ? $dependencyProperty->detach()
                    : clone $dependencyProperty;

                $conversion = $isNewProperty ? new DependencyPropertyConversionValidator($transferredProperty) : null;

                $removeDeclaration = static function () use ($transferredProperty, $conversion): void {
                    $transferredProperty
                        ->setRequired(false)
                        ->setType(null)
                        ->filterValidators(static fn(): bool => false)
                        ->filterDecorators(static fn(): bool => false);

                    if ($conversion !== null) {
                        $transferredProperty->addValidator($conversion, 0);
                    }
                };

                // Registered before the property is added to the schema: the callbacks of the schema (which count the
                // resolved properties) must see the changed property.
                $dependencyProperty instanceof PropertyProxy
                    ? $transferredProperty->onResolve($removeDeclaration)
                    : $removeDeclaration();

                // Registered as a transferred property (not as a property of the base schema): a property which the
                // base schema declares takes precedence, see PropertyMerger::merge().
                $schema->addProperty($transferredProperty, SchemaDependencyValidator::class);
            }

            if ($conversion !== null) {
                $conversion->addDeclaration($trigger);
                $conversions[$propertyName] = $conversion;
            }
        }

        if ($conversions === []) {
            return;
        }

        // The declarations are known once the properties of the dependency schema are resolved (a dependency schema
        // may reference a definition which is still being processed).
        $dependencySchema->onAllPropertiesResolved(
            function () use ($dependencySchema, $schema, $schemaProcessor, $trigger, $conversions): void {
                $this->addDependencyProbes($dependencySchema, $schema, $schemaProcessor, $trigger, $conversions);
            },
        );
    }

    /**
     * Generates the probe classes of a dependency schema: a class which declares the properties of the dependency
     * schema with the declaration of the dependency schema, and nothing else (no required properties, no other
     * keyword of the object). An instance of the probe created from a single value converts the value exactly like
     * the dependency schema converts it, if the declaration holds.
     *
     * The declarations are inlined into the probe. A declaration located in another file than the dependency schema
     * (a dependency schema referencing another file, or an allOf branch referencing one) is resolved against the
     * definitions of its own file, so the declarations of each file get a probe of their own.
     *
     * @param array<string, DependencyPropertyConversionValidator> $conversions
     *
     * @throws SchemaException
     */
    private function addDependencyProbes(
        Schema $dependencySchema,
        Schema $schema,
        SchemaProcessor $schemaProcessor,
        string $trigger,
        array $conversions,
    ): void {
        $declarationsByFile = [];
        $settledDeclarations = [];

        foreach (array_keys($conversions) as $propertyName) {
            $declaration = $this->findUnambiguousDeclaration($dependencySchema, (string) $propertyName)
                ?? $dependencySchema->getProperty((string) $propertyName);

            if ($declaration instanceof PropertyInterface) {
                $declarationsByFile[$declaration->getJsonSchema()->getFile()][(string) $propertyName] = $declaration;
            }
        }

        foreach ($declarationsByFile as $file => $declarations) {
            // Located at the dependency schema, which names the probe. The location of a declaration in another file
            // isn't used: a declaration inside a definition would name the probe like the definition, so the probes of
            // the files of one dependency schema would collide.
            $dependencyJsonSchema = $dependencySchema->getJsonSchema();
            [$anchor, $dictionary] = $file === $dependencyJsonSchema->getFile()
                ? [$dependencyJsonSchema, $dependencySchema->getSchemaDictionary()]
                : [
                    reset($declarations)->getJsonSchema()->withPointer($dependencyJsonSchema->getPointer()),
                    // The file of a declaration is registered as processed before a schema of the file is resolved
                    // (SchemaProcessor::generateModel(), the external schema of SchemaDefinitionDictionary). Skipping
                    // the declaration was rejected: the property would silently stay unconverted.
                    $schemaProcessor->getProcessedFileSchema($file)?->getSchemaDictionary()
                        ?? throw new LogicException("The file '$file' of a dependency declaration wasn't processed"),
                ];

            $probe = $schemaProcessor->processSchema(
                $anchor->withJson([
                    'type' => 'object',
                    'properties' => array_map(
                        // The dependencies of a property inside the dependency schema validate the dependency schema
                        // (the object), they aren't part of the declaration of the property.
                        static fn(PropertyInterface $declaration): array =>
                            array_diff_key($declaration->getJsonSchema()->getJson(), ['_dependencies' => true]),
                        $declarations,
                    ),
                ]),
                $schema->getClassPath(),
                sprintf(
                    '%s_%s_DependencyProperties',
                    $schema->getClassName(),
                    preg_replace('/[^a-zA-Z0-9_\x80-\xff]/', '', $trigger),
                ),
                $dictionary,
            );

            foreach ($declarations as $propertyName => $declaration) {
                // Keyed with the references located by the dictionary of the declaration's file. Not by the text of
                // the declaration: two dependency schemas in different files may declare the property with the same
                // reference text, e.g. '#/definitions/item', which points to a different schema in each file.
                $settledDeclarations[$propertyName] = [
                    $probe,
                    $schemaProcessor->getDeduplicationKey($declaration->getJsonSchema(), $dictionary),
                ];
            }
        }

        // Every declaration is settled, also one without a probe: the conversion waits for each declaring dependency
        foreach ($conversions as $propertyName => $conversion) {
            $conversion->settleDeclaration($trigger, ...($settledDeclarations[$propertyName] ?? [null, null]));
        }
    }

    /**
     * The single declaration of the property inside the schema: a declaration in the properties of the schema or in
     * an allOf branch, which always applies, also nested. False if the schema declares the property more than once or
     * inside an anyOf, oneOf, if/then/else or not branch: whether such a declaration applies depends on the whole
     * object, so it can't convert a single value. Null if the schema doesn't declare the property itself (e.g. it
     * takes it over from a referenced schema).
     */
    private function findUnambiguousDeclaration(Schema $schema, string $propertyName): PropertyInterface|false|null
    {
        $declarations = $schema->isRootRegistered($propertyName) ? [$schema->getProperty($propertyName)] : [];

        foreach ($schema->getBaseValidators() as $validator) {
            if (!$validator instanceof AbstractComposedPropertyValidator) {
                continue;
            }

            foreach ($validator->getComposedProperties() as $branch) {
                $branchSchema = $branch->getNestedSchema();

                if ($branchSchema?->getProperty($propertyName) === null) {
                    continue;
                }

                if (!$validator->isAllOf()) {
                    return false;
                }

                $branchDeclaration = $this->findUnambiguousDeclaration($branchSchema, $propertyName)
                    ?? $branchSchema->getProperty($propertyName);

                if ($branchDeclaration === false) {
                    return false;
                }

                $declarations[] = $branchDeclaration;
            }
        }

        return match (count($declarations)) {
            0 => null,
            1 => $declarations[0],
            default => false,
        };
    }
}
