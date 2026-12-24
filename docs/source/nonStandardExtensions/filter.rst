Filter
======

Filter can be used to preprocess values. Filters are applied after the required and type validation.
If the property type and the filter's accepted types have **no overlap at all**, a ``SchemaException`` is thrown at generation time. When there is only a **partial overlap**, the filter is silently skipped at runtime for values whose type is not in the accepted set — the value passes through unchanged.
Filters can be either supplied as a string or as a list of filters (multiple filters can be applied to a single property):

.. code-block:: json

    {
        "title": "Person",
        "type": "object",
        "properties": {
            "firstname": {
                "type": "string",
                "filter": "trim"
            },
            "lastname": {
                "type": "string",
                "filter": [
                    "trim"
                ]
            }
        }
    }

If the implementation of a filter throws an exception this exception will be caught by the generated model. The model will either throw the exception directly as a InvalidFilterValueException or insert it into the error collection based on your GeneratorConfiguration (compare `collecting errors <../gettingStarted.html#collect-errors-vs-early-return>`__). This behaviour also allows you to hook into the validation process and execute extended validations on the provided property. Unlike the exception of a format validator or a schema hook, which leaves the model unchanged (compare `exceptions which are no validation errors <../gettingStarted.html#exceptions-which-are-no-validation-errors>`__), the exception of a filter always means an invalid value.

If multiple filters are applied to a single property they will be executed in the order of their definition inside the JSON Schema.

Filters may include additional option parameters. In this case a single filter must be provided as an object with the key **filter** defining the filter (possible as a single filter or as a list):

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "created": {
                "type": "string",
                "filter": {
                    "filter": "dateTime",
                    "denyEmptyValue": true
                }
            },
            "updated": {
                "type": "string",
                "filter": [
                    {
                        "filter": "dateTime",
                        "denyEmptyValue": true
                    }
                ]
            }
        }
    }

Array filter
------------

Filters may be applied to arrays. In this case the filter operates on the whole array.

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "names": {
                "type": "array",
                "filter": "notEmpty",
                "items": {
                    "type": "string",
                    "filter": "trim"
                }
            }
        }
    }

The array filter is executed before the items are processed. Consequently strings which aren't empty at the beginning but are empty after the trim filter is applied to each element won't be filtered out in the example given above.

It is not possible to use transforming filters on arrays. Transforming filters on the *items* of an array are supported,
see `Filters on array items`_.

Transforming filter
-------------------

.. warning::

    Read this section carefully and understand it if you want to use filters which transform the type of the property without breaking your bones

    You may keep it simple and skip this for your first tries and only experiment with non-transforming filters like the trim filter

Filters may change the type of the property. For example the builtin filter **dateTime** creates a DateTime object. When a transforming filter is present, the generator automatically classifies all validators on the property into two groups based on which type-space they target:

- **Input-space validators** (e.g. ``pattern``, ``minLength`` for a string property) run *before* the filter, against the raw input value.
- **Output-space validators** (e.g. ``minimum``, ``maximum`` for an integer returned by a string-to-int filter) run *after* the filter, against the transformed value.

This classification is derived from the Draft type registry and applies to both schema validators and composition branches (see `Composition with transforming filters`_ below). For multi-type properties (e.g. ``['string', 'integer']``) with a transforming filter, validators that target only the string type run pre-transform and validators that target only the integer type run post-transform. Additionally enum validations will not be executed if an already transformed value is provided.

As the required check is executed before the filter a filter may transform a required value into a null value. Be aware when writing custom filters which transform values to not break your validation rules by adding filters to a property.

Only one transforming filter per property is allowed. The filter may be positioned anywhere in the filter chain of a single property. If multiple filters are applied and a transforming filter is among them you have to make sure the property types are compatible. If you use a custom filter after the dateTime filter for example the custom filter has to accept a DateTime value. Filters used before a transforming filter must accept the base type of the property the filter is applied to defined in the schema. If the transformation of a property fails (the transforming filter throws an exception), subsequent filters won't be executed as their execution would add another error due to incompatible types which is irrelevant for the currently provided value.

If you write a custom transforming filter you must define the return type of your filter function as the implementation uses Reflection methods to determine to which type a value is transformed by a filter.

The return type of the transforming filter will be used to define the type of the property inside the generated model (in the example one section above given above the method **getCreated** will return a DateTime object). Additionally the generated model also accepts the transformed type as input type. So **setCreated** will accept a string and a DateTime object. The annotations follow: **getCreated** is annotated ``@return DateTime|null``, **setCreated** ``@param string|DateTime|null``, also if the property is defined by a type list (``["string", "integer"]`` results in ``@param string|int|DateTime|null``) or carries a composition. If an already transformed value is provided the filter which transforms the value will **not** be executed. Also all filters which are defined before the transformation will **not** be executed (eg. a trim filter before a dateTime filter will not be executed if a DateTime object is provided).

If you use a filter on a property which accepts multiple types (e.g. ``['string', 'null']`` or ``['string', 'integer']``), the filter only needs to overlap with **at least one** of those types. Values whose type is not accepted by the filter are silently skipped at runtime. Only if the filter's accepted types have *no overlap at all* with the property's types is a ``SchemaException`` raised at generation time.

Composition with transforming filters
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

Composition keywords (``allOf``, ``anyOf``, ``oneOf``, ``if``/``then``/``else``, ``not``) may be combined with a transforming filter on the same property. Each branch is automatically classified at generation time as targeting the **input type-space** or the **output type-space** of the filter:

- **Input-space branches** are evaluated *before* the filter, against the raw input value.
- **Output-space branches** are evaluated *after* the filter, against the transformed value.

A branch that spans both type-spaces raises a ``SchemaException`` at generation time because it cannot be placed correctly in either phase of the pipeline. The following additional constraints are also enforced:

- A filter keyword inside a composition branch which is not object-typed always raises a ``SchemaException``, regardless of whether the property itself carries a filter. The composition engine resets the value to the original input after each branch evaluation, which would silently discard any transformation applied inside the branch (with two filters in two different branches only one of them would take effect). A nested composition is checked on its own level, so the rule applies at any nesting depth. Branches of an object schema are not affected, see `Filters on properties of object branches`_.
- ``anyOf`` / ``oneOf``: all branches must share a single type-space; cross-space branches raise a ``SchemaException``.
- ``not``: the inner schema must target a single type-space.
- ``if`` / ``then`` / ``else``: all three sub-schemas must share the same type-space.

**Example — input-space allOf** (validates the raw string before the dateTime filter runs):

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "scheduledAt": {
                "type": "string",
                "filter": "dateTime",
                "allOf": [
                    {
                        "type": "string",
                        "pattern": "^\\d{4}-\\d{2}-\\d{2}$"
                    }
                ]
            }
        }
    }

The ``pattern`` constraint fires against the raw string *before* the ``dateTime`` filter transforms it to a ``DateTime`` object. Passing ``"hello"`` raises an ``AllOfException`` because the pattern fails. Passing ``"2024-01-01"`` passes the pattern and is then converted to a ``DateTime``. Passing an already-constructed ``DateTime`` object bypasses the pre-transform pipeline entirely and is accepted as-is.

**Example — output-space allOf** (validates the integer *after* a string-to-int filter):

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "quantity": {
                "type": ["string", "integer"],
                "filter": "stringToInt",
                "allOf": [
                    {
                        "minimum": 0,
                        "maximum": 100
                    }
                ]
            }
        }
    }

The property accepts both raw strings (transformed by the filter) and already-converted integers (which bypass the filter). The ``minimum`` and ``maximum`` constraints are output-space and fire against the final integer *after* the filter has run. Passing ``"50"`` is transformed to ``50`` and passes both constraints. Passing ``"200"`` is transformed to ``200`` and fails ``maximum``. Passing the already-transformed integer ``50`` directly skips the filter and is still validated by the output-space allOf.

.. hint::

    The ``type`` keyword inside a composition branch always validates against the **raw input value** (before the filter runs). For a ``stringToInt`` filter, a branch like ``{"type": "integer", "minimum": 0}`` mixes an input-space constraint (``type``) with an output-space constraint (``minimum``), which raises a ``SchemaException`` at generation time. Declare the type at the **property level** instead.

Filters on properties of object branches
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

