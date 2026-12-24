Object
======

Properties which contain an object will result in an additional PHP class. The PHP classes will be connected via type hinting to provide autocompletion during the development.

.. code-block:: json

    {
        "title": "Person",
        "type": "object",
        "properties": {
            "name": {
                "type": "string"
            },
            "car": {
                "title": "Car",
                "type": "object",
                "properties": {
                    "model": {
                        "type": "string"
                    },
                    "ps": {
                        "type": "integer"
                    }
                }
            }
        }
    }

Generated interface:

.. code-block:: php

    // class Person
    public function setName(string $name): static;
    // As the property is not required it may be initialized with null. Consequently the return value is nullable
    public function getName(): ?string;
    public function setCar(Car $car): static;
    public function getCar(): ?Car;

    // class Car
    public function setModel(string $model): static;
    public function getModel(): ?string;
    public function setPs(int $ps): static;
    public function getPs(): ?int;

Possible exceptions:

.. code-block:: none

    * Invalid type for 'car': requires 'object', got '__TYPE__'

    * Invalid nested object for property 'car':
      - Invalid type for 'model': requires 'string', got '__TYPE__'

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

The nested object will be validated in the nested class Car which may throw additional exceptions if invalid data is provided. If the internal validation of a nested object fails a *PHPModelGenerator\\Exception\\Object\\NestedObjectException* will be thrown which provides the following methods to get further error details:

.. code-block:: php

    // Returns the exception which was thrown in the nested object
    public function getNestedException()
    // get the name of the property which contains the nested object
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

If `error collection <../gettingStarted.html#collect-errors-vs-early-return>`__ is enabled the nested exception returned by `getNestedException` will be an **ErrorRegistryException** containing all validation errors of the nested object. Otherwise it will contain the first validation error which occurred during the validation of the nested object.

.. hint::

    If the class created for a nested object is instantiated manually you will either get a collection exception or a specific exception based on your error collection configuration if invalid data is provided.

Object applicators without an explicit type
-------------------------------------------

A property subschema that declares object applicators — ``properties``, ``patternProperties``, ``additionalProperties``, ``unevaluatedProperties``, ``propertyNames``, ``minProperties`` or ``maxProperties`` — is treated as an object even when it omits ``type: object``. JSON Schema applicators are not gated on a type declaration, so the keywords apply whenever the provided value is an object.

Because an untyped schema imposes no type constraint, a value of any other type is still accepted and passes through unchanged. The property is therefore *not* typed as the nested class alone:

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "child": {
                "properties": {
                    "known": {
                        "type": "string"
                    }
                },
                "unevaluatedProperties": false
            }
        }
    }

Generated interface — an object value for ``child`` is wrapped in and validated by the generated nested class, while any other value is accepted unchanged:

.. code-block:: php

    /** @return Child|mixed */
    public function getChild(): mixed;

The native return type is ``mixed``, not ``Child | mixed``: ``mixed`` already subsumes every type, and PHP rejects it inside a union. The annotation carries the additional information that the value may be an instance of the generated nested class.

A ``child`` object carrying an unevaluated key is rejected, while a scalar ``child`` value is accepted without modification. A bare untyped schema (``{}``) declares no applicators, so no nested class is generated and the property remains a plain ``mixed`` value.

A composition (``allOf``, ``anyOf``, ``oneOf``, ``not``, ``if`` / ``then`` / ``else``) next to the applicators belongs to the same schema: the nested class validates it for an object value, together with the applicators, and it validates every other value by itself. With ``"not": {"type": "string"}`` next to the ``properties`` of ``child``, the string ``"x"`` is rejected, ``1`` is accepted and an object value is validated by the nested class. The annotation stays ``Child|mixed`` whatever the composition is: an object value is always an instance of the nested class, not of the merged class of the branches of an ``anyOf``. A composition next to a ``$ref`` to an object definition (Draft 2019-09 and later, see `$ref with sibling keywords <../generic/references.html#ref-with-sibling-keywords>`__) is validated by the class of the property as well.

A subschema which carries nothing but object applicators, like ``child`` above, makes the generator emit a warning: the missing ``type: object`` is easy to forget and lets every other value pass. A subschema which also constrains another type (e.g. ``minLength``) declares the mixture itself and is not reported. See `Composition-implied objects <../combinedSchemas/impliedObjects.html#object-describing-bare-validation-keywords-no-type>`__ for the details.

This applies to property subschemas. A *root* schema without ``type: object`` doesn't generate a class by default, so an ``unevaluatedProperties`` keyword on a typeless root has nothing to apply to: the generator warns about the file, naming the class and the fix. Declare ``type: object`` on the root, or enable `setImplicitObjectComposition <../gettingStarted.html#implicit-object-composition>`__ to generate the class as if the type was declared.

