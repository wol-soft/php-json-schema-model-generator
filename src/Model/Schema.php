<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model;

use PHPModelGenerator\Attributes\Deprecated;
use PHPModelGenerator\Attributes\JsonPointer;
use PHPModelGenerator\Attributes\JsonSchema as JsonSchemaAttribute;
use PHPModelGenerator\Attributes\Source;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Interfaces\JSONModelInterface;
use PHPModelGenerator\Model\Attributes\AttributesTrait;
use PHPModelGenerator\Model\Attributes\PhpAttribute;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyProxy;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchemaTrait;
use PHPModelGenerator\Model\SchemaDefinition\ResolvedDefinitionsCollection;
use PHPModelGenerator\Model\SchemaDefinition\SchemaDefinitionDictionary;
use PHPModelGenerator\Model\Validator\AbstractComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\AdditionalPropertiesValidator;
use PHPModelGenerator\Model\Validator\DependencyValidatorInterface;
use PHPModelGenerator\Model\Validator\PatternPropertiesValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\Model\Validator\SchemaDependencyValidator;
use PHPModelGenerator\Model\Validator\Factory\Composition\AllOfValidatorFactory;
use PHPModelGenerator\PropertyProcessor\Decorator\SchemaNamespaceTransferDecorator;
use PHPModelGenerator\SchemaProcessor\Hook\SchemaHookInterface;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\PcrePattern;
use PHPModelGenerator\Utils\PropertyMerger;

class Schema
{
    use JsonSchemaTrait;
    use AttributesTrait;

    /** @var string */
    protected $description;

    /** @var string[] */
    protected $traits = [];
    /** @var string[] */
    protected $interfaces = [];
    /** @var PropertyInterface[] The properties which are part of the class */
    protected $properties = [];
    /** @var MethodInterface[] */
    protected $methods = [];

    /** @var PropertyValidatorInterface[] A Collection of validators which must be applied
     *                                    before adding properties to the model
     */
    protected $baseValidators = [];
    /** @var PropertyValidatorInterface[] Validators that run after all composition validators */
    private array $postCompositionValidators = [];
    /** @var string[] */
    protected $usedClasses = [];
    /** @var SchemaNamespaceTransferDecorator[] */
    protected $namespaceTransferDecorators = [];
    /** @var SchemaHookInterface[] */
    protected $schemaHooks = [];

    protected SchemaDefinitionDictionary $schemaDefinitionDictionary;

    private int $resolvedProperties = 0;
    /** @var callable[] */
    private array $onAllPropertiesResolvedCallbacks = [];

    private const INTERNAL_PROPERTY_SLOT_PREFIX = "\0internal\0";

    /** The steps which still add content to the schema, see startCreation() */
    private int $pendingCreationSteps = 0;

    private int $pendingTakeOvers = 0;

    /** @var (callable(): void)[] */
    private array $afterTakeOverCallbacks = [];

    /** @var array<string, true> */
    private array $rootRegisteredPropertyNames = [];

    /** @var array<string, true> Used as a set; see addUnconditionallyEvaluatedPropertyName() */
    private array $unconditionallyEvaluatedPropertyNames = [];
    /** @var array<string, true> Used as a set; see addUnconditionallyEvaluatedPropertyPattern() */
    private array $unconditionallyEvaluatedPropertyPatterns = [];

    private bool $claimsEveryKeyThroughReference = false;

    /**
     * @var array<string, array{names: string[], claimsEveryKey: bool}>
     *      Keyed by the trigger property name; see addDependentEvaluatedProperties()
     */
    private array $dependentEvaluatedProperties = [];

    /** @var array<int, array{trigger: string, keywords: string[]}> See addDependentContributionShortfall() */
    private array $dependentContributionShortfalls = [];

    /**
     * Maps the lowercased attribute → raw property name and attribute; used to detect property-vs-property
     * collisions
     *
     * @var array<string, array{name: string, attribute: string}>
     */
    private array $attributeIndex = [];

    /**
     * @var array<string, true> Internal accessor-cache fields that must be cleared before
     *                          populate() runs so a stale cached accessor instance isn't reused
     *                          after the underlying storage changes.
     */
    private array $accessorCacheProperties = [];

    /** @var array<string, int> Number of times each candidate method name has been reserved */
    private array $reservedMethodNames = [];

    /** @var array<string, true> The method names reserved by this schema or claimed by another schema */
    private array $occupiedMethodNames = [];

    /** @var array<string, array{Schema, string}[]> The names other schemas claimed, per name they reserved */
    private array $methodNameClaims = [];