The branches of a composition on an object schema (explicitly typed ``object`` or inheriting ``object`` from the parent schema) are instantiated as classes of their own. A filter on a property of such a branch is applied inside the branch class, independent of the value reset described above, and runs before the validators of the same property. The properties of the branches are also part of the generated parent class. Which branch is allowed to filter a property of the parent class depends on the composition keyword:

- ``if`` / ``then`` / ``else`` and ``oneOf``: exactly one branch is active. The filter only affects the value while its branch is the active one; the parent class receives the filtered value of the active branch. While the branch is inactive the property keeps the value as provided. The branches of one ``oneOf`` or ``if``/``then``/``else`` exclude each other and may filter the same property differently (e.g. ``trim`` in ``then`` and a different filter in ``else``). Filters inside branches which are nested in an ``allOf`` branch (or in another ``oneOf`` / ``if``/``then``/``else``) work in the same way, the value is passed on to the parent class.
- The condition of an ``if`` and the schema of a schema dependency (``dependencies``): the filter runs inside the condition or the dependency schema (so a ``trim`` applies before a ``const`` or a ``minLength`` of the same property is checked) but the parent class keeps the value as provided. To get the filtered value declare the property including the filter in the main schema.
- ``allOf``: all branches are always active, so the filter of a property which is declared in a single ``allOf`` branch is applied to every value. Several ``allOf`` branches may declare the same property with an identical filter list (the same filters with the same options in the same order): every branch filters the same input, the filters are executed once. Diverging filter lists raise a ``SchemaException`` (see below).
- ``anyOf``: several branches can match, so the filtered value can only be attributed to a branch when the matching branch doesn't matter: every branch must declare the property with the same filter, which is then applied to the property independent of the matching branch. Any other filtered property in a branch of an ``anyOf`` raises a ``SchemaException`` (a branch without the property, different filters or options, or a filter which is handed over by a ``oneOf`` or ``if``/``then``/``else`` nested in the ``anyOf`` branch).

If the schema itself declares the property without a filter and the filter of an ``allOf`` branch (or the identical filter of every ``anyOf`` branch) applies to every value, the property of the schema adopts the filter, as if it was declared on the property: the filter is executed first, the validators of the schema check the filtered value.

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "title": {
                "type": "string",
                "minLength": 3
            }
        },
        "allOf": [
            {
                "properties": {
                    "title": {
                        "type": "string",
                        "filter": "trim"
                    }
                }
            }
        ]
    }

The title ``"  My list  "`` is trimmed to ``"My list"``, the title ``"  ab  "`` is trimmed to ``"ab"`` and violates the ``minLength`` of the schema.

.. code-block:: json

    {
        "type": "object",
        "allOf": [
            {
                "if": {
                    "properties": {
                        "mode": {
                            "const": 1
                        }
                    },
                    "required": ["mode"]
                },
                "then": {
                    "properties": {
                        "title": {
                            "type": "string",
                            "minLength": 1,
                            "filter": "trim"
                        }
                    },
                    "required": ["title"]
                }
            }
        ]
    }

With ``mode`` set to ``1`` the title ``"  My list  "`` is trimmed to ``"My list"``, a title consisting only of whitespace is empty after the filter and violates ``minLength``. With ``mode`` set to ``3`` the ``then`` branch is inactive: the title is not constrained and stays ``"  My list  "``. Values of a type the filter doesn't accept are passed through unchanged.

If a setter or ``populate()`` changes the property which selects the branch (``mode`` in the example) the properties of the branches are validated again, so a title which was trimmed for ``mode`` ``1`` is returned as provided after ``mode`` was changed to ``3``. The same applies if adding or removing an additional property via the `AdditionalPropertiesAccessorPostProcessor <../generator/builtin/additionalPropertiesAccessorPostProcessor.html>`__ switches the active branch (e.g. a branch with **maxProperties**).

A setter, ``populate()`` or additional property update which fails doesn't change the model: the filtered values which the active branches hand over and the properties which are validated again because the active branch switched are only adopted after the whole update was validated. A rejected update keeps the previous branch and the previous values, also if the property which depends on the branch rejects the update (e.g. a title which violates a ``minLength`` of the schema after it was trimmed by the newly active branch).

