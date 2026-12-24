<?php

declare(strict_types=1);

namespace PHPModelGenerator\SchemaProcessor;

use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyProxy;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\RenderJob;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\SchemaDefinition\SchemaDefinitionDictionary;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Model\Validator\AbstractComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\ArrayContainsValidator;
use PHPModelGenerator\Model\Validator\ArrayItemValidator;
use PHPModelGenerator\Model\Validator\ComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\ConditionalPropertyValidator;
use PHPModelGenerator\Model\Validator\DependencyPropertyConversionValidator;
use PHPModelGenerator\Model\Validator\DependencyValidatorInterface;
use PHPModelGenerator\Model\Validator\Factory\Composition\AllOfValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\AnyOfValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\ComposedPropertiesValidatorFactoryInterface;
use PHPModelGenerator\Model\Validator\Factory\Composition\OneOfValidatorFactory;
use PHPModelGenerator\Model\Validator\FilterValidator;
use PHPModelGenerator\Model\Validator\NoUnevaluatedItemsValidator;
use PHPModelGenerator\Model\Validator\PropertyTemplateValidator;
use PHPModelGenerator\Model\Validator\UnevaluatedItemsValidator;
use PHPModelGenerator\Model\Validator\UniqueItemsValidator;
use PHPModelGenerator\PropertyProcessor\Composition\CompositionCycleDetector;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\DefaultArrayToEmptyArrayDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\ObjectInstantiationDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\SchemaNamespaceTransferDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\CompositionTypeHintDecorator;
use PHPModelGenerator\PropertyProcessor\ObjectShape\ObjectShape;
use PHPModelGenerator\PropertyProcessor\ObjectShape\ObjectShapeResolver;
use PHPModelGenerator\PropertyProcessor\PropertyFactory;
use PHPModelGenerator\SchemaProvider\SchemaProviderInterface;
use PHPModelGenerator\Utils\BranchFilterScope;
use PHPModelGenerator\Utils\JsonSchema as JsonSchemaUtil;
use PHPModelGenerator\Utils\NumericLiteral;
use PHPModelGenerator\Utils\PcrePattern;
use PHPModelGenerator\Utils\PropertyAttributeSynthesizer;
use PHPModelGenerator\Utils\PropertyMerger;
use PHPModelGenerator\Utils\ReservedClassNames;

class SchemaProcessor
{
    /**
     * The minimum number of the objects of a merged class applying to a value if every object applies (allOf)
     */
    private const EVERY_OBJECT_APPLIES = PHP_INT_MAX;

    protected string $currentClassPath;
    protected string $currentClassName;

    private PropertyAttributeSynthesizer $propertyAttributeSynthesizer;

    private BranchFilterScope $branchFilterScope;

    private CompositionCycleDetector $compositionCycleDetector;

    /** @var Schema[] Collect processed schemas to avoid duplicated classes */
    protected array $processedSchema = [];
    /** @var PropertyInterface[] Collect processed schemas to avoid duplicated classes */
    protected array $processedMergedProperties = [];
    /**
     * The merged classes of the keywords next to a reference by the deduplication key of the property schema, see
     * createObjectRefSiblingMergedSchema()
     *
     * @var array<string, Schema>
     */
    private array $referenceSiblingSchemas = [];
    /**
     * The target files of the merged classes which are complete, see completeObjectRefSiblingMergedSchema()
     *
     * @var array<string, true>
     */
    private array $completedReferenceSiblingSchemas = [];
    /**
     * The base properties of the merged classes by their target file, which hold the compositions next to the reference
     *
     * @var array<string, PropertyInterface>
     */
    private array $referenceSiblingProperties = [];
    /**
     * The completion of the merged classes by their target file, which is requested before their base property exists
     *
     * @var array<string, callable(): void>
     */
    private array $pendingReferenceSiblingCompletions = [];
    /**
     * Global index of schemas keyed by the canonical file path or URL returned by
     * SchemaProviderInterface::getRef(). Used to deduplicate external $ref resolutions across
     * all schema processings, making class generation order-independent.
     *
     * When a $ref triggers processTopLevelSchema() for a file that the provider has not yet
     * reached, the canonical Schema is registered here before property processing begins. If
     * the provider later iterates the same file, generateModel() detects the match via the
     * combined file-path + content-signature check and returns the already-registered Schema
     * without creating a duplicate render job.
     *
     * Note: for providers such as OpenAPIv3Provider that yield multiple distinct schemas from
     * a single source file, each schema has a unique content signature; the signature check
     * prevents false-positive deduplication across schemas that merely share the same file.
     *
     * @var Schema[]
     */
    protected array $processedFileSchemas = [];
    /** @var string[] */
    protected array $generatedFiles = [];
    /**
     * The target files of all classes created in this run with the signature of the schema which claimed the file, see
     * claimClassName(). A class claims its file when it is created, not when it is rendered, as the nested classes of a
     * class are completed before the class itself.
     *
     * @var array<string, string>
     */
    private array $claimedClassFiles = [];
    /**
     * The roots which were skipped with a warning, keyed by file and pointer. A skipped root is not registered as a
     * processed schema, so a file which is referenced by another file is processed again by the reference.
     *
     * @var array<string, true>
     */
    private array $reportedSkippedRoots = [];

    public function __construct(
        protected SchemaProviderInterface $schemaProvider,
        protected string $destination,
        protected GeneratorConfiguration $generatorConfiguration,
        protected RenderQueue $renderQueue,
    ) {
        $this->propertyAttributeSynthesizer = new PropertyAttributeSynthesizer($generatorConfiguration);
        $this->branchFilterScope = new BranchFilterScope($generatorConfiguration);
        $this->compositionCycleDetector = new CompositionCycleDetector($this);
    }

    /**
     * Process a given json schema file
     *
     * @throws SchemaException
     */
    public function process(JsonSchema $jsonSchema): void
    {
        $this->setCurrentClassPath($jsonSchema->getFile());
        $this->currentClassName = $this->generatorConfiguration->getClassNameGenerator()->getClassName(
            str_ireplace('.json', '', basename($jsonSchema->getFile())),
            $jsonSchema,
            false,
        );

        $this->processSchema(
            $jsonSchema,
            $this->currentClassPath,
            $this->currentClassName,
            new SchemaDefinitionDictionary($jsonSchema),
            true,
        );
    }

    /**
     * Process a JSON schema stored as an associative array
     *
     * @param SchemaDefinitionDictionary $dictionary   If a nested object of a schema is processed import the
     *                                                 definitions of the parent schema to make them available for the
     *                                                 nested schema as well
     * @param bool                       $initialClass Is it an initial class or a nested class?
     *
     * @throws SchemaException
     */
    public function processSchema(
        JsonSchema $jsonSchema,
        string $classPath,
        string $className,
        SchemaDefinitionDictionary $dictionary,
        bool $initialClass = false,
    ): ?Schema {
        $json = $jsonSchema->getJson();

        if (
            ($json['type'] ?? null) !== 'object' &&
            !array_intersect(array_keys($json), ['anyOf', 'allOf', 'oneOf', 'if', '$ref'])
        ) {
            // Neither an object, a reference nor a composition is defined on the root level. Only a root which
            // describes an object without declaring it is of interest: the flag generates its class as if the type
            // was declared, otherwise it is skipped like every other root which defines no class - but not silently.
            if (!$this->describesObject($jsonSchema, $dictionary)) {
                return null;
            }

            if (!$this->generatorConfiguration->isImplicitObjectCompositionAllowed()) {
                $this->reportSkippedRoot($jsonSchema, $className);

                return null;
            }

            // The type is stated explicitly, so the class is identical to the one which a reference to the schema
            // generates (PropertyFactory::createObjectProperty() states it as well) and the two share it.
            $jsonSchema = $jsonSchema->withJson(['type' => 'object'] + $json);
        }

        return $this->generateModel($classPath, $className, $jsonSchema, $dictionary, $initialClass);
    }

    /**
     * Whether a schema which declares no type constrains objects only by its keywords (properties, required, ...), see
     * ObjectShapeResolver. Such a schema is satisfied by every value which is no object, too.
     */
    private function describesObject(JsonSchema $jsonSchema, SchemaDefinitionDictionary $dictionary): bool
    {
        return ObjectShapeResolver::forDictionary(
            $this,
            $dictionary,
            $this->generatorConfiguration->getBuiltDraft($jsonSchema),
        )->resolve($jsonSchema->getJson()) === ObjectShape::ObjectDescribing;
    }

    private function reportSkippedRoot(JsonSchema $jsonSchema, string $className): void
    {
        $rootKey = $jsonSchema->getFile() . '#' . $jsonSchema->getPointer();

        if (isset($this->reportedSkippedRoots[$rootKey])) {
            return;
        }

        $this->reportedSkippedRoots[$rootKey] = true;

        $this->generatorConfiguration->getLogger()->warning(
            "Schema for '{class}' in file {file} carries object-constraining keywords (eg. 'properties',"
                . " 'required') without a 'type' declaration and no class is generated for it: add an explicit"
                . " '\"type\": \"object\"' constraint, or enable"
                . " 'GeneratorConfiguration::setImplicitObjectComposition(true)' to generate it",
            ['class' => $className, 'file' => $jsonSchema->getFile()],
        );
    }

