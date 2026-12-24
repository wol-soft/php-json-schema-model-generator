Merged Property
===============

If multiple subschemas are combined with `anyOf` and the subschemas contain multiple nested objects all properties of the nested objects will be merged together in a single object representing all composition elements.

If the composition is used on object level no merged property will be generated as the object itself works as a merged property holding all properties of the nested objects from the composition subschemas. A merged class is generated on object level only for a property which several branches of an `anyOf` or `allOf` declare with different objects (see `Properties declared with different objects <crossTypedComposition.html#properties-declared-with-different-objects>`__).

.. note::

    `anyOf` produces a merged property. The other two reach a single class by a different route, or not at all:

    - `allOf` of object branches guarantees that every valid value is an object, so the property is routed through the ordinary object path and typed with a regular nested class instead — see `Composition-implied objects <impliedObjects.html>`__ and the comparison below. Only an `allOf` whose branches merely describe objects (no `type`, see `object-describing <impliedObjects.html#object-describing-bare-validation-keywords-no-type>`__) doesn't guarantee an object and produces a merged property as well.
    - `oneOf` matches exactly one branch, so the value keeps that branch's own class; the property stays `mixed` and its annotation lists the branch classes as a union.

For example we combine two objects with `anyOf` for an object property:

.. code-block:: json

    {
        "title": "Company",
        "type": "object",
        "properties": {
            "ceo": {
                "anyOf": [
                    {
                        "type": "object",
                        "properties": {
                            "name": {
                                "type": "string"
                            }
                        }
                    },
                    {
                        "type": "object",
                        "properties": {
                            "age": {
                                "type": "integer"
                            }
                        }
                    }
                ]
            }
        }
    }

This schema will generate four classes. The main class will be `Company`, two classes to validate the subschemas combined with the `anyOf` independent and one merged class containing all properties of the CEO (name and age in this example).
As the subschemas don't contain IDs they will be named with a hash of their content (compare the `naming of classes <../complexTypes/object.html#naming>`__):

* Company.php
* Company_Ceo91970cbb844ec1beb624eaa26295bd8d.php
* Company_Ceoc51f76a84e24113bdb256d8bab180156.php
* Company_Merged_Ceo.php

The classes Company_Ceo91970cbb844ec1beb624eaa26295bd8d and Company_Ceoc51f76a84e24113bdb256d8bab180156 are only used for internal validation and can't be accessed via the generated interface of Company.

A merged class is named after its property or its definition. If two merged classes of different schemas get the same name (e.g. a property ``x`` and a definition ``x``), the second one gets a hash of its schema appended to the name. Identical schemas (e.g. a property which is declared on the root and once more in a composition branch) share one merged class.

Generated interface:

.. code-block:: php

    # class Company
    public function setCeo(mixed $ceo): static;

    /** @return Company_Merged_Ceo|null */
    public function getCeo(): mixed;

    # class Company_Merged_Ceo
    public function getName(): mixed
    public function setName(mixed $name): static
    public function getAge(): mixed
    public function setAge(mixed $age): static

The merged class doesn't validate its properties, the branches did. A property which only some of the object branches of the `anyOf` declare holds any value: the value ``{"name": 5, "age": 30}`` matches the second branch only, the merged class keeps the name ``5`` as provided. So the accessors of such a property are ``mixed``, like the accessors of a property which only some branches of a composition on object level declare. A branch which doesn't allow additional properties (``"additionalProperties": false``) can't provide a value for a property it doesn't declare, it keeps the property typed, unless one of its ``patternProperties`` matches the name of the property. Each branch of an `allOf` applies to the value, so there every property is typed.

A property which every branch declares is typed with the types of all declarations, as its value comes from a branch which applies: ``string | int`` for a string and an integer, the union of both classes for different objects, ``mixed`` if one of the declarations has no type. A value of a declaration which isn't an object (an array, an untyped value) is kept as provided, also if another branch declares the property as an object. While several branches declaring different objects apply, the property holds the object of the last of them; the values which only the other objects declare are available from its raw input (``meta()->rawInput()``).

A value which a `filter <../nonStandardExtensions/filter.html>`__ of a branch transformed (e.g. a ``DateTime`` of the ``dateTime`` filter) is serialized by the serializer of the filter. If every branch which applies declares the property with the same filters, the merged class filters the property like a regular class: ``setSince('2020-01-01')`` transforms the date. Otherwise the property holds the value of a branch without the filter as provided, and so does its setter. The items of an array which the filters of the branches transformed are serialized as well: each item by the filter whose output type it has. The merged class doesn't filter the items itself, an item provided to the setter is kept as provided.

