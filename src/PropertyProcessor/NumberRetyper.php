<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor;

use PHPModelGenerator\Draft\Element\Type;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\DeclaredTypeNames;
use PHPModelGenerator\Model\Validator\MultiTypeCheckValidator;
use PHPModelGenerator\Model\Validator\TypeCheckInterface;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\IntegralFloatToIntCastDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\IntToFloatCastDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\PropertyDecoratorInterface;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\PropertyTransferDecorator;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\NumericLiteral;

/**
 * Retypes a `number` property (and the `number` branches validating the same value) once it is known to hold an int
 * (`int`) or an int as well as a float (`int | float`): the int-to-float cast is removed and the draft's `integer`
 * modifiers rebuild the type check and the range keywords for the int.
 */
class NumberRetyper
{
    public function __construct(
        private readonly SchemaProcessor $schemaProcessor,
        private readonly Schema $schema,
    ) {}

    /**
     * Retypes the `number` properties among $property and its composition branches once the
     * composition narrowed the type of $property to include `int`.
     *
     * A `number` property casts an int input to float and checks for a float before any other
     * validation runs, and the draft registers its range keywords (minimum, multipleOf, ...) behind
     * an `is_float` guard. Under a type which accepts `int` all of it is wrong: a `{type: integer}`
     * branch would see 42.0 and reject the value 42 which the narrowed type accepts, the float
     * check would reject the int that is left once the cast is gone, and the `is_float` guard never
     * holds for an int, so the range keywords would silently stop applying. The cast is therefore
     * removed and the draft's `integer` type modifiers are run, which build the type check and the
     * range keywords for an int, like PropertyMerger does when it narrows float to int:
     *
     * - Narrowed to `int` only (allOf with an integer branch, or anyOf / oneOf whose branches all
     *   admit int only): everything the draft's `number` type added is removed, the property
     *   becomes an integer property. The branches are retyped together with the property: a
     *   `number` branch hands its cast value on as the value of the property, so leaving its cast
     *   in place would store a float in a property whose type hint says `int`, and its range
     *   keywords would stop applying just like the property's.
     * - Narrowed to `int | float` (anyOf / oneOf with an integer and a number branch): the float
     *   check becomes an int | float check and the `number` range keywords stay next to the
     *   `integer` ones, so both an int and a float are checked. The number branches (declared or
     *   inherited) are retyped the same way: the property stores the value of the branch which
     *   matched, so a number branch which kept its cast would store 5.0 for the input 5, and the
     *   stored type would depend on the order of the branches (`[number, integer]` gave 5.0,
     *   `[integer, number]` gave 5). Without any cast an int stays an int, a float a float.
     *
     * An integer `default` of the retyped property stays the int the schema declares. For a
     * composition the draft runs DefaultValueModifier after the composition modifiers, so the
     * property already accepts an int when its default is applied. A merge (PropertyMerger)
     * narrows a property whose default was already cast to float, so a retyped property gets its
     * integer default back (see restoreIntegerDefault()).
     *
     * Rejected alternatives:
     * - Dropping the type check without a replacement: an anyOf narrowed to int by an `integer` and
     *   a `string` branch would then accept strings, since the string branch no longer meets a
     *   declared-type check.
     * - Swapping only the cast and the type check: leaves the range keywords behind their
     *   `is_float` guard, so `{type: number, minimum: 10, allOf: [{type: integer}]}` accepts 5.
     * - Widening the number guards of the draft to `is_int || is_float`: changes the generated code
     *   of every number property, and a custom draft would still carry the float-only guards.
     * - Hard-coding the range keywords: duplicates the draft registration and misses the keywords a
     *   custom draft registers for `number`.
     * - Keeping the cast of an `int | float` property and casting after the composition instead:
     *   needs a post-validation step the model template doesn't have, and the range keywords of the
     *   property would still have to be rebuilt for the raw int.
     *
     * Only a property which carries the cast is changed: a plain `number` property or branch, or a
     * multi-type property or branch whose `number` variant carries it (see
     * retypeMultiTypeNumberVariant()). The narrowed type is read from $property, so this runs
     * after CompositionTypeTransfer::transfer().
     *
     * @param CompositionPropertyDecorator[] $compositionProperties
     *
     * @throws SchemaException
     */
    public function retypeForNarrowedType(
        PropertyInterface $property,
        array $compositionProperties,
    ): void {
        $typeNames = $property->getType()?->getNames() ?? [];

        if (!in_array('int', $typeNames, true)) {
            return;
        }

        $keepFloat = in_array('float', $typeNames, true);

        foreach ([$property, ...$compositionProperties] as $candidate) {
            $numberVariantTransfers = array_filter(
                $candidate->getDecorators(),
                static fn(PropertyDecoratorInterface $decorator): bool =>
                    $decorator instanceof PropertyTransferDecorator
                    && self::carriesIntToFloatCast($decorator->getProperty()),
            );

            if (!self::carriesIntToFloatCast($candidate) && $numberVariantTransfers === []) {
                continue;
            }

            // A branch is retyped on its own copy: a `$ref` branch is the shared property of the
            // referenced definition, retyping it in place would retype every other reference to it.
            if ($candidate instanceof CompositionPropertyDecorator) {
                $candidate->detachWrappedProperty();
            }

            if (self::carriesIntToFloatCast($candidate)) {
                $this->retypeNumberProperty($candidate, $keepFloat);
                continue;
            }

            foreach (self::detachNumberVariants($candidate) as $numberVariant) {
                $this->retypeMultiTypeNumberVariant($candidate, $numberVariant, $keepFloat);
            }
        }
    }

