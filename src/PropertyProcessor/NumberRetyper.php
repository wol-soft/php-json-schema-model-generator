<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor;

use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\DeclaredTypeNames;
use PHPModelGenerator\Model\Validator\MultiTypeCheckValidator;
use PHPModelGenerator\Model\Validator\TypeCheckInterface;
use PHPModelGenerator\Model\Validator\TypeCheckValidator;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;
use PHPModelGenerator\Utils\NumericLiteral;

/**
 * Retypes a `number` property once it is known to hold an int (`int`) or an int as well as a float (`int | float`):
 * the type check of the property is rebuilt for the narrowed type, and an integer default the schema declares is
 * restored. Nothing else depends on the narrowed type: the property casts a number by the type it has when the code
 * is rendered (see NumericCastDecorator), and the type checks and range keywords judge a number by its value (see
 * TypeCheck and NumberGuard), so the range keywords of the number apply to an int as they are, and the branches of
 * the composition validate the number in the form the property stores it.
 *
 * Rejected alternatives:
 * - Dropping the type check without a replacement: an anyOf narrowed to int by an `integer` and a `string` branch
 *   would then accept strings, since the string branch no longer meets a declared-type check.
 * - Keeping the `float` type check: it accepts every int, but its message (`requires 'float'`) names a type the
 *   property no longer has, and a property narrowed to int accepted a float with a fractional part.
 */
class NumberRetyper
{
    public function __construct(private readonly SchemaProcessor $schemaProcessor)
    {}

    /**
     * Retypes $property once its compositions or a merge narrowed its type to include `int`: a number property
     * (`float` type check) gets an `int` or an `int | float` type check, a type list holding `number` gets `int` in
     * place of `float` (or next to it, for `int | float`), keeping its other types. Replacing the check of a type list
     * with an int-only check was rejected: `["number", "string"]` narrowed by an `integer` and a `string` branch has
     * to keep accepting strings. The narrowed type is read from $property, so this runs after
     * CompositionTypeTransfer::transfer().
     *
     * A merge (PropertyMerger) removes every type check of the property and adds the check of the narrowed type
     * itself, so no number check is left to replace.
     *
     * An integer `default` of the retyped property stays the int the schema declares. For a composition the draft
     * runs DefaultValueModifier after the composition modifiers, so the property already accepts an int when its
     * default is applied. A merge narrows a property whose default was already converted to float, so a retyped
     * property gets its integer default back (see restoreIntegerDefault()), also when no number check was replaced.
     */
    public function retypeForNarrowedType(PropertyInterface $property): void
    {
        $typeNames = $property->getType()?->getNames() ?? [];

        if (!in_array('int', $typeNames, true)) {
            return;
        }

        $replacementTypeNames = in_array('float', $typeNames, true) ? ['int', 'float'] : ['int'];
        $numberChecks = array_filter(
            $property->getValidators(),
            static fn(Validator $validator): bool => $validator->getValidator() instanceof TypeCheckInterface
                && in_array('float', $validator->getValidator()->getTypes(), true)
                && !in_array('int', $validator->getValidator()->getTypes(), true),
        );

        $property->filterValidators(
            static fn(Validator $validator): bool => !in_array($validator, $numberChecks, true),
        );

        foreach ($numberChecks as $numberCheck) {
            $property->addValidator(
                $this->buildRetypedCheck($property, $numberCheck, $replacementTypeNames),
                $numberCheck->getPriority(),
                $numberCheck->getSourceKey(),
            );
        }

        self::restoreIntegerDefault($property);
    }

    /**
     * Types a `number` property as int | float when one of its `if`, `then`, `else` or `not` schemas declares
     * `integer`, like an anyOf / oneOf with an integer and a number branch (see retypeForNarrowedType()). These
     * keywords don't narrow the type of the property, but they tell an int from other numbers, so the property holds
     * the int it gets as provided instead of casting it to float.
     *
     * Only a `type` the schema declares itself counts: a schema which inherits the `number` of the property keeps the
     * float property.
     *
     * A `not` whose schema accepts every int rejects every int, so the property hands out a float only: the output type
     * leaves the int out, while the input type keeps it like for every other integer schema, so an int reaches the
     * `not` as provided and is rejected. The `not` judges a number by its value, so it rejects the integral float 5.0
     * like the int 5. A property which another composition already narrowed to `int` keeps it, no value satisfies both.
     * Rejecting such a schema was ruled out: it may be a branch of an `anyOf` whose other branches are satisfiable.
     *
     * @param CompositionPropertyDecorator[] $compositionProperties
     * @param bool $integersRejected whether the schemas reject every int (a `not` of a schema accepting every int)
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
        $typeNamesWithoutInt = array_values(array_diff($typeNames, ['int']));
        $property->setType(
            new PropertyType($typeNames, $type->isNullable()),
            new PropertyType(
                $integersRejected && $typeNamesWithoutInt !== [] ? $typeNamesWithoutInt : $typeNames,
                $type->isNullable(),
            ),
        );

        $this->retypeForNarrowedType($property);
    }

    /**
     * The type check of $numberCheck with $replacementTypeNames in place of `float`: a single number check becomes
     * an `int` check, or an `int | float` check, a type list keeps its other types.
     *
     * @param string[] $replacementTypeNames
     */
    private function buildRetypedCheck(
        PropertyInterface $property,
        Validator $numberCheck,
        array $replacementTypeNames,
    ): TypeCheckInterface {
        $typeCheck = $numberCheck->getValidator();

        if ($typeCheck instanceof MultiTypeCheckValidator) {
            return $typeCheck->withTypes(array_values(array_unique(array_merge(...array_map(
                static fn(string $typeName): array => $typeName === 'float' ? $replacementTypeNames : [$typeName],
                $typeCheck->getTypes(),
            )))));
        }

        $allowImplicitNull = $this->schemaProcessor->getGeneratorConfiguration()->isImplicitNullAllowed()
            && !$property->isRequired();

        $retypedCheck = count($replacementTypeNames) === 1
            ? new TypeCheckValidator('int', $property, $allowImplicitNull)
            : new MultiTypeCheckValidator($replacementTypeNames, $property, $allowImplicitNull);

        return $retypedCheck->withJsonPointer($typeCheck->getJsonPointer());
    }

    /**
     * Gives a retyped property the integer default the schema declares back, after the number had converted it to
     * float: an int property can't hold the float, and an int | float property hands out an int input as provided, so
     * the default stays the int as well. A default the schema declares as a float is kept by an int | float property
     * (it hands out the input 5.0 as the float as well), while an int property holds an integral float default as the
     * int: keeping the float was rejected, the int property rejected its own default.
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
}
