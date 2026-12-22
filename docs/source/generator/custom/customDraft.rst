Custom Drafts
=============

The *Draft* system defines which JSON Schema keywords are recognised during model generation and
how each keyword is translated into PHP code.  Every ``GeneratorConfiguration`` has a
*draft* — by default ``AutoDetectionDraft``, which inspects the ``$schema`` keyword in each
schema file and picks the appropriate draft automatically.

You can replace the default draft with a concrete ``DraftInterface`` implementation to pin all
schemas to a single set of rules, or supply a ``DraftFactoryInterface`` implementation to choose
the draft dynamically per schema node.

Concepts
--------

Type
    A named JSON Schema type (``"object"``, ``"string"``, ``"integer"``, ``"number"``,
    ``"boolean"``, ``"array"``, ``"null"``, or the virtual ``"any"`` type that applies to every
    property regardless of its declared type).

    Each type entry holds an ordered list of *modifiers*.

Modifier (``ModifierInterface``)
    A unit of work that reads the raw JSON Schema for a property and modifies the in-memory
    ``PropertyInterface`` object — adding validators, decorators, type hints, or any other
    enrichment.  Modifiers are executed in registration order, and the ``"any"`` modifiers run
    for every property.

Validator factory (``AbstractValidatorFactory``)
    A special modifier that is keyed to a single JSON Schema keyword (e.g. ``"minLength"``).
    It checks whether that keyword is present in the schema and, if so, adds the corresponding
    validator to the property.  Validator factories are registered via ``Type::addValidator()``.

Implementing a custom draft
---------------------------

The simplest approach is to extend an existing draft (e.g. ``Draft_07``) via the builder API and
override the parts you need.

**Example: add a custom keyword modifier to Draft 7**

.. code-block:: php

    use PHPModelGenerator\Draft\Draft_07;
    use PHPModelGenerator\Draft\DraftBuilder;
    use PHPModelGenerator\Draft\DraftInterface;
    use PHPModelGenerator\Draft\Modifier\ModifierInterface;
    use PHPModelGenerator\Model\Property\PropertyInterface;
    use PHPModelGenerator\Model\Schema;
    use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
    use PHPModelGenerator\SchemaProcessor\SchemaProcessor;

    class DeprecatedModifier implements ModifierInterface
    {
        public function modify(
            SchemaProcessor $schemaProcessor,
            Schema $schema,
            PropertyInterface $property,
            JsonSchema $propertySchema,
        ): void {
            if (!($propertySchema->getJson()['deprecated'] ?? false)) {
                return;
            }

            // Add a PHPDoc annotation or any other enrichment here.
        }
    }

    class MyDraft implements DraftInterface
    {
        public function getDefinition(): DraftBuilder
        {
            // Obtain the standard Draft 7 builder and append a modifier to the 'any' type.
            $builder = (new Draft_07())->getDefinition();
            $builder->getType('any')->addModifier(new DeprecatedModifier());

            return $builder;
        }
    }

Register the custom draft in your generator configuration:

.. code-block:: php

    use PHPModelGenerator\Model\GeneratorConfiguration;

    $configuration = (new GeneratorConfiguration())
        ->setDraft(new MyDraft());

Implementing a draft factory
-----------------------------

If you need to select the draft dynamically, implement ``DraftFactoryInterface``.

``getDraftForSchema()`` is called for every schema node which is processed: the root object of a
schema file as well as each nested property, array item and composition branch. A decision based on
the JSON of the given node (e.g. ``$schema->getJson()['x-my-flag']``) therefore only affects the
nodes carrying the flag, and a single file ends up being processed with different drafts. To select
one draft for a whole document base the decision on information every node of the document shares:

* ``$schema->getFile()`` returns the schema file the node belongs to
* ``$schema->getSchemaUri()`` returns the ``$schema`` URI declared by the document (or by the
  nearest embedded resource), also for nested nodes which don't declare ``$schema`` themselves

.. code-block:: php

    use PHPModelGenerator\Draft\AutoDetectionDraft;
    use PHPModelGenerator\Draft\DraftFactoryInterface;
    use PHPModelGenerator\Draft\DraftInterface;
    use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;

    class MyDraftFactory implements DraftFactoryInterface
    {
        private AutoDetectionDraft $autoDetect;
        private MyDraft $myDraft;

        public function __construct()
        {
            $this->autoDetect = new AutoDetectionDraft();
            $this->myDraft    = new MyDraft();
        }

        public function getDraftForSchema(JsonSchema $schema): DraftInterface
        {
            // Use the custom draft for every node of the schema files located in a legacy directory.
            if (str_contains($schema->getFile(), '/legacy/')) {
                return $this->myDraft;
            }

            return $this->autoDetect->getDraftForSchema($schema);
        }
    }

    $configuration = (new GeneratorConfiguration())
        ->setDraft(new MyDraftFactory());

.. hint::

    The generator builds the rules of a draft once per draft instance and reuses them for every schema the
    instance is returned for. Return the same instance for the same draft (as the factory above does) instead of
    creating a new instance per call. Different instances of one draft class may define different drafts: each
    instance gets rules of its own.
