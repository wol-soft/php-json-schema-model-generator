Getting started
===============

Installation
------------

The recommended way to install php-json-model-generator is through `Composer <http://getcomposer.org>`_:

.. code-block:: console

    composer require --dev wol-soft/php-json-schema-model-generator
    composer require wol-soft/php-json-schema-model-generator-production

To avoid adding all dependencies of the php-json-model-generator to your production dependencies it's recommended to add the library as a dev-dependency and include the php-json-model-generator-production library. The production library provides all classes to run the generated code. Generating the classes should either be a step done in the development environment or as a build step of your application (which is the recommended workflow).

Generating classes
------------------

The base object for generating models is the *ModelGenerator*. After you have created a ModelGenerator you can use the object to generate your model classes without any further configuration:

.. code-block:: php

    (new ModelGenerator())
        ->generateModels(new RecursiveDirectoryProvider(__DIR__ . '/schema'), __DIR__ . '/result');

The first parameter of the *generateModels* method must be a class implementing the *SchemaProviderInterface*. The provider fetches the JSON schema files and provides them for the generator. The following providers are available:

=========================== ===========
Provider                    Description
=========================== ===========
RecursiveDirectoryProvider  Fetches all ``*.json`` files from the given source directory. Each file must contain a JSON Schema object definition on the top level
OpenAPIv3Provider           Fetches all objects defined in the #/components/schemas section of an Open API v3 spec file
SingleFileProvider          Provides exactly one JSON Schema file. The file must contain a JSON Schema object definition on the top level
=========================== ===========

The built-in providers pass the raw, undecoded text of each schema file into the ``JsonSchema``
objects they yield. This is what allows a `SchemaException <#schema-errors>`__ raised while
processing that schema to report the exact line and column of the problem. If you implement a
custom ``SchemaProviderInterface``, you can opt into the same behaviour by passing your schema's
raw source text as the optional fourth constructor argument when you create a ``JsonSchema``:

.. code-block:: php

    new JsonSchema($file, $decodedJson, rawSource: $rawFileContents);

Omitting the raw source is safe — location reporting is simply skipped and ``SchemaException``
messages fall back to naming only the file.

The second parameter must point to an existing and empty directory (you may use the *generateModelDirectory* helper method to create your destination directory). This directory will contain the generated PHP classes after the generator is finished.

As an optional parameter you can set up a *GeneratorConfiguration* object to configure your ModelGenerator and/or use the method *generateModelDirectory* to generate your model directory (will generate the directory if it doesn't exist; if it exists, all contained files and folders will be removed for a clean generation process):

.. code-block:: php

    $generator = new ModelGenerator(
        (new GeneratorConfiguration())
            ->setNamespacePrefix('MyApp\Model')
            ->setImmutable(false)
    );

    $generator
        ->generateModelDirectory(__DIR__ . '/result')
        ->generateModels(new RecursiveDirectoryProvider(__DIR__ . '/schema'), __DIR__ . '/result');

The generator will check the given source directory recursive and convert all found \*.json files to models. All JSON-Schema files inside the source directory must provide a schema of an object.

Schema errors
^^^^^^^^^^^^^

If a schema file can't be parsed as JSON, or is valid JSON but contradicts itself (e.g. an
``allOf`` composition requiring incompatible types for the same property), the generator throws a
**PHPModelGenerator\\Exception\\SchemaException** while processing that file. This is a
generation-time error about the schema itself, distinct from the runtime
``ValidationException``/``ErrorRegistryException`` thrown by generated model classes when they're
given bad *data* (see `Collect errors vs. early return <#collect-errors-vs-early-return>`__).

Whenever the location of the problem can be determined, ``getMessage()`` includes the line and
column, and the same information is available as structured accessors:

.. code-block:: php

    public function getSchemaFile(): ?string;   // the JSON schema file the problem was found in
    public function getSourceLine(): ?int;      // 1-indexed line, or null if unresolved
    public function getSourceColumn(): ?int;    // 1-indexed column, or null if unresolved