    /**
     * Generate a model and store the model to the file system
     *
     * @throws SchemaException
     */
    protected function generateModel(
        string $classPath,
        string $className,
        JsonSchema $jsonSchema,
        SchemaDefinitionDictionary $dictionary,
        bool $initialClass,
    ): Schema {
        // A reserved word can never be declared as a class: the rendered file would not compile
        // (a ParseError, or for builtin type names an uncatchable fatal error that ends the PHP
        // process), so reject it here where the offending schema is still known.
        if (ReservedClassNames::isReserved($className)) {
            throw new SchemaException(
                sprintf(
                    "Class name '%s' is a reserved PHP word and cannot be used for the generated class of file %s:"
                        . " set a different 'title' on the schema or configure a custom class name generator",
                    $className,
                    $jsonSchema->getFile(),
                ),
                $jsonSchema,
            );
        }

        $schemaSignature = $this->getDeduplicationKey($jsonSchema, $dictionary);

        if (!$initialClass && isset($this->processedSchema[$schemaSignature])) {
            $processedJsonSchema = $this->processedSchema[$schemaSignature]->getJsonSchema();

            // The very same location is processed again when a definition is created for several differently named
            // references (see SchemaDefinition::resolveReference()). That is no duplicate worth a notice.
            if (
                $processedJsonSchema->getFile() !== $jsonSchema->getFile()
                || $processedJsonSchema->getPointer() !== $jsonSchema->getPointer()
            ) {
                $this->generatorConfiguration->getLogger()->notice(
                    'Duplicated signature {signature} for class {class}. Redirecting to {redirectClass}',
                    [
                        'signature' => $schemaSignature,
                        'class' => $className,
                        'redirectClass' => $this->processedSchema[$schemaSignature]->getClassName(),
                    ],
                );
            }

            return $this->processedSchema[$schemaSignature];
        }

        // For initial-class calls: if this exact file+content was already processed eagerly via
        // processTopLevelSchema() (triggered by a $ref resolution), reuse that schema to avoid a
        // duplicate render job. Both checks are required:
        // - The file-path check detects that this file was already processed via a $ref.
        // - The signature check ensures we do not short-circuit when a different schema shares
        //   the same source file (e.g. OpenAPI v3 where all component schemas are yielded from
        //   the same spec file — each has a unique signature).
        if (
            $initialClass
            && isset($this->processedSchema[$schemaSignature])
            && $this->getProcessedFileSchema($jsonSchema->getFile()) !== null
        ) {
            return $this->processedSchema[$schemaSignature];
        }

        $className = $this->claimClassName($classPath, $className, $jsonSchema, $schemaSignature, $initialClass);

        $schema = new Schema(
            $this->getTargetFileName($classPath, $className),
            $classPath,
            $className,
            $jsonSchema,
            $dictionary,
            $initialClass,
            $this->generatorConfiguration,
        );

        // Populated here (rather than lazily inside createBaseProperty(), the only other caller)
        // because checkObjectRepresentability() below needs it ready to resolve $ref chains.
        // addDefinition() is idempotent, so createBaseProperty()'s own call stays a harmless no-op.
        $dictionary->setUpDefinitionDictionary($this, $schema);

        // Register by content signature (secondary dedup for content-identical inline schemas).
        $this->processedSchema[$schemaSignature] = $schema;
        // Register by canonical file path/URL (primary dedup for external $ref resolutions).
        // Registering here — before property processing — ensures that any $ref back to this
        // file encountered while processing the referencing schema finds this canonical schema
        // immediately, regardless of which schema was discovered first by the provider.
        //
        // Both registrations must happen BEFORE checkObjectRepresentability(), not after: its
        // classification peeks through $ref chains, and for a cross-file reference that peek runs
        // the real SchemaDefinitionDictionary::parseExternalFile(), which processes the target
        // eagerly via processTopLevelSchema(). If this schema were still unregistered at that
        // point, a reference cycle back to it would not hit parseExternalFile()'s
        // getProcessedFileSchema() short-circuit: two mutually referencing files would recurse
        // until the stack is exhausted, and a target whose own properties reference this file back
        // would build a second, duplicate render job for it ("File X.php already exists").
        // ObjectShapeResolver's own $visitedReferences guard cannot cover either case - it is
        // local to a single classify() call and cannot see re-entrancy through the SchemaProcessor.
        // Registering a schema whose check then fails is harmless: the SchemaException aborts
        // generation entirely.
        $this->registerProcessedFileSchema($jsonSchema->getFile(), $schema);

        $this->checkObjectRepresentability($jsonSchema, $className, $dictionary);

        $json = $jsonSchema->getJson();
        $json['type'] = 'base';

        $schema->startCreation();

        (new PropertyFactory())->create(
            $this,
            $schema,
            $className,
            $jsonSchema->withJson($json),
        );

        // A property referencing a definition which is still being processed isn't resolved yet
        $schema->onAllPropertiesResolved(fn() => $this->mergeDependencyObjects($schema));
        $schema->finishCreation();

        $this->generateClassFile($schema);

        return $schema;
    }

    /**
     * Creates the class merging the objects which several dependency schemas declare for a property: if the triggers
     * of several such dependencies are present, all of them apply, and the property holds an instance of the merged
     * class like the property declared by several allOf branches (see DependencyPropertyConversionValidator). The class
     * is created once every dependency schema of the schema is known: creating it whenever another declaring dependency
     * is added was rejected, a property declared by three dependencies would leave an unused class behind.
     *
     * A dependency schema referencing a definition which is still being processed gets its probe once the definition
     * is processed, which may happen after this schema is complete: the objects are merged as soon as every
     * declaration knows its probe. Merging the objects known when the schema is complete was rejected: the object of
     * such a dependency was left out, so the value converted by several dependencies stayed as provided, depending on
     * the order of the properties (see DependencyPropertyConversionTest, a declaration referencing the definition in
     * process).
     *
     * @throws SchemaException
     */
    private function mergeDependencyObjects(Schema $schema): void
    {
        foreach ($schema->getProperties() as $property) {
            $conversion = DependencyPropertyConversionValidator::of($schema, $property->getName());

            $conversion?->onDeclarationsSettled(
                fn() => $this->mergeDependencyObject($schema, $property->getName(), $conversion),
            );
        }
    }

    /**
     * @throws SchemaException
     */
    private function mergeDependencyObject(
        Schema $schema,
        string $propertyName,
        DependencyPropertyConversionValidator $conversion,
    ): void {
        $objectDeclarations = $conversion->getObjectDeclarations();

        $nestedSchemas = [];
        foreach ($objectDeclarations as $objectDeclaration) {
            $nestedSchema = $objectDeclaration->getNestedSchema();
            $nestedSchemas[spl_object_id($nestedSchema)] = $nestedSchema;
        }

        // Identical objects share one class (see generateModel()), which represents the value of every dependency.
        if (count($nestedSchemas) < 2) {
            return;
        }

        $mergeSchema = reset($objectDeclarations)->getJsonSchema();
        $mergeSchema = $mergeSchema->withJson([
            'anyOf' => array_values(array_map(
                static fn(PropertyInterface $objectDeclaration): array =>
                    $objectDeclaration->getJsonSchema()->getJson(),
                $objectDeclarations,
            )),
        ]);

        // Not every declaring dependency applies to a value, but the conversion uses the merged class only while at
        // least two of the objects apply. Treating the objects like anyOf branches (a single object applies) was
        // rejected: it left the properties declared by every object but one untyped and optional, although any two
        // applying objects validate them.
        $mergedProperty = $this->getMergedProperty(
            $schema,
            $propertyName,
            array_values($objectDeclarations),
            $mergeSchema->withJson(['propertySchema' => $mergeSchema]),
            $schema->getClassName(),
            2,
        );

        // The merged class declares the properties of the objects: it needs the imports of their classes.
        foreach ($nestedSchemas as $nestedSchema) {
            $mergedProperty->getNestedSchema()->addNamespaceTransferDecorator(
                new SchemaNamespaceTransferDecorator($nestedSchema),
            );
        }

        $conversion->setMergedProperty($mergedProperty);
    }

    /**
     * Every schema reaching this point becomes a generated PHP class, so its value must be
     * guaranteed to be a JSON object - a composition that only sometimes resolves to an object
     * cannot be faithfully represented by a single generated class. Classifies the pristine
     * schema JSON, before generateModel() overwrites `type` with the internal 'base' dispatch
     * sentinel and thereby erases whether the author declared `type: object` themselves.
     *
     * A `$ref` schema is skipped here on purpose: the real reference resolution that runs moments
     * later already handles every non-representable-target case with better attribution than a
     * speculative peek from here could - and peeking was tried and reverted, since it triggers
     * that same real (non-speculative) resolution as a side effect, and a legitimate failure from
     * it gets swallowed by the peek's own conservative error handling, replacing a precise,
     * correctly-attributed error with a confusing one blaming the referencing wrapper instead.
     *
     * The check is on the raw top-level key, so it covers a `$ref` root whether or not it carries
     * siblings. That is deliberate for both: whether siblings apply at all is the draft's
     * decision (Draft 07 suppresses them, Draft 2019-09 applies them), and the reference
     * resolution that follows implements whichever rule is in force, so deferring to it keeps this
     * method out of a policy it would otherwise have to duplicate. A `$ref` nested inside a
     * composition has no top-level `$ref` key and is therefore still classified below, where
     * ObjectShapeResolver applies the same draft-derived sibling rule.
     *
     * A filter-bearing schema is not exempted by an early return at all (a filter nested inside a
     * composition branch, e.g. an `allOf` branch, has no top-level `filter` key to check for, so
     * an early return here could never have covered that shape anyway). It is instead classified
     * below like everything else: ObjectShapeResolver deliberately classifies filter-bearing
     * schemas as Undecidable (they are owned by the filter-composition subsystem, not the object
     * path), and the guard just after the shape is resolved lets that verdict through without
     * throwing here, so the filter subsystem's own compatibility check - which runs moments later
     * and reports a precise, correctly-attributed error (e.g. naming the incompatible filter and
     * property type) - is not preempted by a generic "does not resolve to a definite object"
     * verdict from this method.
     *
     * @throws SchemaException
     */
    private function checkObjectRepresentability(
        JsonSchema $jsonSchema,
        string $className,
        SchemaDefinitionDictionary $dictionary,
    ): void {
        if (array_key_exists('$ref', $jsonSchema->getJson())) {
            return;
        }

        $shape = ObjectShapeResolver::forDictionary(
            $this,
            $dictionary,
            $this->generatorConfiguration->getBuiltDraft($jsonSchema),
        )->resolve($jsonSchema->getJson());

        // Object-ness could not be determined at all (an unresolvable/cyclic $ref, or a
        // filter-bearing branch owned by another subsystem); let the real pipeline run and
        // produce its own precise, correctly-attributed error rather than rejecting here with a
        // generic representability message that would name the wrong cause.
        if ($shape === ObjectShape::Undecidable) {
            return;
        }

        $acceptedShapes = $this->generatorConfiguration->isImplicitObjectCompositionAllowed()
            ? [ObjectShape::ObjectAsserting, ObjectShape::ObjectDescribing]
            : [ObjectShape::ObjectAsserting];

        if (!in_array($shape, $acceptedShapes, true)) {
            $message = sprintf(
                "Composition for '%s' in file %s does not resolve to a definite object and"
                    . ' cannot be represented as a generated class',
                $className,
                $jsonSchema->getFile(),
            );

            // Both variants name the explicit type as the fix, because declaring it always
            // resolves the schema to ObjectAsserting - classify() short-circuits on `type` before
            // it ever looks at the branches. Only the flag is withheld for NotObject: it widens
            // acceptance from ObjectAsserting to ObjectAsserting|ObjectDescribing and no further
            // (see $acceptedShapes above), so offering it there would point at an option that
            // provably cannot help.
            //
            // The two wordings differ deliberately. An ObjectDescribing schema has no `type` at
            // all, so "add" is exact, and its keywords already constrain nothing but objects -
            // declaring the type merely states what the schema already means, which is why it is
            // named unconditionally and first (it makes the intent explicit, where the flag only
            // leaves the ambiguity in place). A NotObject schema genuinely accepts non-object
            // values - a scalar branch, a multi-type declaration, a vacuous branch - so declaring
            // the type CHANGES what it accepts rather than clarifying it. That is the right fix
            // only if the author meant objects throughout, which the generator cannot know, so the
            // suggestion is stated conditionally rather than as an instruction.
            $message .= $shape === ObjectShape::ObjectDescribing
                ? ': add an explicit \'"type": "object"\' constraint, or enable'
                    . " 'GeneratorConfiguration::setImplicitObjectComposition(true)' to accept it"
                : ': if every value it accepts is meant to be an object, declare'
                    . ' \'"type": "object"\' on the schema itself';

            throw new SchemaException($message, $jsonSchema);
        }
    }