.. note::

    The same principle applies to scalar and array applicators: a subschema declaring ``minLength`` without ``type: string``, or ``minItems`` without ``type: array``, enforces the constraint only when the value is of the matching type and accepts values of every other type.

Namespaces
----------

If a nested class is generated the nested class will be located in the same namespace as the parent class.
If the nested class occurs somewhere else and has already been generated a class from another namespace may be used (compare `namespaces <../generic/namespaces.html>`__ for additional information concerning class re-usage).

Naming
------

Naming of classes
^^^^^^^^^^^^^^^^^

If the given main object in a JSON-Schema file contains a `title`, the title will be used as class name.
Otherwise, if an `$id` is present, the basename of the ``$id`` is used. Otherwise, if an ``$anchor`` is
present (Draft 2019-09 and later), its value is used. As a last fallback the name of the file will be used.

Naming of nested classes
^^^^^^^^^^^^^^^^^^^^^^^^

The class name of a nested class is prefixed with the name of its parent class. For the remaining part of the name the
following priority order applies:

1. **title** — used if present on the nested schema (e.g. a nested schema with the title ``Member`` inside ``Family``
   becomes **Family_Member**).
2. **$id** — the basename of the ``$id`` URI is used if present.
3. **$anchor** — the ``$anchor`` value is used if present (Draft 2019-09 and later). ``$anchor``
   is a plain-string identifier with the same intent as ``$id`` but without URI semantics.
4. **Definition key** — when the nested schema is referenced from a named ``definitions`` or
   ``$defs`` slot (e.g. ``$ref: "#/definitions/address"``), the definition key is used
   (e.g. ``address``). This produces stable, readable names even for schemas that carry no
   ``title``, ``$id``, or ``$anchor``.
5. **Inline property name** — when the schema is defined inline directly under a ``properties``
   keyword, the property key is used without a content hash. For example, an inline ``car``
   object inside ``Person`` becomes **Person_Car**. Several schemas of one class may declare the
   same property with different objects, see `Colliding class names`_.
6. **Array items** — when the schema is the ``items`` of a named array property, the array
   property name is extracted and ``Item`` is appended, making it clear that the class
   represents one element of the array rather than the array itself. For example, the items
   of a ``tags`` array property become **{Parent}_TagsItem**.
7. **Property name + content hash** — final fallback for schemas that do not match any of the
   above (e.g. inline schemas inside composition branches like ``anyOf``/``oneOf``). The
   property key is prefixed with the parent class name and a short content hash is appended
   to avoid collisions between branches that share the same property name.

   The branches of a composition declared on an object (an ``allOf``/``anyOf``/``oneOf``/``not``/``if`` keyword next
   to ``type: object``) use the key of the property or definition the object lives in instead of the name of the
   object's class. For an ``allOf`` composition on a ``ceo`` property the branches are named
   **{RootClass}_Ceo{hash}**, exactly like the branches of an ``anyOf`` declared on the ``ceo`` property. A
   composition declared on the object of the schema file itself has no such key; its branches are named
   **{RootClass}_Branch{hash}**.

   The names don't grow with the nesting depth: a branch which contains another composition again results in the
   same name pattern, so deeply nested compositions stay below the file name limit of the file system.

.. hint::

    Set ``title``, ``$id``, or ``$anchor`` on nested schemas, or use named
    ``definitions``/``$defs`` entries, to get the most explicit and predictable class names.
    Schemas with large ``definitions`` blocks that lack these keywords will automatically
    receive names derived from their definition key.

    For full control over class naming, implement ``ClassNameGeneratorInterface`` and pass it
    to the generator configuration via
    `setClassNameGenerator() <../gettingStarted.html#class-name-generator>`__.

Colliding class names
^^^^^^^^^^^^^^^^^^^^^

The branches of a composition and the schemas of `schema dependencies <#schema-dependencies>`__ may declare the same
property with different objects. A name which is derived from the property (rules 5 and 6, and the ``_Merged_``
classes of compositions and of the keywords next to a reference) is then the same for all of them. The class processed
first keeps the derived name, every further class gets the content hash of its schema appended:

.. code-block:: json

    {
        "$id": "Contract",
        "type": "object",
        "oneOf": [
            {
                "properties": {
                    "owner": {
                        "type": "object",
                        "properties": {
                            "name": {
                                "type": "string"
                            }
                        }
                    }
                }
            },
            {
                "properties": {
                    "owner": {
                        "type": "object",
                        "properties": {
                            "registrationNumber": {
                                "type": "string"
                            }
                        }
                    }
                }
            }
        ]
    }

