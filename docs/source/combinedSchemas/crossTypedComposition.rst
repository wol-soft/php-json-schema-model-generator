Cross-typed compositions
========================

When the same property name appears in multiple composition branches with **different types**, the
generator must decide what PHP type hint to emit for that property. The behaviour depends on the
composition keyword used.

anyOf / oneOf: union type widening
-----------------------------------

For ``anyOf`` and ``oneOf``, exactly one branch (or at least one branch for ``anyOf``) applies at
runtime. Because the matching branch is not known at generation time, the generator widens the
property type to the union of all branch types.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "anyOf": [
            {
                "type": "object",
                "properties": {
                    "age": {
                        "type": "integer"
                    }
                }
            },
            {
                "type": "object",
                "properties": {
                    "age": {
                        "type": "string"
                    }
                }
            }
        ]
    }

Generated interface:

.. code-block:: php

    public function setAge(int | string | null $age): static;
    public function getAge(): int | string | null;

The ``age`` property appears in both branches with different types, so the generator produces an
``int | string`` union. It is nullable because the property is optional in each branch — an input
object might satisfy the ``anyOf`` constraint via a branch that carries a different property
entirely, leaving ``age`` absent.

The annotations of the accessors name every type of the union as well (``@return int|string|null``), in the
order of the branches. If a branch declares the property as an array, also within a type list
(``{"type": ["array", "string"]}``), the annotation names its items instead of the plain array: a branch declaring
``{"type": "array", "items": {"type": "integer"}}`` followed by a branch declaring a string results in
``@return int[]|string``, the reverse order in ``@return string|int[]``.

The annotations name the types of the property only:

* A branch type the declared type excludes is left out, see `Declared type and branch types`_ below.
* The branch of a ``not`` describes the values the property rejects, so it doesn't annotate the property:
  ``{"not": {"type": "string"}}`` is annotated ``mixed``, not ``string``.
* A ``true`` branch accepts every type of the property, so the annotation names all of them: ``mixed`` for a
  property without a type (``{"anyOf": [true, {"type": "string"}]}`` is annotated ``string|mixed``).
* A branch without a ``type`` which carries object keywords only (``{"required": ["name"]}``) accepts every value
  which isn't an object as well: next to the `merged class <mergedProperty.html>`__ the annotation names ``mixed``.

Nullability and required promotion
------------------------------------

A property that is present in some branches but not others is always nullable in the generated
class. The matching branch at runtime may not define the property at all, so the getter must be
able to return ``null``.

When the composition structure **guarantees** that a property will always be present, the generator
promotes the property to non-nullable — regardless of whether ``implicitNull`` is enabled. The
promotion rules depend on the keyword:

* **allOf** — property is promoted when it appears in ``required`` in **any** branch (because all
  branches must hold simultaneously, so any branch's ``required`` constraint applies globally).
* **anyOf** / **oneOf** — property is promoted only when it appears in ``required`` in **every**
  branch (because only one branch applies at runtime; the property is present only if all branches
  guarantee it).
* **if / then / else** — property is promoted only when it appears in ``required`` in **both**
  ``then`` and ``else``. If only a ``then`` block exists (no ``else``), the property is never
  promoted because the ``else`` path may apply at runtime and the property would be absent.
* **not** — a property is never promoted. A ``required`` inside a ``not`` branch forbids objects
  which satisfy the whole branch (e.g. ``"not": {"required": ["name"]}`` rejects every object which
  provides ``name``), so a valid object may lack the property and the getter stays nullable.

For example, with a two-branch ``oneOf`` where ``age`` is required in both branches:

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "oneOf": [
            {
                "type": "object",
                "required": ["age"],
                "properties": {
                    "age": {
                        "type": "integer"
                    }
                }
            },
            {
                "type": "object",
                "required": ["age"],
                "properties": {
                    "age": {
                        "type": "string"
                    }
                }
            }
        ]
    }

Generated interface:

.. code-block:: php

    public function setAge(int | string $age): static;
    public function getAge(): int | string;

Because ``age`` is required in every branch, the generator removes the ``null`` from the union — a
valid input always provides ``age``. If ``age`` were optional in even one branch, the getter would
be ``int | string | null``.

.. note::

    Promotion only affects the PHP type hint (nullability). It does **not** set ``isRequired()``
    to ``true`` on the property. The schema-level ``required`` constraint is still enforced by the
    composition validator, not by a separate required-value check. This means omitting a promoted
    property still raises a composition exception, not a ``RequiredValueException``.

Properties not declared by every branch
----------------------------------------

