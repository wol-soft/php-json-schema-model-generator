Numeric types
=============

Used for properties containing numeric values. Properties with the type `integer` are converted to the PHP type `int`, Properties with the type `number` to the type `float` (even if an integral number is provided). JSON Schema treats integers and numbers differently from PHP, see `Integers and numbers`_ below.

A float with a zero fractional part (``1.0``) is an integer: a property of the type `integer` accepts it and holds it as `int`, the keywords of the property (e.g. ``minimum``, ``enum``) validate the `int`. A float with a fractional part, an infinite float and a float beyond the range of an `int` are rejected. A property with a type list which contains `integer` holds an integral float as `int` as well, unless the list also contains `number`: then the property holds every number as `float`. A property which holds integers and floats (a type list with `integer` and `number`, or an enum of integers and floats) compares a number with its ``enum`` or ``const`` by value: ``1.0`` equals the allowed ``1``.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "properties": {
            "example1": {
                "type": "integer"
            },
            "example2": {
                "type": "number"
            }
        }
    }

Generated interface:

.. code-block:: php

    public function setExample1(int $example1): static;
    // As the property is not required it may be initialized with null. Consequently the return value is nullable
    public function getExample1(): ?int;

    public function setExample2(float $example2): static;
    public function getExample2(): ?float;

Possible exceptions:

* Invalid type for 'example1': requires 'int', got '__TYPE__'
* Invalid type for 'example2': requires 'float', got '__TYPE__'

The thrown exception will be a *PHPModelGenerator\\Exception\\Generic\\InvalidTypeException* which provides the following methods to get further error details:

.. code-block:: php

    // returns a string if the property expects exactly one type, an array if the property accepts multiple types
    public function getExpectedType()
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

Integers and numbers
--------------------

JSON Schema knows only one kind of number: ``1`` and ``1.0`` are the same value, every integer is a ``number``, and
a number without a fractional part is an ``integer``. PHP distinguishes ``int`` and ``float``, and so does the decoded
JSON input (``json_decode('1')`` is an ``int``, ``json_decode('1.0')`` a ``float``). The generator bridges the two as
follows.

**Property types**

.. list-table::
    :header-rows: 1

    * - Schema
      - PHP type
      - Provided ``1`` / ``1.0`` / ``1.5``
    * - ``{"type": "integer"}``
      - ``int``
      - ``1`` / rejected / rejected
    * - ``{"type": "number"}``
      - ``float``
      - ``1.0`` (the int is cast to float) / ``1.0`` / ``1.5``
    * - ``{"type": ["integer", "number"]}``
      - ``int | float``
      - ``1`` / ``1.0`` / ``1.5`` (stored as provided)

.. note::

    An ``integer`` property currently rejects a float without a fractional part (``1.0``), which JSON Schema counts
    as an integer.

The raw model data always keeps the provided value; the cast of a ``number`` only applies to the value the model
holds.

**Compositions narrowing a number**

A ``number`` whose composition only admits integers becomes an ``int`` property: ``{"type": "number", "allOf":
[{"type": "integer"}]}`` generates an ``int`` getter, and ``minimum``, ``maximum``, ``exclusiveMinimum``,
``exclusiveMaximum`` and ``multipleOf`` keep validating the int. A ``number`` with an ``integer`` and a ``number``
``anyOf`` / ``oneOf`` branch, or with an ``if`` / ``then`` / ``else`` / ``not`` schema declaring ``integer``, becomes
``int | float`` and casts nothing, so an int is stored as an int and a float as a float. Details:
`Declared type and branch types <../combinedSchemas/crossTypedComposition.html#declared-type-and-branch-types>`__.

**Enum and const values**

The values of an ``enum`` or a ``const`` are compared by their number value, not by their PHP type:

* A property with a single numeric type compares the type it holds: a ``number`` compares floats
  (``{"type": "number", "enum": [1, 2.5]}`` accepts ``1`` and stores ``1.0``; ``{"type": "number", "const": 5}`` is
  typed ``float``), an ``integer`` compares ints (``{"type": "integer", "enum": [1.0, 2]}`` accepts ``1``).
