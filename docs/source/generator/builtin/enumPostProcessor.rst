EnumPostProcessor
=================

.. code-block:: php

    $generator = new ModelGenerator();
    $generator->addPostProcessor(new EnumPostProcessor(__DIR__ . '/generated/enum/', '\\MyApp\\Enum'));

The **EnumPostProcessor** generates a `PHP enum <https://www.php.net/manual/en/language.enumerations.basics.php>`_ for each `enum <../../complexTypes/enum.html>`__ found in the processed schemas.
Enums which contain only integer values or only string values will be rendered into a `backed enum <https://www.php.net/manual/en/language.enumerations.backed.php>`_.
Numbers are compared by their value, so an integral float like ``1.0`` in the enum (and the **enum-map**) of an ``integer`` property is the integer case ``1``. A default is the case of the enum value it equals, so the default ``2`` of a ``number`` enum containing ``2.0`` is the case of ``2.0``. A provided number is the case of the identical enum value, otherwise the case of the enum value of the same number: ``{"enum": [1, 2.5]}`` maps the input ``1.0`` to the case of ``1``, and an enum of integers stays a backed ``int`` enum also for a ``number`` property, which holds the input ``1`` as ``1.0``. An untyped enum listing the same number as an int and as a float (``[1, 1.0]``, reported with a warning) gets a case for each of them; a provided ``1.0`` is the case of the float ``1.0``.
Other enums will provide the following interface similar to the capabilities of a backed enum:

.. code-block:: php

    public static function from(mixed $value): self;
    public static function tryFrom(mixed $value): ?self;

    public function value(): mixed;

Let's have a look at the most simple case of a string-only enum:

.. code-block:: json

    {
        "title": "Offer",
        "type": "object",
        "properties": {
            "state": {
                "enum": ["open", "sold", "cancelled"]
            }
        }
    }

The provided schema will generate the following enum:

.. code-block:: php

    enum OfferState: string {
        case Open = 'open';
        case Sold = 'sold';
        case Cancelled = 'cancelled';
    }

The type hints and annotations of the generated class will be changed to match the generated enum:

.. code-block:: php

    /**
     * @param string|OfferState|null $state
     */
    public function setState(string | OfferState | null $state): static;

    /**
     * @return OfferState|null
     */
    public function getState(): ?OfferState;

Mapping
~~~~~~~

Each enum which is not a string-only enum must provide a mapping in the **enum-map** property, for example an integer-only enum:

.. code-block:: json

    {
        "title": "Offer",
        "type": "object",
        "properties": {
            "state": {
                "enum": [0, 1, 2],
                "enum-map": {
                    "open": 0,
                    "sold": 1,
                    "cancelled": 2
                }
            }
        }
    }

The provided schema will generate the following enum:

.. code-block:: php

    enum OfferState: int {
        case Open = 0;
        case Sold = 1;
        case Cancelled = 2;
    }

If an enum which requires a mapping is found but no mapping is provided a **SchemaException** will be thrown.

The **enum-map** maps each value of the enum to a case name of its own, in any order. The values are compared strictly, so ``1``, ``"1"`` and ``true`` are mapped separately. A mapping which misses a value of the enum, maps a value twice or maps a value which is no value of the enum results in a **SchemaException**.

.. note::

    By enabling the *$skipNonMappedEnums* option of the **EnumPostProcessor** you can skip enums which require a mapping but don't provide a mapping. Those enums will provide the default `enum <../../complexTypes/enum.html>`__ behaviour.

Enums inside compositions
~~~~~~~~~~~~~~~~~~~~~~~~~

Enum schemas are also discovered inside composition keywords (**oneOf**, **anyOf**, **allOf**, **if** / **then** / **else**) and inside array **items** schemas, including nested compositions. The generated enum class is added to the parent property's PHP type hint so the setter accepts the enum instance directly.

Consider a property that accepts either a single status or a list of statuses:

.. code-block:: json

    {
        "type": "object",
        "properties": {
            "status_filter": {
                "oneOf": [
                    { "$ref": "#/definitions/Status" },
                    {
                        "type": "array",
                        "items": { "$ref": "#/definitions/Status" }
                    }
                ]
            }
        },
        "definitions": {
            "Status": {
                "type": "string",
                "title": "Status",
                "enum": ["active", "paused", "completed"]
            }
        }
    }

The generated setter exposes the enum class in both the PHPDoc and the native type hint:

.. code-block:: php

    /**
     * @param string|Status|string[]|Status[]|null $statusFilter
     */
    public function setStatusFilter(string | Status | array | null $statusFilter): static;

Branches under **not** are intentionally skipped — a value that fails an inner schema is not itself enum-typed and contributes no useful type information.