The owner of the first branch is generated as **Contract_Owner**, the owner of the second branch as
**Contract_Owner{hash}**. Objects with an identical schema share one class without a hash.

A name chosen by the schema author (a ``title``, an ``$id``, an ``$anchor`` or a definition key) and the name of the
class of a schema file are never changed (the name of a ``_Merged_`` class is always derived, even if it contains the
``title`` of the schema): a collision of such a name with another class fails the generation with
``File ... already exists. Make sure object IDs are unique.`` This includes a name which a derived name processed
earlier already took. Set distinct titles to resolve it. The rule is decided from the schema, so it applies to a custom
`class name generator <../gettingStarted.html#class-name-generator>`__ as well.

Property Name Normalization
^^^^^^^^^^^^^^^^^^^^^^^^^^^

Property names are normalized to provide valid and readable PHP code. All non alpha numeric characters will be removed
and the name is converted to camel case. The words of a name are separated by the removed characters, by a change from
a lowercase letter or digit to an uppercase letter and by the end of a run of capitals if the last capital starts a new
word (an acronym followed by a word). Each word is then written with a leading capital letter followed by lowercase
letters.

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "underscore_property-minus": {
                "type": "string"
            },
            "CAPS and space 100": {
                "type": "string"
            },
            "SHSArtistId": {
                "type": "string"
            },
            "HTTP2Server": {
                "type": "string"
            },
            "userID": {
                "type": "string"
            }
        }
    }

Generated interface:

.. code-block:: php

    public function setUnderscorePropertyMinus(string $underscorePropertyMinus): static;
    public function getUnderscorePropertyMinus(): ?string;
    public function setCapsAndSpace100(string $capsAndSpace100): static;
    public function getCapsAndSpace100(): ?string;
    public function setShsArtistId(string $shsArtistId): static;
    public function getShsArtistId(): ?string;
    public function setHttp2Server(string $http2Server): static;
    public function getHttp2Server(): ?string;
    public function setUserId(string $userId): static;
    public function getUserId(): ?string;

A digit followed by a lowercase letter does not start a new word (``1000string`` becomes ``get1000string()``).

A purely numeric property name is supported as well (``1000`` becomes ``get1000()``). PHP stores a numeric array key
as an integer, so the arrays the model returns (eg. ``toArray()``, ``meta()->rawInput()`` or the accessors of additional
properties) contain the integer key ``1000`` for the property ``"1000"``.

.. note::

    The provided data of a nested object is an array. An array whose keys are exactly ``0`` to ``n-1`` in ascending
    order can't be distinguished from a list (``json_decode`` returns the same array for ``{"0": "a"}`` and ``["a"]``),
    so such a value is rejected as an array for a property of the type ``object``. As soon as any other key is present
    the array is treated as an object.

If the name normalization results in an empty attribute name (eg. '__ -- __') an exception will be thrown.

If two properties of an object result in the same attribute name (eg. ``foo-bar`` and ``fooBar``, or ``SHSArtistId`` and
``shsArtistId``) or in attribute names which only differ in case (eg. ``fooBar`` and ``foobar``, the accessor methods
``getFooBar()`` and ``getFoobar()`` are identical for PHP) an exception will be thrown.

.. note::

    The conversion also applies to the names of the cases generated by the
    `EnumPostProcessor <../generator/builtin/enumPostProcessor.html>`__.

Required properties
-------------------

Using the keyword `required` a list of properties may be defined which must be provided.


.. code-block:: json

    {
        "title": "Person",
        "type": "object",
        "properties": {
            "name": {
                "type": "string"
            },
            "age": {
                "type": "integer"
            }
        },
        "required": [
            "name"
        ]
    }

Possible exceptions:

* Missing required value for 'name'

.. hint::

    Properties defined in the `required` array but not defined in the `properties` will be added to the interface of the generated class.

Boolean property schemas
^^^^^^^^^^^^^^^^^^^^^^^^

A property schema can be the boolean literal ``true`` or ``false`` instead of a JSON object schema.

``true`` — the property accepts any value without restriction. A getter is generated with return type ``mixed``.

``false`` — the property is explicitly forbidden. Providing it throws a ``DeniedPropertyException``. Listing a forbidden property in ``required`` is a schema error detected at generation time.

.. code-block:: json

    {
      "type": "object",
      "properties": {
        "name": {
          "type": "string"
        },
        "anything": true,
        "forbidden": false
      }
    }

Generated interface:

.. code-block:: php

    public function getName(): ?string;
    public function getAnything(): mixed;
    // No getter is generated for 'forbidden'; providing it throws DeniedPropertyException

Size
----

With the keywords `minProperties` and `maxProperties` the number of allowed properties can be limited:

