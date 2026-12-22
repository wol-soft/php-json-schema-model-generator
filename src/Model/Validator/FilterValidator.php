<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Filter\IncompatibleFilterException;
use PHPModelGenerator\Exception\Filter\InvalidFilterValueException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Filter\FilterInterface;
use PHPModelGenerator\Filter\TransformingFilterInterface;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Utils\FilterReflection;
use PHPModelGenerator\Utils\RenderHelper;
use PHPModelGenerator\Utils\TypeCheck;
use PHPModelGenerator\Utils\TypeConverter;
use PHPModelGenerator\Utils\TypeNameFormatter;
use ReflectionException;

class FilterValidator extends PropertyTemplateValidator
{
    private bool $executed = true;

    /**
     * @throws SchemaException
     * @throws ReflectionException
     */
    public function __construct(
        GeneratorConfiguration $generatorConfiguration,
        protected FilterInterface $filter,
        PropertyInterface $property,
        protected array $filterOptions = [],
        private readonly ?TransformingFilterInterface $transformingFilter = null,
    ) {
        $this->isResolved = true;

        $acceptedTypes = FilterReflection::getAcceptedTypes($this->filter, $property);

        $this->transformingFilter !== null
            ? $this->validateFilterCompatibilityWithTransformedType(
                $acceptedTypes,
                $this->transformingFilter,
                $property,
            )
            : $this->runCompatibilityCheck($acceptedTypes, $property);

        parent::__construct(
            $property,
            DIRECTORY_SEPARATOR . 'Validator' . DIRECTORY_SEPARATOR . 'Filter.phptpl',
            [
                'skipTransformedValuesCheck' => $this->transformingFilter !== null ? '!$transformationFailed' : '',
                'isTransformingFilter' => $this->filter instanceof TransformingFilterInterface,
                // Positive type guard: the filter only executes when the value's runtime type
                // matches one of the acceptedTypes. Non-matching values skip the filter entirely
                // (the && short-circuits before the filter function is called).
                // Empty acceptedTypes means "run for all types" — no guard needed.
                'typeCheck' => !empty($acceptedTypes)
                    ? TypeCheck::buildCompound($acceptedTypes)
                    : '',
                'filterClass' => $this->filter->getFilter()[0],
                'filterMethod' => $this->filter->getFilter()[1],
                'filterInput' => '$value',
                'filterOptions' => RenderHelper::varExportArray($this->filterOptions),
                'filterValueValidator' => new PropertyValidator(
                    $property,
                    '',
                    InvalidFilterValueException::class,
                    [$this->filter->getToken(), '&$filterException'],
                ),
                'viewHelper' => new RenderHelper($generatorConfiguration),
            ],
            IncompatibleFilterException::class,
            [$this->filter->getToken()],
        );
    }

    /**
     * Also propagate the pointer to the embedded filterValueValidator, since
     * InvalidFilterValueException is thrown by that nested validator, not by $this directly.
     */
    public function withJsonPointer(string $jsonPointer): static
    {
        $clone = parent::withJsonPointer($jsonPointer);
        $clone->templateValues['filterValueValidator'] = $clone->templateValues['filterValueValidator']
            ->withJsonPointer($jsonPointer);

        return $clone;
    }

    /**
     * Returns a copy which hands the filter the value of $inputConversion, an expression of `$value`, instead of the
     * validated value itself. Only the filter call receives the converted value: the validators before the filter
     * validate the value as provided, and a failing filter reports it as provided.
     */
    public function withInputConversion(string $inputConversion): static
    {
        $clone = clone $this;
        $clone->templateValues['filterInput'] = $inputConversion;

        return $clone;
    }

    /**
     * Track if a transformation failed. If a transformation fails don't execute subsequent filter as they'd fail with
     * an invalid type
     */
    public function getValidatorSetUp(): string
    {
        return $this->executed && $this->filter instanceof TransformingFilterInterface
            ? '$transformationFailed = false;'
            : '';
    }