    private PropertyMerger $propertyMerger;

    public function __construct(
        protected string $targetFileName,
        protected string $classPath,
        protected string $className,
        JsonSchema $schema,
        ?SchemaDefinitionDictionary $dictionary = null,
        protected bool $initialClass = false,
        ?GeneratorConfiguration $generatorConfiguration = null,
    ) {
        $this->jsonSchema = $schema;
        $this->schemaDefinitionDictionary = $dictionary ?? new SchemaDefinitionDictionary($schema);
        $this->description = $schema->getJson()['description'] ?? '';
        $this->propertyMerger = new PropertyMerger($generatorConfiguration);

        $this
            ->addInterface(JSONModelInterface::class)
            ->addAttribute(
                new PhpAttribute(JsonPointer::class, [$schema->getPointer()]),
                $generatorConfiguration,
                PhpAttribute::JSON_POINTER,
            )
            ->addAttribute(
                new PhpAttribute(
                    JsonSchemaAttribute::class,
                    [empty($schema->getJson()) ? '{}' : json_encode($schema->getJson())],
                ),
                $generatorConfiguration,
                PhpAttribute::JSON_SCHEMA,
            )
            ->addAttribute(
                new PhpAttribute(Source::class, [$schema->getFile()]),
                $generatorConfiguration,
                PhpAttribute::SOURCE,
            );

        if (isset($schema->getJson()['deprecated']) && $schema->getJson()['deprecated'] === true) {
            $this->addAttribute(
                new PhpAttribute(Deprecated::class),
                $generatorConfiguration,
                PhpAttribute::DEPRECATED,
            );
        }
    }

    public function getTargetFileName(): string
    {
        return $this->targetFileName;
    }

    public function getClassName(): string
    {
        return $this->className;
    }