    /**
     * Create the merged Schema for a property-level $ref+object-sibling merge (Draft 2019-09+).
     *
     * Processes the sibling structural keywords (properties, required, additionalProperties, …)
     * directly into the merged Schema via a base-property pass. The caller is responsible for
     * transferring the $ref's nested Schema's properties into the merged Schema (with allOf
     * semantics for name collisions) by completeObjectRefSiblingMergedSchema() once the ref has
     * resolved.
     *
     * The same keywords next to a reference to the same schema share one merged Schema (e.g. a property declared
     * identically on the root and in a composition branch, or in two files which reference one shared definition), see
     * getDeduplicationKey(). Looking the class up by its target file was rejected: the class of an identical merge in
     * another directory has another target file, so each directory would generate a class of its own, unlike the
     * identical nested objects of generateModel() and the merged classes of compositions.
     *
     * @throws SchemaException
     */
    public function createObjectRefSiblingMergedSchema(
        Schema $parentSchema,
        string $propertyName,
        JsonSchema $propertySchema,
        array $siblingJson,
    ): Schema {
        $deduplicationKey = $this->getDeduplicationKey($propertySchema, $parentSchema->getSchemaDictionary());

        if (isset($this->referenceSiblingSchemas[$deduplicationKey])) {
            return $this->referenceSiblingSchemas[$deduplicationKey];
        }

        $mergedClassName = $this->getMergedClassName(
            $propertyName,
            $propertySchema,
            $parentSchema->getClassPath(),
            $deduplicationKey,
            $this->currentClassName,
        );
        $targetFile = $this->getTargetFileName($parentSchema->getClassPath(), $mergedClassName);

        // Exclude keywords that belong to the outer property (not the merged class body).
        // Mirrors the exclusions that createObjectProperty() applies before passing the schema
        // to processSchema().
        $mergedBaseJson = array_diff_key($siblingJson, array_flip(PropertyFactory::OUTER_PROPERTY_KEYWORDS));
        $mergedBaseJson['type'] = 'base';

        $mergedSchemaJson = $propertySchema->withJson($mergedBaseJson);

        $mergedSchema = new Schema(
            $targetFile,
            $parentSchema->getClassPath(),
            $mergedClassName,
            $mergedSchemaJson,
            $parentSchema->getSchemaDictionary(),
            false,
            $this->generatorConfiguration,
        );

        // Registered before the siblings are processed: they may lead back to the same property.
        $this->referenceSiblingSchemas[$deduplicationKey] = $mergedSchema;
        // Finished by completeObjectRefSiblingMergedSchema()
        $mergedSchema->startCreation();

        // Process the sibling structural keywords directly into the merged Schema as a base
        // property. This registers sibling-defined properties (via PropertiesValidatorFactory,
        // RequiredPropertyValidator, etc.) on the merged Schema before the $ref's properties
        // are wired in with allOf semantics. The properties of the compositions next to the $ref
        // follow the $ref's properties, see completeObjectRefSiblingMergedSchema().
        $this->referenceSiblingProperties[$targetFile] = (new PropertyFactory())->createBaseProperty(
            $this,
            $mergedSchema,
            $mergedClassName,
            $mergedSchemaJson,
        );

        if (isset($this->pendingReferenceSiblingCompletions[$targetFile])) {
            $this->pendingReferenceSiblingCompletions[$targetFile]();
            unset($this->pendingReferenceSiblingCompletions[$targetFile]);
        }

        return $mergedSchema;
    }

    /**
     * The key under which identical schemas share one class: the signature of the schema, in which every reference is
     * replaced by the location of the schema it points to (see JsonSchema::getSignature()). The references are located
     * by the dictionary of the document the schema is written in, which resolves them as well. Also compares the
     * declarations of a property in several schema dependencies, which convert a value alike if their keys are equal.
     *
     * Keying a schema which contains a reference by its document (or every schema by its document) was rejected: the
     * identical nested objects of different files are documented to share one class, including those which reference
     * the same schema of a shared file, possibly through different relative paths.
     */
    public function getDeduplicationKey(JsonSchema $jsonSchema, SchemaDefinitionDictionary $dictionary): string
    {
        return $jsonSchema->getSignature(
            fn(string $reference, string $baseId): string => $dictionary->getReferenceLocation(
                $reference,
                $this,
                $baseId,
            ),
        );
    }

    /**
     * Several schemas of one class may declare the same property with different objects (the branches of a
     * composition, the schemas of schema dependencies), and a class name which is derived from the property name is
     * the same for all of them. A name which is already taken by the class of another schema gets the signature of the
     * schema appended, so the class processed first keeps the name it always had. The signature identifies the schema
     * the same way the deduplication of the calling site does: a schema with the signature of the class which took the
     * name is the same schema and keeps the name, the calling site shares the class (see getMergedClassName()).
     *
     * A name chosen by the schema author (see hasExplicitClassName()) and the name of an initial class are kept unless
     * $keepExplicitName is false: the author addresses the class by its name. Their collision fails when the class is
     * rendered, as before. A merged class gets the signature appended in any case: its name is derived from the
     * property or the definition it is built for, the author never chose it for the merged class. Making
     * ClassNameGenerator produce unique names was rejected: the generator is stateless and replaceable, so a custom
     * generator would keep producing the colliding names. Appending the signature to every name derived inside a
     * composition branch or a schema dependency was rejected as well: it would rename every such class, including all
     * which never collide. Numbering the classes was rejected: a number depends on how many classes collided before,
     * so adding a property could renumber the others.
     */
    private function claimClassName(
        string $classPath,
        string $className,
        JsonSchema $namingSchema,
        string $signature,
        bool $initialClass = false,
        bool $keepExplicitName = true,
    ): string {
        $claimingSignature = $this->claimedClassFiles[$this->getTargetFileName($classPath, $className)] ?? $signature;

        if (
            !$initialClass
            && $claimingSignature !== $signature
            && !($keepExplicitName && $this->hasExplicitClassName($namingSchema))
        ) {
            $className .= $signature;
        }

        $this->claimedClassFiles[$this->getTargetFileName($classPath, $className)] = $signature;

        return $className;
    }

    /**
     * Whether the class name of the schema is chosen by the schema author: a title, an $id, an $anchor or the key of a
     * definition. The decision is taken from the schema rather than from the name, so it holds for a custom
     * ClassNameGenerator as well.
     */
    private function hasExplicitClassName(JsonSchema $jsonSchema): bool
    {
        $json = $jsonSchema->getJson();

        if (isset($json['title']) || isset($json['$id']) || isset($json['$anchor'])) {
            return true;
        }

        $segments = explode('/', $jsonSchema->getPointer());

        return count($segments) >= 2 && in_array($segments[count($segments) - 2], ['definitions', '$defs'], true);
    }

    /**
     * Transfer the referenced schema into a merged Schema created by createObjectRefSiblingMergedSchema() and generate
     * its class. The first property sharing the merged Schema completes it: a second transfer would validate the
     * referenced schema twice, a second render job fails ("already exists").
     *
     * The keywords next to the reference may lead back to the property (`"node": {"$ref": ..., "properties":
     * {"children": {"items": {"$ref": <node>}}}}`), which requests the completion while they are still being processed.
     * It waits for them: the properties of their compositions follow the ones of the referenced schema.
     *
     * @param (callable(): void)|null $transferReferencedSchema
     */
    public function completeObjectRefSiblingMergedSchema(
        Schema $mergedSchema,
        ?callable $transferReferencedSchema = null,
    ): void {
        $targetFile = $mergedSchema->getTargetFileName();

        if (isset($this->completedReferenceSiblingSchemas[$targetFile])) {
            return;
        }

        if (!isset($this->referenceSiblingProperties[$targetFile])) {
            $this->pendingReferenceSiblingCompletions[$targetFile] ??= fn() =>
                $this->completeObjectRefSiblingMergedSchema($mergedSchema, $transferReferencedSchema);

            return;
        }

        $this->completedReferenceSiblingSchemas[$targetFile] = true;

        if ($transferReferencedSchema !== null) {
            $transferReferencedSchema();
        }

        $mergedSchema->afterTakeOver(
            fn() => $this->transferComposedPropertiesToSchema(
                $this->referenceSiblingProperties[$targetFile],
                $mergedSchema,
            ),
        );

        $mergedSchema->finishCreation();

        $this->generateClassFile($mergedSchema);
    }