When a branch doesn't declare a property and doesn't declare ``additionalProperties: false``, the
generator cannot safely assign a typed slot to that property — while only that branch applies, an
arbitrary input value is valid for the property. The type hint is widened to ``mixed`` in this case,
also if several other branches declare the property:

.. code-block:: json

    {
        "type": "object",
        "oneOf": [
            {
                "properties": {
                    "kind": {
                        "const": "person"
                    },
                    "owner": {
                        "type": "string"
                    }
                }
            },
            {
                "properties": {
                    "kind": {
                        "const": "company"
                    },
                    "owner": {
                        "type": "string"
                    }
                }
            },
            {
                "properties": {
                    "kind": {
                        "const": "other"
                    }
                }
            }
        ]
    }

The input ``{"kind": "other", "owner": 5}`` matches the third branch, so ``getOwner()`` returns
``mixed`` and provides the ``5``.

If every branch which doesn't declare the property declares ``additionalProperties: false``, the
generator knows no conflicting value can arrive and preserves the branch type (as nullable). A
``patternProperties`` entry of such a branch which matches the name of the property accepts a value
of its own type, so the property is widened to ``mixed`` again.

An ``if``/``then``/``else`` which defines only one of ``then`` and ``else`` behaves as if the missing
branch was another branch without any constraint: a property which is only defined in the present branch is
widened to ``mixed``, as a value of any type is valid while that branch is inactive.

if / then / else: conditional union widening
---------------------------------------------

The ``if``/``then``/``else`` construct is semantically equivalent to a two-branch ``oneOf``:
exactly one of ``then`` or ``else`` applies at runtime. The same union-widening rules therefore
apply when ``then`` and ``else`` define the same property with different types.

See `If <if.html>`__ for examples and further details.

Declared type and branch types
------------------------------

A property which declares a ``type`` and carries a composition validates its own type independently
of the branches. The branch types are therefore checked against the declared type:

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "property": {
                "type": "string",
                "allOf": [
                    {
                        "type": "integer"
                    }
                ]
            }
        }
    }

No value can satisfy both the type of the property and the branch, so the generation fails with a
``SchemaException``:

.. code-block:: text

    Property 'property' is declared with type 'string' which conflicts with the type 'integer' of allOf branch #1 (file ...): allOf requires all constraints to hold simultaneously, making this schema unsatisfiable

The check follows these rules:

* ``allOf``: every branch type which does not overlap the declared type is rejected.
* ``anyOf`` / ``oneOf``: a branch type which does not overlap the declared type is reported with a
  generation-time warning (the branch can never match, but another branch still may). When no branch
  overlaps the declared type the schema is rejected with a ``SchemaException``. The type of the property
  is narrowed to the overlap of the declared type and the branch types instead of being replaced by the
  branch types. The annotations of the accessors name the narrowed type as well:
  ``{"type": "string", "anyOf": [{"type": "string"}, {"type": "integer"}]}`` is annotated ``string``.
* ``then`` / ``else``: a branch type which does not overlap the declared type is reported with a warning,
  also when the other branch is absent (the values selecting the other branch are still valid). When both
  branches conflict the schema is rejected with a ``SchemaException``. This also applies to the ``then`` and
  ``else`` schemas at the schema root, which are checked against ``object``. The ``if`` condition itself is not
  checked.
* A composition below a branch of an ``anyOf``, ``oneOf``, ``not``, ``if``, ``then`` or ``else`` only
  makes that branch dead (or the ``not`` always hold), the schema stays satisfiable: its conflicts with the
  declared type are reported with a warning instead of a ``SchemaException``. For example
  ``{"type": "string", "not": {"allOf": [{"type": "integer"}]}}`` accepts every string. This also applies to a
  property of an object, or to the items of an array, inside such a branch: the branch only rejects the objects
  providing the property, the other branches still accept the value. An ``allOf`` inside an ``allOf`` branch is
  rejected like the outer one. The warning names the pointer of the dead branch:

  .. code-block:: text

      allOf branch #1 at '/properties/property/anyOf/0/properties/kind/allOf/0' for property 'kind' in file ... declares the type 'integer' which does not overlap the declared type 'string' and can never be satisfied

  An ``anyOf`` or ``oneOf`` whose branches are dead partly through their types and partly through their values
  (an ``enum`` or ``const`` the property rejects) is rejected as well, see
  `Values checked at generation time <../complexTypes/enum.html#values-checked-at-generation-time>`__.
* ``allOf`` branches which contradict each other (``{"allOf": [{"type": "string"}, {"type": "integer"}]}``) fail
  the generation in every position, also below a branch of an ``anyOf``, ``oneOf``, ``not``, ``if``, ``then`` or
  ``else``. Unlike a branch whose type doesn't overlap the declared type, which may be a deliberately tolerant
  variant, branches contradicting each other are always an authoring error.