    /**
     * Returns a copy which keeps describing the filter but is not rendered into the validation code.
     *
     * Used for a property which receives the filtered value from the branch of a composition that owns
     * the filter. The property still has to expose the filter: the output type of a transforming filter
     * and its serializer are derived from the FilterValidators of a property. Deleting the validator
     * instead would lose both, keeping it executed would run the filter outside of its branch.
     */
    public function withoutExecution(): static
    {
        $clone = clone $this;
        $clone->executed = false;

        return $clone;
    }

    public function isExecuted(): bool
    {
        return $this->executed;
    }

    /**
     * Identifies the filter including its options: two declarations of the same filter with different options
     * transform (and serialize) differently. The identifier is rendered into the generated code (the source of a
     * branch filtered value), so the options are represented by their hash instead of their JSON representation.
     */
    public function getIdentifier(): string
    {
        return $this->filterOptions === []
            ? $this->filter->getToken()
            : $this->filter->getToken() . '_' . md5((string) json_encode($this->filterOptions));
    }

    /**
     * The transforming filters which branches of compositions execute for the property (see withoutExecution()),
     * distinct by filter and options.
     *
     * @return FilterValidator[]
     */
    public static function branchTransformingFiltersOf(PropertyInterface $property): array
    {
        $filterValidators = [];

        foreach (self::of($property) as $filterValidator) {
            if (
                !$filterValidator->isExecuted()
                && $filterValidator->getFilter() instanceof TransformingFilterInterface
            ) {
                $filterValidators[$filterValidator->getIdentifier()] ??= $filterValidator;
            }
        }

        return array_values($filterValidators);
    }

    /**
     * Whether the property has to remember which filter produced the value it holds. Several transforming filters
     * of branches (or one filter with different options) can produce values of the same type, the serializer can't
     * tell them apart by the type of the value.
     */
    public static function requiresSourceTracking(PropertyInterface $property): bool
    {
        return count(self::branchTransformingFiltersOf($property)) > 1;
    }

    /**
     * @return FilterValidator[] The filters of the property, executed or not, in the order of the validators
     */
    public static function of(PropertyInterface $property): array
    {
        $filterValidators = [];

        foreach ($property->getValidators() as $wrapper) {
            if ($wrapper->getValidator() instanceof self) {
                $filterValidators[] = $wrapper->getValidator();
            }
        }

        return $filterValidators;
    }

    /**
     * Make sure the filter is only executed if a non-transformed value is provided.
     * This is required as a setter (eg. for a string property which is modified by the DateTime filter into a DateTime
     * object) also accepts a transformed value (in this case a DateTime object).
     * If transformed values are provided neither filters defined before the transforming filter in the filter chain nor
     * the transforming filter must be executed as they are only compatible with the original value
     *
     * @throws ReflectionException
     * @throws SchemaException
     */
    public function addTransformedCheck(TransformingFilterInterface $filter, PropertyInterface $property): self
    {
        $returnTypeNames = FilterReflection::getReturnTypeNames($filter, $property);
        $acceptedTypes = FilterReflection::getAcceptedTypes($filter, $property);
        $nonAccepted = array_values(array_diff($returnTypeNames, $acceptedTypes));

        if (!empty($nonAccepted)) {
            $this->templateValues['skipTransformedValuesCheck'] = TypeCheck::buildNegatedCompound($nonAccepted);
        }

        return $this;
    }

    /**
     * Check if the given filter is compatible with the base type of the property defined in the schema.
     *
     * A filter is compatible when:
     * - it accepts all types (empty acceptedTypes derived from callable's first parameter type hint), or
     * - the property is untyped (any non-empty acceptedTypes has overlap with the infinite type space), or
     * - the property's types have at least one overlap with the filter's acceptedTypes.
     *
     * Only a complete zero overlap on a typed property is an error, because the filter could never
     * execute under any circumstances. Partial overlap is fine: the runtime typeCheck guard in the
     * generated code already skips the filter for non-matching value types.
     *
     * Type source: only an explicit 'type' key in the schema JSON is used for the check,
     * not $property->getType() — the resolved type may be widened by composition modifiers
     * (allOf, anyOf, oneOf) via deferred CompositionTypeTransfer callbacks, making it unreliable
     * at FilterValidator construction time. When no direct 'type' is declared, the effective
     * input type space would require full composition branch analysis to determine; the
     * filter's runtime type guard handles non-matching types, so the static check is skipped.
     * Skipping when there is no direct type declaration is order-independent and avoids
     * false-positive incompatibility errors regardless of which modifier ran first.
     *
     * @param string[] $acceptedTypes Pre-computed accepted types of the filter.
     *
     * @throws SchemaException
     */
    private function runCompatibilityCheck(array $acceptedTypes, PropertyInterface $property): void
    {
        if (empty($acceptedTypes)) {
            return;
        }

        if ($property->getNestedSchema() !== null) {
            $typeNames  = ['object'];
            $isNullable = false;
        } else {
            // Prefer the schema-declared type for the overlap check rather than $property->getType():
            // composition modifiers widen the resolved type with branch types via deferred
            // CompositionTypeTransfer callbacks — reading getType() here may return a wider type than
            // the schema-declared input type, producing false-positive compatibility results.
            $schemaJson  = $property->getJsonSchema()->getJson();
            $schemaType  = $schemaJson['type'] ?? null;

            if (is_string($schemaType) && $schemaType !== 'any') {
                // Single-string schema type: derive the PHP type name directly from the declaration.
                $typeNames  = [TypeConverter::jsonSchemaToPHP($schemaType)];
                $isNullable = $property->getType()?->isNullable() ?? false;
            } elseif ($property->getType() === null || $schemaType === null) {
                // No direct type declaration in the schema JSON: the property is either
                // unconstrained (any value is valid input) or its effective input type is
                // determined by composition branch constraints. Analysing composition branches
                // to derive the effective type is out of scope for this check — the filter's
                // runtime type guard handles non-matching types at execution time.
                // Exception: allOf branches with 'type' keywords narrow the set of values
                // that can legally reach the filter. When the intersection of those type sets
                // has no overlap with the filter's accepted types, the filter is unreachable.
                $this->detectDeadFilterViaAllOfConstraints($acceptedTypes, $property, $schemaJson);
                return;
            } else {
                $typeNames  = $property->getType()->getNames();
                $isNullable = $property->getType()->isNullable() ?? false;
            }
        }

        $hasOverlap = !empty(array_intersect($typeNames, $acceptedTypes))
            || ($isNullable && in_array('null', $acceptedTypes, true));

        if (!$hasOverlap) {
            throw new SchemaException(
                sprintf(
                    "Filter '%s' is not compatible with property type %s for property '%s' in file %s",
                    $this->filter->getToken(),
                    TypeNameFormatter::fromPhpTypes(array_merge($typeNames, $isNullable ? ['null'] : [])),
                    $property->getName(),
                    $property->getJsonSchema()->getFile(),
                ),
                $property->getJsonSchema(),
            );
        }
    }

    /**
     * Check if the given filter is compatible with the result of the given transformation filter.
     *
     * All parts of the transformed output (including null when nullable) must be accepted by
     * the subsequent filter. Any unhandled return type is an error.
     *
     * @param string[] $filterAcceptedTypes Pre-computed accepted types of the current filter.
     *
     * @throws ReflectionException
     * @throws SchemaException
     */
    private function validateFilterCompatibilityWithTransformedType(
        array $filterAcceptedTypes,
        TransformingFilterInterface $transformingFilter,
        PropertyInterface $property,
    ): void {
        $returnTypeNames = FilterReflection::getReturnTypeNames($transformingFilter, $property);
        $returnNullable = FilterReflection::isReturnNullable($transformingFilter);

        if (empty($returnTypeNames) && !$returnNullable) {
            // Return type is mixed or null-only — subsequent filter must accept all types.
            if (!empty($filterAcceptedTypes)) {
                throw new SchemaException(
                    sprintf(
                        "Filter '%s' is not compatible with the unconstrained output of"
                            . " transforming filter '%s' for property '%s' in file %s:"
                            . ' not all types are accepted',
                        $this->filter->getToken(),
                        $transformingFilter->getToken(),
                        $property->getName(),
                        $property->getJsonSchema()->getFile(),
                    ),
                    $property->getJsonSchema(),
                );
            }

            return;
        }

        if (empty($filterAcceptedTypes)) {
            // Next filter accepts everything — always compatible.
            return;
        }

        // All parts of the return type must be handled by the next filter's accepted types.
        $allReturnTypes = $returnNullable
            ? array_merge($returnTypeNames, ['null'])
            : $returnTypeNames;
        $unhandled = array_diff($allReturnTypes, $filterAcceptedTypes);

        if (!empty($unhandled)) {
            $displayTypes = $returnNullable
                ? array_merge(['null'], $returnTypeNames)
                : $returnTypeNames;

            throw new SchemaException(
                sprintf(
                    "Filter '%s' is not compatible with transformed property type %s for property '%s' in file %s",
                    $this->filter->getToken(),
                    TypeNameFormatter::fromPhpTypes($displayTypes),
                    $property->getName(),
                    $property->getJsonSchema()->getFile(),
                ),
                $property->getJsonSchema(),
            );
        }
    }

