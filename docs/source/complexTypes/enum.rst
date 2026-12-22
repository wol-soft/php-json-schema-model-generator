Enum
====

Enums can be used to define a set of constant values a property must accept.

.. hint::

    If you define constraints via `enum` you may want to use the `EnumPostProcessor <../generator/builtin/enumPostProcessor.html>`__ to generate PHP enums.

.. code-block:: json

    {
        "title": "Example",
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

.. note::

    If ``enum`` lists more than 8 allowed values, the exception message truncates the list to the
    first 5 values followed by ``, ... (and N more)`` instead of printing every value (e.g.
    ``Value for 'example' must be one of ["A","B","C","D","E", ... (and 4 more)], got "X"`` for nine values).
    ``getAllowedValues()`` on the exception always returns the complete, untruncated list.

Untyped Enum
------------

An enum can also be defined without a specific type.

.. code-block:: json

    {
        "title": "Example",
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

Object and array values
-----------------------

The allowed values of an enum (and the value of a `const <../types/const.html>`__) may be objects and arrays. The provided value is compared with the allowed values as JSON data:

.. code-block:: json

    {
        "$id": "example",
        "type": "object",
        "properties": {
            "example": {
                "$id": "person",
                "type": "object",
                "properties": {
                    "name": {
                        "type": "string"
                    }
                },
                "enum": [
                    {
                        "name": "Albert"
                    },
                    {
                        "name": "Hannes"
                    }
                ]
            }
        }
    }

Generated interface (the property holds the model which is set up from the provided data):

.. code-block:: php

    public function setExample(?Person $example): static;
    public function getExample(): ?Person;

Possible exceptions:

* Value for 'example' must be one of [{"name":"Albert"},{"name":"Hannes"},null], got {"name":"Peter"}

The rules of the comparison:

* Arrays and objects are compared recursively. The keys of an object are compared independent of their order (``{"a": 1, "b": 2}`` equals ``{"b": 2, "a": 1}``), the items of an array must be provided in the order of the schema.
* Numbers are compared by their value, also inside of an array or an object: ``1`` equals ``1.0`` (see `Numbers`_ below).
* ``0``, ``false``, ``null``, ``""`` and ``"0"`` are different values.
* The value of an object property is the data which was provided for the object, not the generated model. A model which is provided to a setter is compared by the data it was set up with. The exception contains the data which was compared.
* An object value which violates the schema of the object (eg. a property of the object has an invalid type) is reported by the errors of the object only, also with collected errors: the enum and the const aren't compared with it.
* The enum of the root of a schema file constrains the whole object. A model which was updated (setter, populate, accessors of additional properties) is validated against the enum with the state after the update. The same holds for the enum of a definition the root references (``{"$ref": "#/$defs/choice"}``), also through a chain of references.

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

Numbers are compared by their value, like JSON Schema compares them: ``1`` and ``1.0`` are the same enum value. The
number is stored in the type of the property, like any other value of the property (see
`Integers and numbers <../types/number.html#integers-and-numbers>`__):

* A property with a single numeric type casts the number to it: ``{"type": "number", "enum": [1, 2.5]}`` accepts
  ``1`` and stores ``1.0``, ``{"type": "integer", "enum": [1.0, 2]}`` accepts ``1.0`` and stores ``1``. The type of an
  untyped enum is derived from its values: ``{"enum": [1, 2]}`` is typed ``int`` and stores ``2`` for the input
  ``2.0``.
* A property which holds ints and floats (``{"enum": [1, 2.5]}``, ``["integer", "number"]``, or a ``number`` typed
  ``int | float`` by a composition, see
  `Declared type and branch types <../combinedSchemas/crossTypedComposition.html#declared-type-and-branch-types>`__)
  stores the number as provided: ``{"enum": [1, 2.5]}`` stores ``1.0`` for the input ``1.0``. The raw model data
  keeps the provided value in any case.
* An enum listing the same number as an int and as a float (``[1, 1.0]``) lists one value twice. Both values are kept
  (a generated `enum class <../generator/builtin/enumPostProcessor.html>`__ gets a case for each of them), and the
  duplicate is reported with a warning:

  .. code-block:: text

      Enum values 1 and 1.0 of property 'example' in file ... are the same number in JSON Schema: both are kept

Values checked at generation time
---------------------------------

The values a schema lists itself - the values of an ``enum``, a ``const`` and a ``default`` - are validated at
generation time against the other keywords of their property, with the same validators the generated class runs
(``type``, ``minLength``, ``pattern``, ``minimum``, ``multipleOf``, ``format``, ``enum``, compositions, array items,
...):

* An enum value which can never be accepted is reported with a warning; the other values stay valid:

  .. code-block:: text

      Enum value "a" of property 'example' in file ... violates 'minLength' 2 and can never be accepted

* An enum without any acceptable value, a const or a default which can never be accepted fails the generation with a
  ``SchemaException``:

  .. code-block:: text

      Property 'example' in file ... can never be valid: every enum value violates the schema of the property: "a" ('type' 'integer'), "b" ('type' 'integer')
      Property 'example' in file ... can never be valid: its const 6 violates 'multipleOf' 4
      Invalid default value "ab" for property 'example' in file ...: it violates 'minLength' 3

* From Draft 2019-09 on the keywords next to a ``$ref`` apply together with the referenced definition, so the values
  of the definition are checked against the keywords next to the reference and vice versa:
  ``{"$ref": "#/$defs/letter", "minLength": 2}`` with ``"letter": {"type": "string", "const": "a"}`` fails with
  ``Property 'example' in file ... can never be valid: its const "a" violates 'minLength' 2``.
* An ``anyOf`` or ``oneOf`` whose every branch can never be satisfied - through its values, through a type which
  doesn't overlap the type of the property, or as it accepts no value by design (``false``, or a ``not`` of a schema
  accepting every value like ``{"not": {}}``) - and an ``if`` / ``then`` / ``else`` whose ``then`` and ``else`` both
  can't, fail the generation like the values they consist of. This applies to the compositions of the schema itself
  (named like its class) as well as to the ones of a property:

  .. code-block:: text

      Property 'example' in file ... can never be valid: no anyOf branch can be satisfied: #1 (its const 1 violates 'type' 'string'), #2 (its const 2 violates 'type' 'string')
      Property 'example' in file ... can never be valid: no anyOf branch can be satisfied: #1 (it is false and accepts no value), #2 (its const 1 violates 'type' 'string')
      Property 'example' in file ... can never be valid: neither the then nor the else branch can be satisfied: then (...), else (...)

* A schema which accepts no value by design is the way to deny a property, so it is never reported on its own:
  ``false``, ``{"not": {}}``, ``{"not": true}``, an ``allOf`` with a ``false`` branch, or an ``anyOf`` / ``oneOf`` /
  ``then`` + ``else`` consisting of such schemas only (the generator warns about an always-unsatisfiable composition).
  Only together with a branch which can never be satisfied through its values or its type does it fail the generation.

* Below a branch of an ``anyOf``, ``oneOf``, ``not``, ``if``, ``then`` or ``else`` such a schema only makes the branch
  dead while the other branches still accept the value, so it is reported with a warning naming the branch instead.
  This applies to the branch itself, to compositions inside it, and to the properties of an object and the items of an
  array inside it:

  .. code-block:: json

      {
          "oneOf": [
              {
                  "type": "object",
                  "properties": {
                      "kind": {
                          "type": "string",
                          "const": 5
                      }
                  }
              },
              {
                  "type": "string"
              }
          ]
      }

  .. code-block:: text

      Property 'kind' at '/oneOf/0/properties/kind' below the composition branch at '/oneOf/0' in file ... can never be valid: its const 5 violates 'type' 'string'

  The first branch only matches the objects without ``kind``, the second branch every string. A branch which can never
  be satisfied itself is reported as ``Composition branch at '/properties/example/anyOf/0' of property 'example' in
  file ... can never be satisfied: ...``, an invalid default below a branch as ``Invalid default value ... for property
  '...' at '...' below the composition branch at '...' in file ...: it violates ...``. Inside an ``allOf`` branch the
  value fails the generation, as every branch has to hold.
* A definition which can never be valid fails the generation wherever it is referenced, also as a single branch of an
  ``anyOf``: a definition is checked on its own, independently of the places referencing it. The message names the
  definition, as the referencing property may still be satisfiable through its other branches:
  ``Definition at '/$defs/letter' referenced by property 'example' in file ... can never be valid: ...``.
* A property which can never be valid fails the generation whenever it is provided outside of such a branch - also
  when it is optional (the schema stays satisfiable by omitting it).

Numbers listed in the schema are compared by their value: an ``enum``, ``const`` or ``default`` value ``1.0`` of an
``integer`` property is accepted like a provided ``1.0`` (see `Number <../types/number.html>`__). Implicit null is
applied like at runtime, so ``null`` in the enum, or as the ``default``, of an optional property is acceptable with
implicit null enabled, and for an optional array with
`setDefaultArraysToEmptyArray <../gettingStarted.html#default-arrays-to-empty-arrays>`__ (the null is stored as the empty
array without being validated). Without implicit null, the ``"default": null`` of an optional property which rejects null is
reported with a warning only (``Null default of optional property 'example' in file ... violates 'type' 'string': it is
ignored, the property is null whenever it is not provided``): the generated class doesn't assign a null default, so it
behaves like the schema without it. The null default of a required property fails the generation like any other
invalid default.

The validators of the property are executed during the generation, including the validators of custom
`formats <../types/string.html>`__: a format validator is called with the values of the schema at generation time
as well as with the input at runtime. The check can be disabled with the
`generation-time value validation <../gettingStarted.html#generation-time-value-validation>`__ option, then no
validator code runs during the generation and the values are only rejected by the generated class at runtime.

Only a value which is certain to be rejected is reported. A rule which can't be evaluated at generation time leaves the
value unchecked: the rules applied after a `filter <../nonStandardExtensions/filter.html>`__ (the filter isn't executed
at generation time), object values (they become instances of generated classes) and rules which depend on other
properties.