* ``integer`` is a subtype of ``number``: ``{"type": "number", "allOf": [{"type": "integer"}]}`` is valid
  and generates an ``int`` property, which stores ``5`` for the input ``5.0``. ``minimum``, ``maximum``,
  ``exclusiveMinimum``, ``exclusiveMaximum`` and ``multipleOf`` judge a number by its value, so they keep
  validating the ``int`` value. The same
  applies to a ``number`` within a multi-type declaration such as ``["number", "null"]``, and to a ``number``
  property narrowed by an ``integer`` declaration of the same property (an ``allOf`` branch of the object, the
  sibling of a ``$ref`` or a matching ``patternProperties`` entry).
* ``anyOf`` / ``oneOf`` narrow every branch to the declared type on its own. A ``number`` property with an
  ``integer`` and a ``number`` branch generates an ``int | float`` property, which stores a number as provided
  (``5`` as ``5``, ``5.0`` as ``5.0``), whichever branch matches and in whichever order the branches are written.
  No branch casts the number: the branches judge it by its value, an ``integer`` branch accepts ``5.0``, and the
  range keywords of every branch apply to an ``int`` and a ``float`` alike. An integer ``default`` stays an ``int``
  as well. ``{"type": "number", "oneOf": [{"type": "integer"}, {"type": "number"}]}`` therefore rejects ``5`` and
  ``5.0`` (both match both branches) and accepts ``5.5``.
* The same applies to a ``number`` property whose ``if``, ``then``, ``else`` or ``not`` schema declares
  ``"type": "integer"``: the property is typed ``int | float`` and holds a number as provided.
  ``{"type": "number", "if": {"minimum": 0}, "then": {"type": "integer"}}`` accepts ``5`` (stored as an ``int``),
  ``5.0`` (stored as a ``float``) and ``-1.5``, and rejects ``5.5``. A schema which only inherits ``number`` keeps
  the ``float`` property. A ``not`` whose schema accepts every ``int``
  (``{"type": "number", "not": {"type": "integer"}}``) rejects every integer, ``5`` as well as ``5.0``, so its
  getter returns a ``float`` only, while its setter still accepts an ``int`` (which the ``not`` rejects).
* ``null`` is a type like any other: a declared ``string`` and a ``null`` branch do not overlap. With
  `implicit null <../gettingStarted.html#implicit-null>`__ enabled an optional property additionally accepts
  ``null``, so a ``null`` branch overlaps its declared type. A required property is not widened, and a branch
  allowing ``null`` doesn't make its type hint nullable: ``{"type": "string", "anyOf": [{"type": "string"},
  {"type": "null"}]}`` on a required property generates a ``string`` getter, annotated ``string``.
* A composition which leaves ``null`` as the only valid value types the property ``null``, like a
  `null <../types/null.html>`__ property: ``{"type": ["string", "null"], "allOf": [{"type": "null"}]}``, an
  ``anyOf`` / ``oneOf`` whose only branch overlapping the declared type is ``null``, an untyped property with an
  ``allOf`` / ``anyOf`` of ``{"type": "null"}`` only, and ``allOf`` branches allowing ``null`` without a common
  non-null type (``["string", "null"]`` and ``["integer", "null"]``) generate ``null`` getters and setters. With
  implicit null this also holds for an optional ``{"type": "string", "allOf": [{"type": "null"}]}``.
* A branch without a ``type`` keyword, and the boolean ``true`` branch, constrain no type and never
  conflict.
* A ``$ref`` branch is checked with the ``type`` of the referenced definition. A branch which declares no
  ``type`` usually inherits the declared type, but not a ``$ref`` branch whose definition declares a type
  which does not overlap it: such a branch is reported like an inline branch with that type. A reference to
  a reference is followed to the definition at its end, as long as the chain stays within one file; every
  reference of the chain is resolved against the ``$id`` in effect where it is written. This also applies to
  the ``not``, ``if``, ``then`` and ``else`` schemas.
* A filter does not change the check. A branch ``type`` is validated against the raw input, so a
  ``{"type": "integer"}`` branch conflicts with a declared ``"type": "string"`` even if a filter
  transforms the string into another type.
* A definition is checked on its own, wherever it is referenced. A definition whose declared type conflicts
  with its own ``allOf`` branch, like ``{"type": "string", "allOf": [{"type": "integer"}]}``, is rejected even
  if it is only referenced inside an ``anyOf`` / ``oneOf`` / ``not`` / ``if`` branch, where it would merely make
  that branch dead. A definition contradicting itself is almost always an authoring error, and the same holds
  for an ``allOf`` whose branches contradict each other.