    public function getClassPath(): string
    {
        return $this->classPath;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    /**
     * A schema in creation may have resolved every property registered up to now, the callback has to see all of them.
     */
    public function onAllPropertiesResolved(callable $callback): self
    {
        $this->pendingCreationSteps === 0 && $this->resolvedProperties === count($this->properties)
            ? $callback()
            : $this->onAllPropertiesResolvedCallbacks[] = $callback;

        return $this;
    }

    /**
     * Start a step which adds content (properties, validators) to the schema. A schema which references itself is
     * reachable before it is complete, so a reader which copies the content waits for the last step, see
     * onAllPropertiesResolved().
     */
    public function startCreation(): void
    {
        $this->pendingCreationSteps++;
    }

    public function finishCreation(): void
    {
        $this->pendingCreationSteps--;

        $this->callOnAllPropertiesResolvedCallbacks();
    }

    /**
     * Copy content of a referenced schema into this schema as soon as the referenced schema is complete. This schema
     * isn't complete before, either.
     *
     * Copying immediately was rejected: a reference inside the definition it references (`{"children": {"items":
     * {"$ref": <the definition>, "minProperties": 1}}, "name": ...}`) copied the definition without the content which
     * follows the reference, the copy accepted every `name`.
     */
    public function takeOver(Schema $referencedSchema, callable $copy): void
    {
        $this->startCreation();
        $this->pendingTakeOvers++;

        $referencedSchema->onAllPropertiesResolved(function () use ($copy): void {
            $copy();

            if (--$this->pendingTakeOvers === 0) {
                foreach ($this->afterTakeOverCallbacks as $callback) {
                    $callback();
                }

                $this->afterTakeOverCallbacks = [];
            }

            $this->finishCreation();
        });
    }

    /**
     * Run the callback as soon as the content of the referenced schema is copied, immediately if there is none to wait
     * for (see takeOver()). The schema isn't complete before.
     */
    public function afterTakeOver(callable $callback): void
    {
        $this->pendingTakeOvers === 0
            ? $callback()
            : $this->afterTakeOverCallbacks[] = $callback;
    }

    /**
     * @return PropertyInterface[]
     */
    public function getProperties(): array
    {
        $hasSchemaDependencyValidator = static function (PropertyInterface $property): bool {
            // A reference to a definition which is still being created has no validators yet.
            if ($property instanceof PropertyProxy && !$property->isResolved()) {
                return false;
            }

            foreach ($property->getValidators() as $validator) {
                if ($validator->getValidator() instanceof SchemaDependencyValidator) {
                    return true;
                }
            }

            return false;
        };

        // Order the properties to make sure properties with a SchemaDependencyValidator are validated at the beginning
        // of the validation process for correct exception order of the messages.
        // uasort preserves the string keys (property names) that getProperty() relies on;
        // usort would reindex to 0,1,2,... and break all subsequent name-based lookups.
        uasort(
            $this->properties,
            static function (
                PropertyInterface $property,
                PropertyInterface $comparedProperty,
            ) use ($hasSchemaDependencyValidator): int {
                $propertyHasSchemaDependencyValidator = $hasSchemaDependencyValidator($property);
                $comparedPropertyHasSchemaDependencyValidator = $hasSchemaDependencyValidator($comparedProperty);
                return $comparedPropertyHasSchemaDependencyValidator <=> $propertyHasSchemaDependencyValidator;
            },
        );

        return $this->properties;
    }

    /**
     * @param string|null $compositionProcessor The FQCN of the composition processor (or of another component which
     *                                           transfers the property from a nested schema, e.g. the schema
     *                                           dependency validator) transferring this property, or null when the
     *                                           property is declared by this schema itself.
     * @param JsonSchema|null $rebuildFrom See PropertyMerger::merge()'s docblock. Only meaningful together with
     *                                     $schemaProcessor; both are forwarded as-is.
     *
     * @throws SchemaException
     */
    public function addProperty(
        PropertyInterface $property,
        ?string $compositionProcessor = null,
        ?JsonSchema $rebuildFrom = null,
        ?SchemaProcessor $schemaProcessor = null,
    ): self {
        $slot = $this->getPropertySlot($property);

        if (!isset($this->properties[$slot])) {
            // Register by name immediately — the name is always held locally on the property
            // or proxy, independent of whether the proxy's target is resolved yet.
            $this->properties[$slot] = $property;

            if ($compositionProcessor === null && $slot === $property->getName()) {
                $this->rootRegisteredPropertyNames[$property->getName()] = true;
            }

            // getAttribute() → isInternal() delegates to getProperty() on a PropertyProxy, which
            // returns null while the proxy's target is a dummy placeholder during recursive $ref
            // resolution. Defer the attribute-collision check until the proxy is resolved — at
            // that point the underlying property is guaranteed to be populated. For already-resolved
            // properties (all Property/BaseProperty subclasses call $this->resolve() in their
            // constructor) the closure is called immediately, preserving the existing behaviour.
            $registerAttribute = function () use ($property): void {
                $attribute = $property->getAttribute();

                // Indexed by the lowercased attribute - do NOT index by the exact attribute: the accessors
                // (getFooBar() / getFoobar()) are PHP method names which are case-insensitive, so attributes
                // differing only in case ('fooBar' and 'foobar') generate a class which can't be loaded.
                $existing = $this->attributeIndex[strtolower($attribute)] ?? null;
                if ($existing !== null && $existing['name'] !== $property->getName()) {
                    throw new SchemaException(
                        $existing['attribute'] === $attribute
                            ? sprintf(
                                "Property names '%s' and '%s' both normalize to attribute '%s' in file %s",
                                $existing['name'],
                                $property->getName(),
                                $attribute,
                                $this->jsonSchema->getFile(),
                            )
                            : sprintf(
                                "Property names '%s' and '%s' result in the attributes '%s' and '%s' whose "
                                    . 'accessor methods only differ in case in file %s',
                                $existing['name'],
                                $property->getName(),
                                $existing['attribute'],
                                $attribute,
                                $this->jsonSchema->getFile(),
                            ),
                        $property->getJsonSchema(),
                    );
                }

                $this->attributeIndex[strtolower($attribute)] = [
                    'name' => $property->getName(),
                    'attribute' => $attribute,
                ];
            };

            $property->isResolved() ? $registerAttribute() : $property->onResolve($registerAttribute);

            $property->onResolve($this->onPropertyResolved(...));

            return $this;
        }

        // The merge changes the registered property, other properties referencing the same definition must not be
        // affected.
        $this->detachSharedProperty($slot);

        $replacesExisting = $this->propertyMerger->merge(
            $this->properties[$slot],
            $property,
            is_a($compositionProcessor, AllOfValidatorFactory::class, true),
            $this->isRootRegistered($property->getName()),
            $rebuildFrom,
            $schemaProcessor,
            $this,
            $compositionProcessor === null,
        );

        if ($replacesExisting) {
            $this->replaceRegisteredProperty($property);
        }

        return $this;
    }

    /**
     * The key of the property in the property list. An internal property (the runtime state of the model, e.g. the
     * collected additional properties) is registered beside a property of the schema carrying the same name: the
     * attributes differ (the internal attribute is prefixed), so both must be kept. Keying the internal properties by
     * their plain name merged a property of the schema into the internal property (or the other way around).
     *
     * An unresolved property (a reference to a definition which is still being processed) can't be internal, its
     * internal flag isn't available yet.
     */
    private function getPropertySlot(PropertyInterface $property): string
    {
        return $property->isResolved() && $property->isInternal()
            ? self::INTERNAL_PROPERTY_SLOT_PREFIX . $property->getName()
            : $property->getName();
    }

    /**
     * Replaces the property registered under the name by a copy of its own if it is shared with other references to
     * the same definition: the first property referencing a definition is the property every other reference
     * (PropertyProxy) delegates to, so a change of a shared property would show up in every schema referencing the
     * definition. An unresolved property is kept, the resolution bookkeeping is bound to it.
     */
    private function detachSharedProperty(string $name): void
    {
        $existing = $this->properties[$name];

        if ($existing->isResolved() && $existing instanceof PropertyProxy) {
            $this->properties[$name] = $existing->detach();
        } elseif ($existing->isResolved() && ResolvedDefinitionsCollection::isShared($existing)) {
            $this->properties[$name] = clone $existing;
        }
    }

    /**
     * Applies a change which belongs to this schema only (e.g. a validator added because of the schema's own
     * 'required' keyword) to the property registered under the name, which must exist. A property recycled for several
     * references to the same definition is replaced by a copy of its own first, see detachSharedProperty().
     *
     * A reference to a definition which is still being processed (a recursive definition) is a PropertyProxy without a
     * property to delegate to. The change is applied as soon as the reference resolved. Queueing the change in the
     * proxy instead was rejected: the proxy can only delegate it to the property recycled for the definition, which is
     * exactly the shared property the change must not reach.
     *
     * @param callable(PropertyInterface): mixed $change
     */
    public function withOwnedProperty(string $name, callable $change): void
    {
        $apply = function () use ($name, $change): void {
            $this->detachSharedProperty($name);

            $change($this->properties[$name]);
        };

        $property = $this->properties[$name];

        $property instanceof PropertyProxy && !$property->isResolved()
            ? $property->onResolve($apply)
            : $apply();
    }

    /**
     * The slot keeps its position in the property order, the generated class lists the property where it was first
     * registered.
     */
    private function replaceRegisteredProperty(PropertyInterface $property): void
    {
        $slot = $this->getPropertySlot($property);
        $wasResolved = $this->properties[$slot]->isResolved();

        $this->properties[$slot] = $property;
        $this->rootRegisteredPropertyNames[$property->getName()] = true;

        // The resolution counter counts the slot, not the property: a replaced property which was resolved already
        // counted it, the replacement has to count it again once it resolves. The pending callback of an unresolved
        // replaced property counts the slot when that one resolves.
        if ($wasResolved && !$property->isResolved()) {
            $this->resolvedProperties--;
            $property->onResolve($this->onPropertyResolved(...));
        }
    }

    private function onPropertyResolved(): void
    {
        $this->resolvedProperties++;

        $this->callOnAllPropertiesResolvedCallbacks();
    }

    private function callOnAllPropertiesResolvedCallbacks(): void
    {
        if ($this->pendingCreationSteps === 0 && $this->resolvedProperties === count($this->properties)) {
            foreach ($this->onAllPropertiesResolvedCallbacks as $callback) {
                $callback();

                $this->onAllPropertiesResolvedCallbacks = [];
            }
        }
    }

    public function isRootRegistered(string $name): bool
    {
        return isset($this->rootRegisteredPropertyNames[$name]);
    }

    public function getProperty(string $name): ?PropertyInterface
    {
        return $this->properties[$name] ?? null;
    }

    /**
     * @return PropertyValidatorInterface[]
     */
    public function getBaseValidators(): array
    {
        return $this->baseValidators;
    }

    /**
     * The validators which record the matches of a schema pattern in the `_patternProperties` field. The field is
     * only written by these, so whether it is declared (PatternPropertiesPostProcessor) and whether the generated
     * code reads it unconditionally (PatternPropertiesAccessorPostProcessor) both follow from this list rather than
     * from the `patternProperties` keyword of the schema's own JSON: a base-level `$ref` transfers the referenced
     * schema's validators, and a keyword whose patterns are all boolean produces none.
     *
     * @return PatternPropertiesValidator[]
     */
    public function getPatternPropertiesValidators(): array
    {
        return array_values(array_filter(
            $this->baseValidators,
            static fn(PropertyValidatorInterface $validator): bool => $validator instanceof PatternPropertiesValidator,
        ));
    }

    /**
     * The validators which validate (and, once switched to collecting, store) the additional properties against a
     * schema. Together with the validator which stores them for a schema without one
     * (UpdateAdditionalPropertiesValidator) these are what writes the `_additionalProperties` field. Whether the
     * field is declared therefore follows from the validators and not from the `additionalProperties` keyword of
     * the schema's own JSON alone: a base-level `$ref` transfers the referenced schema's validators, so one can run
     * on a class whose own JSON never mentions the keyword.
     *
     * The transferred instance is the one the referenced schema owns and keeps its state (collecting, and the names
     * the referenced schema declares). Cloning it for the referencing class was rejected: its template values hold a
     * reference to the collecting flag, which a clone would keep sharing with the original.
     *
     * @return AdditionalPropertiesValidator[]
     */
    public function getAdditionalPropertiesValidators(): array
    {
        return array_values(array_filter(
            $this->baseValidators,
            static fn(PropertyValidatorInterface $validator): bool =>
                $validator instanceof AdditionalPropertiesValidator,
        ));
    }

    /**
     * The base validators except the compositions: they validate the object itself (e.g. additionalProperties,
     * maxProperties) and are rendered into _executeObjectValidators(). Keys are kept.
     *
     * @return PropertyValidatorInterface[]
     */
    public function getObjectValidators(): array
    {
        return array_filter(
            $this->baseValidators,
            static fn(PropertyValidatorInterface $validator): bool =>
                !is_a($validator, AbstractComposedPropertyValidator::class),
        );
    }

    /**
     * @return array<string, PropertyValidatorInterface[]> The dependency validators of the properties keyed by the
     *                                                     property name
     */
    public function getDependencyValidators(): array
    {
        $dependencyValidators = [];

        foreach ($this->properties as $property) {
            if ($property->isInternal()) {
                continue;
            }

            foreach ($property->getOrderedValidators() as $validator) {
                if ($validator instanceof DependencyValidatorInterface) {
                    $dependencyValidators[$property->getName()][] = $validator;
                }
            }
        }

        return $dependencyValidators;
    }

    /**
     * Records a property name this schema evaluates at its own instance location without any
     * runtime condition, even though the name does not appear in the schema's own `properties`
     * keyword. From Draft 2019-09 on a `$ref` applies alongside its siblings instead of replacing
     * them, and the referenced schema's properties are merged into this one — the merged names are
     * evaluated exactly as locally declared ones are, so `unevaluatedProperties` must credit them.
     *
     * Deliberately a dedicated channel rather than reading `getProperties()`: that list also holds
     * names transferred purely for accessibility from anyOf/oneOf/if branches, which are evaluated
     * only when their branch succeeds and must stay under the composition slots' runtime control.
     */
    public function addUnconditionallyEvaluatedPropertyName(string $propertyName): self
    {
        $this->unconditionallyEvaluatedPropertyNames[$propertyName] = true;

        return $this;
    }

    /**
     * The `patternProperties` counterpart of {@see addUnconditionallyEvaluatedPropertyName()}:
     * patterns merged in from a referenced schema, whose matches this schema evaluates too.
     */
    public function addUnconditionallyEvaluatedPropertyPattern(string $pattern): self
    {
        $this->unconditionallyEvaluatedPropertyPatterns[$pattern] = true;

        return $this;
    }

    /**
     * @return string[]
     */
    public function getUnconditionallyEvaluatedPropertyNames(): array
    {
        return array_keys($this->unconditionallyEvaluatedPropertyNames);
    }

    /**
     * @return string[]
     */
    public function getUnconditionallyEvaluatedPropertyPatterns(): array
    {
        return array_keys($this->unconditionallyEvaluatedPropertyPatterns);
    }

    /**
     * The defaults of the patterns which apply to a property of the given name, in the order of the patterns.
     *
     * The patterns are taken from the validators: the JSON of the schema doesn't contain the patterns of a definition
     * which applies through a `$ref` next to the other keywords. A map of the defaults by their pattern was rejected:
     * both sides of the reference may declare the same pattern with different defaults, which has to be reported as a
     * conflict.
     *
     * @return array<int, array{string, DefaultValue}> pairs of the pattern and its default
     */
    public function getPatternDefaults(string $propertyName): array
    {
        $patternDefaults = [];

        foreach ($this->getPatternPropertiesValidators() as $validator) {
            $default = $validator->getPatternSchema()->getJson()['default'] ?? null;

            if (
                $default !== null
                && preg_match(PcrePattern::fromSchemaPattern($validator->getPattern()), $propertyName)
            ) {
                $patternDefaults[] = [$validator->getPattern(), DefaultValue::fromValue($default)];
            }
        }

        return $patternDefaults;
    }

    /**
     * Adopts what a conjunctively-referenced schema evaluates. A `$ref` applies at the same
     * instance location as the schema carrying it, so from Draft 2019-09 on — where the reference
     * no longer replaces its siblings — the referenced schema's declarations are evaluated here
     * too and a sibling `unevaluatedProperties` must credit them.
     *
     * Reads the referenced schema's own JSON rather than its resolved property list: the list also
     * carries names its own composition branches contributed, which are conditional on those
     * branches succeeding and are accounted for through the base validators the merge transfers.
     * Its own unconditional set is carried over as well, so a chain of references still arrives
     * intact when an intermediate schema contributed nothing of its own.
     */
    public function adoptEvaluatedPropertiesOfReferencedSchema(Schema $referencedSchema): self
    {
        $referencedJson = $referencedSchema->getJsonSchema()->getJson();

        foreach (array_keys($referencedJson['properties'] ?? []) as $propertyName) {
            $this->addUnconditionallyEvaluatedPropertyName((string) $propertyName);
        }
        foreach ($referencedSchema->getUnconditionallyEvaluatedPropertyNames() as $propertyName) {
            $this->addUnconditionallyEvaluatedPropertyName($propertyName);
        }

        foreach (array_keys($referencedJson['patternProperties'] ?? []) as $pattern) {
            $this->addUnconditionallyEvaluatedPropertyPattern((string) $pattern);
        }
        foreach ($referencedSchema->getUnconditionallyEvaluatedPropertyPatterns() as $pattern) {
            $this->addUnconditionallyEvaluatedPropertyPattern($pattern);
        }

        // A non-false `additionalProperties` evaluates every key the referenced schema does not declare itself,
        // which together with its `properties` is every key of the instance — a claim of the same kind as the one
        // of a dependent subschema, and one no name list can express.
        if (
            (isset($referencedJson['additionalProperties']) && $referencedJson['additionalProperties'] !== false)
            || $referencedSchema->claimsEveryKeyThroughReference()
        ) {
            $this->claimsEveryKeyThroughReference = true;
        }

        return $this;
    }

    /**
     * Whether a referenced schema (directly or further down a chain of references) declares a non-false
     * `additionalProperties`, so that this schema evaluates every key of its instance. Rendered as an unconditional
     * short-circuit by the unevaluatedProperties check and by `_getEvaluatedProperties()`.
     */
    public function claimsEveryKeyThroughReference(): bool
    {
        return $this->claimsEveryKeyThroughReference;
    }

    /**
     * Records what the schema form of `dependencies` evaluates while its trigger property is
     * present on the instance. The dependent subschema applies at the same instance location as
     * the schema declaring it, so the names it claims are evaluated there — but only while the
     * trigger key is actually present, which is why this cannot join the unconditional set.
     *
     * There is deliberately no pattern list. A pattern match is credited only when the key is
     * recorded in the enclosing class's own `_patternProperties` with the value currently in the
     * model, and the dependent subschema's `PatternPropertiesValidator` writes that record into
     * the dependency schema's class instead. Handing the accumulator the regexes anyway would
     * promise a credit it can never give; crediting on the regex alone would credit a key whose
     * value failed the pattern's subschema, so an invalid instance would be accepted.
     *
     * @param string[] $names          Names the dependent subschema's `properties` declares
     * @param bool     $claimsEveryKey Whether it declares a non-false `additionalProperties`, which
     *                                 claims every remaining key rather than a nameable set
     */
    public function addDependentEvaluatedProperties(
        string $triggerPropertyName,
        array $names,
        bool $claimsEveryKey,
    ): self {
        $this->dependentEvaluatedProperties[$triggerPropertyName] = [
            'names' => $names,
            'claimsEveryKey' => $claimsEveryKey,
        ];

        return $this;
    }

    /**
     * The names of the dependent subschemas by their trigger property, for the triggers which have any. Both places
     * which render the dependent contribution (the unevaluatedProperties check and a branch class's
     * `_getEvaluatedProperties()`) read it from here, so they agree on what is credited.
     *
     * @return array<string, string[]>
     */
    public function getDependentEvaluatedNamesByTrigger(): array
    {
        return array_map(
            static fn(array $dependency): array => $dependency['names'],
            array_filter(
                $this->dependentEvaluatedProperties,
                static fn(array $dependency): bool => $dependency['names'] !== [],
            ),
        );
    }

    /**
     * The trigger properties whose dependent subschema claims every remaining key (a non-false
     * `additionalProperties`), which only holds while the trigger is present.
     *
     * @return string[]
     */
    public function getDependentAllKeysTriggerNames(): array
    {
        return array_map(
            strval(...),
            array_keys(array_filter(
                $this->dependentEvaluatedProperties,
                static fn(array $dependency): bool => $dependency['claimsEveryKey'],
            )),
        );
    }

    /**
     * Records that a dependent subschema evaluates properties through keywords the dependent contribution cannot
     * credit (see addDependentEvaluatedProperties()). Reported by the post processor once it knows whether an
     * unevaluatedProperties accumulator consults this schema; the schema itself cannot know yet, since a composition
     * branch gets its accumulator from the schema it belongs to.
     *
     * @param string[] $keywords
     */
    public function addDependentContributionShortfall(string $triggerPropertyName, array $keywords): self
    {
        $this->dependentContributionShortfalls[] = ['trigger' => $triggerPropertyName, 'keywords' => $keywords];

        return $this;
    }

    /**
     * Hands out the recorded shortfalls and forgets them, so each is reported once however many enclosing schemas
     * reach this schema.
     *
     * @return array<int, array{trigger: string, keywords: string[]}>
     */
    public function takeDependentContributionShortfalls(): array
    {
        $shortfalls = $this->dependentContributionShortfalls;
        $this->dependentContributionShortfalls = [];

        return $shortfalls;
    }

    /**
     * @return int[]
     */
    public function getCompositionValidatorKeys(): array
    {
        $keys = [];

        foreach ($this->baseValidators as $key => $validator) {
            if (is_a($validator, AbstractComposedPropertyValidator::class)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    public function addBaseValidator(PropertyValidatorInterface $baseValidator): self
    {
        $this->baseValidators[] = $baseValidator;

        return $this;
    }

    public function addPostCompositionValidator(PropertyValidatorInterface $postCompositionValidator): self
    {
        $this->postCompositionValidators[] = $postCompositionValidator;

        return $this;
    }

    /**
     * @return PropertyValidatorInterface[]
     */
    public function getPostCompositionValidators(): array
    {
        return $this->postCompositionValidators;
    }

    public function getSchemaDictionary(): SchemaDefinitionDictionary
    {
        return $this->schemaDefinitionDictionary;
    }

    /**
     * Add a class to the schema which is required
     */
    public function addUsedClass(string $fqcn): self
    {
        $this->usedClasses[] = trim($fqcn, '\\');

        return $this;
    }

    public function addNamespaceTransferDecorator(SchemaNamespaceTransferDecorator $decorator): self
    {
        $this->namespaceTransferDecorators[] = $decorator;

        return $this;
    }

    /**
     * @param Schema[] $visitedSchema
     *
     * @return string[]
     */
    public function getUsedClasses(array $visitedSchema = []): array
    {
        $usedClasses = $this->usedClasses;

        foreach ($this->namespaceTransferDecorators as $decorator) {
            $usedClasses = array_merge($usedClasses, $decorator->resolve(array_merge($visitedSchema, [$this])));
        }

        return $usedClasses;
    }

    /**
     * @param string $methodKey An unique key in the scope of the schema to identify the method
     */
    public function addMethod(string $methodKey, MethodInterface $method): self
    {
        $this->methods[$methodKey] = $method;

        return $this;
    }

    /**
     * @return MethodInterface[]
     */
    public function getMethods(): array
    {
        return $this->methods;
    }

    /**
     * Reserve a method name unique within this class. The first reservation of a candidate keeps
     * it unchanged; each further reservation of the same candidate gets a numeric suffix
     * (`_2`, `_3`, ...). Names are therefore a function of the candidates requested for this
     * class and their order only - never of object identity or of other classes generated in the
     * same run - so regenerating an unchanged schema reproduces the same names.
     */
    public function reserveMethodName(string $candidate): string
    {
        $this->reservedMethodNames[$candidate] = ($this->reservedMethodNames[$candidate] ?? 0) + 1;

        $methodName = $this->reservedMethodNames[$candidate] === 1
            ? $candidate
            : $candidate . '_' . $this->reservedMethodNames[$candidate];

        $this->occupiedMethodNames[$methodName] = true;

        return $methodName;
    }

    /**
     * The name under which this class holds a method whose name $reservingSchema reserved (see reserveMethodName()).
     * A class renders the methods of validators which other schemas created as well: the validators of a definition
     * of another file. Each schema reserves its names on its own, so two files holding a definition with the same JSON
     * reserve the same name, and a class rendering both called the method of the first one for both. The class gives
     * the method of another schema the first name derived from $candidate (the name $reservingSchema reserved the
     * method for, see reserveMethodName()) which is neither reserved by the class itself nor claimed by another
     * method: $candidate, then $candidate with the suffix _2, _3, ... A method claimed again gets the same name: the
     * validators which are bound to equally named properties share their method (see
     * ExtractedMethodValidator::withProperty()), a method derived from the method appends its suffix to the name (see
     * ReservedMethodName::withSuffix()). All names of the class are reserved before the first one is claimed, the
     * schemas are rendered once all of them are processed.
     *
     * Rejected alternatives: mixing the file and the JSON pointer of the definition into the reserved name, as the
     * file is an absolute path and the generated code would differ between two checkouts. Mixing the name of the class
     * of the reserving schema into the reserved name, as every file without a class of its own holds its definitions
     * in a placeholder class named ExternalSchema. Reserving the names for the whole generation run, as the names of
     * a class would shift with unrelated schemas processed earlier in the run. Claiming the name the method was
     * reserved under instead of the candidate, for the same reason: a file holding two definitions with the same JSON
     * reserves the names of both in the order the schemas of the run refer to them, the method of the definition a
     * class refers to was renamed when an unrelated schema referring to the other one was processed first.
     */
    public function claimMethodName(string $methodName, string $candidate, Schema $reservingSchema): string
    {
        if ($reservingSchema === $this) {
            return $methodName;
        }

        foreach ($this->methodNameClaims[$methodName] ?? [] as [$claimingSchema, $claimedMethodName]) {
            if ($claimingSchema === $reservingSchema) {
                return $claimedMethodName;
            }
        }

        $claimedMethodName = $candidate;

        for ($suffix = 2; isset($this->occupiedMethodNames[$claimedMethodName]); $suffix++) {
            $claimedMethodName = $candidate . '_' . $suffix;
        }

        $this->occupiedMethodNames[$claimedMethodName] = true;
        $this->methodNameClaims[$methodName][] = [$reservingSchema, $claimedMethodName];

        return $claimedMethodName;
    }

    public function hasMethod(string $methodKey): bool
    {
        return isset($this->methods[$methodKey]);
    }

    /**
     * @return string[]
     */
    public function getTraits(): array
    {
        return $this->traits;
    }

    /**
     * Registration is idempotent: a trait can be requested through more than one activation path,
     * a schema's own activation and the branch-class activation of an enclosing schema. Duplicate
     * trait use is legal PHP, so this is about the generated file's readability and the coding
     * standard run over it, not about avoiding an error. Do NOT remove the guard as unnecessary on
     * the grounds that PHP tolerates the duplicate: the class would render the trait twice.
     */
    public function addTrait(string $trait): self
    {
        if (!in_array($trait, $this->traits, true)) {
            $this->traits[] = $trait;
        }

        $this->addUsedClass($trait);

        return $this;
    }

    /**
     * @return string[]
     */
    public function getInterfaces(): array
    {
        return $this->interfaces;
    }

    public function addInterface(string $interface): self
    {
        $this->interfaces[] = $interface;
        $this->addUsedClass($interface);

        return $this;
    }

    /**
     * Add an additional schema hook
     */
    public function addSchemaHook(SchemaHookInterface $schemaHook): self
    {
        $this->schemaHooks[] = $schemaHook;

        return $this;
    }

    /**
     * @return SchemaHookInterface[]
     */
    public function getSchemaHooks(): array
    {
        return $this->schemaHooks;
    }

    public function isInitialClass(): bool
    {
        return $this->initialClass;
    }

    /**
     * Register an internal accessor-cache field that must be reset before populate() runs.
     */
    public function addAccessorCacheProperty(string $internalPropertyName): self
    {
        $this->accessorCacheProperties[$internalPropertyName] = true;

        return $this;
    }

    /**
     * @return string[]
     */
    public function getAccessorCacheProperties(): array
    {
        return array_keys($this->accessorCacheProperties);
    }

    public function getPropertyMerger(): PropertyMerger
    {
        return $this->propertyMerger;
    }
}