.. code-block:: php

    try {
        (new ModelGenerator())->generateModels(new RecursiveDirectoryProvider(__DIR__ . '/schema'), __DIR__ . '/result');
    } catch (\PHPModelGenerator\Exception\SchemaException $e) {
        $e->getMessage();     // e.g. 'Invalid JSON-Schema file schema/Person.json at line 4, column 12'
        $e->getSchemaFile();  // 'schema/Person.json'
        $e->getSourceLine();  // 4
        $e->getSourceColumn(); // 12
    }

The accessors return ``null`` when a location can't be determined — for example when the schema
file couldn't be read at all, or when a custom ``SchemaProviderInterface`` doesn't supply the raw
source text needed to locate the problem (see the note on custom providers above). A missing
location never prevents the exception from being thrown; it only means the message names the file
without a line and column.

Reusing a generator
^^^^^^^^^^^^^^^^^^^

A generator instance may execute several *generateModels* runs, e.g. for different schema sources and
destination directories. Each run applies the *GeneratorConfiguration* as it is at the time of the run and the
post processors added to the generator up to then.

.. warning::

    The generator loads every generated class into the running PHP process. Two runs within one process must
    therefore not generate the same classes: use a different namespace prefix per run (or a separate process) when
    generating the same schemas again.

Default interface of configured classes
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

The constructor of a generated model takes an array as argument. The array must contain the structure defined in the JSON-Schema which is afterwards validated and applied to the state of the model.

.. code-block:: json

    {
        "title": "Person",
        "type": "object",
        "properties": {
            "name": {
                "type": "string"
            },
            "age": {
                "type": "integer",
                "minimum": 0
            }
        },
        "required": [
            "name"
        ]
    }

After generating a class with this JSON-Schema our class with the name `Person` will provide the following interface (immutability disabled via GeneratorConfiguration):

.. code-block:: php

    // the constructor takes an array with data which is validated and applied to the model
    public function __construct(array $modelData);

    // getters to fetch the validated properties. Age is nullable as it's not required
    public function getName(): string;
    public function getAge(): ?int;

    // setters to change the values of the model after instantiation
    public function setName(string $name): static;
    public function setAge(?int $age): static;

    // meta()->rawInput() always delivers the raw input which was provided on instantiation
    public function meta(): Meta;

Now let's have a look at the behaviour of the generated model:

.. code-block:: php

    // Throws an exception as the required name isn't provided.
    // Exception: "Missing required value for 'name'"
    $person = new Person([]);

    // Throws an exception as the name provides an invalid value.
    // Exception: "Invalid type for 'name': requires 'string', got 'integer'"
    $person = new Person(['name' => 12]);

    // Throws an exception as the age contains an invalid value due to the minimum definition.
    // Exception: "Value for 'age' must not be smaller than 0"
    $person = new Person(['name' => 'Albert', 'age' => -1]);

    // A valid example as the age isn't required
    $person = new Person(['name' => 'Albert']);
    $person->getName(); // returns 'Albert'
    $person->getAge(); // returns NULL
    $person->meta()->rawInput(); // returns ['name' => 'Albert']

    // If setters are generated the setters also perform validations.
    // Exception: "Value for 'age' must not be smaller than 0"
    $person->setAge(-10);

Each generated class will implement the interface **PHPModelGenerator\\Interfaces\\JSONModelInterface** implemented in the php-json-schema-model-generator-production repository and thus provide the method *meta()* which exposes ``rawInput()`` for access to the original data provided on instantiation.

Configuring the generator
-------------------------

The *GeneratorConfiguration* object offers methods to configure the generator in a fluid interface.

Namespace prefix
^^^^^^^^^^^^^^^^

.. code-block:: php

    setNamespacePrefix(string $prefix);

Configures a namespace prefix for all generated classes. By default no namespace prefix will be set. Generated namespaces are PSR-4 compatible.
Further information about the generated namespaces can be found at `Namespaces <generic/namespaces.html>`__.