    /**
     * Attach a new class file render job to the render proxy
     */
    public function generateClassFile(Schema $schema): void
    {
        $this->renderQueue->addRenderJob(new RenderJob($schema));

        $this->generatorConfiguration->getLogger()->info(
            'Generated class {class}',
            [
                'class' => join(
                    '\\',
                    array_filter([
                        $this->generatorConfiguration->getNamespacePrefix(),
                        $schema->getClassPath(),
                        $schema->getClassName(),
                    ]),
                ),
            ],
        );

        $this->generatedFiles[] = $schema->getTargetFileName();
    }

    /**
     * Gather all nested object properties and merge them together into a single merged property
     *
     * $isAllOf must be true when every composition property applies to a value (allOf), false when a value may
     * match a single composition property only (anyOf).
     *
     * @param CompositionPropertyDecorator[] $compositionProperties
     * @param bool $annotateProperty Whether the merged property makes up the annotation of $property, see
     *                               AbstractCompositionValidatorFactory::branchesAnnotateTheProperty()
     *
     * @throws SchemaException
     */
    public function createMergedProperty(
        Schema $schema,
        PropertyInterface $property,
        array $compositionProperties,
        JsonSchema $propertySchema,
        bool $isAllOf,
        bool $annotateProperty,
    ): ?PropertyInterface {
        $redirectToProperty = $this->redirectMergedProperty($compositionProperties);
        if ($redirectToProperty === null || $redirectToProperty instanceof PropertyInterface) {
            if ($redirectToProperty && $annotateProperty) {
                $property->addTypeHintDecorator(new CompositionTypeHintDecorator($redirectToProperty));
            }

            return $redirectToProperty;
        }

        $mergedProperty = $this->getMergedProperty(
            $schema,
            $property->getName(),
            $compositionProperties,
            $propertySchema,
            $this->getCurrentClassName(),
            $isAllOf ? self::EVERY_OBJECT_APPLIES : 1,
        );

        if ($annotateProperty) {
            $property->addTypeHintDecorator(new CompositionTypeHintDecorator($mergedProperty));
        }

        return $mergedProperty;
    }

    /**
     * Creates the class which merges the objects the given properties declare (or reuses the class created for an
     * identical merge) and returns a property instantiating it. The class carries no validators: every object was
     * validated by the composition which declares it.
     *
     * @param PropertyInterface[] $compositionProperties
     * @param JsonSchema $propertySchema A schema wrapping the merged schema under the key 'propertySchema', which
     *                                   names and deduplicates the class
     * @param int $minimumApplyingObjects The minimum number of the objects applying to a value, see
     *                                    transferPropertiesToMergedSchema()
     *
     * @throws SchemaException
     */
    private function getMergedProperty(
        Schema $schema,
        string $propertyName,
        array $compositionProperties,
        JsonSchema $propertySchema,
        string $currentClassName,
        int $minimumApplyingObjects,
    ): PropertyInterface {
        /** @var JsonSchema $jsonSchema */
        $jsonSchema = $propertySchema->getJson()['propertySchema'];
        $schemaSignature = $this->getDeduplicationKey($jsonSchema, $schema->getSchemaDictionary());

        // The composition keyword of the merged schema implies the minimum number of applying objects of an anyOf
        // (one) and an allOf (every object) only. The objects of several dependencies are merged with an anyOf as well,
        // but two of them apply: their merged class types other properties, it must not be shared with the class of an
        // anyOf of the same objects. Adding the minimum to every signature was rejected: it changes the hash appended
        // to the names of colliding merged classes of compositions.
        if (!in_array($minimumApplyingObjects, [1, self::EVERY_OBJECT_APPLIES], true)) {
            $schemaSignature = md5($schemaSignature . $minimumApplyingObjects);
        }

        if (!isset($this->processedMergedProperties[$schemaSignature])) {
            $mergedClassName = $this->getMergedClassName(
                $propertyName,
                $propertySchema,
                $schema->getClassPath(),
                $schemaSignature,
                $currentClassName,
            );

            $mergedPropertySchema = new Schema(
                $this->getTargetFileName($schema->getClassPath(), $mergedClassName),
                $schema->getClassPath(),
                $mergedClassName,
                $propertySchema,
            );

            $this->processedMergedProperties[$schemaSignature] = (new Property(
                'MergedProperty',
                new PropertyType($mergedClassName),
                $mergedPropertySchema->getJsonSchema(),
            ))
                ->addDecorator(new ObjectInstantiationDecorator($mergedClassName, $this->getGeneratorConfiguration()))
                ->setNestedSchema($mergedPropertySchema);

            $this->transferPropertiesToMergedSchema(
                $mergedPropertySchema,
                $compositionProperties,
                $minimumApplyingObjects,
            );

            // make sure the merged schema knows all imports of the parent schema
            $mergedPropertySchema->addNamespaceTransferDecorator(new SchemaNamespaceTransferDecorator($schema));

            $this->generateClassFile($mergedPropertySchema);
        }

        $mergedSchema = $this->processedMergedProperties[$schemaSignature]->getNestedSchema();
        $schema->addUsedClass(
            join(
                '\\',
                array_filter([
                    $this->generatorConfiguration->getNamespacePrefix(),
                    $mergedSchema->getClassPath(),
                    $mergedSchema->getClassName(),
                ]),
            )
        );

        return $this->processedMergedProperties[$schemaSignature];
    }

    /**
     * The name of a merged class: the name the class name generator derives, followed by the signature of the schema
     * if a class of another schema took the name already (see claimClassName()). The generator names a merged class by
     * the property or the definition only: the merged class of object keywords next to a reference on a property `x`
     * and the one of a definition `x` consisting of a composition got the same name, as did the merged classes of a
     * composition built for the object variant of a type list and for the property (the branches inherit the object
     * type in the object variant only). The second class failed the generation ("already exists"). Which of the
     * colliding schemas keeps the plain name still depends on the order in which they are processed.
     */
    private function getMergedClassName(
        string $propertyName,
        JsonSchema $propertySchema,
        string $classPath,
        string $signature,
        string $currentClassName,
    ): string {
        return $this->claimClassName(
            $classPath,
            $this->generatorConfiguration->getClassNameGenerator()->getClassName(
                $propertyName,
                $propertySchema,
                true,
                $currentClassName,
            ),
            $propertySchema,
            $signature,
            keepExplicitName: false,
        );
    }

    /**
     * Check if multiple $compositionProperties contain nested schemas. Only in this case a merged property must be
     * created. If no nested schemas are detected null will be returned. If only one $compositionProperty contains a
     * nested schema the $compositionProperty will be used as a replacement for the merged property.
     *
     * Returns false if a merged property must be created.
     *
     * @param CompositionPropertyDecorator[] $compositionProperties
     *
     * @return PropertyInterface|null|false
     */
    private function redirectMergedProperty(array $compositionProperties)
    {
        $redirectToProperty = null;
        foreach ($compositionProperties as $property) {
            if ($property->getNestedSchema()) {
                if ($redirectToProperty !== null) {
                    return false;
                }

                $redirectToProperty = $property;
            }
        }

        return $redirectToProperty;
    }

