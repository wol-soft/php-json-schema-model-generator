Enum
====

Enums can be used to define a set of constant values a property must accept.

.. hint::

    If you define constraints via `enum` you may want to use the `EnumPostProcessor <../generator/builtin/enumPostProcessor.html>`__ to generate PHP enums.

.. code-block:: json

    {
        "$id": "example",
        "type": "object",
        "properties": {
            "example": {
                "type": "string",
                "enum": ["ABC", "DEF"]
            }
        }
    }

Generated interface:

.. code-block:: php

    public function setExample(string $example): static;
    public function getExample(): ?string;

Possible exceptions:

* Invalid type for 'example': requires 'string', got '__TYPE__'
* Value for 'example' must be one of ["ABC","DEF"], got "GHI"

Untyped Enum
------------

An enum can also be defined without a specific type.

.. code-block:: json

    {
        "$id": "example",
        "type": "object",
        "properties": {
            "example": {
                "enum": ["ABC", 10, true, null]
            }
        }
    }

Generated interface (no typehints are generated as it's a mixed untyped enum. If all values in the untyped enum are of the same type [eg. only strings] the generated interface will contain type hinting):

.. code-block:: php

    public function setExample($example): static;
    public function getExample();

Possible exceptions:

* Value for 'example' must be one of ["ABC",10,true,null], got "GHI"

The thrown exception will be an *PHPModelGenerator\\Exception\\Generic\\EnumException* which provides the following methods to get further error details:

.. code-block:: php

    // get all values which are allowed by the enum
    public function getAllowedValues(): array
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

Numbers
-------

Numbers are compared by their value, like JSON Schema compares them: ``1`` and ``1.0`` are the same enum value.

* A ``number`` property compares the float it holds: ``{"type": "number", "enum": [1, 2.5]}`` accepts ``1`` and
  stores ``1.0``. An ``integer`` property compares the int it holds: ``{"type": "integer", "enum": [1.0, 2]}``
  accepts ``1``.
* A property without a single numeric type (an untyped enum, or a ``number`` typed ``int | float`` by a composition,
  see `Declared type and branch types <../combinedSchemas/crossTypedComposition.html#declared-type-and-branch-types>`__)
  stores the enum value a provided number equals: ``{"enum": [1, 2.5]}`` stores ``1`` for the input ``1.0``, so the
  value always matches the type hint generated from the enum values. The setter replaces the value the same way. The
  raw model data keeps the provided value.