.. code-block:: php

    (new GeneratorConfiguration())
        ->setNamespacePrefix('MyApp\Model');

Immutable classes
^^^^^^^^^^^^^^^^^

.. code-block:: php

    setImmutable(bool $immutable);

If set to true the generated model classes will be delivered without setter methods for the object properties. By default the classes are generated without setter methods. Each setter will validate the provided value and throw either a specific exception or a collection exception depending on the `error collection configuration <#collect-errors-vs-early-return>`__. If all validations pass the internal value will be updated as well as the value which will be returned when `meta()->rawInput()` is called. If a validation fails, the model stays unchanged, including its internal state (e.g. the default values applied by a composition branch). Each setter validates everything the update may change, so a setter rejects data the constructor rejects: the compositions of the schema whose branches depend on the property, the object level keywords of the schema itself (e.g. **maxProperties**, **propertyNames**, **patternProperties**, **additionalProperties** for a property which is only declared by a composition branch) and the schema dependencies of other properties. Constraints which only depend on the keys of the model (e.g. **maxProperties**, **minProperties**, **propertyNames**, denied additional properties, property dependencies), also in composition branches, are only validated if the setter adds the property to the model; changing the value of a property which is already present doesn't validate them again.

.. code-block:: php

    (new GeneratorConfiguration())
        ->setImmutable(false);

Implicit null
^^^^^^^^^^^^^

By default the properties are strictly checked against their defined types. Consequently if you want a property to accept null you have to extend the type of your property explicitly (eg. ['string', 'null']).

By setting the implicit null option to true all of your object properties which aren't required will implicitly accept null. All properties which are required and don't explicitly allow null in the type definition will still reject null.

If the implicit null option is enabled the interface of your classes may change. If you have disabled immutability the type hints of your optional property setters will be nullable (eg. a string property will be type hinted with `?string`).

.. code-block:: php

    setImplicitNull(bool $allowImplicitNull);

.. code-block:: php

    (new GeneratorConfiguration())
        ->setImplicitNull(true);

Default arrays to empty arrays
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

By default optional properties which contain an `array <complexTypes/array.html>`__ will contain **null** if no array is provided (or null is provided with the `implicit null <#implicit-null>`_ setting enabled). For using the generated getter methods for those properties without a fallback the generator can be configured to default not provided arrays and null values to an empty array (by default this setting is disabled). By enabling this setting it's ensured that all optional arrays will always contain an array even if no default value or null is provided.