A property which is filtered more than once by declarations which can apply to the same value raises a ``SchemaException``, as the filters of a property have no defined order. This applies to

- a property which declares a filter and is filtered again in a branch (of an ``allOf``, ``oneOf`` or ``if``/``then``/``else``), also if the branch repeats the identical filter,
- a property which is filtered in more than one branch of an ``allOf`` with diverging filter lists (different filters, options or order, or a list which is a part of the other one), or with values which the ``allOf`` branches hand over from nested ``oneOf`` or ``if``/``then``/``else`` compositions (they can select different branches),
- a property which is filtered in the branches of different compositions of the same schema,
- a property which matches a ``patternProperties`` entry with a filter (the filter of a matching pattern property applies to the declared property for every value) and is filtered by its own declaration, by a branch or by another matching ``patternProperties`` entry.

.. code-block:: text

    Property 'name' is filtered more than once ('trim', 'upper') in file <file>: filters of the same property have no defined order

Transforming filters in the branches of an ``if``/``then``/``else`` or ``oneOf`` follow the same rules. As the branch may be inactive the property may hold the value as provided or the transformed value: the type hints of the getter and setter contain the type of the value as provided as well as the types returned by the filters of all branches, and the serialization only applies the serializer of a filter to a value of its output type:

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "kind": {
                "type": "string"
            },
            "when": {
                "type": "string"
            }
        },
        "if": {
            "properties": {
                "kind": {
                    "const": "a"
                }
            },
            "required": ["kind"]
        },
        "then": {
            "properties": {
                "when": {
                    "type": "string",
                    "filter": "dateTime"
                }
            }
        }
    }

With ``kind`` set to ``"a"`` the property ``when`` contains a ``DateTime`` object, with any other ``kind`` the string is kept as provided (and not validated by the filter). The getter and the setter of ``when`` are typed ``string | DateTime | null``.

The branches may also use the same transforming filter with different options (e.g. ``dateTime`` with the ``outputFormat`` ``Y-m-d`` in ``then`` and ``H:i`` in ``else``) or different transforming filters which return the same type. The type of a value can't tell which serializer applies, so the property remembers which filter produced the value it holds and the value is serialized by exactly that filter (also if the active branch switches via a setter or ``populate()``, or if an already transformed value is set while a branch is active). A value which no branch filter produced (e.g. a ``DateTime`` set while no branch which filters the property is active) is serialized by the first filter whose output type matches.

.. hint::

    A property which is declared only inside a branch (without a declaration in the parent schema) has no raw type of its own. As the branch may be inactive its getter and setter are typed ``mixed``, independent of the filter.

Filters on array items
^^^^^^^^^^^^^^^^^^^^^^

A transforming filter may be applied to the items of an array: to the schema of ``items``, to a single index of a tuple-form ``items`` or to ``unevaluatedItems`` (for the limit of ``unevaluatedItems`` in nested arrays see the end of this section). The transformed items are stored in the property, so the getter returns the transformed values. Like for any other property an already transformed item is accepted as input (the setter of the array and the constructor accept a ``DateTime`` object as well as a date string) and the serialization applies the serializer of the filter to each transformed item (also if the items are arrays themselves, see `Nested arrays`_). A property which holds no array (``null`` or another type the property accepts) is serialized without the filter:

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "dates": {
                "type": "array",
                "items": {
                    "type": "string",
                    "filter": [
                        {
                            "filter": "dateTime",
                            "outputFormat": "Y-m-d"
                        }
                    ]
                }
            }
        }
    }

The same applies if the items are validated inside a branch of a composition:

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "dates": {
                "type": "array",
                "allOf": [
                    {
                        "items": {
                            "type": "string",
                            "filter": "dateTime"
                        }
                    }
                ]
            }
        }
    }

The items of every branch which succeeded are transformed, independent of the position of the branch in the composition. A branch of an ``allOf`` is always active. A branch of an ``anyOf``, a ``oneOf`` or the ``then`` and ``else`` branch of an ``if``/``then``/``else`` may be inactive: the items then keep the value as provided and the serialization only applies the serializer of the filter to an item of the output type of the filter (a ``DateTime`` object in the example). If a transforming filter doesn't declare a return type (or declares ``mixed``) the output type can't be recognized and its serializer is applied to every item, so the serializer of such a filter has to accept all values.

The same holds for an array property which a branch of a composition of the schema declares (see `Branch validation of properties <../combinedSchemas/crossTypedComposition.html#branch-validation-of-properties>`__), including the ``unevaluatedItems`` of the branch: while another branch applies, the items keep the value as provided.

Nested arrays
~~~~~~~~~~~~~

The items of an array may be arrays themselves. The transforming filter of the inner items is executed, stored and serialized like the filter of the items of an array which is a property of the model. This applies to any depth, to schema-form ``items`` and tuple indices as well as to inner arrays which are validated by a branch of a composition:

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "calendar": {
                "type": "array",
                "items": {
                    "type": "array",
                    "items": {
                        "type": "string",
                        "filter": [
                            {
                                "filter": "dateTime",
                                "outputFormat": "Y-m-d"
                            }
                        ]
                    }
                }
            }
        }
    }

The getter of ``calendar`` returns a list of lists of ``DateTime`` objects. Already transformed values are accepted as input, the serialization creates the date strings again. A level of nested arrays which may be inactive (the inner array is validated by a branch of an ``anyOf``, a ``oneOf`` or the ``then`` and ``else`` branch of an ``if``/``then``/``else``) keeps its items as provided if another branch was the active one, and so does a value which isn't an array at all (the items are a composition of types). The serialization only applies the serializer of the filter to items of the output type of the filter, with the same limitation for filters without a declared return type as described above.

A schema which refers to itself is supported as well, for example a tree of arrays whose leaves are arrays of dates: each level of the tree is serialized by the same generated method.

Arrays held by additional, pattern and unevaluated properties
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The same applies to arrays which are the values of ``additionalProperties``, ``patternProperties`` and ``unevaluatedProperties`` (the latter with the `UnevaluatedPropertiesAccessorPostProcessor <../generator/builtin/unevaluatedPropertiesAccessorPostProcessor.html>`__). The items are transformed when the properties are collected and serialized by the filter, also if the arrays are nested:

.. code-block:: json

    {
        "type": "object",
        "additionalProperties": {
            "type": "array",
            "items": {
                "type": "string",
                "filter": [
                    {
                        "filter": "dateTime",
                        "outputFormat": "Y-m-d"
                    }
                ]
            }
        }
    }

The items of one slot (the schema-form ``items``, a single index of a tuple-form ``items`` or ``unevaluatedItems``) can only be filtered by a single declaration. The property itself and all of its branches together may declare at most one transforming filter for a slot, otherwise a ``SchemaException`` is thrown at generation time, also if the filters are identical. The branches of an ``allOf`` would filter the same items twice, and for branches which exclude each other (``oneOf``, ``then`` and ``else``) the serializer can't tell which branch transformed an item. If the items of a slot are arrays themselves, the filters of their items on any level count for the slot: branches which filter the items of nested arrays are rejected like branches which filter the items directly, also if they do so at a different depth. A declaration which is reached more than once (a definition which is referenced by several branches or which refers to itself) is still one declaration. Schema-form ``items`` validate every index, so they also conflict with a filter on a tuple index. Different tuple indices (also in different branches) and ``unevaluatedItems`` don't conflict. The rule doesn't apply to object branches which each declare the array as a property of their object: each branch filters the items of its own object, the `merged class <../combinedSchemas/mergedProperty.html>`__ serializes every item by the filter whose output type it has.

.. code-block:: text

    Array items of property 'dates' are filtered more than once ('dateTime', 'dateTime') in file <file>: filters of the same array item have no defined order

A ``not`` branch and the ``if`` condition of an ``if``/``then``/``else`` only decide whether the value is valid: their filters run while the branch is evaluated, but the property keeps the items as provided. A filter on the items of such a branch is rejected with a ``SchemaException``:

.. code-block:: text

    A filter keyword inside the array items of a 'not' composition branch is not supported for property 'dates' in file <file>
    A filter keyword inside the array items of the 'if' condition of an 'if/then/else' composition is not supported for property 'dates' in file <file>

The filter is also found if the items of the branch refer to a definition which declares it, including a reference to the definition which owns the ``not`` or ``if`` keyword (a recursion) or to a definition which refers back to it. The exception above is thrown also if the filter is reached through a reference to a definition, the reference doesn't restate the failure.