A property of the merged class is required, so its getter isn't nullable, only if every object branch of the `anyOf` requires it: a value matching a single branch doesn't provide the properties which are required by the other branches only. If both branches of the example declare and require ``name``, ``getName()`` returns ``string``; if both declare it but only the first one requires it, ``getName()`` returns ``?string``. Each branch of an `allOf` applies to the value, so there a property is required as soon as one branch requires it.

A ``default`` declared by a branch is applied only if the branch succeeds for the value. If the second branch of the example declares ``"age": {"type": "integer", "default": 18}``, ``getAge()`` returns ``18`` for a CEO matching the second branch, but ``null`` for a CEO matching only the first branch (for example because the second branch forbids additional properties). As the default doesn't apply to every value, ``getAge()`` keeps returning ``?int``. Each branch of an `allOf` applies to the value, so the defaults of every branch are applied.

The accessors stay ``mixed`` — an `anyOf` does not guarantee that a matching value is an object — so the merged class is named in the annotation instead of the signature. Branches which carry object keywords without ``"type": "object"`` (``{"required": ["name"]}``) accept every value which isn't an object as well, the annotation names them with ``mixed``: ``@return Company_Merged_Ceo|mixed``. Combine the same two objects with `allOf` and no merged class is created at all: the composition does guarantee an object, so it is routed through the object path and the property is typed with a single regular nested class:

* Company.php
* Company_Ceo.php
* Company_Ceo91970cbb844ec1beb624eaa26295bd8d.php
* Company_Ceoc51f76a84e24113bdb256d8bab180156.php

.. code-block:: php

    # class Company
    public function setCeo(Company_Ceo $ceo): static;
    public function getCeo(): ?Company_Ceo;

If your composition is defined on object level the object will gain access to all properties of the combined schemas:

.. code-block:: json

    {
        "title": "CEO",
        "type": "object",
        "allOf": [
            {
                "type": "object",
                "properties": {
                    "name": {
                        "type": "string"
                    }
                }
            },
            {
                "type": "object",
                "properties": {
                    "age": {
                        "type": "integer"
                    }
                }
            }
        ]
    }

This schema will generate three classes as no merged property is created. The main class will be `CEO` and two classes will be generated to validate the subschemas combined with the `allOf` independent:

* CEO.php
* CEO_Branch91970cbb844ec1beb624eaa26295bd8d.php
* CEO_Branchc51f76a84e24113bdb256d8bab180156.php

.. code-block:: php

    # class CEO
    public function getName(): ?string
    public function setName(string $name): static
    public function getAge(): ?int
    public function setAge(int $age): static

Branch-constraint isolation
---------------------------

When the same property name appears in multiple composition branches with different constraints
(e.g. one ``oneOf`` branch requires an ``enum`` value while another allows a free-form string),
the outer merged class does **not** inherit branch-specific constraints from any individual
branch. Validation constraints such as ``enum``, ``minLength``, or ``pattern`` remain scoped to
their respective branch and are enforced only when that branch is being validated.

This means that the ``EnumPostProcessor`` and similar post-processors will correctly operate on
the branch-level property — not on the outer merged property — so the generated merged class
setter accepts the full union of allowed values from all branches rather than being narrowed to
the constraints of a single branch.

Attributes for shared properties
---------------------------------

When ``JSON_POINTER`` or ``JSON_SCHEMA`` attributes are enabled (see
`Attributes <../gettingStarted.html#attributes>`__), properties that appear in more than one
composition branch receive synthesised attributes:

- **JSON_POINTER**: one ``#[JsonPointer]`` attribute is emitted per branch that defines the
  property. When the property is also declared in the root ``properties`` block, the root
  pointer is prepended. A property defined by the branches of several compositions (e.g. an
  ``allOf`` and a ``oneOf``) receives the pointers of all of them. A branch which defines the
  property by a ``$ref`` contributes the pointer of the reference, not the pointer of the
  referenced definition. Identical branches share one generated class, each of them still
  contributes the pointer into the branch itself.

- **JSON_SCHEMA**: a single ``#[JsonSchema]`` attribute is emitted whose value is a synthesised
  JSON object containing the composition keyword (``allOf``, ``anyOf``, ``oneOf``, or
  ``if``/``then``/``else`` sub-objects) with only those branch sub-schemas that involve this
  property. Root-level constraints are merged into the top-level object when the property is
  also root-registered.
