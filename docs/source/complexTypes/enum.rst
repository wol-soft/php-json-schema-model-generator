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
* Inside a branch of an ``anyOf``, ``oneOf``, ``not``, ``if``, ``then`` or ``else`` such a value only makes the branch
  dead, so it is reported with a warning instead (``Composition branch at '/properties/example/anyOf/0' of property
  'example' in file ... can never be satisfied: ...``). Inside an ``allOf`` branch it fails the generation, as every
  branch has to hold.
* Only the composition directly enclosing the schema absorbs its failure. A property which can never be valid fails
  the generation whenever it is provided - also when it is optional (the schema stays satisfiable by omitting it), and
  also when it belongs to an object, or to array items, inside a composition branch:

  .. code-block:: json

      {
          "anyOf": [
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

  The const of ``kind`` fails the generation although the first branch still matches every object without ``kind``.
  An impossible property is almost always an authoring error, so it is reported loudly instead of silently narrowing
  the branch to the objects which omit the property.
* A definition which can never be valid fails the generation wherever it is referenced, also as a single branch of an
  ``anyOf``. The message names the definition, as the referencing property may still be satisfiable through its other
  branches: ``Definition at '/$defs/letter' referenced by property 'example' in file ... can never be valid: ...``.

Numbers are compared by their value: ``1.0`` is an acceptable value of an ``integer`` property. Implicit null is
applied like at runtime, so ``null`` in the enum, or as the ``default``, of an optional property is acceptable with
implicit null enabled. An explicit ``"default": null`` is checked like any other default.

Only a value which is certain to be rejected is reported. A rule which can't be evaluated at generation time leaves the
value unchecked: the rules applied after a `filter <../nonStandardExtensions/filter.html>`__ (the filter isn't executed
at generation time), object values (they become instances of generated classes) and rules which depend on other
properties.
