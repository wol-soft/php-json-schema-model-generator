References
==========

References can be used to re-use parts/objects of JSON-Schema definitions.

Supported reference types
-------------------------

* internal (in a single file) self-reference to the enclosing scope, for recursive schemas (example: `"$ref": ""`, equivalent to `"$ref": "#"`)
* internal (in a single file) reference by id (example: `"$ref": "#IdOfMyObject"`)
* internal (in a single file) reference by path using ``definitions`` (Draft 7, example: `"$ref": "#/definitions/myObject"`)
* internal (in a single file) reference by path using ``$defs`` (Draft 2019-09, example: `"$ref": "#/$defs/myObject"`)
* relative reference based on the location on the file system to a complete file (example: `"$ref": "./../modules/myObject.json"`)
* relative reference based on the location on the file system to an object by id (example: `"$ref": "./../modules/myObject.json#IdOfMyObject"`)
* relative reference based on the location on the file system to an object by path (example: `"$ref": "./../modules/myObject.json#/definitions/myObject"` or `"$ref": "./../modules/myObject.json#/$defs/myObject"`)
* absolute reference based on the location on the file system to a complete file (example: `"$ref": "/modules/myObject.json"`)
* absolute reference based on the location on the file system to an object by id (example: `"$ref": "/modules/myObject.json#IdOfMyObject"`)
* absolute reference based on the location on the file system to an object by path (example: `"$ref": "/modules/myObject.json#/definitions/myObject"` or `"$ref": "/modules/myObject.json#/$defs/myObject"`)
* network reference to a complete file (example: `"$ref": "https://my.domain.com/schema/modules/myObject.json"`)
* network reference to an object by id (example: `"$ref": "https://my.domain.com/schema/modules/myObject.json#IdOfMyObject"`)
* network reference to an object by path (example: `"$ref": "https://my.domain.com/schema/modules/myObject.json#/definitions/myObject"` or `"$ref": "https://my.domain.com/schema/modules/myObject.json#/$defs/myObject"`)

If an `$id` is present in the schema, the `$ref` will be resolved relative to the `$id` (except the `$ref` already is an absolute reference, e.g. a full URL). The nearest `$id` enclosing the `$ref` is used, so two references written alike (e.g. `"$ref": "item.json"`) below two subschemas with different `$id` URLs point to two different files.
The behaviour of `$ref` resolving can be overwritten by implementing a custom **SchemaProviderInterface**, for example when you want to use network references behind an authorization.

.. note::

    For absolute local references, the default implementation traverses up the directory tree until it finds a matching file to find the project root

Object reference
----------------

An example for properties referring to a definition inside the same schema (Draft 7 using ``definitions``):

.. code-block:: json

    {
        "definitions": {
            "person": {
                "$id": "#person",
                "type": "object",
                "properties": {
                    "name": {
                        "type": "string"
                    }
                }
            }
        },
        "$id": "https://example.com/schemas/team",
        "type": "object",
        "properties": {
            "leader": {
                "$ref": "#person"
            },
            "members": {
                "type": "array",
                "items": {
                    "$ref": "#/definitions/person"
                }
            }
        }
    }

Draft 2019-09 introduced ``$defs`` as the standard replacement for ``definitions``. Both keywords are supported and behave identically:

.. code-block:: json

    {
        "$schema": "https://json-schema.org/draft/2019-09/schema",
        "$defs": {
            "person": {
                "$id": "#person",
                "type": "object",
                "properties": {
                    "name": {
                        "type": "string"
                    }
                }
            }
        },
        "$id": "https://example.com/schemas/team",
        "type": "object",
        "properties": {
            "leader": {
                "$ref": "#person"
            },
            "members": {
                "type": "array",
                "items": {
                    "$ref": "#/$defs/person"
                }
            }
        }
    }

Boolean schema reference
------------------------

A definition can be a boolean schema instead of an object (``"definitions": {"anything": true, "nothing": false}``). A reference to it behaves like the boolean literal at the position of the reference: ``true`` accepts every value, ``false`` accepts no value.