.. code-block:: json

    {
        "title": "Person",
        "type": "object",
        "properties": {
            "name": {
                "type": "string"
            }
        },
        "minProperties": 2,
        "maxProperties": 3
    }

Possible exceptions:

* Provided object for 'Person' must not contain less than 2 properties
* Provided object for 'Person' must not contain more than 3 properties

The thrown exception will be a *PHPModelGenerator\\Exception\\Object\\MaxPropertiesException* or a *PHPModelGenerator\\Exception\\Object\\MinPropertiesException* which provides the following methods to get further error details:

.. code-block:: php

    // for a MaxPropertiesException: get the minimum amount of object properties
    public function getMaxProperties(): int
    // for a MinPropertiesException: get the maximum amount of object properties
    public function getMinProperties(): int
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

Additional Properties
---------------------

Using the keyword `additionalProperties` the object can be limited to not contain any additional properties by providing `false`. If a schema is provided all additional properties must be valid against the provided schema. Simple checks like 'must provide a string' are possible as well as checks like 'must contain an object with a specific structure'.

.. hint::

    If you define constraints via `additionalProperties` you may want to use the `AdditionalPropertiesAccessorPostProcessor <../generator/builtin/additionalPropertiesAccessorPostProcessor.html>`__ to access and modify your additional properties.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "properties": {
            "example": {
                "type": "integer"
            }
        },
        "additionalProperties": {
            "type": "object",
            "properties": {
                "name": {
                    "type": "string"
                },
                "age": {
                    "type": "integer"
                }
            }
        }
    }

Possible exceptions:

* Provided JSON for 'Example' contains not allowed additional properties ['additional1', 'additional2']

The thrown exception will be a *PHPModelGenerator\\Exception\\Object\\AdditionalPropertiesException* which provides the following methods to get further error details:

.. code-block:: php

    // Get a list of all additional properties which are denied by the schema
    public function getAdditionalProperties(): array
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

If invalid additional properties are provided a detailed exception will be thrown containing all violations:

.. code-block:: none

    Provided JSON for 'Example' contains invalid additional properties
      - invalid additional property 'additional1'
        * Invalid type for 'name': requires 'string', got 'integer'
      - invalid additional property 'additional2'
        * Invalid type for 'age': requires 'int', got 'string'

The thrown exception will be a *PHPModelGenerator\\Exception\\Object\\InvalidAdditionalPropertiesException* which provides the following methods to get further error details:

.. code-block:: php

    // returns a two-dimensional array which contains all validation exceptions grouped by property names
    public function getNestedExceptions(): array
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

.. warning::

    The validation of additional properties is independently from the `implicit null <../gettingStarted.html#implicit-null>`__ setting. If you require your additional properties to accept null define a `multi type <multiType.html>`__ with explicit null.

Unevaluated Properties
----------------------

The ``unevaluatedProperties`` keyword (Draft 2019-09 and later) constrains every property whose
name was not evaluated by any positive sibling applicator at the same schema level. A key is
counted as *evaluated* when it is claimed by ``properties``, matched by ``patternProperties``,
claimed by ``additionalProperties`` (when that keyword is present), claimed by the schema form of
``dependencies`` while its trigger property is present on the instance (a non-standard extension,
see the note below), or claimed by a
**successful** branch of an adjacent composition (``allOf``, ``anyOf``, ``oneOf``,
``if``/``then``/``else``, ``$ref``). ``not`` is a negative applicator and contributes nothing.

Unlike ``additionalProperties``, ``unevaluatedProperties`` looks across composition branches:
a property covered by a branch that ended up succeeding is credited, and a property covered only
by a branch that failed is not. This holds at every nesting depth — a composition inside another
composition's branch, written inline or behind a chain of ``$ref``, is resolved the same way, so a
name declared only by a branch that lost is never credited, and one declared by a branch that won
always is. This makes the keyword suitable for enforcing "no leftovers" at the outermost schema
level while individual branches are free to declare their own properties. A branch which succeeds
counts also if its composition fails (an ``allOf`` failing on another branch, a conditional whose
``then`` branch fails after the condition succeeded): the object is rejected by the failed
composition anyway, and with collected errors ``unevaluatedProperties`` doesn't report the
properties the succeeding branches evaluated.

A ``$ref`` to a schema which declares an ``additionalProperties`` other than ``false`` claims every
remaining key, exactly as the keyword does on the schema itself: the referenced schema evaluates
what it declares through ``properties`` and everything else through ``additionalProperties``, so
nothing is left for ``unevaluatedProperties`` to reject. The keys are still validated against the
``additionalProperties`` of the referenced schema.

.. note::

    ``dependencies`` is not a keyword of Draft 2019-09 and later, which split it into
    ``dependentSchemas`` and ``dependentRequired``. The generator keeps applying ``dependencies`` in
    every draft as a non-standard extension, and as it validates the keys its dependent subschema
    declares, it counts them as evaluated, the way ``dependentSchemas`` does. A validator which
    follows the specification strictly ignores ``dependencies`` in these drafts and reports such
    keys as unevaluated.

    ``dependencies`` in its schema form contributes only while its trigger property is present. In
    the schema below, ``extra`` is evaluated for ``{"kind": "a", "extra": 5}`` but not for
    ``{"extra": 5}``, where the dependent subschema never applies:

    .. code-block:: json

        {
            "type": "object",
            "properties": {
                "kind": {
                    "type": "string"
                }
            },
            "dependencies": {
                "kind": {
                    "properties": {
                        "extra": {
                            "type": "integer"
                        }
                    }
                }
            },
            "unevaluatedProperties": false
        }

    A ``dependencies`` written inside a composition branch contributes the same way: while the
    branch succeeds and its trigger property is present, the names of its dependent subschema are
    evaluated.

    Only the names the dependent subschema declares directly under its own ``properties`` count.
    Names it reaches through a composition (``allOf``, ``anyOf``, ``oneOf``, ``if``) or a ``$ref``
    are not credited, and neither are keys matched by its ``patternProperties``. The generator emits
    a warning naming the keyword when it sees one. Such a key is then reported as unevaluated even
    though the dependent subschema evaluates it — declare the names as ``properties`` of the
    dependent subschema itself to avoid this; a pattern has no such substitute.

    ``dependentSchemas``, the Draft 2019-09 spelling of the same applicator, is not yet supported.

.. hint::

    If you define constraints via ``unevaluatedProperties`` you may want to use the
    `UnevaluatedPropertiesAccessorPostProcessor <../generator/builtin/unevaluatedPropertiesAccessorPostProcessor.html>`__
    to access and modify unevaluated properties on the model.

Using ``false``
^^^^^^^^^^^^^^^

Setting ``unevaluatedProperties: false`` forbids any property not claimed by a sibling.

.. code-block:: json

    {
        "title": "Person",
        "type": "object",
        "properties": {
            "name": {
                "type": "string"
            }
        },
        "allOf": [
            {
                "properties": {
                    "age": {
                        "type": "integer"
                    }
                }
            }
        ],
        "unevaluatedProperties": false
    }

The generated model accepts ``name`` (claimed by ``properties``) and ``age`` (claimed by the
``allOf`` branch). Any other key raises an ``UnevaluatedPropertiesException``:

.. code-block:: none

    Provided JSON for 'Person' contains not allowed unevaluated properties ['extra']

The thrown exception will be a *PHPModelGenerator\\Exception\\Object\\UnevaluatedPropertiesException*
which provides the following methods to get further error details:

.. code-block:: php

    // Get the list of property names that were left unevaluated
    public function getUnevaluatedProperties(): array
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

Using a schema
^^^^^^^^^^^^^^

When ``unevaluatedProperties`` is set to a schema, every unevaluated key's value must validate
against that schema:

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "properties": {
            "example": {
                "type": "integer"
            }
        },
        "unevaluatedProperties": {
            "type": "string",
            "maxLength": 10
        }
    }

If invalid unevaluated properties are provided a detailed exception is thrown containing all
violations:

.. code-block:: none

    Provided JSON for 'Example' contains invalid unevaluated properties
      - invalid unevaluated property 'note'
        * Value for 'unevaluated property' must not be longer than 10

The thrown exception will be a *PHPModelGenerator\\Exception\\Object\\InvalidUnevaluatedPropertiesException*
which provides the following methods to get further error details:

.. code-block:: php

    // returns a two-dimensional array which contains all validation exceptions grouped by property names
    public function getNestedExceptions(): array
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

Interaction with ``additionalProperties``
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

When ``additionalProperties`` is present at the same schema level, it claims every key not
covered by ``properties`` or ``patternProperties`` first — leaving nothing for
``unevaluatedProperties`` to see. The generator recognises these dead-code shapes at generation
time and emits a warning, then skips the ``unevaluatedProperties`` validator entirely:

- ``additionalProperties: true`` alongside any ``unevaluatedProperties`` value.
- ``additionalProperties: false`` alongside any ``unevaluatedProperties`` value.
- ``additionalProperties: {schema}`` alongside any ``unevaluatedProperties`` value.
- An implicit ``additionalProperties: false`` produced by the
  `deny additional properties setting <../gettingStarted.html#deny-additional-properties>`__.

Contradictory inner schemas (e.g. ``unevaluatedProperties`` combining a subschema that no value
could satisfy with an outer configuration that still allows keys to reach it) are rejected with
a ``SchemaException`` at generation time.

