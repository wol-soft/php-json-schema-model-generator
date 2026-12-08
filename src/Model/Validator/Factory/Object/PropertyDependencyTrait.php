<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Object;

use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyProxy;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\DeniedPropertyValidator;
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

        $this->transferDependentPropertiesToBaseSchema($dependencySchema, $schema);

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
     * The transferred properties neither validate nor transform: the dependency schema only validates the data (also
     * with its filters, which keep running inside the dependency schema). A property which is declared by the base
     * schema keeps the declaration of the base schema, independent of the order of the properties.
     *
     * A property referencing a definition is detached from the definition first: the transferred property is changed
     * and a change of the shared property would show up in every property referencing the definition. The reference
     * may belong to a definition which is still being created (the dependency schema refers to the definition owning
     * the dependency): the transferred property is registered at once and changed as soon as the reference is
     * resolved. Registering the transferred property when the reference is resolved was rejected: the property would
     * be missing from the schema until then.
     */
    private function transferDependentPropertiesToBaseSchema(Schema $dependencySchema, Schema $schema): void
    {
        foreach ($dependencySchema->getProperties() as $dependencyProperty) {
            $transferredProperty = $dependencyProperty instanceof PropertyProxy
                ? $dependencyProperty->detach()
                : clone $dependencyProperty;

            $removeValidation = static fn(): PropertyInterface => $transferredProperty
                ->setRequired(false)
                ->setType(null)
                ->filterValidators(static fn(): bool => false);

            // Registered before the property is added to the schema: the callbacks of the schema (which count the
            // resolved properties) must see the changed property.
            $dependencyProperty instanceof PropertyProxy
                ? $transferredProperty->onResolve($removeValidation)
                : $removeValidation();

            // Registered as a transferred property (not as a property of the base schema): a property which the base
            // schema declares takes precedence, see PropertyMerger::merge().
            $schema->addProperty($transferredProperty, SchemaDependencyValidator::class);
        }
    }
}
