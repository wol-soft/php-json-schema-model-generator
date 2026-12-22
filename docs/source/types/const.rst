Const
=====

Used for properties which only accept a single value.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "properties": {
            "example": {
                "const": 42
            }
        }
    }

Generated interface (the typehint is auto-detected from the given constant value):

.. code-block:: php

    public function setExample(int $example): static;
    public function getExample(): ?int;

A number is compared by its value, like JSON Schema compares numbers: ``42.0`` matches the const ``42`` and is stored as
the ``int`` the typehint requires (the raw model data keeps the provided ``42.0``). A const of a ``number`` property is
compared as the float the property holds, so ``{"type": "number", "const": 42}`` accepts ``42`` and generates a
``float`` typehint; a const of an ``integer`` property is compared as an int.

A const which the other keywords of the property can never accept (``{"type": "string", "const": "ab", "minLength": 3}``,
``{"type": "integer", "const": "a"}``) is rejected at generation time with a ``SchemaException``, e.g. ``Property 'example'
in file ... can never be valid: its const "ab" violates 'minLength' 3``. See
`values checked at generation time <../complexTypes/enum.html#values-checked-at-generation-time>`__.

Possible exceptions:

* Value for 'example' must be 42, got 41

.. hint::

    A property with the constant `null` is typed with the `null` type of PHP, see `Null <null.html>`__.

The constant may also be an object or an array. The provided value is compared with the constant as JSON data (the order of the keys of an object doesn't matter, ``1`` equals ``1.0`` inside of an array or an object), see `Object and array values <../complexTypes/enum.html#object-and-array-values>`__.

The thrown exception will be a *PHPModelGenerator\\Exception\\Generic\\InvalidConstException* which provides the following methods to get further error details:

.. code-block:: php

    // returns the expected value of the const property
    public function getExpectedValue()
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer
