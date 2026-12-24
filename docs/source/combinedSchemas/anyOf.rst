Any Of
======

The `anyOf` keyword can be used to combine multiple subschemas. The provided value must be valid against at least one of the subschemas.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "properties": {
            "example": {
                "anyOf": [
                    {
                        "type": "number",
                        "multipleOf": 5
                    },
                    {
                        "type": "number",
                        "multipleOf": 3
                    }
                ]
            }
        }
    }

Valid values are eg. 3, 5, 6, 9, 10, 12, 15. Invalid values are eg. 1, 2, 4, 7, 8, 11 or any non numeric values.

Generated interface:

.. code-block:: php

    public function setExample(float $example): static;
    public function getExample(): ?float;


Possible exception (if a string is provided):

.. code-block:: none

    Invalid value for 'example' declined by composition constraint
      Requires to match at least one composition element
      - Composition element #1: Failed
        * Invalid type for 'example': requires 'float', got 'string'
      - Composition element #2: Failed
        * Invalid type for 'example': requires 'float', got 'string'

The thrown exception will be a *PHPModelGenerator\\Exception\\ComposedValue\\AnyOfException* which provides the following methods to get further error details:

.. code-block:: php

    // returns a two-dimensional array which contains all validation exceptions grouped by composition elements
    public function getCompositionErrorCollection(): array
    // get the amount of succeeded composition elements
    public function getSucceededCompositionElements(): int
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

.. note::

    ``anyOf`` branches can be the boolean literals ``true`` or ``false``.

    - ``true`` branch — always satisfies the branch; treated as an empty schema. The generator
      emits a generation-time warning that the branch carries no validation keyword and matches
      any value.
    - ``false`` branch — can never be satisfied; always-failing branches participate in the
      composition but never succeed. If all branches are ``false``, any provided value raises an
      ``AnyOfException`` at runtime, and the generator emits a warning at generation time.
      Absent optional properties are still allowed. A ``false`` branch counts as a branch which can never be
      satisfied: when every other branch can't be satisfied through its values or its type either, the schema is
      rejected with a ``SchemaException``. A ``false`` branch of a composition of the
      object itself never matches, the object is always present.

.. note::

    A branch which declares no ``type`` inherits the ``type`` of its schema (a schema root always has
    ``"type": "object"`` applied to it). An ``enum`` or ``const`` of the branch which lists no value of the
    inherited type (e.g. ``{"enum": [1, 2, 3]}`` inside an object schema) can never be satisfied. Another branch
    can still match, so the generation proceeds and the generator emits a warning for the dead branch. When every
    branch is dead - through its values or its type - no value can be valid and the schema is rejected with a
    ``SchemaException``.
    This is one case of the `values checked at generation time <../complexTypes/enum.html#values-checked-at-generation-time>`__.

.. hint::

    When combining multiple nested objects with an `anyOf` composition a `merged property <mergedProperty.html>`__ will be generated. On object level a property which several branches declare with different objects holds an instance of a merged class as well, an array whose items they declare with different objects holds instances of a merged item class, see `Properties declared with different objects <crossTypedComposition.html#properties-declared-with-different-objects>`__.

.. hint::

    An ``anyOf`` branch does not need to declare ``"type": "object"`` itself to be treated as an
    object — the generator also detects object-ness implied by a ``$ref`` chain or nested
    ``allOf``, and object-constraining keywords used without any ``type`` at all. See
    `Composition-implied objects <impliedObjects.html>`__ for the full explanation, including the
    asymmetry between ``anyOf`` and ``oneOf`` for bare-validator (object-describing) branches.

.. note::

    When a property is also defined in the root ``properties`` section, the root type definition
    is authoritative. ``anyOf`` branches may add further constraints but will not widen the
    property's type. When branches define the same property with different types, the generator
    widens the property to a union type. See
    `Cross-typed compositions <crossTypedComposition.html>`__ for the full explanation including
    nullability rules and the ``allOf`` contrast.

.. note::

    The ``type`` declared on the property itself is not replaced by the branch types: the type of the
    property is narrowed to the types of the ``anyOf`` branches which overlap the declared type. A
    branch whose type does not overlap the declared type can never match and is reported with a
    generation-time warning; if no branch overlaps, the schema is rejected with a ``SchemaException``.
    See `Declared type and branch types <crossTypedComposition.html#declared-type-and-branch-types>`__.

.. note::

    For object-level ``anyOf`` compositions, when a property appears in the ``required`` array of
    **every** branch, the generator promotes that property to non-nullable in the generated class.
    Because at least one branch must apply and all branches guarantee the property's presence, the
    getter can safely be non-nullable. See `Cross-typed compositions <crossTypedComposition.html>`__
    for the full promotion rules.