    /**
     * The properties are transferred once the properties of every nested schema are resolved: whether a property of
     * the merged class is required and which values it holds depends on all nested schemas. A value matching a single
     * anyOf composition property is validated by the nested schema of this composition property only, each allOf
     * composition property applies to the value. $minimumApplyingObjects is the minimum number of the (different)
     * nested schemas applying to a value: one for anyOf, every nested schema for allOf (EVERY_OBJECT_APPLIES).
     *
     * A property is required if the nested schemas which don't require it can't make up the composition properties
     * applying to a value: for anyOf if every nested schema requires it, for allOf if a single one does. Keeping the
     * required flag of the first nested schema declaring the property was rejected: it types a getter as not nullable
     * which returns null for a value matching an anyOf composition property which doesn't declare the property.
     *
     * A property is typed only if a nested schema which declares it applies to every value, as the merged class
     * doesn't validate its values: a value of the property is kept as provided while only nested schemas apply which
     * don't declare it (a nested schema which doesn't allow additional properties can't hold it). Typing the property
     * by its declarations was rejected: the getter threw a TypeError for a value invalid for the declaring nested
     * schema (anyOf [{a: string}, {b: integer}] with {"a": "x", "b": "y"}), and the class of a declared object was
     * instantiated with a value the declaring nested schema rejects, failing a valid value.
     *
     * A typed property holds the value of any declaring nested schema which applies, so the types of the declarations
     * are united: different objects are held as the object of the class of either declaration. Keeping the type of
     * the first declaration was rejected: the getter threw a TypeError for the object of another declaration. An
     * intersection for allOf was rejected as well: the value is the output of a single declaration (an object of its
     * class, the value its filter transformed), which other declarations don't produce.
     *
     * @param PropertyInterface[] $compositionProperties
     */
    private function transferPropertiesToMergedSchema(
        Schema $mergedPropertySchema,
        array $compositionProperties,
        int $minimumApplyingObjects,
    ): void {
        // Identical objects share their nested schema, they count as a single object
        $nestedSchemas = [];
        foreach ($compositionProperties as $compositionProperty) {
            $nestedSchema = $compositionProperty->getNestedSchema();

            if ($nestedSchema !== null) {
                $nestedSchemas[spl_object_id($nestedSchema)] = $nestedSchema;
            }
        }

        $nestedSchemas = array_values($nestedSchemas);
        $unresolvedSchemas = count($nestedSchemas);
        $minimumApplyingSchemas = min($minimumApplyingObjects, count($nestedSchemas));

        $transferProperties = function () use (
            &$unresolvedSchemas,
            $nestedSchemas,
            $mergedPropertySchema,
            $minimumApplyingSchemas,
        ): void {
            if (--$unresolvedSchemas > 0) {
                return;
            }

            $propertyMerger = new PropertyMerger($this->generatorConfiguration);
            // A list of names - do NOT key an array by the names: a numeric name becomes an integer key.
            $propertyNames = [];
            foreach ($nestedSchemas as $nestedSchema) {
                foreach ($nestedSchema->getProperties() as $nestedProperty) {
                    $propertyNames[] = $nestedProperty->getName();
                }
            }

            foreach (array_unique($propertyNames) as $propertyName) {
                $mergedProperty = null;
                $notRequiringSchemas = 0;
                $notDeclaringSchemas = 0;
                $declarationFilters = [];

                foreach ($nestedSchemas as $nestedSchema) {
                    $nestedProperty = $nestedSchema->getProperty($propertyName);

                    if (!$nestedProperty?->isRequired()) {
                        $notRequiringSchemas++;
                    }

                    if ($nestedProperty === null) {
                        if (self::acceptsUndeclaredProperty($nestedSchema->getJsonSchema()->getJson(), $propertyName)) {
                            $notDeclaringSchemas++;
                        }

                        continue;
                    }

                    // Don't validate fields in merged properties. All fields were validated before corresponding
                    // to the defined constraints of the composition property.
                    // A property referencing a definition delegates to the property shared by every reference to
                    // the definition: it is detached, changing a clone would change every property referencing
                    // the definition.
                    // The default of a branch is applied only if the branch succeeds: the composition hands the
                    // values the objects of the successful branches produced, defaults included, to the merged
                    // class. Keeping the default on the merged property was rejected: the merged class applied it
                    // also to a value matching only another anyOf branch.
                    $declaration = $nestedProperty instanceof PropertyProxy
                        ? $nestedProperty->detach()
                        : clone $nestedProperty;
                    $declarationFilters[] = array_values(array_filter(
                        $declaration->getValidators(),
                        static fn(Validator $wrapper): bool => $wrapper->getValidator() instanceof FilterValidator,
                    ));
                    $declaration
                        ->filterValidators(static fn(): bool => false)
                        ->setDefaultValue(null);

                    if ($mergedProperty === null) {
                        $mergedProperty = $declaration;
                    } else {
                        $propertyMerger->mergeIntoUnion($mergedProperty, $declaration);
                    }
                }

                self::transferFilters(
                    $mergedProperty,
                    $declarationFilters,
                    $notDeclaringSchemas < $minimumApplyingSchemas,
                );

                $mergedProperty->setRequired($notRequiringSchemas < $minimumApplyingSchemas);

                // A declaration without a type makes the united type unbounded as well: its type hints are dropped
                // like the type hints of a property which isn't declared by every applying nested schema.
                if ($notDeclaringSchemas >= $minimumApplyingSchemas || $mergedProperty->getType(true) === null) {
                    $mergedProperty->setType(null, null, reset: true);
                }

                if (!self::holdsArraysOfObjectsOnly($mergedProperty)) {
                    $mergedProperty->filterDecorators(
                        static fn($decorator): bool => !($decorator instanceof ObjectInstantiationDecorator),
                    );
                }

                $mergedPropertySchema->addProperty($mergedProperty);
            }
        };

        foreach ($nestedSchemas as $nestedSchema) {
            $nestedSchema->onAllPropertiesResolved($transferProperties);
        }
    }

    /**
     * The merged class holds the value which the filters of a declaration transformed (a DateTime), the serializer
     * of the value is derived from the filters. Dropping the filters was rejected: the transformed value was
     * serialized as an empty array.
     *
     * If every applying nested schema declares the property with the same filters, every value the merged class
     * receives is their output: the filters are executed like the filters of a regular class, they skip a value which
     * is transformed already and transform the value provided to a setter. Otherwise the filters of every declaration
     * only describe the value: executing them was rejected, they transformed (or rejected) the value of a declaration
     * without the filter. The serializers of described filters tell the values apart by their type only, the merged
     * class doesn't know which nested schema produced the value.
     *
     * @param array<int, Validator[]> $declarationFilters The filter validators of each declaration
     * @param bool $declaredByEveryApplyingSchema Whether a declaring nested schema applies to every value
     */
    private static function transferFilters(
        PropertyInterface $mergedProperty,
        array $declarationFilters,
        bool $declaredByEveryApplyingSchema,
    ): void {
        $filterChains = array_map(
            static fn(array $filters): array => array_map(
                static fn(Validator $wrapper): string => $wrapper->getValidator()->getIdentifier(),
                $filters,
            ),
            $declarationFilters,
        );
        $executeFilters = $declaredByEveryApplyingSchema && count(array_unique($filterChains, SORT_REGULAR)) === 1;
        $transferredFilters = [];

        foreach ($executeFilters ? [$declarationFilters[0]] : $declarationFilters as $filters) {
            foreach ($filters as $wrapper) {
                $filterValidator = $wrapper->getValidator();

                if (isset($transferredFilters[$filterValidator->getIdentifier()])) {
                    continue;
                }

                $transferredFilters[$filterValidator->getIdentifier()] = true;
                $mergedProperty->addValidator(
                    $executeFilters ? clone $filterValidator : $filterValidator->withoutExecution(),
                    $wrapper->getPriority(),
                    $wrapper->getSourceKey(),
                );
            }
        }
    }

    /**
     * Whether every array a property of a merged class holds is an object of a declaration, which the composition
     * hands over as the instance of its class: the instantiation of the class of the first declaration (which the
     * united declarations keep) is applied only then. Not if a declaration keeps an array as provided (an untyped
     * declaration, an array declaration): the value of such a declaration matching only its own nested schema was
     * turned into an object of the class of the first declaration, which rejects it (an empty array missing a
     * required property, an object invalid for the class).
     */
    private static function holdsArraysOfObjectsOnly(PropertyInterface $mergedProperty): bool
    {
        $type = $mergedProperty->getType(true);

        return $type !== null && !in_array('array', $type->getNames(), true);
    }

    /**
     * Get the class path out of the file path of a schema file
     */
    protected function setCurrentClassPath(string $jsonSchemaFile): void
    {
        $fileDir  = str_replace('\\', '/', dirname($jsonSchemaFile));
        $baseDir  = str_replace('\\', '/', $this->schemaProvider->getBaseDirectory());
        $relative = str_replace($baseDir, '', $fileDir);

        // If the file is outside the provider's base directory, str_replace leaves the absolute
        // path untouched. In that case fall back to using just the last directory component so
        // the generated class path stays sensible rather than encoding an absolute path.
        if ($relative === $fileDir) {
            $relative = basename($fileDir);
        }

        $pieces = array_map(
            static fn(string $directory): string => ucfirst((string) preg_replace('/\W/', '', $directory)),
            explode('/', $relative),
        );

        $this->currentClassPath = join('\\', array_filter($pieces));
    }

    public function getCurrentClassPath(): string
    {
        return $this->currentClassPath;
    }

    public function getCurrentClassName(): string
    {
        return $this->currentClassName;
    }

    public function getGeneratedFiles(): array
    {
        return $this->generatedFiles;
    }

    public function getGeneratorConfiguration(): GeneratorConfiguration
    {
        return $this->generatorConfiguration;
    }

    /**
     * The detector of compositions which require their own schema, shared by the generation run so the locations
     * found free of cycles are walked once
     */
    public function getCompositionCycleDetector(): CompositionCycleDetector
    {
        return $this->compositionCycleDetector;
    }

    public function getSchemaProvider(): SchemaProviderInterface
    {
        return $this->schemaProvider;
    }

    public function getProcessedFileSchema(string $fileKey): ?Schema
    {
        return $this->processedFileSchemas[$this->normaliseFileKey($fileKey)] ?? null;
    }

    public function registerProcessedFileSchema(string $fileKey, Schema $schema): void
    {
        $this->processedFileSchemas[$this->normaliseFileKey($fileKey)] = $schema;
    }

    /**
     * Normalise a file path or URL to a consistent key for processedFileSchemas.
     * On Windows, RecursiveDirectoryIterator may produce backslash-separated paths while
     * RefResolverTrait produces forward-slash paths for the same file. Normalising to forward
     * slashes ensures the two representations map to the same key.
     */
    private function normaliseFileKey(string $fileKey): string
    {
        return str_replace('\\', '/', $fileKey);
    }

    /**
     * The location of a schema file which is the same wherever the schemas are generated from: the path relative to
     * the base directory of the provider, a URL as it is. The location of a referenced file enters the hash which a
     * colliding class name gets appended (see claimClassName()), so the absolute path would make the generated code
     * depend on the directory the schemas are checked out to.
     */
    public function getPortableFileLocation(string $file): string
    {
        $file = $this->normaliseFileKey($file);

        if (str_contains($file, '://')) {
            return $file;
        }

        $baseDirectory = rtrim($this->normaliseFileKey($this->schemaProvider->getBaseDirectory()), '/');
        $baseDirectorySegments = explode('/', $baseDirectory);
        $fileSegments = explode('/', $file);
        $commonSegments = 0;

        while (
            $commonSegments < count($baseDirectorySegments)
            && ($fileSegments[$commonSegments] ?? null) === $baseDirectorySegments[$commonSegments]
        ) {
            $commonSegments++;
        }

        return str_repeat('../', count($baseDirectorySegments) - $commonSegments)
            . implode('/', array_slice($fileSegments, $commonSegments));
    }

    /**
     * Process an external schema file with its canonical class name and path, exactly as
     * process() would, but without overwriting the current class path / class name context
     * (which belongs to the schema that triggered the $ref resolution).
     *
     * Returns the resulting Schema, or null if the file does not define an object/composition.
     *
     * @throws SchemaException
     */
    public function processTopLevelSchema(JsonSchema $jsonSchema): ?Schema
    {
        $savedClassPath  = $this->currentClassPath;
        $savedClassName  = $this->currentClassName;

        $this->setCurrentClassPath($jsonSchema->getFile());
        $this->currentClassName = $this->generatorConfiguration->getClassNameGenerator()->getClassName(
            str_ireplace('.json', '', basename($jsonSchema->getFile())),
            $jsonSchema,
            false,
        );

        try {
            $schema = $this->processSchema(
                $jsonSchema,
                $this->currentClassPath,
                $this->currentClassName,
                new SchemaDefinitionDictionary($jsonSchema),
                true,
            );
        } catch (SchemaException $exception) {
            // Everything thrown here is a fault in the referenced schema itself, not a failure to
            // reach it - this method only runs once the reference has already resolved to a file.
            // Marking it keeps RefResolver::resolveReference() from restating it as
            // "Unresolved Reference", which would blame the reference site for a problem in the
            // content it points at.
            throw $exception->markAsReferencedSchemaFailure();
        }

        $this->currentClassPath = $savedClassPath;
        $this->currentClassName = $savedClassName;

        return $schema;
    }