.. code-block:: json

    {
        "definitions": {
            "anything": true,
            "nothing": false
        },
        "type": "object",
        "properties": {
            "extension": {
                "$ref": "#/definitions/anything"
            },
            "removed": {
                "$ref": "#/definitions/nothing"
            }
        }
    }

The ``extension`` property accepts any value. Providing the ``removed`` property is rejected with a *PHPModelGenerator\\Exception\\Generic\\DeniedPropertyException*. As for the boolean literals, a branch which references ``true`` in a composition (``allOf``, ``anyOf``, ``oneOf``) matches any value and is reported with a warning during the generation.

.. note::

    Unlike the literal ``false`` of a ``properties`` entry, a property which references ``false`` is part of the generated class (the getter always returns ``null``). A ``null`` value of such a property is treated like a missing value when implicit null is enabled, as for every other optional property.

A reference on base level (the whole model) and the reference of a schema dependency have to lead to an object definition, a boolean schema is rejected with a **SchemaException**:

* A referenced schema on base level must provide an object definition [Citizen]

Keywords next to a reference to a boolean schema follow the rules of the reference to any other definition without a type, see `$ref with sibling keywords`_.

Self-reference (recursive schemas)
-----------------------------------

An empty ``$ref`` (``"$ref": ""``) references the enclosing document or ``$id`` scope itself,
without needing to name it. This is the standard idiom for recursive schemas, e.g. an object that
may contain further objects of its own type:

.. code-block:: json

    {
        "$id": "#person",
        "type": "object",
        "properties": {
            "name": {
                "type": "string"
            },
            "children": {
                "type": "array",
                "items": {
                    "$ref": ""
                }
            }
        }
    }

``""`` resolves against the *nearest enclosing* ``$id`` (or the document root if none is in
scope) — a ``$ref: ""`` written inside a ``$id``-scoped definition recurses into that definition,
not into the top-level document. It behaves identically to explicitly writing the enclosing
scope's own id (``"$ref": "#person"`` above), just without needing to name it.

Using an empty (or ``"#"``) ``$ref`` at a schema's own base level (see `Base Reference`_ below)
is rejected instead: it would ask the schema to be merged with itself, which has no fixed point
to compute.

Base Reference
--------------

The whole model may contain a reference. In this case all base validations (eg. number of allowed attributes) must be defined in the referenced schema.

.. code-block:: json

    {
        "definitions": {
            "person": {
                "$id": "#person",
                "type": "object",
                "properties": {
                    "name": {
                        "type": "string"
                    }
                }
            }
        },
        "$id": "#Citizen",
        "$ref": "#person"
    }

The same pattern works with ``$defs`` (Draft 2019-09):

.. code-block:: json

    {
        "$schema": "https://json-schema.org/draft/2019-09/schema",
        "$defs": {
            "person": {
                "$id": "#person",
                "type": "object",
                "properties": {
                    "name": {
                        "type": "string"
                    }
                }
            }
        },
        "$id": "#Citizen",
        "$ref": "#person"
    }

Generated interface:

.. code-block:: php

    // class Citizen
    public function setName(string $name): static;
    public function getName(): ?string;

If a base reference is used and the reference doesn't point to an object definition an Exception will be thrown during the model generation process:

* A referenced schema on base level must provide an object definition [Citizen]

A base reference must also not reference the schema's own root (``"$ref": ""`` or ``"$ref": "#"``
at base level) — an Exception will be thrown during the model generation process:

* A referenced schema on base level must not reference itself [Citizen]

$ref with sibling keywords
--------------------------

When additional keywords appear alongside ``$ref`` in the same schema object — such as
``properties``, ``required``, ``type``, ``minLength``, ``enum``, or others — their treatment
depends on the active JSON Schema draft.

**Draft 2019-09+ (siblings applied)**
    Sibling keywords take full effect alongside ``$ref``.  At the base/root level, sibling
    ``properties`` and ``required`` are merged with the referenced object's own properties —
    constraints from both sides apply (type intersection, required union).  At the property
    level, sibling constraints (``type``, ``minLength``, ``enum``, etc.) narrow the referenced
    type.