    /**
     * Replaces the transfer of every number variant of the multi-type $property by a transfer of a
     * copy of the variant, keeping the order of the decorators. The variant is shared with every
     * copy of the multi-type property (e.g. the definition a detached `$ref` branch was copied from),
     * so removing its cast in place would remove it there as well.
     *
     * @return PropertyInterface[] the copied number variants
     */
    private static function detachNumberVariants(PropertyInterface $property): array
    {
        $decorators = $property->getDecorators();
        $numberVariants = [];

        $property->filterDecorators(static fn(): bool => false);

        foreach ($decorators as $decorator) {
            if (
                $decorator instanceof PropertyTransferDecorator
                && self::carriesIntToFloatCast($decorator->getProperty())
            ) {
                $numberVariant = clone $decorator->getProperty();
                $numberVariants[] = $numberVariant;
                $decorator = new PropertyTransferDecorator($numberVariant);
            }

            $property->addDecorator($decorator);
        }

        return $numberVariants;
    }

    /**
     * Types a `number` property as int | float when one of its `if`, `then`, `else` or `not`
     * schemas declares `integer`, and retypes it and its schemas like an anyOf / oneOf with an
     * integer and a number branch (see retypeForNarrowedType()). These keywords don't narrow the
     * type of the property, but they validate the same value: casting an int to float before them
     * made a `{"type": "integer"}` schema reject every int (`then`) or accept it (`not`), as the
     * generated integer type check accepts an int only. Not casting gives the int to the schema;
     * the property is typed int | float as it stores the int it got.
     *
     * Only a `type` the schema declares itself counts: a schema which inherits the `number` of the
     * property keeps the float property. Accepting a float without a fractional part in the
     * integer type check instead (JSON Schema counts 1.0 as an integer) was rejected here: it
     * changes every integer property, and an int property would then have to store the float as
     * an int.
     *
     * A `not` whose schema accepts every int rejects every int, so the property hands out a float
     * only: the output type leaves the int out, while the input type keeps it, so an int reaches the
     * `not` and is rejected. Typing the input float as well was rejected: a caller without strict
     * types would pass 5 to the setter as 5.0, which the `not` accepts.
     *
     * @param CompositionPropertyDecorator[] $compositionProperties
     * @param bool $integersRejected whether the schemas reject every int (a `not` of a schema accepting every int)
     *
     * @throws SchemaException
     */
    public function retypeForIntegerSchemas(
        PropertyInterface $property,
        array $compositionProperties,
        bool $integersRejected = false,
    ): void {
        $declaredTypeNames = DeclaredTypeNames::ofProperty($property) ?? [];
        $type = $property->getType();

        if (
            !in_array('float', $declaredTypeNames, true)
            || in_array('int', $declaredTypeNames, true)
            || $type === null
            || $type->getNames() !== ($property->getType(true)?->getNames() ?? [])
        ) {
            return;
        }

        $hasIntegerSchema = array_filter(
            $compositionProperties,
            static fn(CompositionPropertyDecorator $branch): bool =>
                in_array('int', DeclaredTypeNames::ofBranch($branch) ?? [], true),
        ) !== [];

        if (!$hasIntegerSchema) {
            return;
        }

        $typeNames = array_values(array_unique(array_merge(['int'], $type->getNames())));
        $property->setType(
            new PropertyType($typeNames, $type->isNullable()),
            new PropertyType(
                $integersRejected
                    ? array_values(array_diff($typeNames, ['int']))
                    : $typeNames,
                $type->isNullable(),
            ),
        );

        $this->retypeForNarrowedType($property, $compositionProperties);
    }

    private static function carriesIntToFloatCast(PropertyInterface $property): bool
    {
        return array_filter(
            $property->getDecorators(),
            static fn(PropertyDecoratorInterface $decorator): bool => $decorator instanceof IntToFloatCastDecorator,
        ) !== [];
    }

    /**
     * @param bool $keepFloat true to retype to `int | float`, false to retype to `int`
     *
     * @throws SchemaException
     */
    private function retypeNumberProperty(
        PropertyInterface $candidate,
        bool $keepFloat,
    ): void {
        $numberKeywords = $keepFloat ? [] : $this->getNumberKeywords($candidate);

        self::removeIntToFloatCast($candidate);
        $candidate->filterValidators(
            static fn(Validator $validator): bool =>
                !($validator->getValidator() instanceof TypeCheckInterface)
                && !in_array($validator->getSourceKey(), $numberKeywords, true),
        );

        if ($keepFloat) {
            // The integer type check modifier skips a property whose type check already accepts
            // an int, so it adds nothing next to this one.
            $candidate->addValidator(
                (new MultiTypeCheckValidator(
                    ['int', 'float'],
                    $candidate,
                    $this->schemaProcessor->getGeneratorConfiguration()->isImplicitNullAllowed()
                        && !$candidate->isRequired(),
                ))->withJsonPointer($candidate->getJsonSchema()->getPointer() . '/type'),
                2,
            );
        }

        $this->applyIntegerTypeModifiers($candidate, $keepFloat);
        NumericLiteral::rebuildLiteralValidators($candidate);
        self::restoreIntegerDefault($candidate);
    }

    /**
     * A multi-type property (`"type": ["number", ...]`) carries no cast itself: the cast sits on
     * its number variant, which the multi-type property reaches through a
     * PropertyTransferDecorator, while the validators of every variant were copied onto the
     * multi-type property, and one MultiTypeCheckValidator checks all declared types. The cast is
     * removed from the variant, and the type check is rebuilt with `int` in place of `float` (or
     * next to it, for `int | float`), keeping the other declared types. For `int` only, the copied
     * number validators are removed from the multi-type property as well. Replacing the check with
     * an int-only check was rejected: `["number", "string"]` narrowed by an `integer` and a
     * `string` branch has to keep accepting strings. The integer type modifiers then build the
     * range keywords for an int; their type check modifier adds nothing, as the rebuilt check
     * already accepts `int`.
     *
     * @param bool $keepFloat true to retype the variant to `int | float`, false to retype it to `int`
     *
     * @throws SchemaException
     */
    private function retypeMultiTypeNumberVariant(
        PropertyInterface $multiTypeProperty,
        PropertyInterface $numberVariant,
        bool $keepFloat,
    ): void {
        $numberKeywords = $keepFloat ? [] : $this->getNumberKeywords($multiTypeProperty);
        $replacementTypeNames = $keepFloat ? ['int', 'float'] : ['int'];
        $multiTypeChecks = [];

        foreach ($multiTypeProperty->getValidators() as $validator) {
            if ($validator->getValidator() instanceof MultiTypeCheckValidator) {
                $multiTypeChecks[] = $validator;
            }
        }

        self::removeIntToFloatCast($numberVariant);
        $multiTypeProperty->filterValidators(
            static fn(Validator $validator): bool =>
                !($validator->getValidator() instanceof MultiTypeCheckValidator)
                && !in_array($validator->getSourceKey(), $numberKeywords, true),
        );

        foreach ($multiTypeChecks as $multiTypeCheck) {
            $multiTypeProperty->addValidator(
                $multiTypeCheck->getValidator()->withTypes(array_values(array_unique(array_merge(...array_map(
                    static fn(string $typeName): array => $typeName === 'float' ? $replacementTypeNames : [$typeName],
                    $multiTypeCheck->getValidator()->getTypes(),
                ))))),
                $multiTypeCheck->getPriority(),
            );
        }

        $this->applyIntegerTypeModifiers($multiTypeProperty, $keepFloat);
        NumericLiteral::rebuildLiteralValidators($multiTypeProperty);
        self::restoreIntegerDefault($multiTypeProperty);
    }