    /**
     * Transfer properties of composed properties to the given schema to offer a complete model
     * including all composed properties.
     *
     * This is an internal pipeline mechanic: not a JSON Schema keyword and therefore not
     * a Draft modifier. It is called as an explicit post-step from generateModel after all Draft
     * modifiers have run on the root-level BaseProperty, and for a root which references a
     * definition consisting of a composition (RefResolver).
     *
     * @throws SchemaException
     */
    public function transferComposedPropertiesToSchema(PropertyInterface $property, Schema $schema): void
    {
        foreach ($property->getValidators() as $validator) {
            $validator = $validator->getValidator();

            // Only the compositions are transferred. The property of a referenced definition also
            // carries the validators of its value keywords: its enum and const are built for the
            // object of the class by RefResolver, the keywords of other types never apply to it.
            if (!is_a($validator, AbstractComposedPropertyValidator::class)) {
                continue;
            }

            // The composition of a referenced definition is bound to the property which was built for the definition.
            // It validates the object of the class now, like a composition of the class: its exceptions name the
            // class, which is no location (see PropertyValidatorInterface::validatesGeneratedClass()). Transferring
            // the validator as it is was rejected: the class name became a segment of the instance pointer of each
            // error below the composition. The name of the property doesn't name the class: a definition merged
            // with the keywords next to a reference on a property is named like the property.
            if (!$property instanceof BaseProperty) {
                $validator = $validator->withProperty(
                    new BaseProperty($schema->getClassName(), new PropertyType('object'), $property->getJsonSchema()),
                );
            }

            // If the transferred validator of the composed property is also a composed property
            // strip the nested composition validations from the added validator. The nested
            // composition will be validated in the object generated for the nested composition
            // which will be executed via an instantiation. Consequently, the validation must not
            // be executed in the outer composition.
            // The transfer continues with the validator the schema renders: state the transfer adds to the validator
            // (see mergeBranchObjects()) must reach the rendered copy.
            $validator = ($validator instanceof ComposedPropertyValidator)
                ? $validator->withoutNestedCompositionValidation()
                : $validator;

            $schema->addBaseValidator($validator);

            if (
                !is_a(
                    $validator->getCompositionProcessor(),
                    ComposedPropertiesValidatorFactoryInterface::class,
                    true,
                )
            ) {
                $this->registerAffectedPropertiesOfNonTransferringComposition($validator);

                continue;
            }

            $branchesForValidator = $validator instanceof ConditionalPropertyValidator
                ? $validator->getConditionBranches()
                : $validator->getComposedProperties();

            $totalBranches = count($branchesForValidator);
            $resolvedPropertiesCallbacks = 0;
            $seenBranchPropertyNames = [];

            foreach ($validator->getComposedProperties() as $branchIndex => $composedProperty) {
                $composedProperty->onResolve(function () use (
                    $branchIndex,
                    $composedProperty,
                    $property,
                    $validator,
                    $branchesForValidator,
                    $totalBranches,
                    $schema,
                    &$resolvedPropertiesCallbacks,
                    &$seenBranchPropertyNames,
                ): void {
                    if (!$composedProperty->getNestedSchema()) {
                        // allOf requires every branch to hold simultaneously, so a typed branch
                        // with no nested schema (only an object-asserting branch gets one) can
                        // never be satisfied alongside this object context - a genuine
                        // contradiction (e.g. allOf: [{type: integer}] under an object schema).
                        // oneOf/anyOf/if-then-else need only ONE branch to match, so a
                        // differently-typed branch (e.g. the array branch of a oneOf reached while
                        // narrowing a `{type: [object, array]}` property to its object variant)
                        // is simply not reachable from here, not a contradiction.
                        $isConjunctiveComposition = is_a(
                            $validator->getCompositionProcessor(),
                            AllOfValidatorFactory::class,
                            true,
                        );

                        if ($isConjunctiveComposition && $composedProperty->getType() !== null) {
                            throw new SchemaException(
                                sprintf(
                                    "No nested schema for composed property %s in file %s found",
                                    $property->getName(),
                                    $property->getJsonSchema()->getFile(),
                                ),
                                $property->getJsonSchema(),
                            );
                        }

                        // A branch with neither a nested schema nor an explicit type (e.g. a $ref
                        // to a definition carrying only annotation keywords) matches any value and
                        // contributes no properties to transfer - not an error, unlike the
                        // conjunctive/typed conflict handled above.
                        $this->finalizeComposedBranchResolution(
                            in_array($composedProperty, $branchesForValidator, true),
                            $totalBranches,
                            $resolvedPropertiesCallbacks,
                            $seenBranchPropertyNames,
                            $validator,
                            $property,
                            $schema,
                        );

                        return;
                    }

                    $isBranchForValidator = in_array($composedProperty, $branchesForValidator, true);

                    $composedProperty->getNestedSchema()->onAllPropertiesResolved(
                        function () use (
                            $branchIndex,
                            $composedProperty,
                            $property,
                            $validator,
                            $isBranchForValidator,
                            $totalBranches,
                            $schema,
                            &$resolvedPropertiesCallbacks,
                            &$seenBranchPropertyNames,
                        ): void {
                            foreach ($composedProperty->getNestedSchema()->getProperties() as $branchProperty) {
                                if ($this->declaresArrayWithUniqueItems($branchProperty)) {
                                    return;
                                }
                            }

                            $branchLabel = $this->getCompositionBranchLabel(
                                $validator,
                                $composedProperty,
                                $branchIndex,
                            );

                            foreach ($composedProperty->getNestedSchema()->getProperties() as $branchProperty) {
                                $this->branchFilterScope->assertBranchFilterIsDeclaredOnce(
                                    $schema,
                                    $validator,
                                    $composedProperty,
                                    $branchProperty,
                                );

                                if ($branchLabel !== null) {
                                    $this->checkRootBranchDefaultConflict(
                                        $branchProperty,
                                        $branchLabel,
                                        $validator,
                                        $schema,
                                    );
                                }

                                $transferredProperty = $this->cloneTransferredProperty(
                                    $schema,
                                    $branchProperty,
                                    $composedProperty,
                                    $validator,
                                );
                                $adoptFilters = $this->branchFilterScope->detachFiltersForAdoption(
                                    $schema,
                                    $transferredProperty,
                                    $branchProperty,
                                );

                                // The schema processor lets a merge with a property already registered
                                // retype it (e.g. a number narrowed to int by an integer branch).
                                $schema->addProperty(
                                    $transferredProperty,
                                    $validator->getCompositionProcessor(),
                                    null,
                                    $this,
                                );

                                if ($adoptFilters !== null) {
                                    $adoptFilters();
                                }

                                if ($validator->publishesBranchValueOf($schema, $composedProperty, $branchProperty)) {
                                    $this->branchFilterScope->takeOverBranchFilteredValue($schema, $branchProperty);
                                }

                                $composedProperty->appendAffectedObjectProperty($branchProperty);
                                $seenBranchPropertyNames[$branchProperty->getName()] = true;
                            }

                            $this->finalizeComposedBranchResolution(
                                $isBranchForValidator,
                                $totalBranches,
                                $resolvedPropertiesCallbacks,
                                $seenBranchPropertyNames,
                                $validator,
                                $property,
                                $schema,
                            );
                        },
                    );
                });
            }
        }
    }