.. note::

    ``unevaluatedProperties`` also accepts the boolean literal ``true``. On its own this is a
    no-op — every property is considered evaluated — and no validator is emitted. Inside a
    composition branch an explicit ``unevaluatedProperties: true`` annotates every property, so a
    successful branch credits all keys to an enclosing ``unevaluatedProperties``. An *omitted*
    keyword produces no annotation.

.. hint::

    See `combined schemas <../toc-combinedSchemas.html>`__ for the per-keyword rules that govern
    how each composition contributes to the evaluated set.

Recursive Objects
-----------------

If objects are defined recursive the recursion will be resolved into a single class. A recursion which runs over the keywords of an array (``additionalItems``, ``unevaluatedItems``, ``contains``) is described in `Recursive array keywords <array.html#recursive-array-keywords>`__.

.. code-block:: json

    {
        "definitions": {
            "person": {
                "title": "Person",
                "type": "object",
                "properties": {
                    "name": {
                        "type": "string"
                    },
                    "children": {
                        "type": "array",
                        "items": {
                            "$ref": "#/definitions/person"
                        }
                    }
                }
            }
        },
        "title": "Family",
        "type": "object",
        "properties": {
            "members": {
                "type": "array",
                "items": {
                    "$ref": "#/definitions/person"
                }
            }
        }
    }

Generated interface:

.. code-block:: php

    // class Family, arrays type hinted in docblocks with Family_Person[]
    public function setMembers(array $members): static;
    public function getMembers(): ?array;

    // class Person, arrays type hinted in docblocks with Family_Person[]
    public function setName(string $name): static;
    public function getName(): ?string;
    public function setChildren(array $children): static;
    public function getChildren(): ?array;

Property Names
--------------

With the keyword `propertyNames` rules can be defined which must be fulfilled by each given property.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "propertyNames": {
            "pattern": "^test[0-9]+$",
            "maxLength": 8
        }
    }

Compare `strings <../types/string.html>`__ for information concerning possible property name validators.

Exceptions contain detailed information about the violations:

.. code-block:: none

    Provided JSON for 'Example' contains properties with invalid names
      - invalid property 'test12345a'
        * Value for 'property name' does not match pattern '^test[0-9]+$'
        * Value for 'property name' must not be longer than 8
      - invalid property 'test123456789'
        * Value for 'property name' must not be longer than 8

The thrown exception will be a *PHPModelGenerator\\Exception\\Object\\InvalidPropertyNamesException* which provides the following methods to get further error details:

.. code-block:: php

    // returns a two-dimensional array which contains all validation exceptions grouped by property names
    // each entry contains all name violations of the given property
    public function getNestedExceptions(): array
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

Dependencies
------------

With the keyword `dependencies` a list of properties can be defined which require a given dependency to be fulfilled if the property is present.

Property Dependencies
^^^^^^^^^^^^^^^^^^^^^

Property dependencies refer to a list of other object properties. Each of the referred property is required if the property utilizing the dependency is present.

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "credit_card": {
                "type": "integer"
            },
            "billing_address": {
                "type": "string"
            }
        },
        "dependencies": {
            "credit_card": [
                "billing_address"
            ]
        }
    }

The generated object accepts input which provide none of the defined properties, both of the defined properties or only the billing_address. If only a credit_card is provided the validation will fail as the presence of the credit_card property depends on the presence of the billing_address.

Exceptions contain a list of all violated properties which are declared as a dependency but aren't provided:

.. code-block:: none

    Missing required attributes which are dependants of 'credit_card':
      - 'billing_address'

The thrown exception will be a *PHPModelGenerator\\Exception\\Dependency\\InvalidPropertyDependencyException* which provides the following methods to get further error details:

.. code-block:: php

    // returns an array containing all missing attributes
    public function getMissingAttributes(): array
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

As stated above the dependency declaration is not bidirectional. If the presence of a billing_address shall also require the credit_card property to be required the dependency has to be declared separately:


.. code-block:: json

    {
        "type": "object",
        "properties": {
            "credit_card": {
                "type": "integer"
            },
            "billing_address": {
                "type": "string"
            }
        },
        "dependencies": {
            "credit_card": [
                "billing_address"
            ],
            "billing_address": [
                "credit_card"
            ]
        }
    }

Schema Dependencies
^^^^^^^^^^^^^^^^^^^

Schema dependencies allow you to define a schema which must be fulfilled if a given property is present. The schema is validated against the object which holds the property, so it describes an object: an object schema, a composition schema or a reference to an object schema. A type list which includes ``object`` (e.g. ``["object", "null"]``) is treated as ``"type": "object"``, as the other types can never apply. A schema whose type excludes ``object`` (e.g. ``"type": "string"``) is valid JSON Schema, but no object can satisfy it, so it merely forbids the property. The generator doesn't support this spelling and rejects it with a **SchemaException** during the generation; use the dependency ``false`` to forbid a property explicitly.