Properties declared with different objects
-------------------------------------------

Several branches of a composition of the schema may declare the same property with different objects. The property
behaves like a composition on the property itself:

* **oneOf** and **if / then / else** — exactly one branch applies, so the property holds the object this branch
  produced: an instance of the class of the branch. A branch which declares a scalar for the property leaves the
  scalar as it is, a branch which doesn't declare the property leaves the value as provided. An object which only the
  ``if`` schema declares is not instantiated, the condition only selects the branch which applies.
* **anyOf** and **allOf** — more than one branch may apply, so the property holds an instance of a
  `merged class <mergedProperty.html>`__ which provides the properties of all the objects. It is filled with the
  values of every successful branch which declares the property, including the defaults of its object: the default of
  an object of a failed branch doesn't apply. If only a branch which doesn't declare the property
  succeeds, the value stays as provided. A property of the objects which only some ``anyOf`` branches declare keeps
  its value as provided as well while only the other branches apply, so its accessors are ``mixed``.

Branches which declare identical objects share a single class, no merged class is needed then.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "oneOf": [
            {
                "properties": {
                    "kind": {
                        "const": "person"
                    },
                    "owner": {
                        "title": "Person",
                        "type": "object",
                        "properties": {
                            "name": {
                                "type": "string"
                            }
                        },
                        "required": ["name"]
                    }
                },
                "required": ["kind"]
            },
            {
                "properties": {
                    "kind": {
                        "const": "company"
                    },
                    "owner": {
                        "title": "Company",
                        "type": "object",
                        "properties": {
                            "id": {
                                "type": "integer"
                            }
                        },
                        "required": ["id"]
                    }
                },
                "required": ["kind"]
            }
        ]
    }

Generated interface:

.. code-block:: php

    public function getOwner(): Example_Person | Example_Company | null;

The input ``{"kind": "company", "owner": {"id": 5}}`` provides an ``Example_Company`` with the ``id`` 5. Combining the
same branches with ``anyOf`` instead generates the merged class ``Example_Merged_Owner``:

.. code-block:: php

    public function getOwner(): ?Example_Merged_Owner;

    # class Example_Merged_Owner
    public function getName(): mixed;
    public function getId(): mixed;

The same holds for the items of an array property which several branches declare with different objects:

* **oneOf** and **if / then / else** — the items are instances of the item class of the branch which applies.
* **anyOf** and **allOf** — each item is an instance of a merged item class (``Example_Merged_OwnersItem`` for the
  property ``owners``) which provides the properties of all the item objects. An item is filled with the values the
  item objects of the successful branches produced. A branch applies to the whole array: a branch which fails for the
  array contributes nothing, also not to the items which satisfy its item schema, and a ``default`` of its item
  schema doesn't apply.

The annotation of the getter lists the items of every declaring branch, for example
``@return Example_Person[]|Example_Company[]|null`` for a ``oneOf``, or the merged item class
(``@return Example_Merged_OwnersItem[]|null``) for an ``anyOf``. If a branch which doesn't declare the property
applies, the property is ``mixed``.

Some branches of an ``anyOf`` or ``allOf`` may declare the property with different objects and others as an array
of different item objects. An object is then an instance of the merged class, the items of an array are instances of
the merged item class (``@return Example_Merged_OwnerItem[]|Example_Merged_Owner|null`` for the property ``owner``).

Branch validation of properties
-------------------------------

A property declared by a branch of a composition of the schema is validated by the branch only. The validators of the
branch which convert the value — the items of an array, a tuple, a filter, a composition, condition or ``not`` on the
property — run while the branch is evaluated, the schema takes over the value the branch produced. The same holds
for the constraints of an array like ``uniqueItems`` and ``contains``. Therefore:

* a value which another branch accepts isn't rejected by the declaration of a branch which doesn't apply (for
  example the items of an array which one ``oneOf`` branch declares as strings and another one as integers),
* a value is never converted by the declaration of a branch which doesn't apply,
* a violation inside an ``allOf`` branch is reported once, by the composition.

Root-level property precedence
--------------------------------

When a property is defined in the root ``properties`` section **and** in a composition branch, the
root definition takes precedence. Composition branches may add further constraints but will not
widen the property type.

.. note::

    The same intersection behaviour also applies to properties defined via
    ``patternProperties`` when their names match declared properties. See
    `Pattern properties <../complexTypes/object.html#pattern-properties>`__ for details.