    /**
     * Known gap: the schema takes over no property of a branch which declares an array with `uniqueItems` itself, the
     * accessors are missing. The schema validates the items of an array it takes over as well, also in the data of
     * another branch. Taking over the properties was rejected until the branch alone validates them: two branches of a
     * oneOf which declare different items for one array would reject each other's valid data.
     *
     * Type lists and references next to other keywords are taken over like an array without `uniqueItems`.
     */
    private function declaresArrayWithUniqueItems(PropertyInterface $property): bool
    {
        $json = $property->getJsonSchema()->getJson();

        if ($property instanceof PropertyProxy || is_array($json['type'] ?? null)) {
            return false;
        }

        foreach ($property->getValidators() as $validator) {
            $validator = $validator->getValidator();

            if (
                ($validator instanceof UniqueItemsValidator && isset($json['uniqueItems']))
                || (
                    $validator instanceof ArrayItemValidator
                    && $this->declaresArrayWithUniqueItems($validator->getNestedProperty())
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A composition which doesn't transfer its branch properties to the schema (not) still caches the result of each
     * branch for updates, and a branch is only evaluated again if an update changes one of its affected properties.
     * The properties of the branch are registered as affected without transferring them: a not branch must not add
     * properties to the schema.
     *
     * Registering nothing was rejected: the cached result of a branch which didn't match would never be invalidated,
     * so an update which makes the not branch match (e.g. adding the property the branch requires) was accepted
     * although the constructor rejects the resulting data.
     */
    private function registerAffectedPropertiesOfNonTransferringComposition(
        AbstractComposedPropertyValidator $validator,
    ): void {
        foreach ($validator->getComposedProperties() as $composedProperty) {
            $composedProperty->onResolve(static function () use ($composedProperty): void {
                $nestedSchema = $composedProperty->getNestedSchema();

                if (!$nestedSchema) {
                    return;
                }

                $nestedSchema->onAllPropertiesResolved(
                    static function () use ($composedProperty, $nestedSchema): void {
                        foreach ($nestedSchema->getProperties() as $branchProperty) {
                            $composedProperty->appendAffectedObjectProperty($branchProperty);
                        }
                    },
                );
            });
        }
    }

    /**
     * Run the once-per-composition cross-branch checks and property-attribute synthesis after the
     * final branch of a composed property has finished contributing its properties to the schema -
     * whether by transferring named properties from a nested schema, or by contributing none
     * because the branch has neither a nested schema nor an explicit type.
     *
     * @param array<string, true> $seenBranchPropertyNames
     */
    private function finalizeComposedBranchResolution(
        bool $isBranchForValidator,
        int $totalBranches,
        int &$resolvedPropertiesCallbacks,
        array $seenBranchPropertyNames,
        AbstractComposedPropertyValidator $validator,
        PropertyInterface $property,
        Schema $schema,
    ): void {
        if (!$isBranchForValidator || ++$resolvedPropertiesCallbacks !== $totalBranches) {
            return;
        }

        // PHP stores a numeric property name ("1000") as an integer key of the map: the names are cast back.
        $branchPropertyNames = array_map(strval(...), array_keys($seenBranchPropertyNames));

        $this->branchFilterScope->assertAnyOfFiltersAreUnambiguous($validator, $schema, $branchPropertyNames);

        foreach ($branchPropertyNames as $branchPropertyName) {
            $schema->getPropertyMerger()->checkForTotalConflict(
                $branchPropertyName,
                $totalBranches,
                $schema->getJsonSchema(),
            );
        }

        $this->checkCrossBranchDefaultConflicts($validator, $property);

        $this->mergeBranchObjects($validator, $schema);

        $this->propertyAttributeSynthesizer->synthesiseForValidator($validator, $schema, $branchPropertyNames);
    }

    /**
     * Several branches of an anyOf or allOf may declare the same property with different objects. More than one of
     * them may apply (every branch of an allOf), so the class of a single branch doesn't represent the value: the
     * composition hands over an instance of a class which merges the objects, like a composition on a property does
     * (see createMergedProperty()). The branches of a oneOf or if/then/else don't need it: exactly one of them applies
     * and hands over the object of its own class.
     *
     * @throws SchemaException
     */
    private function mergeBranchObjects(AbstractComposedPropertyValidator $validator, Schema $schema): void
    {
        if (!$validator->isAnyOf() && !$validator->isAllOf()) {
            return;
        }

        $branchObjects = [];
        foreach ($validator->getComposedProperties() as $componentIndex => $composedProperty) {
            foreach ($composedProperty->getNestedSchema()?->getProperties() ?? [] as $branchProperty) {
                if (
                    $branchProperty->getNestedSchema() !== null
                    && $validator->publishesBranchValueOf($schema, $composedProperty, $branchProperty)
                ) {
                    $branchObjects[$branchProperty->getName()][$componentIndex] = $branchProperty;
                }
            }
        }

        foreach ($branchObjects as $branchPropertyName => $branchProperties) {
            // PHP stores a numeric property name ("1000") as an integer key of the map.
            $propertyName = (string) $branchPropertyName;
            $branchSchemas = [];
            foreach ($branchProperties as $branchProperty) {
                $branchSchemas[spl_object_id($branchProperty->getNestedSchema())] = $branchProperty->getNestedSchema();
            }

            // Identical objects share one class (see generateModel()), which represents the value of every branch.
            if (count($branchSchemas) < 2) {
                continue;
            }

            // Located at the property of the first declaring branch, which names the merged class after the property.
            // The schema of the branch property is not used as the location: a property referencing another file
            // carries the location of the referenced schema, which names the class after a hash of its content.
            $firstBranchSchema = $validator->getComposedProperties()[array_key_first($branchProperties)]
                ->getBranchSchema();
            $mergeSchema = $firstBranchSchema
                ->withPointer(
                    $firstBranchSchema->getPointer() . '/properties/' . JsonSchemaUtil::encodePointer($propertyName),
                )
                ->withJson([
                    ($validator->isAllOf() ? 'allOf' : 'anyOf') => array_values(array_map(
                        static fn(PropertyInterface $branchProperty): array =>
                            $branchProperty->getJsonSchema()->getJson(),
                        $branchProperties,
                    )),
                ]);

            $mergedProperty = $this->getMergedProperty(
                $schema,
                $propertyName,
                $branchProperties,
                $mergeSchema->withJson(['propertySchema' => $mergeSchema]),
                $schema->getClassName(),
                $validator->isAllOf() ? self::EVERY_OBJECT_APPLIES : 1,
            );

            // The merged class declares the properties of the objects: it needs the imports of their classes.
            foreach ($branchSchemas as $branchSchema) {
                $mergedProperty->getNestedSchema()->addNamespaceTransferDecorator(
                    new SchemaNamespaceTransferDecorator($branchSchema),
                );
            }

            $validator->addMergedBranchProperty($schema, $propertyName, $mergedProperty, $branchProperties);

            $branchClassNames = array_map(
                static fn(Schema $branchSchema): string => $branchSchema->getClassName(),
                $branchSchemas,
            );

            $schema->withOwnedProperty(
                $propertyName,
                static function (PropertyInterface $property) use ($mergedProperty, $branchClassNames): void {
                    $property->setNestedSchema($mergedProperty->getNestedSchema());

                    // A property which is widened to mixed (a branch which doesn't declare it applies) stays mixed.
                    if ($property->getType(true) !== null) {
                        $replaceBranchClasses = static fn(PropertyType $type): PropertyType => new PropertyType(
                            [
                                ...array_diff($type->getNames(), $branchClassNames),
                                $mergedProperty->getNestedSchema()->getClassName(),
                            ],
                            $type->isNullable(),
                        );

                        $property->setType(
                            $replaceBranchClasses($property->getType()),
                            $replaceBranchClasses($property->getType(true)),
                        );
                    }
                },
            );
        }
    }

    /**
     * Clone the provided property to transfer it to a schema. Sets the nullability and required
     * flag based on the composition processor used to set up the composition. Widens the type to
     * mixed when a path exists on which no anyOf/oneOf/conditional branch declaring the property
     * applies, preventing TypeError when raw input values of an arbitrary type are stored in the
     * property slot.
     */
    private function cloneTransferredProperty(
        Schema $schema,
        PropertyInterface $property,
        CompositionPropertyDecorator $sourceBranch,
        AbstractComposedPropertyValidator $validator,
    ): PropertyInterface {
        $compositionProcessor = $validator->getCompositionProcessor();

        // The unevaluated items are converted on the transferred property, which has to know the items evaluated by a
        // contains next to them
        $convertsUnevaluatedItems = array_filter(
            $property->getValidators(),
            static fn(Validator $container): bool => $container->getValidator() instanceof UnevaluatedItemsValidator,
        ) !== [];

        // A property referencing a definition must not change the definition, which other properties share.
        // A dependency validates the keys of the object only if the branch applies: the composition validates it.
        // Keeping it on the transferred property was rejected: the model then enforces the dependency of a
        // oneOf/anyOf branch also for data matching another branch, and reports a violation of an allOf branch twice.
        // The same holds for a contains, a uniqueItems and an unevaluatedItems: false, which never convert the value.
        $transferredProperty = PropertyProxy::copy($property)
            ->filterValidators(static fn(Validator $container): bool => match (true) {
                $container->getValidator() instanceof DependencyValidatorInterface,
                $container->getValidator() instanceof UniqueItemsValidator,
                $container->getValidator() instanceof NoUnevaluatedItemsValidator => false,
                $container->getValidator() instanceof ArrayContainsValidator => $convertsUnevaluatedItems,
                default => $container->getValidator() instanceof PropertyTemplateValidator,
            })
            ->setDefaultValue(null)
            ->filterDecorators(static fn($decorator): bool =>
                !($decorator instanceof DefaultArrayToEmptyArrayDecorator));

        $this->branchFilterScope->scopeFiltersToBranch($schema, $transferredProperty, $sourceBranch, $validator);

        // The class of the branch instantiates a nested object and the active branch hands the instance over (see
        // AbstractComposedPropertyValidator::publishesBranchValueOf()). The copy must not instantiate the class of its
        // branch itself: it would do so for the data of every other branch. The condition of an if/then/else only
        // selects the branch, the schema keeps the value as provided unless then/else hands over a value.
        if (
            $property->getNestedSchema() !== null
            && (
                $validator->publishesBranchValueOf($schema, $sourceBranch, $property)
                || ($validator instanceof ConditionalPropertyValidator && $sourceBranch === $validator->getIfBranch())
            )
        ) {
            $transferredProperty->filterDecorators(
                static fn($decorator): bool => !($decorator instanceof ObjectInstantiationDecorator),
            );
        }

        if (!is_a($compositionProcessor, AllOfValidatorFactory::class, true)) {
            $transferredProperty->setRequired(false);

            if ($transferredProperty->getType()) {
                $transferredProperty->setType(
                    new PropertyType($transferredProperty->getType()->getNames(), true),
                    new PropertyType($transferredProperty->getType(true)->getNames(), true),
                );
            }

            $wideningBranches = $validator instanceof ConditionalPropertyValidator
                ? $validator->getConditionBranches()
                : $validator->getComposedProperties();

            if (
                $this->hasImplicitUnconstrainedBranch($validator)
                || $this->branchPropertyNeedsWidening($property->getName(), $sourceBranch, $wideningBranches)
            ) {
                $transferredProperty->setType(null, null, reset: true);
            }

            // Blank the branch schema for disjunctive compositions (anyOf/oneOf/if): a constraint
            // declared on one branch (e.g. an enum on a single oneOf branch while another branch
            // accepts free-form values) must not leak onto the outer merged property, which a
            // value may satisfy via a different branch. For allOf every branch constraint applies
            // to the same value, so the schema is preserved instead - keeping representation-level
            // information such as enum sub-schemas visible to post processors on the merged
            // property, matching the dedicated _Merged_ class path.
            $transferredProperty->setJsonSchema($transferredProperty->getJsonSchema()->withJson([]));
        }

        return $transferredProperty;
    }

    /**
     * Returns true for an if/then/else which defines only one of its branches. The missing branch is
     * an implicit branch without any constraint: while the defined branch is inactive a value of any
     * type is valid for the properties it declares. The defined branch alone therefore cannot assign
     * a typed slot to such a property.
     *
     * Rejected alternative: keeping the typed slot and rejecting a value of another type outside of the
     * active branch. That would invalidate instances the schema allows and silently change which values
     * are valid instead of the type contract of the generated accessor.
     */
    private function hasImplicitUnconstrainedBranch(AbstractComposedPropertyValidator $validator): bool
    {
        return $validator instanceof ConditionalPropertyValidator && count($validator->getConditionBranches()) < 2;
    }

    /**
     * Returns true when another anyOf/oneOf (or then/else) branch doesn't declare the property named $propertyName
     * but allows additional properties (i.e. does NOT declare additionalProperties: false). While only such a branch
     * applies, the property slot receives the raw input value of any type, so the type hint is removed.
     *
     * A property which other branches declare as well is no exception: Schema::addProperty merges the types of the
     * declaring branches only. Skipping the widening as soon as another branch declares the property was rejected:
     * oneOf [{owner: string}, {owner: string}, {}] then typed the property as string, and the valid input
     * {"owner": 5} matching the third branch made the getter throw a TypeError.
     *
     * Returns false when every other branch declares the property or doesn't allow additional properties (the
     * property can't be present while only such a branch applies).
     *
     * @param CompositionPropertyDecorator[] $allBranches
     */
    private function branchPropertyNeedsWidening(
        string $propertyName,
        CompositionPropertyDecorator $sourceBranch,
        array $allBranches,
    ): bool {
        foreach ($allBranches as $branch) {
            if ($branch === $sourceBranch || $branch->getNestedSchema()?->getProperty($propertyName) !== null) {
                continue;
            }

            if (self::acceptsUndeclaredProperty($branch->getBranchSchema()->getJson(), $propertyName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an object schema which doesn't declare the property holds a value for it: the schema allows additional
     * properties, or one of its patternProperties accepts the name. Checking additionalProperties only was rejected:
     * a schema with `"additionalProperties": false` holds the value of a matching pattern of any type, a getter typed
     * by another schema threw a TypeError for it. A pattern with the schema `false` rejects every value.
     *
     * @param array<string, mixed> $json
     */
    private static function acceptsUndeclaredProperty(array $json, string $propertyName): bool
    {
        if (($json['additionalProperties'] ?? true) !== false) {
            return true;
        }

        foreach ($json['patternProperties'] ?? [] as $pattern => $patternSchema) {
            if (
                $patternSchema !== false
                && preg_match(PcrePattern::fromSchemaPattern((string) $pattern), $propertyName) === 1
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Throws a SchemaException when a branch property carries a non-null default that differs
     * from a root-registered property of the same name in the parent schema.
     *
     * Transferred branch properties have their default removed before they are added to the parent
     * schema (a branch default is applied by the composition when the branch matches), so only
     * root-level properties carry an assigned default. A property of the parent schema with an
     * assigned default (see DefaultValue::assignedTo()) was therefore added at the root level.
     *
     * Does NOT classify against output-space defaults — only the raw branch default (before
     * transfer clears it) is compared to the existing root default.
     *
     * @param string $branchLabel Human-readable branch identifier for the error message
     *                            (e.g. 'allOf/0', 'then', 'else').
     */
    private function checkRootBranchDefaultConflict(
        PropertyInterface $branchProperty,
        string $branchLabel,
        AbstractComposedPropertyValidator $validator,
        Schema $schema,
    ): void {
        $branchDefault = DefaultValue::assignedTo($branchProperty);
        $existingProperty = $schema->getProperty($branchProperty->getName());

        if ($branchDefault !== null && $existingProperty !== null) {
            $existingDefault = DefaultValue::assignedTo($existingProperty);

            if ($existingDefault !== null && !$existingDefault->declaresSameValueAs($branchDefault)) {
                throw new SchemaException(
                    sprintf(
                        "Conflicting default values for property '%s' under %s composition in file %s:"
                            . ' root=%s, %s=%s',
                        $branchProperty->getName(),
                        $this->getCompositionKeyword($validator),
                        $branchProperty->getJsonSchema()->getFile(),
                        $existingDefault->format(),
                        $branchLabel,
                        $branchDefault->format(),
                    ),
                    $branchProperty->getJsonSchema(),
                );
            }
        }

        // Check patternProperties defaults applying to the outer schema. Any pattern that matches
        // the branch property name either agrees with the branch default (fine) or conflicts with
        // it (SchemaException). When the branch property has no explicit default, the first
        // matching pattern default is propagated to it; subsequent patterns must agree.
        $effectiveBranchDefault = $branchDefault;

        foreach ($schema->getPatternDefaults($branchProperty->getName()) as [$pattern, $patternDefault]) {
            if ($effectiveBranchDefault !== null && !$effectiveBranchDefault->declaresSameValueAs($patternDefault)) {
                throw new SchemaException(
                    sprintf(
                        "Conflicting default values for property '%s' under %s composition in file %s:"
                            . " pattern '%s'=%s, %s=%s",
                        $branchProperty->getName(),
                        $this->getCompositionKeyword($validator),
                        $branchProperty->getJsonSchema()->getFile(),
                        $pattern,
                        $patternDefault->format(),
                        $branchLabel,
                        $effectiveBranchDefault->format(),
                    ),
                    $branchProperty->getJsonSchema(),
                );
            }

            // fitted to the type of the branch property like its own default (the stated 5.0 of an `integer` is 5)
            if ($effectiveBranchDefault === null) {
                $effectiveBranchDefault = NumericLiteral::fitDefault($branchProperty, $patternDefault);
                $branchProperty->setDefaultValue($effectiveBranchDefault);
            }
        }
    }

    /**
     * Returns a human-readable label for the given branch suitable for use in conflict error
     * messages, or null when the branch should be excluded from conflict checks.
     *
     * For if/then/else compositions the 'if' branch is purely a condition check and carries no
     * applied defaults, so it returns null. The 'then' and 'else' branches return their keyword.
     * For allOf / anyOf / oneOf the label is '<keyword>/<branchIndex>'.
     */
    private function getCompositionBranchLabel(
        AbstractComposedPropertyValidator $validator,
        CompositionPropertyDecorator $composedProperty,
        int $branchIndex,
    ): ?string {
        if (!($validator instanceof ConditionalPropertyValidator)) {
            return $this->getCompositionKeyword($validator) . '/' . $branchIndex;
        }

        $conditionBranches = $validator->getConditionBranches();
        $conditionIndex = array_search($composedProperty, $conditionBranches, true);

        if ($conditionIndex === false) {
            // This is the 'if' branch — it applies no defaults, so skip it.
            return null;
        }

        // Use object identity rather than the filtered-array index. When only an else branch
        // is present (no then), it occupies index 0 in conditionBranches after array_values,
        // so an index-based check would incorrectly return 'then' for the else branch.
        return $composedProperty === $validator->getThenBranch() ? 'then' : 'else';
    }

    /**
     * Checks all composition branches for properties with conflicting non-null default values.
     * Only meaningful for allOf and anyOf, where multiple branches can match simultaneously —
     * for oneOf and if/then/else at most one branch matches, so per-branch defaults cannot
     * conflict at runtime and this check is skipped.
     */
    private function checkCrossBranchDefaultConflicts(
        AbstractComposedPropertyValidator $validator,
        PropertyInterface $compositionProperty,
    ): void {
        // Only allOf and anyOf can have multiple simultaneously-matching branches.
        // For oneOf and if/then/else exactly one branch matches, so different per-branch
        // defaults are not a conflict.
        if (
            !is_a($validator->getCompositionProcessor(), AllOfValidatorFactory::class, true)
            && !is_a($validator->getCompositionProcessor(), AnyOfValidatorFactory::class, true)
        ) {
            return;
        }

        $keyword = $this->getCompositionKeyword($validator);

        /** @var array<string, array<int, mixed>> $defaultsByProperty Property name → [branchIndex => default] */
        $defaultsByProperty = [];

        foreach ($validator->getComposedProperties() as $branchIndex => $composedBranch) {
            $nestedSchema = $composedBranch->getNestedSchema();
            if ($nestedSchema === null) {
                continue;
            }

            foreach ($nestedSchema->getProperties() as $branchProperty) {
                $branchDefault = DefaultValue::assignedTo($branchProperty);
                if ($branchDefault !== null) {
                    $defaultsByProperty[$branchProperty->getName()][$branchIndex] = $branchDefault;
                }
            }
        }

        foreach ($defaultsByProperty as $propertyName => $defaultsByBranch) {
            $firstDefault = reset($defaultsByBranch);
            $hasConflict = false;
            foreach ($defaultsByBranch as $branchDefault) {
                if (!$branchDefault->declaresSameValueAs($firstDefault)) {
                    $hasConflict = true;
                    break;
                }
            }

            if (!$hasConflict) {
                continue;
            }

            $sites = [];
            foreach ($defaultsByBranch as $branchIndex => $branchDefault) {
                $sites[] = sprintf('%s/%d=%s', $keyword, $branchIndex, $branchDefault->format());
            }

            throw new SchemaException(
                sprintf(
                    "Conflicting default values for property '%s' under %s composition in file %s: %s",
                    $propertyName,
                    $keyword,
                    $compositionProperty->getJsonSchema()->getFile(),
                    implode(', ', $sites),
                ),
                $compositionProperty->getJsonSchema(),
            );
        }
    }

    private function getCompositionKeyword(AbstractComposedPropertyValidator $validator): string
    {
        return match (true) {
            is_a($validator->getCompositionProcessor(), AllOfValidatorFactory::class, true) => 'allOf',
            is_a($validator->getCompositionProcessor(), AnyOfValidatorFactory::class, true) => 'anyOf',
            is_a($validator->getCompositionProcessor(), OneOfValidatorFactory::class, true) => 'oneOf',
            default                                                                          => 'if/then/else',
        };
    }

    private function getTargetFileName(string $classPath, string $className): string
    {
        return join(
            DIRECTORY_SEPARATOR,
            array_filter([$this->destination, str_replace('\\', DIRECTORY_SEPARATOR, $classPath), $className]),
        ) . '.php';
    }
}