* A property without a single numeric type (untyped, ``["integer", "number"]``, a ``number`` typed ``int | float``
  by a composition) stores the enum / const value the provided number equals, so the value always matches the type
  hint derived from the values: ``{"const": 5}`` is typed ``int`` and stores ``5`` for the input ``5.0``,
  ``{"enum": [1.0, "a"]}`` is typed ``float | string`` and stores ``1.0`` for the input ``1``. The setter replaces
  the value the same way.

.. list-table:: Enum values and the stored value of the provided ``1``
    :header-rows: 1

    * - Enum
      - ``integer``
      - ``number``
      - ``["integer", "number"]``
      - untyped
    * - ``[1, 2]``
      - ``1`` (``int``)
      - ``1.0`` (``float``)
      - ``1`` (``int | float``)
      - ``1`` (``int``)
    * - ``[1.0, 2.0]``
      - ``1`` (``int``)
      - ``1.0`` (``float``)
      - ``1.0`` (``int | float``)
      - ``1.0`` (``float``)
    * - ``[1, 2.5]``
      - ``1`` (``int``)
      - ``1.0`` (``float``)
      - ``1`` (``int | float``)
      - ``1`` (``int | float``)
    * - ``[1.5, 2.5]``
      - rejected at generation time
      - rejected (``1.5`` accepted)
      - rejected (``1.5`` accepted)
      - rejected (``1.5`` accepted)

An enum or a const whose values the property can never accept, e.g. ``{"type": "integer", "const": 5.5}`` or
``{"type": "integer", "enum": [1.5, 2.5]}``, is rejected at generation time, see
`values checked at generation time <../complexTypes/enum.html#values-checked-at-generation-time>`__.

**Default values**

An integer ``default`` of a ``number`` is cast to float like a provided value (``{"type": "number", "default": 5}``
holds ``5.0``). A ``number`` typed ``int`` or ``int | float`` by a composition keeps the int.

Range validation
-----------------

To add a range validation to the property use the `minimum`, `maximum` and `exclusiveMinimum`, `exclusiveMaximum` keywords.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "properties": {
            "example1": {
                "type": "integer",
                "minimum": 3,
                "maximum": 5
            },
            "example2": {
                "type": "number",
                "exclusiveMinimum": 1.0,
                "exclusiveMaximum": 2.0
            }
        }
    }

Possible exceptions:

* Value for 'example1' must not be smaller than 3
* Value for 'example1' must not be larger than 5
* Value for 'example2' must be larger than 1.0
* Value for 'example2' must be smaller than 2.0

The thrown exception will be one of the following, corresponding to the JSON schema keywords with the methods to get the constraint:

* *PHPModelGenerator\\Exception\\Number\\MinimumException* (public function getMinimum(), returns int or float)
* *PHPModelGenerator\\Exception\\Number\\MaximumException* (public function getMaximum(), returns int or float)
* *PHPModelGenerator\\Exception\\Number\\ExclusiveMinimumException* (public function getExclusiveMinimum(), returns int or float)
* *PHPModelGenerator\\Exception\\Number\\ExclusiveMaximumException* (public function getExclusiveMaximum(), returns int or float)

Each exception additionally provides the following methods:

.. code-block:: php

    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

Multiple of validation
----------------------

To add a multiple of validation to the property use the `multipleOf` keyword.

.. warning::

    If using multipleOf with `number` properties, or with a fractional value (e.g. ``0.1``) on `integer` properties, the value is a multiple when the quotient of the value and the multipleOf value is integral, up to the rounding error of the floating point division (IEEE-754). So ``0.3`` is a multiple of ``0.1``, although ``0.1`` has no exact floating point representation. An integral multipleOf value (``4`` or ``4.0``) is checked exactly instead, so ``1e20`` is a multiple of ``4`` but not of ``3``, and an int beyond 2^53 is checked without converting it to float. Beyond a quotient of 2^53 a fractional multipleOf value can't be decided by a floating point division and the value is accepted.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "properties": {
            "example": {
                "type": "integer",
                "multipleOf": 3
            }
        }
    }

Possible exceptions:

* Value for 'example' must be a multiple of 3

The thrown exception will be a *PHPModelGenerator\\Exception\\Number\\MultipleOfException* which provides the following methods to get further error details:

.. code-block:: php

    // returns the multipleOf constraint
    public function getMultipleOf()
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer