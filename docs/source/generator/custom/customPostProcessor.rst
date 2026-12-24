Custom Post Processors
======================

You can implement custom post processors to accomplish your tasks. Each post processor must extend the class **PHPModelGenerator\\SchemaProcessor\\PostProcessor\\PostProcessor**. If you have implemented a post processor add the post processor to your `ModelGenerator` and the post processor will be executed for each class.

A custom post processor which adds a custom trait to the generated model (eg. a trait adding methods for an active record pattern implementation) may look like:

.. code-block:: php

    namespace MyApp\Model\Generator\PostProcessor;

    use MyApp\Model\ActiveRecordTrait;
    use PHPModelGenerator\Model\GeneratorConfiguration;
    use PHPModelGenerator\Model\Schema;
    use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;

    class ActiveRecordPostProcessor extends PostProcessor
    {
        public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
        {
            $schema->addTrait(ActiveRecordTrait::class);
        }
    }

.. hint::

    For examples how to implement a custom post processor have a look at the built in post processors located at **src/SchemaProcessor/PostProcessor/**

What can you do inside your custom post processor?

* Add additional traits and interfaces to your models
* Add additional methods and properties to your models
* Add PHP attributes to the generated class or to individual properties (see `PHP Attributes`_ below)
* Hook via **SchemaHooks** into the generated source code and add your snippets at defined places inside the model (see `Schema hooks`_ below):

    * Implement the **ConstructorBeforeValidationHookInterface** to add code to the beginning of your constructor
    * Implement the **ConstructorAfterValidationHookInterface** to add code to the end of your constructor
    * Implement the **GetterHookInterface** to add code to your getter methods
    * Implement the **SetterBeforeValidationHookInterface** to add code to the beginning of your setter methods
    * Implement the **SetterAfterValidationHookInterface** to add code to the end of your setter methods
    * Implement the **SerializationHookInterface** to add code to the end of your serialization process

.. note::

    If an update is rejected (by a setter, the *populate* method, the *additionalProperties().set()* / *additionalProperties().remove()* or the *unevaluatedProperties().set()* / *unevaluatedProperties().remove()* methods), the complete state of the model is restored. This also covers changes the code of your **SetterBeforeValidationHookInterface** hooks applied to the model, so a hook doesn't need to undo its own changes.

.. warning::

    If a setter for a property is called with the same value which is already stored internally (consequently no update of the property is required), the setters will return directly and as a result of that the setter hooks will not be executed.

    This behaviour also applies to properties changed via the *populate* method added by the `PopulatePostProcessor <../builtin/populatePostProcessor.html>`__ and the *additionalProperties().set()* method added by the `AdditionalPropertiesAccessorPostProcessor <../builtin/additionalPropertiesAccessorPostProcessor.html>`__

To execute code before/after the processing of the schemas override the methods **preProcess** and **postProcess** inside your custom post processor.

A post processor instance is used for every run of the generator it was added to (see `Reusing a generator <../../gettingStarted.html#reusing-a-generator>`__). If your post processor collects state while processing the schemas, reset it in **preProcess** so a later run doesn't see the schemas of an earlier one.

PHP Attributes
--------------

You can attach PHP 8.0 `attributes <https://www.php.net/manual/en/language.attributes.overview.php>`__ to the generated class and to individual properties using **PHPModelGenerator\\Model\\Attributes\\PhpAttribute**.

**Class-level attribute** (placed before the ``class`` keyword in the generated file):

.. code-block:: php

    use PHPModelGenerator\Model\Attributes\PhpAttribute;
    use PHPModelGenerator\Model\GeneratorConfiguration;
    use PHPModelGenerator\Model\Schema;
    use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;

    class ORM_EntityPostProcessor extends PostProcessor
    {
        public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
        {
            // No arguments
            $schema->addAttribute(new PhpAttribute(\Doctrine\ORM\Mapping\Entity::class));

            // With positional arguments (pre-rendered PHP expression strings)
            $schema->addAttribute(new PhpAttribute(\Doctrine\ORM\Mapping\Table::class, ["'users'"]));

            // With named arguments
            $schema->addAttribute(new PhpAttribute(
                \Doctrine\ORM\Mapping\Table::class,
                ['name' => "'users'", 'schema' => "'public'"],
            ));
        }
    }

**Property-level attribute** (placed before the property declaration in the generated file):

.. code-block:: php

    use PHPModelGenerator\Model\Attributes\PhpAttribute;
    use PHPModelGenerator\Model\GeneratorConfiguration;
    use PHPModelGenerator\Model\Schema;
    use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;

    class ORM_ColumnPostProcessor extends PostProcessor
    {
        public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
        {
            foreach ($schema->getProperties() as $property) {
                $property->addAttribute(new PhpAttribute(
                    \Doctrine\ORM\Mapping\Column::class,
                    ['name' => "'" . $property->getName() . "'"],
                ));
            }
        }
    }

The constructor of **PhpAttribute** accepts:

* ``$fqcn`` — the fully-qualified class name of the attribute (e.g. ``'Doctrine\\ORM\\Mapping\\Column'``)
* ``$arguments`` — an optional array of pre-rendered PHP expression strings:

  * **Integer keys** → positional arguments (rendered as-is)
  * **String keys** → named arguments (rendered as ``key: value``)

.. hint::

    The library implements a set of attributes which can be configured via the `attribute configuration <../../gettingStarted.html#attributes>`__ on the **GeneratorConfiguration**

Referring to classes
--------------------

Use the name as returned by ``Money::class`` in everything a post processor adds to a model: the code of methods,
validators and schema hooks, the name of a **PropertyType** and type hints. The generator adds the ``use`` statement when
it writes the file and shortens the name. If the short name is taken already the class gets an alias.

.. code-block:: php

    $property->setType(new PropertyType(Money::class));

    // the code of a schema hook
    return sprintf('return %s::fromString($this->price);', Money::class);

A leading backslash is optional: a qualified name always starts at the global namespace, never at the namespace of the
model. The plain name of a class of PHP (eg. ``DateTime``) refers to this class. Any other plain name refers to the
class of this name which the model uses anyway (eg. ``JSONModelInterface``), otherwise to a class of the namespace of
the model. Prefer the full name, which doesn't depend on the content of the model. ``PropertyType::getNames()`` returns
the names of classes with the leading backslash.

.. note::

    ``Schema::addUsedClass()`` is deprecated. It still imports a class for code which uses the short name, but such code
    breaks if another class with the same short name is imported by the method as well.

Schema hooks
------------

A schema hook adds PHP code to a defined place of a generated model. Register it inside the **process** method of your
post processor with ``$schema->addSchemaHook($hook)``; the hook only applies to the class of the given schema. A hook is
an object implementing one of the hook interfaces from the namespace **PHPModelGenerator\\SchemaProcessor\\Hook**.
Its **getCode** method returns the code to insert; an empty string inserts nothing, which allows a hook to apply to a
subset of the properties only.

``ConstructorBeforeValidationHookInterface``: ``getCode(): string``
    Inserted at the beginning of the constructor, before any validation. ``$rawModelDataInput`` contains the provided
    data.

``ConstructorAfterValidationHookInterface``: ``getCode(): string``
    Inserted at the end of the constructor. All properties are validated and set.

``GetterHookInterface``: ``getCode(PropertyInterface $property): string``
    Inserted at the beginning of the getter of the given property.

``SetterBeforeValidationHookInterface``: ``getCode(PropertyInterface $property, bool $batchUpdate = false): string``
    Inserted before the validation of an updated property. ``$modelData['<name>']`` contains the provided value
    (``<name>`` is the name of the property in the schema). ``$batchUpdate`` is ``true`` if the code is inserted into the
    *populate* method of the `PopulatePostProcessor <../builtin/populatePostProcessor.html>`__, ``false`` for the
    setter.

``SetterAfterValidationHookInterface``: ``getCode(PropertyInterface $property, bool $batchUpdate = false): string``
    Inserted after an updated property is validated and set. ``$batchUpdate`` as above.

``SerializationHookInterface``: ``getCode(): string``
    Inserted at the end of the serialization (requires the
    `serialization methods <../../gettingStarted.html#serialization-methods>`__ to be enabled). ``$data`` contains the
    serialized values and may be modified, ``$depth`` and ``$except`` contain the parameters of the serialization.

The code of a hook is inserted verbatim. Render values which originate from the schema (eg. the name of a property) as
a PHP literal (eg. with ``var_export``) instead of interpolating them into a string literal, as a name may contain
quotes or backslashes.

An exception thrown by the code of a hook leaves the model unchanged, also if the hook belongs to a nested object, an
array item or a branch of a composition (compare
`exceptions which are no validation errors <../../gettingStarted.html#exceptions-which-are-no-validation-errors>`__). A
``ValidationException`` is the result of a validation instead: a model which contains the model of the hook as a nested
object evaluates it like the other errors of the nested object. To report several errors, throw an error registry only
if error collection is enabled: without error collection a registry is no validation result and leaves the model
unchanged.

A post processor which records the properties changed via the setters:

.. code-block:: php

    namespace MyApp\Model\Generator\PostProcessor;

    use MyApp\Model\ChangeTrackingTrait;
    use PHPModelGenerator\Model\GeneratorConfiguration;
    use PHPModelGenerator\Model\Property\PropertyInterface;
    use PHPModelGenerator\Model\Schema;
    use PHPModelGenerator\SchemaProcessor\Hook\SetterAfterValidationHookInterface;
    use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;

    class ChangeTrackingPostProcessor extends PostProcessor
    {
        public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
        {
            // the trait declares the property $changedProperties and a getter for it
            $schema->addTrait(ChangeTrackingTrait::class);

            $schema->addSchemaHook(new class () implements SetterAfterValidationHookInterface {
                public function getCode(PropertyInterface $property, bool $batchUpdate = false): string
                {
                    return sprintf('$this->changedProperties[%s] = true;', var_export($property->getName(), true));
                }
            });
        }
    }

Execution order
---------------

The post processors are executed in the following order:

#. **preProcess** of every post processor, once per *generateModels* call.
#. **process** of every post processor for every generated class. The post processors which are always active (they
   implement the handling of compositions, additional, pattern and unevaluated properties) are executed first, followed
   by the post processors added via *addPostProcessor* in the order they were added. The post processor which adds the
   `serialization methods <../../gettingStarted.html#serialization-methods>`__ is executed last, so your post
   processors can't rely on these methods being present yet. All classes are processed before the first class is
   rendered, so a post processor may also modify the schema of another class.
#. **postProcess** of every post processor, once per *generateModels* call after all classes have been rendered.