.. code-block:: php

    // accessing an array property which may contain null may require a fallback
    foreach ($generatedObject->getItems() ?? [] as $item) {

    // by enabling the default to empty array setting the value returned by getItems will always contain an array
    // consequently no fallback is necessary
    foreach ($generatedObject->getItems() as $item) {

.. hint::

    This setting affects only optional properties.

The empty array stands for a value which isn't provided. Consequently it is neither validated nor filtered: an optional array with a `minItems` of 2 holds an empty array if no value (or null, also via the setter) is provided, while an explicitly provided empty array is still rejected. As null is never validated, a ``null`` in the ``enum`` or as the ``const`` of such an array is accepted, and the getter stays typed ``array``. If the array has a `filter <nonStandardExtensions/filter.html>`__ which transforms the array, the property holds the empty array instead of the output of the filter for a value which isn't provided. A `default` defined in the schema replaces the empty array for a value which isn't provided and is processed like a provided value.

.. code-block:: php

    setDefaultArraysToEmptyArray(bool $defaultArraysToEmptyArray);

.. code-block:: php

    (new GeneratorConfiguration())
        ->setDefaultArraysToEmptyArray(true);

Deny additional properties
^^^^^^^^^^^^^^^^^^^^^^^^^^

By default each generated object accepts additional properties. For strict property checks which error if undefined properties are provided each object must contain the *additionalProperties* key set to *false*.

By setting the **denyAdditionalProperties** option each object which doesn't specify a value for *additionalProperties* is restricted to the defined properties.

.. code-block:: php

    setDenyAdditionalProperties(bool $denyAdditionalProperties);

.. code-block:: php

    (new GeneratorConfiguration())
        ->setDenyAdditionalProperties(true);

.. note::

    The option also applies to the branches of a composition (e.g. **oneOf**) of an object. Such a branch rejects all properties it doesn't define, so it depends on the keys of the model: if `immutability <#immutable-classes>`__ is disabled, the composition is validated again by every setter which adds a property to the model, not only by the setters of the properties defined in its branches. To avoid this, set *additionalProperties* to *true* explicitly for the branches.

Implicit object composition
^^^^^^^^^^^^^^^^^^^^^^^^^^^

A schema that defines its own generated class (a schema file's root, or a ``$ref`` target parsed
as a top-level schema in its own right) must be an object — every value it accepts has to be
representable by the single generated class. A schema that only *describes* object shape (bare
``properties``/``required``/... without ever declaring ``"type": "object"``) is per strict JSON
Schema semantics vacuously satisfied by non-object values too. By default the generator therefore
doesn't build a class for it:

* a **composition** of such schemas is rejected with a **SchemaException** at generation time
* a schema file whose root carries such keywords directly is skipped with a warning which names
  the class and the file

See
`Composition-implied objects <combinedSchemas/impliedObjects.html#class-defining-compositions-must-resolve-to-a-definite-object>`__
for the full explanation and examples.

Setting the **implicitObjectComposition** option treats such a schema exactly as if it had
declared ``"type": "object"`` itself: the class is generated.

.. code-block:: php

    setImplicitObjectComposition(bool $allowImplicitObjectComposition);

.. code-block:: php

    (new GeneratorConfiguration())
        ->setImplicitObjectComposition(true);

The option only concerns the schemas that define a class. Everywhere else (a property, an array item, a branch of a
composition, ...) a schema that describes an object without declaring it is accepted whether the option is set or not:
an object value is validated, any other value passes through unchanged and the generator warns about the missing type.

Collect errors vs. early return
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

.. code-block:: php

    setCollectErrors(bool $collectErrors);

By default the complete input is validated and in case of failing validations all error messages will be thrown in a single exception implementing the ErrorRegistryExceptionInterface interface. If set to false the first failing validation will throw an exception.

The exceptions are implemented in the php-json-schema-model-generator-production repository. Default exceptions:

* Error collection enabled: **PHPModelGenerator\\Exception\\ErrorRegistryException**
* Error collection disabled: specific exceptions extending the **PHPModelGenerator\\Exception\\ValidationException**

All collected exceptions from an ErrorRegistryException are accessible via the *getErrors* method. The collected errors are the specific exceptions extending the **PHPModelGenerator\\Exception\\ValidationException** which would be thrown directly if error collection is disabled. Each exception provides various specific details about the validation violation.

A value which fails the type check of its property is reported with the type error. The `combined schemas <combinedSchemas/allOf.html>`__ (**allOf**, **anyOf**, **oneOf**, **not**, **if** / **then** / **else**) of the property are not evaluated for such a value: all of their branches inherit the type of the property and would only restate the type error. Keywords which don't depend on the type (e.g. **enum**, **const**) are still validated and reported. An object value which violates the schema of its object (e.g. a property of the object has an invalid type) is reported by the errors of the object only: neither the combined schemas nor the **enum** and the **const** of the property are evaluated for it.

Every ``ValidationException`` carries a **JSON pointer** (see :rfc:`6901`) to the schema keyword
that rejected the value:

.. code-block:: php

    public function getJsonPointer(): PHPModelGenerator\Attributes\JsonPointer;

.. code-block:: php

    try {
        $person = new Person(['name' => 'Albert', 'age' => -1]);
    } catch (\PHPModelGenerator\Exception\Number\MinimumException $e) {
        $e->getPropertyName();          // 'age'
        $e->getProvidedValue();         // -1
        $e->getJsonPointer()->pointer;  // '/properties/age/minimum'
    }

The pointer identifies the **schema keyword** that rejected the value, not the data location. For
object-level constraints such as ``minProperties`` the pointer is relative to the schema root
(e.g. ``/minProperties``). A schema ``false``, which rejects every value by itself (e.g. a branch of
an ``allOf``), is identified by its own pointer (e.g. ``/properties/age/allOf/1``). A property
without a ``type`` whose ``allOf`` requires an object is validated like a property of the type
``object``: a value which is no object is rejected with a type error which points to the ``type``
of the branch requiring the object (e.g. ``/properties/address/allOf/0/type``).

The location of the rejected value inside the provided data is available as a JSON pointer as well,
e.g. to map the errors to the fields of a form or an API request:

.. code-block:: php

    public function getInstancePointer(): PHPModelGenerator\Attributes\JsonPointer;

.. code-block:: php

    try {
        $person = new Person(['name' => 'Albert', 'age' => -1, 'address' => ['city' => 1]]);
    } catch (\PHPModelGenerator\Exception\ErrorRegistryException $e) {
        foreach ($e->getErrors() as $error) {
            // '/age' for the MinimumException, '/address' for the NestedObjectException
            $error->getInstancePointer()->pointer;
        }
    }

The exception of a nested object (*NestedObjectException*) contains the exceptions of the nested
object's properties (*getNestedException*). Their instance pointers continue the pointer of the
nested object (e.g. ``/address/city``).

The same applies to objects inside a collection (the items of an array or a tuple, the values of
additional, pattern or unevaluated properties): the instance pointer of an error of such an object
contains the position of the object (the index or the key) followed by the object's property, e.g.
``/members/1/age`` for the *age* of the second item of the array *members*. An error of the item
itself (e.g. an item of the wrong type) points to the position (``/members/1``).

.. code-block:: php

    (new GeneratorConfiguration())
        ->setCollectErrors(false);

.. hint::

    All builtin exceptions provide serialization methods (compare `serialization <#serialization-methods>`_). By default sensitive data (file and line) of the exception will not be serialized. The serialization methods provide another parameter `$stripSensitiveData`. When this parameter is set to false file and line information will be included.

Custom exception classes
^^^^^^^^^^^^^^^^^^^^^^^^

.. code-block:: php

    setErrorRegistryClass(string $exceptionClass);

If you want to customize the exception handling you can set an own ErrorRegistryClass to collect all exceptions via *setErrorRegistryClass*. This setting will only affect the generated code if you have enabled error collection. The exception provided via *setErrorRegistryClass* must implement the ErrorRegistryExceptionInterface.

.. code-block:: php

    (new GeneratorConfiguration())
        ->setErrorRegistryClass(MyCustomException::class);

Exceptions which are no validation errors
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

A generated model only evaluates the results of a validation: a ``ValidationException``, or the error registry which
collects them. Any other exception raised while a value is validated, for example by a
`custom format validator <types/string.html#custom-formats>`__ which throws instead of returning ``false`` or by the code
of a `schema hook <generator/custom/customPostProcessor.html#schema-hooks>`__, leaves the model unchanged as the
original exception object. This applies in both error modes and wherever the value is nested: a nested object, an array
item, an additional or pattern property, a branch of a composition (also of a ``not``), a conditional or a dependency.

Such an exception is not converted into a validation error, as it signals a defect rather than an invalid value: inside
a ``not``, an ``if`` condition, a ``contains`` or an ``anyOf``/``oneOf`` a crashing validator would otherwise turn into
a validation verdict, a ``not`` would even accept the value. Errors collected before the exception are dropped with the
model, and a setter or ``populate`` call which is aborted by the exception keeps the previous state of the model.

`Filters <nonStandardExtensions/filter.html>`__ and `content validators <types/string.html#content-validation>`__ are
the exception: they signal an invalid value by throwing, so their exceptions are converted into validation errors.

Serialization methods
^^^^^^^^^^^^^^^^^^^^^

.. code-block:: php

    setSerialization(bool $serialization);

If set to true the serialization methods `toArray`, `toJSON` and `jsonSerialize` will be added to the public interface of the generated classes. By default no serialization methods are added.

.. code-block:: php

    (new GeneratorConfiguration())
        ->setSerialization(true);

Generated interface:

.. code-block:: php

    /** @return array|false */
    public function toArray(array $except = [], int $depth = 512);
    /** @return string|false */
    public function toJSON(array $except = [], int $options = 0, int $depth = 512);
    public function jsonSerialize(array $except = []);

The generated class will implement the interface **PHPModelGenerator\\Interfaces\\SerializationInterface** implemented in the php-json-schema-model-generator-production repository. This interface can be used to write additional generic modules to handle the generated models. Via the $except parameter you can pass an array of properties which will not be serialized (eg. password data for a user object). The $depth parameter defines the maximum amount of nested objects which are serialized; a $depth smaller than 1 makes ``toArray`` and ``toJSON`` return ``false``. ``toJSON`` also returns ``false`` if ``json_encode`` fails. The $options parameter for the toJSON method provides access to the underlying option bitmask of `json_encode <https://www.php.net/manual/de/function.json-encode.php>`_.

Additionally the class will implement the PHP builtin interface **\JsonSerializable** which allows the direct usage of the generated classes in a custom json_encode.

Output keys
"""""""""""

The keys in the serialized output are the **original JSON Schema property names**, not the PHP property names. For example, a schema property named ``product_id`` will appear as ``product_id`` in the output, even though the generated PHP property is named ``$productId``. This ensures that the output of ``toArray()`` / ``toJSON()`` can be fed back into the same class constructor without validation errors (round-trip).

The ``$except`` parameter must also contain **schema names** (not PHP property names). Passing the PHP-normalized form will not exclude the property.

If a generated model contains nested objects that also have serialization enabled, the ``$depth`` budget is shared across all nesting levels. A ``$depth`` of 1 serializes only the top-level properties; nested objects are replaced with ``null`` when the budget is exhausted.

Not provided properties
"""""""""""""""""""""""

With the `implicit null <#implicit-null>`_ setting disabled, an optional property which isn't provided is left out of the serialized output, as it holds no value of its type. An optional property with a ``default`` is always serialized: when it isn't provided, its default is serialized. This includes a falsy default like ``0``, ``false`` or ``""`` and an explicit ``"default": null``, which is serialized as ``null``. With implicit null enabled every property is serialized, a not provided one without a default as ``null``.

.. warning::

    If you provide `additional properties <complexTypes/object.html#additional-properties>`__ you may want to use the `AdditionalPropertiesAccessorPostProcessor <generator/builtin/additionalPropertiesAccessorPostProcessor.html>`__ as the additional properties by default aren't included into the serialization result.

Attributes
^^^^^^^^^^

By default, the generator adds a predefined set of attributes to the generated classes and their properties.
To control, which attributes are generated, the **GeneratorConfiguration** class provides the following methods:

.. code-block:: php

    // overwrite all defined attributes
    setEnabledAttributes(int $enabledAttributes);
    // enable a specific set of attributes
    enableAttributes(int $attributes);
    // disable a specific set of attributes
    disableAttributes(int $attributes);

The following attributes are available:

.. list-table::
   :header-rows: 1

   * - Attribute
     - Target
     - Description
     - Enabled by default
   * - JSON_POINTER
     - Classes & Properties
     - Adds a JSON Pointer with the path in the source Schema. This attribute can't be disabled.
       For properties that appear in multiple composition branches (e.g. ``oneOf``, ``allOf``),
       one ``#[JsonPointer]`` attribute is emitted per defining branch, plus one for the
       root-level definition when the property is also declared in the top-level ``properties`` block.
       A property defined by a ``$ref`` points to the reference, not to the referenced definition.
     - Yes
   * - SCHEMA_NAME
     - Properties
     - Provides the original JSON Schema name of the property. This attribute can't be disabled.
     - Yes
   * - SOURCE
     - Classes
     - Provides the source file which contains the schema used for generation
     - No
   * - JSON_SCHEMA
     - Classes & Properties
     - Provides the full JSON Schema used to generate the class or the property.
       For properties transferred from composition branches, the attribute value is
       *synthesised*: it contains the composition keyword (e.g. ``oneOf``) with only the
       branch-level sub-schemas that define this property, merged with any root-level
       constraints when the property is also declared in the top-level ``properties`` block.
     - No
   * - REQUIRED
     - Properties
     - Set for required properties
     - Yes
   * - READ_WRITE_ONLY
     - Properties
     - Sets the *ReadOnlyProperty* and *WriteOnlyProperty* attribute depending on the corresponding JSON schema flag
     - Yes
   * - DEPRECATED
     - Classes & Properties
     - If deprecated is set to true in the JSON schema, the *Deprecated* attribute gets added
     - Yes

The following example would keep the *SCHEMA_NAME* and *JSON_SCHEMA* attributes enabled:

.. code-block:: php

    $configuration = (new GeneratorConfiguration())
        ->setEnabledAttributes(PhpAttribute::JSON_POINTER | PhpAttribute::SCHEMA_NAME)
        ->enableAttributes(PhpAttribute::SOURCE | PhpAttribute::JSON_SCHEMA)
        ->disableAttributes(PhpAttribute::JSON_POINTER | PhpAttribute::SOURCE);

Generation-time value validation
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

.. code-block:: php

    setGenerationTimeValueValidation(bool $generationTimeValueValidation);

By default the values a schema lists itself (``enum``, ``const`` and ``default``) are `validated at generation time <complexTypes/enum.html#values-checked-at-generation-time>`__: the validators the generated class runs for a property are executed with these values, so a value which can never be accepted is reported with a warning or fails the generation with a *SchemaException*. This executes the validator code during the generation, including custom `format <types/string.html>`__ validators, content validators and the validators of a custom draft.

If these validators must not run during the generation (e.g. a custom format validator which depends on a service only available at runtime, or which has side effects), disable the validation. No validator code is executed during the generation then, and the values of the schema are not checked: a value which can never be accepted is only rejected by the generated class at runtime (an invalid ``default`` when the model is instantiated without the property). Conflicts which are detected without executing validator code, like a composition branch whose type conflicts with the declared type of the property, still fail the generation.

.. code-block:: php

    (new GeneratorConfiguration())
        ->setGenerationTimeValueValidation(false);

Logging the generation process
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

.. code-block:: php

    setLogger(Psr\Log\LoggerInterface $logger);

The generation process reports its progress (generated/rendered classes), notable events (duplicated schema signatures being redirected to an already-generated class) and warnings (schema constructs that are unreachable, unsatisfiable, or otherwise likely a mistake) through a `PSR-3 <https://www.php-fig.org/psr/psr-3/>`_ logger. By default a *GeneratorConfiguration* uses the built-in ``PHPModelGenerator\Logger\EchoLogger``, which writes every message to STDOUT:

.. code-block:: none

    Generated class MyApp\User\Response\Login
    Generated class MyApp\User\Response\Register
    Duplicated signature 444fd086d8d1f186145a6f81a3ac3f7a for class Register_Message. Redirecting to Login_Message
    Rendered class MyApp\User\Response\Login
    Rendered class MyApp\User\Response\Register

To silence the generation process, supply PSR-3's ``NullLogger``:

.. code-block:: php

    use Psr\Log\NullLogger;

    (new GeneratorConfiguration())
        ->setLogger(new NullLogger());

To integrate the generation process with your own logging infrastructure (e.g. `Monolog <https://github.com/Seldaek/monolog>`_), pass any object implementing ``Psr\Log\LoggerInterface``:

.. code-block:: php

    (new GeneratorConfiguration())
        ->setLogger($monolog);

Every message is emitted as a PSR-3 message template together with a context array of the underlying values (e.g. ``$logger->warning('Property {property} ...', ['property' => $name])``) instead of a single pre-formatted string, so a structured logging backend can filter, index, and query on the individual fields rather than parsing text.

JSON Schema draft version
^^^^^^^^^^^^^^^^^^^^^^^^^

.. code-block:: php

    setDraft(DraftInterface|DraftFactoryInterface $draft);

Controls which JSON Schema draft version is used during generation. Accepts either a concrete
draft instance (``DraftInterface``) to pin all schemas to one draft, or a factory
(``DraftFactoryInterface``) to select the draft dynamically. A factory is asked for the draft of
every schema node it processes (the root object, each nested property, array item and composition
branch), so it decides per node; see `Implementing a draft factory
<generator/custom/customDraft.html#implementing-a-draft-factory>`__.

By default ``AutoDetectionDraft`` is used. It implements ``DraftFactoryInterface`` and inspects
the ``$schema`` keyword of each schema file to select the appropriate draft automatically. The
declared draft applies to the whole document, including every nested object, array item and
composition branch. When the keyword is absent or unrecognised, it falls back to JSON Schema
Draft 2020-12 behaviour, so schemas with different ``$schema`` declarations in the same
generation run can use different drafts.

Available draft classes:

================== ===============================================================
Draft class        Description
================== ===============================================================
``Draft_07``       JSON Schema Draft 7
``Draft_2019_09``  JSON Schema Draft 2019-09
``Draft_2020_12``  JSON Schema Draft 2020-12 (default without a recognised $schema)
================== ===============================================================

.. warning::

    **Upgrading: keywords introduced after Draft 7 are now enforced.** Schemas without a
    recognised ``$schema`` are processed with Draft 2020-12 rules. Keywords that Draft 7 does not
    define — for example ``unevaluatedProperties``, ``unevaluatedItems``, ``minContains`` and
    ``maxContains`` — are enforced for these schemas wherever they appear, including nested
    objects and array properties; versions that only supported Draft 7 ignored them silently.
    Input that was accepted before can therefore be rejected after the upgrade. To keep the
    previous behaviour for a schema declare ``"$schema": "http://json-schema.org/draft-07/schema#"``
    in it, or pin the draft for the whole run with ``setDraft(new Draft_07())``.

.. seealso::

    :doc:`generator/custom/customDraft` — how to implement a custom draft or modifier.

Class name generator
^^^^^^^^^^^^^^^^^^^^

.. code-block:: php

    setClassNameGenerator(ClassNameGeneratorInterface $classNameGenerator);

Replace the built-in class naming strategy with a custom implementation. The generator calls
``getClassName()`` on the provided object for every nested class it creates. This gives you
complete control over naming: you can derive names from external sources, enforce project
conventions, strip prefixes, and so on.

See `Naming of nested classes <complexTypes/object.html#naming-of-nested-classes>`__ for a
description of the built-in priority order.

A class name that is a reserved PHP word (``Class``, ``Match``, ``ReadOnly``, ``Int``, ``Mixed``,
``Self``, ... — matched case-insensitively) cannot be declared as a class. Generation throws a
``SchemaException`` naming the class and the schema file; set a different ``title`` on the schema
or use a custom class name generator to choose another name.

Custom filter
^^^^^^^^^^^^^

.. code-block:: php

    addFilter(FilterInterface $customFilter);

Add a custom filter to the generator. For more details see `Filter <nonStandardExtensions/filter.html>`__.

Post Processors
---------------

Additionally to the described generator configuration options you can add post processors to your model generator object to change or extend the generated code. For more details see `post processors <generator/postProcessor.html>`__.
