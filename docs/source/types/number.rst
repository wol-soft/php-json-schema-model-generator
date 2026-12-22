Numeric types
=============

Used for properties containing numeric values. Properties with the type `integer` are converted to the PHP type `int`, Properties with the type `number` to the type `float` (even if an integral number is provided). JSON Schema treats integers and numbers differently from PHP, see `Integers and numbers`_ below.

A float with a zero fractional part (``1.0``) is an integer: a property of the type `integer` accepts it and holds it as `int`. A float with a fractional part, an infinite float and a float beyond the range of an `int` are rejected. A property with a type list which contains `integer` holds an integral float as `int` as well, unless the list also contains `number`: then the property holds every number as provided. An ``enum`` or ``const`` compares a number by its value: ``1.0`` equals the allowed ``1``.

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
      - ``1`` / ``1`` (the float is cast to int) / rejected
    * - ``{"type": "number"}``
      - ``float``
      - ``1.0`` (the int is cast to float) / ``1.0`` / ``1.5``
    * - ``{"type": ["integer", "number"]}``
      - ``int | float``
      - ``1`` / ``1.0`` / ``1.5`` (stored as provided)

A property casts a number to its own type before the number is validated. The type is the one the property ends up
with, also when it is derived from an ``enum`` / ``const`` or narrowed by a composition (see below). The raw model data
always keeps the provided value; the cast only applies to the value the model holds. A validation error reports the
number as the property holds it: the input ``2`` of a ``number`` property is reported as ``2.0`` (eg. ``Value for
'example' must be one of [1.5,2.5], got 2.0``, also by ``getProvidedValue()`` of the exception), the input ``2.0`` of
an ``integer`` property as ``2``. A setter of a ``number`` property gets the number already converted by PHP to the
``float`` of its parameter, so ``setExample(2)`` reports ``2.0`` as well.

**Validation by value**

The validation keywords judge a number by its value, not by its PHP type: ``{"type": "integer"}`` accepts ``1.0``,
``{"type": "number"}`` accepts ``1``, and ``minimum``, ``maximum``, ``exclusiveMinimum``, ``exclusiveMaximum`` and
``multipleOf`` apply to an int and a float alike. A schema which only validates the value without storing it (a
composition branch, ``if`` / ``then`` / ``else``, ``not``) never casts the number, so the branches of a composition
see, and leave, the number in the form the property stores it.

The same applies to the keywords which expect an integer (``minLength``, ``maxLength``, ``minItems``, ``maxItems``,
``minContains``, ``maxContains``, ``minProperties`` and ``maxProperties``): ``"maxItems": 2.0`` is the limit ``2``.

**Compositions narrowing a number**

A ``number`` whose composition only admits integers becomes an ``int`` property: ``{"type": "number", "allOf":
[{"type": "integer"}]}`` generates an ``int`` getter and stores ``5`` for the input ``5.0``. A ``number`` with an
``integer`` and a ``number`` ``anyOf`` / ``oneOf`` branch, or with an ``if`` / ``then`` / ``else`` / ``not`` schema
declaring ``integer``, becomes ``int | float`` and casts nothing, so a number is stored as provided (``5`` as ``5``,
``5.0`` as ``5.0``), whichever branch matches. Details:
`Declared type and branch types <../combinedSchemas/crossTypedComposition.html#declared-type-and-branch-types>`__.

**Enum and const values**

The values of an ``enum`` or a ``const`` are compared by their number value, not by their PHP type: ``1`` equals
``1.0``. The matching number is stored like any other value of the property: a property with a single numeric type
(declared, or derived from the values) casts it to that type, any other property stores it as provided.

* ``{"type": "number", "enum": [1, 2.5]}`` accepts ``1`` and stores ``1.0``; ``{"type": "number", "const": 5}`` is
  typed ``float``.
* ``{"type": "integer", "enum": [1.0, 2]}`` accepts ``1.0`` and stores ``1``.
* ``{"const": 5}`` is typed ``int`` and stores ``5`` for the input ``5.0``; ``{"enum": [1.0, "a"]}`` is typed
  ``float | string`` and stores ``1.0`` for the input ``1``.
* ``{"enum": [1, 2.5]}`` and ``{"type": ["integer", "number"], "enum": [1.0, 2]}`` are typed ``int | float`` and
  store ``1`` for the input ``1`` and ``1.0`` for the input ``1.0``.

.. list-table:: Enum values and the stored value of the provided ``1`` / ``1.0``
    :header-rows: 1

    * - Enum
      - ``integer``
      - ``number``
      - ``["integer", "number"]``
      - untyped
    * - ``[1, 2]``
      - ``1`` / ``1`` (``int``)
      - ``1.0`` / ``1.0`` (``float``)
      - ``1`` / ``1.0`` (``int | float``)
      - ``1`` / ``1`` (``int``)
    * - ``[1.0, 2.0]``
      - ``1`` / ``1`` (``int``)
      - ``1.0`` / ``1.0`` (``float``)
      - ``1`` / ``1.0`` (``int | float``)
      - ``1.0`` / ``1.0`` (``float``)
    * - ``[1, 2.5]``
      - ``1`` / ``1`` (``int``)
      - ``1.0`` / ``1.0`` (``float``)
      - ``1`` / ``1.0`` (``int | float``)
      - ``1`` / ``1.0`` (``int | float``)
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
holds ``5.0``). A ``number`` typed ``int`` by a composition holds an integral default as the int, one typed
``int | float`` holds the default as the schema declares it (``5`` or ``5.0``).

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

    If using multipleOf with a fractional value (e.g. ``0.1``), the value is a multiple when the quotient of the value and the multipleOf value is integral, up to the rounding error of the floating point division (IEEE-754). So ``0.3`` is a multiple of ``0.1``, although ``0.1`` has no exact floating point representation. An integral multipleOf value (``4`` or ``4.0``) is checked exactly instead, so ``1e20`` is a multiple of ``4`` but not of ``3``, and an int beyond 2^53 is checked without converting it to float. Beyond a quotient of 2^53 a fractional multipleOf value can't be decided by a floating point division and the value is accepted.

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