Not
===

Used to validate a provided schema or property doesn't match the given schema. In our example object the value for the property example may contain anything except a boolean value to be valid.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "properties": {
            "example": {
                "not": {
                    "type": "boolean"
                }
            }
        }
    }

Generated interface:

.. code-block:: php

    public function setExample($example): static;
    public function getExample();

A ``not`` validates the values which are provided. An optional property which isn't provided is valid, the getter of the property returns ``null`` (the getter of a property with a type is nullable, like the getter of any other optional property). A value which is provided explicitly is validated, including ``null``: ``"not": {"type": "null"}`` rejects a provided ``null`` and a ``not`` which is satisfied by ``null`` (eg. ``"not": {"minimum": 5}``, a keyword which doesn't apply to ``null``) rejects it, too.

Possible exceptions:

.. code-block:: none

    Invalid value for 'example' declined by composition constraint
      Requires to match none composition element but matched 1 element
      - Composition element #1: Valid

The thrown exception will be a *PHPModelGenerator\\Exception\\ComposedValue\\NotException* which provides the following methods to get further error details:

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

    The ``not`` schema can be the boolean literal ``true`` or ``false``.

    - ``not: false`` — negation of the impossible schema; always valid. No validator is generated.
    - ``not: true`` — negation of the always-valid schema; always invalid. Providing any value
      raises a ``NotException`` at runtime. The generator also emits a warning at generation time.
      On the object itself ``not: true`` rejects every object.

.. note::

    A ``not`` schema which declares no ``type`` inherits the ``type`` of its schema (a schema root always has
    ``"type": "object"`` applied to it). An ``enum`` or ``const`` of the ``not`` schema which lists no value of the
    inherited type (e.g. ``{"enum": [1, 2, 3]}`` inside an object schema) can never be satisfied, so ``not`` holds
    for every value. The generator emits a warning at generation time.
    This is one case of the `values checked at generation time <../complexTypes/enum.html#values-checked-at-generation-time>`__.

.. hint::

    The ``not`` schema does not need to declare ``"type": "object"`` itself to be treated as an
    object — the generator also detects object-ness implied by a ``$ref`` chain or nested
    ``allOf``. Unlike the other composition keywords, a value forbidden by an implied-object
    ``not`` schema legitimately stays a raw array/associative array rather than being
    instantiated — ``not`` describes what the value must *not* be, so no representation class
    is needed for it.
    See `Composition-implied objects <impliedObjects.html>`__ for the full explanation.

.. note::

    A ``"filter"`` on the items of an array inside the ``not`` schema is rejected with a ``SchemaException``: the schema
    only decides whether the value is valid and never transforms the stored value. See `Filters on array items <../nonStandardExtensions/filter.html#filters-on-array-items>`__.

.. note::

    A branch must not lead back to the schema it is a branch of without descending into the value (a ``$ref`` to the
    schema itself or to a schema which composes it again): the schema would require itself for the very same value and
    the generator rejects it with a ``SchemaException``. See
    `A recursion has to descend into the value <../generic/references.html#a-recursion-has-to-descend-into-the-value>`__.

Property and item evaluation propagation
----------------------------------------

For an enclosing schema that uses `unevaluatedProperties <../complexTypes/object.html#unevaluated-properties>`__
or `unevaluatedItems <../complexTypes/array.html#unevaluated-items>`__ (Draft 2019-09 and later),
``not`` is a **negative** applicator and contributes nothing. ``not`` succeeds when its inner
subschema *fails*, so any keys or indices touched by that inner subschema are, by definition,
not evaluated. The generator explicitly discards anything the inner subschema tried to record —
even an inner ``unevaluatedProperties``/``unevaluatedItems`` cannot leak into the enclosing
accumulator.
