Default values
==============

Default values are set inside the model if a property which is not required isn't provided in the input data.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "properties": {
            "example": {
                "type": "string",
                "default": "Not provided"
            }
        }
    }

Behaviour with different inputs:

.. code-block:: php

    // property example not provided --> fallback to the default value
    $example = new Example([]);
    $example->getExample();     // returns "Not provided"

    // property example explicitly set to null (allowed as the property isn't required)
    $example = new Example(['example' => null]);
    $example->getExample();     // returns NULL

    // property example set to a custom value
    $example = new Example(['example' => 'My Input']);
    $example->getExample();     // returns "My Input"

.. hint::

    If no value for a property with a default value is defined the default value will be validated against all rules defined in the schema. A default which can never pass these rules is rejected at generation time with a ``SchemaException`` (e.g. ``Invalid default value "ab" for property 'example' in file ...: it violates 'minLength' 3``), see `values checked at generation time <../complexTypes/enum.html#values-checked-at-generation-time>`__. A rule the generator can't evaluate at generation time (e.g. one applied after a filter) is only checked when the model is created, like every rule if the `generation-time value validation <../gettingStarted.html#generation-time-value-validation>`__ is disabled.

    Numbers are compared by their value: an integer default of a ``number`` property is the float of the same value, and an integral float default (e.g. ``5.0``) of an ``integer`` property is the int ``5`` (a float beyond the int range, from 2^63 on, has no int counterpart and is rejected). The default of a property narrowed to ``int`` (by a composition, or by an ``integer`` declaration next to a ``$ref`` to a ``number`` definition) is converted from the value the schema declares as well.

    Without `implicit null <../gettingStarted.html#implicit-null>`__ the ``"default": null`` of an optional property which rejects null is only reported with a warning: the generated class doesn't assign a null default, a property which isn't provided is null anyway. The null default of a required property is rejected.

    If you use a `filter <../nonStandardExtensions/filter.html>`__ on a property with a default value the default value will be filtered if no value is provided for the property. If the filter is a `transforming filter <../nonStandardExtensions/filter.html#transforming-filter>`__ the default value will be transformed.

Branch defaults in compositions
--------------------------------

Properties declared inside ``oneOf``, ``anyOf``, ``allOf``, ``if``/``then``/``else`` branches may
also carry a ``"default"`` value. The generator supports branch-level defaults and applies them
conditionally depending on the composition keyword.

**oneOf / anyOf / if–then–else**

For compositions where a single branch (or conditional branch) is active at a time, the branch
default is applied only when that branch is the active one. A user-supplied value always takes
precedence over the branch default.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "oneOf": [
            {
                "properties": {
                    "kind": {
                        "type": "string",
                        "enum": ["A"]
                    }
                },
                "required": ["kind"]
            },
            {
                "properties": {
                    "kind": {
                        "type": "string",
                        "enum": ["B"]
                    },
                    "timeout": {
                        "type": "integer",
                        "default": 30
                    }
                },
                "required": ["kind"]
            }
        ]
    }

.. code-block:: php

    // Branch B is active — timeout defaults to 30
    $example = new Example(['kind' => 'B']);
    $example->getTimeout();   // returns 30

    // Branch A is active — timeout has no default; returns null
    $example = new Example(['kind' => 'A']);
    $example->getTimeout();   // returns null

    // User-supplied value overrides the branch default
    $example = new Example(['kind' => 'B', 'timeout' => 60]);
    $example->getTimeout();   // returns 60

Branch defaults are **not** included in ``meta()->rawInput()``. Only values explicitly
supplied by the caller appear in the raw input:

.. code-block:: php

    $example = new Example(['kind' => 'B']);
    $example->meta()->rawInput();   // returns ['kind' => 'B']

**allOf**

For ``allOf`` compositions, all branches apply simultaneously. When multiple branches define a
default for the same property, the defaults must agree; a generation-time ``SchemaException`` is
thrown if they differ.

**Compositions on a property**

A composition on a property which combines several objects is represented by a
`merged class <../combinedSchemas/mergedProperty.html>`__ holding the properties of every branch. The
merged object receives the default of a branch only if the branch succeeds for the value: a value
matching only another ``anyOf`` branch leaves the property at ``null``, while every ``allOf`` branch
applies and contributes its defaults.

**Conflict detection**

The generator detects conflicting defaults at schema-processing time and throws a
``SchemaException`` when:

- Two ``oneOf`` or ``anyOf`` branches define the same property with different default values.
- A branch default disagrees with a default on the matching root ``properties`` entry.
- A ``patternProperties`` default disagrees with a branch or root default for the same property.
- Two ``patternProperties`` patterns both match the same named property and specify different
  defaults.

Defaults are compared by the value the schema states, numbers by their value: the default ``5`` of
a ``number`` property and the default ``5`` (or ``5.0``) of an ``integer`` property agree.

**patternProperties defaults**

A ``"default"`` value on a ``patternProperties`` entry propagates to every named property whose
key matches the pattern:

- If the named property is declared in the root ``properties`` section, it receives the default
  unconditionally — equivalent to placing the default directly on the property.
- If the named property exists only inside a composition branch, it receives the default
  conditionally — the same branch-default mechanism applies.
- A numeric default is converted to the type of the property like a default declared on the
  property itself: the pattern default ``5.0`` of an ``integer`` property is the integer ``5``.
- From Draft 2019-09 on the keywords next to a ``$ref`` apply together with the referenced definition:
  a pattern default of either side propagates to the matching properties of both sides, and conflicting
  defaults are reported in the same way.

.. code-block:: json

    {
        "title": "Example",
        "type": "object",
        "properties": {
            "retry_count": {
                "type": "integer"
            }
        },
        "patternProperties": {
            "^retry_": {
                "type": "integer",
                "minimum": 1,
                "default": 3
            }
        }
    }

.. code-block:: php

    // retry_count matches the pattern; default 3 is propagated
    $example = new Example([]);
    $example->getRetryCount();   // returns 3

    // User-supplied value overrides the pattern default
    $example = new Example(['retry_count' => 5]);
    $example->getRetryCount();   // returns 5