.. code-block:: json

    {
        "type": "object",
        "title": "CreditCardOwner",
        "properties": {
            "credit_card": {
                "type": "integer"
            }
        },
        "dependencies": {
            "credit_card": {
                "properties": {
                    "billing_address": {
                        "type": "string"
                    },
                    "date_of_birth": {
                        "type": "string"
                    }
                },
                "required": [
                    "date_of_birth"
                ]
            }
        }
    }

The properties of the dependant schema will be transferred to the base model during the model generation process. If the property which defines the dependency isn't present they will not be required by the base model.

Generated interface:

.. code-block:: php

    // class CreditCardOwner
    // base properties
    public function setCreditCard(int $creditCard): static;
    public function getCreditCard(): ?int;

    // inherited properties
    // the inherited properties will not be type hinted as they may contain any value if credit_card isn't present
    // (see the conversion of transferred properties below).
    public function setBillingAddress($billingAddress): static;
    public function getBillingAddress();
    public function setDateOfBirth($dateOfBirth): static;
    public function getDateOfBirth();

.. hint::

    Basically this means your base object gets getters and setters for the additional properties transferred from the schema dependency but this getters and setters won't report any validation error. If the property which defines the dependency is present, an invalid value is reported by the dependency schema (once, as part of the *InvalidSchemaDependencyException*). If the property isn't present the dependency imposes no constraint, so an invalid value is accepted. If you require type checks and validations performed on the properties independent of the dependency define them in your main schema as not required properties and require them as a property dependency. A property which is declared by the main schema keeps the declaration of the main schema, independent of the order of the properties.

The schema of a dependency may reference the definition which owns the dependency. The following definition describes a node which holds a child node if the property ``a`` is provided; the child is validated by the same definition, so the dependency is evaluated on every level of the nesting:

.. code-block:: json

    {
        "$id": "example",
        "type": "object",
        "definitions": {
            "node": {
                "type": "object",
                "properties": {
                    "a": {
                        "type": "integer"
                    }
                },
                "dependencies": {
                    "a": {
                        "properties": {
                            "child": {
                                "$ref": "#/definitions/node"
                            }
                        }
                    }
                }
            }
        },
        "properties": {
            "tree": {
                "$ref": "#/definitions/node"
            }
        }
    }

A property of a dependency schema which references a definition doesn't change the definition for the other properties referencing it: the property which is transferred to the base model is a copy of the referenced property.

Possible exceptions:

.. code-block:: none

    Invalid schema which is dependant on 'credit_card':
      - Missing required value for 'date_of_birth'

The thrown exception will be a *PHPModelGenerator\\Exception\\Dependency\\InvalidSchemaDependencyException* which provides the following methods to get further error details:

.. code-block:: php

    // Returns the exception which covers all validation errors of the dependant schema
    public function getDependencyException(): Throwable
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

Multiple violations against the schema dependency may be included.

The value of a transferred property is converted like the value of a property your main schema declares (nested objects, filters, array items, compositions) whenever the complete schema of the property inside the dependency schema holds, also if the property which defines the dependency isn't present. A value which violates the schema of the property stays as provided, it is never converted partially (e.g. an array with an invalid item keeps all items as provided). The serialization of the base object serializes a converted value like the property of the dependency schema (e.g. a ``dateTime`` filter serializes the ``DateTime`` object back into a string). Consequently the getters of the transferred properties are not type hinted, as the value may be converted or not:

.. code-block:: json

    {
        "type": "object",
        "title": "CreditCardOwner",
        "properties": {
            "credit_card": {
                "type": "integer"
            }
        },
        "dependencies": {
            "credit_card": {
                "properties": {
                    "owner": {
                        "type": "object",
                        "properties": {
                            "name": {
                                "type": "string",
                                "minLength": 3
                            }
                        }
                    }
                }
            }
        }
    }

.. code-block:: php

    $owner = new CreditCardOwner(['owner' => ['name' => 'Hannes']]);
    // the schema of the property holds: the value is an object, also without credit_card
    $owner->getOwner()->getName();

    $owner = new CreditCardOwner(['owner' => ['name' => 'ab']]);
    // the schema of the property doesn't hold: without credit_card the value stays as provided
    $owner->getOwner(); // ['name' => 'ab']

    // with credit_card the dependency schema rejects the value
    new CreditCardOwner(['credit_card' => 12345, 'owner' => ['name' => 'ab']]);