.. note::

    Properties in object-level ``anyOf`` branches may carry a ``"default"`` value. The generator
    applies the branch default only when that branch is among the active ones — determined at
    construction time by which branches the provided data satisfies. When multiple matching branches
    define a default for the same property, those defaults must agree; the generator throws a
    ``SchemaException`` at generation time if they differ. Branch defaults are **not** included in
    ``meta()->rawInput()``.

    See `Default values <../generic/default.html#branch-defaults-in-compositions>`__ for the full
    explanation.

.. warning::

    A property in an object-level ``anyOf`` branch may only declare a ``"filter"`` if every branch declares the
    property with the same filter: several branches can match, so otherwise the filtered value can't be attributed
    to a single branch. The generator throws a ``SchemaException`` at generation time. A property which the schema
    itself declares without a filter adopts the filter which every branch declares. See
    `Filters on properties of object branches <../nonStandardExtensions/filter.html#filters-on-properties-of-object-branches>`__.

.. note::

    A transforming ``"filter"`` may be declared for the items of an array inside an ``anyOf`` branch. The items of every
    branch which succeeded are transformed, the items keep the value as provided while the branch is inactive. At most
    one declaration (the property itself or one branch) may filter the items of a slot, branches which filter the same
    items differently are rejected with a ``SchemaException``. See `Filters on array items <../nonStandardExtensions/filter.html#filters-on-array-items>`__.

.. note::

    A branch must not lead back to the schema it is a branch of without descending into the value (a ``$ref`` to the
    schema itself or to a schema which composes it again): the schema would require itself for the very same value and
    the generator rejects it with a ``SchemaException``. See
    `A recursion has to descend into the value <../generic/references.html#a-recursion-has-to-descend-into-the-value>`__.

Property and item evaluation propagation
----------------------------------------

For an enclosing schema that uses `unevaluatedProperties <../complexTypes/object.html#unevaluated-properties>`__
or `unevaluatedItems <../complexTypes/array.html#unevaluated-items>`__ (Draft 2019-09 and later),
each ``anyOf`` branch contributes to the evaluated set **only if it succeeded** during the
current validation. Failed branches contribute nothing. Because the branches that succeed
depend on the actual input, the evaluated set is derived per validation call and refreshed
whenever the model is mutated.

Each successful branch credits property names claimed by its ``properties``, ``patternProperties``,
and ``additionalProperties`` (per key with a passing value), and — on the array side — the
indices claimed by its ``items``, ``prefixItems`` and ``additionalItems`` and the indices its
``contains`` matched, as far as the draft gives the keyword an annotation: ``prefixItems`` and the
``items`` behind it from Draft 2020-12 on, ``additionalItems`` behind a tuple ``items`` up to
Draft 2019-09, and ``contains`` from Draft 2020-12 on (see
`Unevaluated Items <../complexTypes/array.html#unevaluated-items>`__).

A composition nested inside a branch (an ``anyOf`` inside an ``allOf`` branch, a conditional
inside a ``oneOf`` branch, ...) contributes the claims of its own successful branches to the
enclosing branch, to any depth.

.. note::

    *Omitting* ``additionalProperties`` from a branch is **not** the same as writing
    ``additionalProperties: true``. An omitted keyword produces no annotation and therefore
    credits nothing to the enclosing ``unevaluatedProperties`` — only an *explicit*
    ``additionalProperties`` (whether ``true`` or ``{schema}``) contributes. Two branches with
    identical extras behaviour but one writing the keyword and the other omitting it will
    therefore credit different evaluated sets. This is a spec-mandated distinction from
    JSON Schema 2019-09. The same rule applies on the array side: an explicit ``additionalItems``
    behind a tuple ``items`` (up to Draft 2019-09) or an explicit ``items`` behind a
    ``prefixItems`` tuple (Draft 2020-12) credits the indices past the tuple, and an explicit
    ``items: true`` or ``items: {}`` without a tuple credits every index. An explicit
    ``unevaluatedProperties: true`` or ``unevaluatedItems: true`` inside
    a branch likewise credits every key or index, while omitting these keywords credits nothing.

.. note::

    Only this *up* direction (a branch's own declarations propagating to an enclosing
    ``unevaluatedProperties``/``unevaluatedItems``) is implemented. The reverse — a branch's own
    ``unevaluatedProperties``/``unevaluatedItems`` (other than a literal ``true``, which never
    rejects anything) seeing property names or indices declared by the *enclosing* schema or a
    *sibling* branch — is not currently supported and throws
    ``PHPModelGenerator\Exception\UnsupportedSchemaFeatureException`` at generation time. See
    `All Of <allOf.html>`__'s equivalent note for a concrete example.
