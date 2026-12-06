AdditionalPropertiesAccessorPostProcessor
=========================================

.. code-block:: php

    $generator = new ModelGenerator();
    $generator->addPostProcessor(new AdditionalPropertiesAccessorPostProcessor(true));

The **AdditionalPropertiesAccessorPostProcessor** adds methods to your model to work with `additional properties <../../complexTypes/object.html#additional-properties>`__ on your objects. By default the post processor only adds methods to objects from a schema which defines constraints for additional properties. If the first constructor parameter *$addForModelsWithoutAdditionalPropertiesDefinition* is set to true the methods will also be added to objects generated from a schema which doesn't define additional properties constraints. If the *additionalProperties* keyword in a schema is set to false the methods will never be added.

.. note::

    If the `deny additional properties setting <../../gettingStarted.html#deny-additional-properties>`__ is set to true the setting *$addForModelsWithoutAdditionalPropertiesDefinition* is ignored as all objects which don't define additional properties are restricted to the defined properties

Added methods
~~~~~~~~~~~~~

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "properties": {
            "example": {
                "type": "string"
            }
        },
        "additionalProperties": {
            "type": "string"
        }
    }

Generated interface with the **AdditionalPropertiesAccessorPostProcessor**:

.. code-block:: php

    public function setExample(string $example): static;
    public function getExample(): ?string;

    public function meta(): Meta;
    public function additionalProperties(): ExampleAdditionalProperties;

Because the example schema constrains additional values to ``string``, the generator produces a
typed companion class ``ExampleAdditionalProperties`` whose signatures are narrowed to the
declared type:

.. code-block:: php

    /** @return string[] */
    public function getAll(): array;
    public function get(string $key): ?string;
    public function set(string $key, string $value): static;
    public function remove(string $key): bool;

.. note::

    The methods **set** and **remove** on the accessor are only available if the `immutable setting <../../gettingStarted.html#immutable-classes>`__ is set to false. Immutable models return a read-only companion exposing only ``get`` and ``getAll``.

When ``additionalProperties`` is ``true`` (or the subschema is untyped), no companion is
generated and the accessor is the bare production-library class
``AdditionalPropertiesAccessor``. Its signatures fall back to ``mixed`` while ``set`` keeps the
fluent ``static`` return:

.. code-block:: php

    public function getAll(): array;
    public function get(string $key): mixed;
    public function set(string $key, mixed $value): static;
    public function remove(string $key): bool;

**getAll**: Returns all additional properties currently part of the model as key-value pairs. Properties defined in the schema (in this case *example*) are not included. Unlike ``meta()->rawInput()``, the values returned here are the processed values — if the schema defines an object schema for additional properties, an array of object instances is returned; if a `filter <../../nonStandardExtensions/filter.html>`__ is applied, the filtered (and for transforming filters, transformed) values are returned.

**get**: Returns the current value of a single additional property. Returns null if the requested property does not exist. Like ``getAll``, returns the processed value.

**set**: Adds or updates an additional property. Performs all necessary validations including property name constraints, min/max properties limits and the compositions of the schema. If the additional properties are processed via a transforming filter an already transformed value will be accepted. Throws *RegularPropertyAsAdditionalPropertyException* if the key conflicts with a property declared by the *properties* keyword of the schema or with a *readOnly* property. If the update is rejected, the model stays unchanged.

**remove**: Removes an existing additional property from the model. Returns true if the property was removed, false if it did not exist. May throw a *MinPropertiesException* if removal would produce an invalid model state. The compositions of the schema (a branch may require the removed property or depend on it via e.g. **minProperties**) and the **dependencies** of the declared properties are validated against the remaining data and may reject the removal as well. If the removal is rejected, the model stays unchanged. Throws *RegularPropertyAsAdditionalPropertyException* for a *readOnly* property.

Properties outside the properties keyword
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

A property which isn't declared by the *properties* keyword of the schema (declared by a branch of a composition, a schema dependency or a base level reference, or only listed in *required*) is an `additional property <../../complexTypes/object.html#properties-outside-the-properties-keyword>`__ although the model provides a getter and a setter for it. The accessor keeps the typed property and the additional property in sync:

* **getAll**/**get** list the property like any other additional property.
* **set** processes the value like the constructor and the setter of the property do: the value is converted and validated by the property (including the validators of all declarations of the property and the dependencies of the property), and the setter hooks of the property are executed. The typed property holds the new value afterwards.
* **remove** resets the typed property to the state of a property which isn't provided: its default value or null. A required property can't be removed (*Missing required value for 'name'*), exactly like the constructor rejects the remaining data.
* The typed setter of the property updates the additional property as well.

The properties declared by the *properties* keyword of the schema are not additional properties: the accessor refuses to set them (*RegularPropertyAsAdditionalPropertyException*), use the setter of the property.

Serialization
~~~~~~~~~~~~~

By default additional properties are only included in the serialized models if the *additionalProperties* field is set to true or contains further restrictions. If the option *$addForModelsWithoutAdditionalPropertiesDefinition* is set to true also additional properties for entities which don't define the *additionalProperties* field will be included in the serialization result. If the **AdditionalPropertiesAccessorPostProcessor** is applied and `serialization <../../gettingStarted.html#serialization-methods>`__ is enabled the additional properties will be merged into the serialization result. If the additional properties are processed via a transforming filter each value will be serialized via the serialisation method of the transforming filter. The same applies to additional properties which are arrays with items processed via a transforming filter (also nested arrays): each transformed item will be serialized via the serialisation method of the transforming filter.