The value is converted by a class which contains only the properties of the dependency schema. The class is generated next to the base class and named ``{BaseClass}_{property}_DependencyProperties``; if the dependency schema declares nothing besides its properties (as in the example above), the class generated for the dependency schema is used instead. The conversion uses the declaration of the property which is unambiguous: a property declared by the ``properties`` of the dependency schema (also of a referenced schema), by a single ``allOf`` branch or by a dependency of the dependency schema itself (converted like a dependency of the base schema) is converted. A property declared several times or inside ``anyOf``, ``oneOf`` or ``if``/``then``/``else`` branches of the dependency schema (also nested in an ``allOf`` branch) stays as provided, as the applying declaration depends on the whole object.

If several dependency schemas declare the same property, the dependencies whose defining property is present decide about the conversion:

- no defining property is present: no declaration is unambiguous, the value stays as provided
- one defining property is present: the declaration of its dependency converts the value
- several defining properties are present whose dependencies declare the property identically: the common declaration converts the value. References are compared by the schema they point to, so declarations written alike in different files (e.g. ``{"$ref": "#/definitions/item"}``) are different declarations if their definitions differ
- several defining properties are present whose dependencies declare different objects: the value is converted into an object of a merged class which contains the properties of all declared objects (like the objects of the branches of an ``allOf`` composition). The merged class is used only while at least two of the objects apply, and it doesn't validate its properties: a property is typed (and required) only if at most one of the objects doesn't declare (require) it. With three dependencies the property declared by a single object holds any value (``mixed``), as two other objects may apply without validating it. The ``default`` of a property of an object applies only while the dependency of the object applies
- several defining properties are present whose dependencies declare the property differently but not all as an object: the value stays as provided

A defining property added by a setter or by ``populate`` converts the values of the properties which depend on it again.

Boolean dependencies
^^^^^^^^^^^^^^^^^^^^

The value of a dependency can be the boolean literal ``true`` or ``false``. A ``true`` dependency imposes nothing. A ``false`` dependency can't be fulfilled by any object which contains the property, so the property is forbidden: an object which contains the key (also with a ``null`` value) is rejected with a *PHPModelGenerator\\Exception\\Generic\\DeniedPropertyException*. A property which is also listed as ``required`` can never be provided validly and is rejected with a **SchemaException** during the generation.

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "legacy_id": {
                "type": "string"
            }
        },
        "dependencies": {
            "legacy_id": false
        }
    }

Pattern Properties
------------------

Using the keyword `patternProperties` further restrictions for properties matching a pattern can be defined.

.. hint::

    If you define constraints via `patternProperties` you may want to use the `PatternPropertiesAccessorPostProcessor <../generator/builtin/patternPropertiesAccessorPostProcessor.html>`__ to access your pattern properties.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "properties": {
            "example": {
                "type": "integer"
            }
        },
        "patternProperties": {
            "^a": {
                "type": "string"
            }
        }
    }

Possible exceptions:

If invalid pattern properties are provided a detailed exception will be thrown containing all violations:

.. code-block:: none

    Provided JSON for 'Example' contains invalid pattern properties
      - invalid property 'a0' matching pattern '\^a'
        * Invalid type for 'pattern property': requires 'string', got 'integer'

The thrown exception will be a *PHPModelGenerator\\Exception\\Object\\InvalidPatternPropertiesException* which provides the following methods to get further error details:

.. code-block:: php

    // returns a two-dimensional array which contains all validation exceptions grouped by property names
    public function getNestedExceptions(): array
    // get the pattern which lead to the error
    public function getPattern(): string
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

.. note::

    When a declared property's name matches a ``patternProperties`` pattern, both the
    ``properties`` schema and the ``patternProperties`` schema apply simultaneously (allOf
    semantics). The generator enforces this at generation time by intersecting the two type
    constraints:

    - If the types are **compatible** (e.g. the declared type is ``number`` and the pattern
      requires ``integer``), the property type is narrowed to the intersection (``int``).
    - If the types are **contradictory** (e.g. declared ``string``, pattern requires
      ``integer``), a ``SchemaException`` is thrown at generation time because no value can
      satisfy both constraints.

    This also applies to properties transferred from composition branches (``anyOf``,
    ``oneOf``, ``allOf``, ``if``/``then``/``else``).

A pattern schema can also be the boolean literal ``true`` or ``false``.

``true`` — properties matching the pattern are accepted without restriction (useful when combining
with ``additionalProperties: false`` to be explicit about intent).

``false`` — properties matching the pattern are forbidden. Providing any such property throws a
``DeniedPropertyException``.

.. code-block:: json

    {
      "type": "object",
      "patternProperties": {
        "^internal_.*": false
      }
    }