    /**
     * Gives a retyped property the integer default the schema declares back, after the number had
     * cast it to float: an int property can't hold the float, and an int | float property hands
     * out an int input as provided, so the default stays the int as well. A default the schema
     * declares as a float is kept by an int | float property (it hands out the input 5.0 as the
     * float as well), while an int property holds an integral float default as the int: keeping
     * the float was rejected, the int property rejected its own default.
     */
    private static function restoreIntegerDefault(PropertyInterface $property): void
    {
        // The default is fitted from the value the schema declares, which is kept by the default of the property:
        // reading it from the schema of the property was rejected, next to a `$ref` the schema holds the siblings only,
        // so a default declared by the definition stayed the float, which the int property rejected.
        $defaultValue = DefaultValue::assignedTo($property);

        if ($defaultValue !== null) {
            $property->setDefaultValue(NumericLiteral::fitDefault($property, $defaultValue));
        }
    }

    /**
     * The keywords the draft registers validators for on the `number` type
     *
     * @return string[]
     */
    private function getNumberKeywords(PropertyInterface $property): array
    {
        $builtDraft = $this->schemaProcessor->getGeneratorConfiguration()->getBuiltDraft($property->getJsonSchema());

        // getCoveredTypes() returns the requested type next to 'any', or throws for a draft which
        // doesn't define it, so the number type is always found.
        $numberTypes = array_filter(
            $builtDraft->getCoveredTypes('number'),
            static fn(Type $coveredType): bool => $coveredType->getType() === 'number',
        );

        return array_values(array_filter(array_keys(reset($numberTypes)->getModifiers()), is_string(...)));
    }

    private static function removeIntToFloatCast(PropertyInterface $property): void
    {
        $property->filterDecorators(
            static fn(PropertyDecoratorInterface $decorator): bool => !($decorator instanceof IntToFloatCastDecorator),
        );
    }

    /**
     * Runs the draft's `integer` modifiers for the int the property holds now. An `int | float` property keeps every
     * number as provided, like a type list of `integer` and `number`, so the cast of an integral float to int the
     * modifiers add is removed again. Keeping it was rejected: the property stored 1 for the input 1.0 behind its
     * `int | float` type hint, and the value equal to an allowed 1.0 differed from the allowed value.
     *
     * @param bool $keepFloat true for a property retyped to `int | float`, false for `int`
     *
     * @throws SchemaException
     */
    private function applyIntegerTypeModifiers(PropertyInterface $property, bool $keepFloat): void
    {
        $propertySchema = $property->getJsonSchema();

        (new PropertyFactory())->applyTypeModifiers(
            $this->schemaProcessor,
            $this->schema,
            $property,
            $propertySchema->withJson(array_merge($propertySchema->getJson(), ['type' => 'integer'])),
        );

        if ($keepFloat) {
            $property->filterDecorators(
                static fn(PropertyDecoratorInterface $decorator): bool =>
                    !($decorator instanceof IntegralFloatToIntCastDecorator),
            );
        }
    }
}