    public function getFilter(): FilterInterface
    {
        return $this->filter;
    }

    public function getFilterOptions(): array
    {
        return $this->filterOptions;
    }

    /**
     * Detect a dead filter caused by allOf type constraints that fully exclude the filter's
     * accepted input types.
     *
     * When allOf branches narrow the effective input type to a set that has no overlap with
     * the filter's accepted types, the filter can never fire under any valid input — it is
     * unreachable regardless of the runtime value.
     *
     * Only allOf branches that declare a 'type' keyword contribute to the narrowed type set;
     * branches without 'type' impose no type constraint and are ignored. The effective type
     * is the intersection of all contributing branch type sets (allOf requires every branch
     * to pass, so only values matching all declared types can reach the filter).
     *
     * When the intersection is empty (contradictory branch types), the check is skipped —
     * composition validation reports the contradiction independently.
     *
     * @param string[]             $acceptedTypes PHP type names accepted by the filter.
     * @param array<string, mixed> $schemaJson    Raw JSON of the property's schema.
     *
     * @throws SchemaException
     */
    private function detectDeadFilterViaAllOfConstraints(
        array $acceptedTypes,
        PropertyInterface $property,
        array $schemaJson,
    ): void {
        $allOfBranches = $schemaJson['allOf'] ?? null;
        if (!is_array($allOfBranches) || empty($allOfBranches)) {
            return;
        }

        // Collect PHP type names from branches that declare a 'type' keyword.
        $constraintSets = [];
        foreach ($allOfBranches as $branch) {
            if (!is_array($branch) || !array_key_exists('type', $branch)) {
                continue;
            }

            $branchTypes = is_array($branch['type']) ? $branch['type'] : [$branch['type']];
            $constraintSets[] = array_values(array_map(
                static fn(string $typeName): string => TypeConverter::jsonSchemaToPHP($typeName),
                $branchTypes,
            ));
        }

        if (empty($constraintSets)) {
            return; // No type constraints in any allOf branch; cannot determine effective type.
        }

        // Effective type = intersection of all constrained type sets (allOf: all must pass).
        $effectiveTypes = array_shift($constraintSets);
        foreach ($constraintSets as $typeSet) {
            $effectiveTypes = array_values(array_intersect($effectiveTypes, $typeSet));
        }

        if (empty($effectiveTypes)) {
            // Contradictory constraints produce an empty effective type set; the schema is
            // already invalid — let composition validation report the contradiction.
            return;
        }

        if (!empty(array_intersect($effectiveTypes, $acceptedTypes))) {
            return; // Overlap exists; the filter can fire for at least some valid values.
        }

        throw new SchemaException(
            sprintf(
                "Filter '%s' on property '%s' in file %s can never be executed:"
                    . ' the allOf type constraints %s exclude all input types accepted by the filter %s',
                $this->filter->getToken(),
                $property->getName(),
                $property->getJsonSchema()->getFile(),
                TypeNameFormatter::fromPhpTypes($effectiveTypes),
                TypeNameFormatter::fromPhpTypes($acceptedTypes),
            ),
            $property->getJsonSchema(),
        );
    }
}
