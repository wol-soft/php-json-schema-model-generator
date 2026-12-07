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
generator knows no conflicting value can arrive and preserves the branch type (as nullable).

An ``if``/``then``/``else`` which defines only one of ``then`` and ``else`` behaves as if the missing
branch was another branch without any constraint: a property which is only defined in the present branch is
widened to ``mixed``, as a value of any type is valid while that branch is inactive.

if / then / else: conditional union widening
---------------------------------------------

The ``if``/``then``/``else`` construct is semantically equivalent to a two-branch ``oneOf``:
exactly one of ``then`` or ``else`` applies at runtime. The same union-widening rules therefore
apply when ``then`` and ``else`` define the same property with different types.

See `If <if.html>`__ for examples and further details.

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
  values of every successful branch which declares the property. If only a branch which doesn't declare the property
  succeeds, the value stays as provided.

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
    public function getName(): ?string;
    public function getId(): ?int;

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