**Draft 7 (siblings silently ignored)**
    Sibling keywords are discarded.  Only the ``$ref`` is effective.  This matches the Draft 7
    specification, where ``$ref`` is exclusive over all co-located keywords.

    .. note::

        If your schemas rely on siblings alongside ``$ref`` and you switch from Draft 7 to
        Draft 2019-09 (or use ``AutoDetectionDraft`` with a ``$schema`` URI pointing to
        2019-09), those siblings will start taking effect.  Review schemas that combine
        ``$ref`` with extra keywords before upgrading.

**Example — base-level $ref + sibling properties (Draft 2019-09+)**

.. code-block:: json

    {
        "$schema": "https://json-schema.org/draft/2019-09/schema",
        "$defs": {
            "person": {
                "type": "object",
                "properties": {
                    "name": {
                        "type": "string"
                    },
                    "age": {
                        "type": "integer"
                    }
                },
                "required": ["name"]
            }
        },
        "$ref": "#/$defs/person",
        "properties": {
            "street": {
                "type": "string"
            }
        },
        "required": ["name", "street"]
    }

The generated class exposes ``name`` and ``age`` (from the ref) together with ``street``
(from the sibling ``properties``):

.. code-block:: php

    public function getName(): ?string;
    public function getAge(): ?int;
    public function getStreet(): ?string;

When a property is declared by **both** the ``$ref``'d object and the sibling ``properties``
block, the two declarations are merged with ``allOf`` semantics: types narrow to their
intersection (for example, ``number`` ∩ ``integer`` → ``int``), narrowing never drops the
``$ref``'d side's own constraints (e.g. ``minimum``) — they're re-applied against the narrowed
type — and conflicting default values cause a generation-time ``SchemaException``. This merge
behavior is uniform across every ``$ref``+sibling position: base level, a property-level
``$ref`` to an object, and a property-level ``$ref`` to a scalar all merge the same way.

**Example — property-level $ref + sibling constraint (Draft 2019-09+)**

A property schema with ``$ref`` pointing to a string definition and a sibling ``minLength``:

.. code-block:: json

    {
        "$schema": "https://json-schema.org/draft/2019-09/schema",
        "type": "object",
        "properties": {
            "code": {
                "$ref": "#/$defs/shortString",
                "minLength": 5
            }
        },
        "$defs": {
            "shortString": {
                "type": "string",
                "minLength": 1
            }
        }
    }

Both constraints are enforced: the effective minimum length is ``5`` (the sibling tightens
the ref's ``minLength: 1``).

A reference to a definition without a ``type`` (an empty definition, a definition which only carries annotations or
keywords like ``minLength``, or a boolean schema) adds no type. The siblings build the property like a schema without
the reference - a ``type`` or a list of types, ``minLength``, ``default``, ... - and the constraints of the definition
apply on top: ``{"$ref": "#/$defs/notEmpty", "type": "string", "maxLength": 10}`` with ``"notEmpty": {"minLength": 1}``
accepts strings of 1 to 10 characters only. A ``default`` of the definition is applied like a ``default`` of the
siblings.

.. note::

    Sibling ``properties`` and ``required`` next to a reference to a definition without a ``type`` are rejected with a
    **SchemaException** during the generation, as the reference doesn't resolve to an object. A sibling
    ``"type": "object"`` isn't enforced for a definition which generates no class (e.g. ``true``) yet: the property
    accepts values of every type. Declare the object in the definition itself or combine the reference with it in an
    ``allOf``.

Property and item evaluation propagation
----------------------------------------

A ``$ref`` is a positive applicator. When an enclosing schema uses
`unevaluatedProperties <../complexTypes/object.html#unevaluated-properties>`__ or
`unevaluatedItems <../complexTypes/array.html#unevaluated-items>`__ (Draft 2019-09 and later),
the resolved schema's evaluated set contributes to the enclosing schema's evaluated set —
exactly as an inline branch of the same shape would. This holds whether the reference sits at the
schema root, on a property, or inside a composition branch, and the names a reference adopted from
a further reference travel on with it. Self-referential ``$ref`` chains are handled without
infinite recursion: the generator terminates the walk when it revisits a schema it has already
processed.