``unevaluatedItems`` declared for an array which is itself an item of another array (or the value of an additional or pattern property) is evaluated for each of these arrays on its own, see `Unevaluated Items <../complexTypes/array.html#nested-arrays>`__. The filter of such an ``unevaluatedItems`` transforms the items of the array it is declared for, but it can't be serialized: the serialization applies the serializer of the filter to the indices ``unevaluatedItems`` evaluated, and the model only keeps these indices for the arrays which are properties of the model. If serialization is enabled, a transforming filter inside the ``unevaluatedItems`` of an array which is not a property of the model is rejected with a ``SchemaException`` at generation time instead of serializing the transformed items as empty arrays:

.. code-block:: text

    Transforming filter 'dateTime' in the unevaluatedItems of the nested array 'dates' can't be serialized in file <file>: the evaluated indices are only kept for the array properties of the model

Without serialization the filter works for the nested array like for any other array. A filter inside the ``items`` of such a nested array is serialized as described above.

Exceptions from filter
----------------------

If the filter throws an exception during execution the exception will be caught and converted into a *PHPModelGenerator\\Exception\\Filter\\InvalidFilterValueException* which provides the following methods to get further error details:

.. code-block:: php

    // returns the token of the filter which wasn't able to be processed
    public function getFilterToken(): string
    // Returns the exception which was thrown inside the filter
    public function getFilterException(): Throwable
    // get the name of the property which failed
    public function getPropertyName(): string
    // get the value provided to the property
    public function getProvidedValue()
    // get the JSON pointer to the schema keyword that rejected the value
    public function getJsonPointer(): JsonPointer

Builtin filter
--------------

trim
^^^^

The trim filter accepts string and null values. Applied to a property that also allows other types (e.g. ``string|integer``), the filter is silently skipped for values of non-matching types and the value passes through unchanged. Only applying trim to a property whose type has *no overlap* with string or null (e.g. a pure integer property) raises an error at generation time.

.. code-block:: json

    {
        "title": "Person",
        "type": "object",
        "properties": {
            "name": {
                "type": "string",
                "filter": "trim",
                "minLength": 2
            }
        }
    }

Let's have a look how the generated model behaves:

.. code-block:: php

    // valid, the name will be NULL as the name is not required
    $person = new Person([]);

    // Throws an exception as the name provides an invalid value after being trimmed.
    // MinLengthException: "Value for 'name' must not be shorter than 2"
    $person = new Person(['name' => '   A   ']);

    // A valid example
    $person = new Person(['name' => '   Albert ']);
    $person->getName(); // returns 'Albert'
    // the raw model data input is not affected by the filter
    $person->meta()->rawInput(); // returns ['name' => '   Albert ']

    // If setters are generated the setters also execute the filter and perform validations.
    // MinLengthException: "Value for 'name' must not be shorter than 2"
    $person->setName('  D ');

If trim is applied to a property whose type has zero overlap with string or null (e.g. a pure boolean property), a ``SchemaException`` is raised at generation time:

* Filter 'trim' is not compatible with property type __TYPE__ for property '__PROPERTY_NAME__' in file __FILE__

``__TYPE__`` names the JSON Schema type of the property, quoted (``'boolean'``), or the list of its types for a
multi-type property (``['boolean', 'integer']``).

notEmpty
^^^^^^^^

The notEmpty filter is only valid for array and null properties.

.. code-block:: json

    {
        "title": "Family",
        "type": "object",
        "properties": {
            "members": {
                "type": "array",
                "filter": "notEmpty"
            }
        }
    }

Let's have a look how the generated model behaves:

.. code-block:: php

    // A valid example
    $family = new Family(['members' => [null, null]]]);
    $family->getMembers(); // returns an empty array
    // the raw model data input is not affected by the filter
    $family->meta()->rawInput(); // returns ['members' => [null, null]]

    $family->setMembers(['Hannes', null]);
    $family->getMembers(); // returns ['Hannes']

dateTime
^^^^^^^^

The dateTime filter is only valid for string, number, float and nullable properties.
Number and float values will be handled as timestamps.
With the type of your property, you can limit the possible inputs, e.g. to accept only strings:

.. code-block:: json

    {
        "title": "Car",
        "type": "object",
        "properties": {
            "productionDate": {
                "type": "string",
                "filter": "dateTime"
            }
        }
    }

.. warning::

    The dateTime filter modifies the type of your property

Generated interface:

.. code-block:: php

    // $productionDate accepts string|DateTime
    // if a string is provided the string will be transformed into a DateTime
    public function setProductionDate(string | DateTime $productionDate): static;
    public function getProductionDate(): ?DateTime;

Let's have a look how the generated model behaves:

.. code-block:: php

    // valid, the productionDate will be NULL as the productionDate is not required
    $car = new Car([]);

    // Throws an InvalidFilterValueException as the provided value is not valid for the DateTime constructor
    $car = new Car(['productionDate' => 'Hello']);

    // A valid example
    $car = new Car(['productionDate' => '2020-10-10']);
    $car->getProductionDate(); // returns a DateTime object
    // the raw model data input is not affected by the filter
    $car->meta()->rawInput(); // returns ['productionDate' => '2020-10-10']

    // Another valid example with an already transformed value
    $car = new Car(['productionDate' => $myDateTimeObject]);

Additional options
~~~~~~~~~~~~~~~~~~

======================= ============= ===========
Option                  Default value Description
======================= ============= ===========
convertNullToNow        false         If null is provided a DateTime object with the current time will be created (works only if the property isn't required as null would be denied otherwise before the filter is executed)
convertEmptyValueToNull false         If an empty string is provided and this option is set to true the property will contain null after the filter has been applied
denyEmptyValue          false         An empty string value will be denied (by default an empty string value will result in a DateTime object with the current time)
createFromFormat        null          Provide a pattern which is used to parse the provided value (DateTime object will be created via DateTime::createFromFormat if a format is provided)
outputFormat            DATE_ISO8601  The output format if serialization is enabled and toArray or toJSON is called on a transformed property. If a createFromFormat is defined but no outputFormat the createFromFormat value will override the default value
======================= ============= ===========

.. hint::

    If the dateTime filter is used without the createFromFormat option the string will be passed into the DateTime constructor. Consequently also strings like '+1 day' will be converted to the corresponding DateTime objects.

.. hint::

    Beside defining custom formats the formatting options *createFromFormat* and *outputFormat* also accept PHPs builtin constants. To accept values formatted with DATE_ATOM simply set the option *createFromFormat* to **ATOM**. The following constants are available: ATOM, COOKIE, ISO8601, RFC822, RFC850, RFC1036, RFC1123, RFC2822, RFC3339, RFC3339_EXTENDED, RFC7231, RSS, W3C

Custom filter
-------------

You can implement custom filter and use them in your schema files. You must add your custom filter to the generator configuration to make them available.

.. code-block:: php

    $generator = new ModelGenerator(
        (new GeneratorConfiguration())
            ->addFilter(new UppercaseFilter())
    );

Your filter must implement the interface **PHPModelGenerator\\Filter\\FilterInterface**. Make sure the given callable array returned by **getFilter** is accessible as well during the generation process as during code execution using the generated model.
The callable filter method must be a static method. Internally it will be called via *call_user_func_array*.

The accepted value types are derived automatically from the **type hint of the first parameter** of the filter callable via reflection. Use a union type (``string|int``), a nullable type (``?string``), or ``mixed`` to express which types the filter handles. **Every filter callable must declare a type hint on its first parameter** — omitting it raises an ``InvalidFilterException`` at generation time. Using ``mixed`` signals that the filter accepts all types (no runtime type guard is generated). A custom filter may look like:

.. code-block:: php

    namespace MyApp\Model\Generator\Filter;

    use PHPModelGenerator\Filter\FilterInterface;

    class UppercaseFilter implements FilterInterface
    {
        // The ?string type hint tells the generator that this filter handles
        // string and null values. Integer, float, etc. are silently skipped.
        public static function uppercase(?string $value): ?string
        {
            return $value !== null ? strtoupper($value) : null;
        }

        public function getToken(): string
        {
            return 'uppercase';
        }

        public function getFilter(): array
        {
            return [self::class, 'uppercase'];
        }
    }

.. hint::

    If a filter with the token of your custom filter already exists the existing filter will be overwritten when adding the filter to the generator configuration. By overwriting filters you may change the behaviour of builtin filters by replacing them with your custom implementation.

If the custom filter is added to the generator configuration you can now use the filter in your schema and the generator will resolve the function:

.. code-block:: json

    {
        "title": "Person",
        "type": "object",
        "properties": {
            "name": {
                "type": "string",
                "filter": [
                    "uppercase",
                    "trim"
                ]
            }
        }
    }

.. code-block:: php

    $person = new Person(['name' => '   Albert ']);
    $person->getName(); // returns 'ALBERT'

Accessing additional filter options
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

Filters may handle additional configuration options like the builtin dateTime-filter. The options will be passed as an array as the second argument of your filter function. Let's assume you want to add additional options to your uppercase-filter you'd add the options parameter to your static filter implementation:

.. code-block:: php

    public static function uppercase(?string $value, array $options): ?string
    {
        // do something with a custom option
        if ($options['onlyVocals'] ?? false) {
            // uppercase only the vocals of the provided value
        }

        // ... default implementation
    }

The option will be available if your JSON-Schema uses the object-notation for the filter:

.. code-block:: json

    {
        "title": "Person",
        "type": "object",
        "properties": {
            "name": {
                "type": "string",
                "filter": [
                    {
                        "filter": "uppercase",
                        "onlyVocals": true
                    },
                    "trim"
                ]
            }
        }
    }

Validating filter options
^^^^^^^^^^^^^^^^^^^^^^^^^

If your filter accepts additional filter options you may want to validate the provided options during the model generation process to avoid runtime errors.
To achieve a validation of the options your custom filter must implement the **PHPModelGenerator\\Filter\\ValidateOptionsInterface**.
This interface adds the following method to your implementation:

.. code-block:: php

    public function validateOptions(array $options): void;

The options provided in the schema which utilizes the filter are passed to the method during the model generation.
If invalid options are detected just throw an exception which will result in a **SchemaException**.

Custom transforming filter
^^^^^^^^^^^^^^^^^^^^^^^^^^

If you want to provide a custom filter which transforms a value (eg. redirect data into a manually written model, transforming between data types [eg. accepting values as an integer but handle them internally as binary strings]) you must implement the **PHPModelGenerator\\Filter\\TransformingFilterInterface**. This interface adds the **getSerializer** method to your filter. The method is similar to the **getFilter** method. It must return a callable which is available during the render process as well as during code execution. The returned callable must return null or a string and undo a transformation (eg. the serializer method of the builtin **dateTime** filter transforms a DateTime object back into a formatted string). The serializer method will be called with the current value of the property as the first argument and with the (optionally provided) additional options of the filter as the second argument. Your custom transforming filter might look like:

The custom serializer method will be called if the model utilizing the custom filter is generated with `serialization methods <../gettingStarted.html#serialization-methods>`__ and *toArray* or *toJSON* is called.

.. code-block:: php

    namespace MyApp\Model\Generator\Filter;

    use MyApp\Model\ManuallyWrittenModels\Customer;
    use PHPModelGenerator\Filter\TransformingFilterInterface;

    class CustomerFilter implements TransformingFilterInterface
    {
        // Let's assume you have written a Customer model manually eg. due to advanced validations
        // and you want to use the Customer model as a part of your generated model.
        // The ?array type hint tells the generator that this filter accepts array and null values.
        public static function instantiateCustomer(?array $data, array $additionalOptions): ?Customer
        {
            return $data !== null ? new Customer($data, $additionalOptions) : null;
        }

        // $customer will contain the current value of the property the filter is applied to
        // $additionalOptions will contain all additional options from the JSON Schema
        public static function serializeCustomer(?Customer $customer, array $additionalOptions): ?string
        {
            return $customer !== null ? $customer->serialize($additionalOptions) : null;
        }

        public function getToken(): string
        {
            return 'customer';
        }

        public function getFilter(): array
        {
            return [self::class, 'instantiateCustomer'];
        }

        public function getSerializer(): array
        {
            return [self::class, 'serializeCustomer'];
        }
    }
