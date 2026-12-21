<?php

declare(strict_types=1);

namespace PHPModelGenerator\SchemaProcessor\PostProcessor\Internal;

use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Filter\TransformingFilterInterface;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\Validator\FilterValidator;
use PHPModelGenerator\Model\Validator\ForbiddenPatternPropertiesValidator;
use PHPModelGenerator\Model\Validator\PatternPropertiesValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\PropertyProcessor\Filter\FilterProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;
use PHPModelGenerator\Utils\NumericLiteral;
use PHPModelGenerator\Utils\PcrePattern;
use PHPModelGenerator\Utils\PropertyMerger;
use PHPModelGenerator\Utils\TypeNameFormatter;

class ExtendObjectPropertiesMatchingPatternPropertiesPostProcessor extends PostProcessor
{
    /**
     * @throws SchemaException
     */
    public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
    {
        $this->checkForbiddenPatternConflicts($schema);
        $this->applyPatternPropertiesTypeIntersection($schema, $generatorConfiguration);
        $this->applyPatternPropertiesDefaults($schema);
        $this->transferPatternPropertiesFilterToProperty($schema, $generatorConfiguration);
    }

    /**
     * The properties a pattern property applies to: every property except the internal ones. While this post processor
     * runs first no internal property (the additional and pattern property collections, the composition and
     * serialization helpers) exists yet, they are added by the post processors which run after it. Filtering them is
     * kept in case the order changes: an internal property whose name matches a pattern (e.g. the collection
     * 'patternProperties' and the pattern '^pattern') would otherwise be narrowed, filtered or fail the generation as
     * forbidden. Guarding every step on its own was rejected: the guards were unreachable branches, kept in sync by
     * hand (the filter transfer missed one).
     *
     * @return PropertyInterface[]
     */
    private function getMatchableProperties(Schema $schema): array
    {
        return array_filter(
            $schema->getProperties(),
            static fn(PropertyInterface $property): bool => !$property->isInternal(),
        );
    }

    /**
     * Detect contradictions between declared properties and boolean-false patternProperties patterns.
     *
     * If a property is declared in `properties` AND its name matches a pattern whose schema is
     * `false`, the schema is unsatisfiable: the property can never be provided without being
     * denied. Throw SchemaException at generation time so the developer sees the problem immediately.
     *
     * @throws SchemaException
     */
    private function checkForbiddenPatternConflicts(Schema $schema): void
    {
        $forbiddenValidators = array_filter(
            $schema->getBaseValidators(),
            static fn(PropertyValidatorInterface $validator): bool =>
                $validator instanceof ForbiddenPatternPropertiesValidator,
        );

        if (empty($forbiddenValidators)) {
            return;
        }

        foreach ($this->getMatchableProperties($schema) as $property) {
            /** @var ForbiddenPatternPropertiesValidator $forbiddenValidator */
            foreach ($forbiddenValidators as $forbiddenValidator) {
                if (
                    !preg_match(
                        PcrePattern::fromSchemaPattern($forbiddenValidator->getPattern()),
                        $property->getName(),
                    )
                ) {
                    continue;
                }

                throw new SchemaException(
                    sprintf(
                        "Property '%s' is declared in properties but forbidden by patternProperties"
                            . " pattern '%s' in file %s",
                        $property->getName(),
                        $forbiddenValidator->getPattern(),
                        $property->getJsonSchema()->getFile(),
                    ),
                    $property->getJsonSchema(),
                );
            }
        }
    }

    /**
     * For every root-declared property (present in the schema's top-level "properties" key) whose
     * name matches a patternProperties pattern that declares a "default", propagate that default
     * to the property when it has none, or verify agreement when it already has one.
     *
     * Branch-exclusive properties (transferred from composition branches via cloneTransferredProperty
     * and therefore absent from the root "properties" key) are excluded here; their pattern defaults
     * are applied earlier by checkRootBranchDefaultConflict so that the branch-default mechanism
     * applies them conditionally rather than unconditionally.
     *
     * Conflicts detected:
     *   - Two or more patterns match the same root property with different defaults.
     *   - A pattern default disagrees with an already-declared root property default.
     *
     * @throws SchemaException
     */
    private function applyPatternPropertiesDefaults(Schema $schema): void
    {
        $json = $schema->getJsonSchema()->getJson();

        if (!isset($json['patternProperties'])) {
            return;
        }

        // Only apply to properties explicitly declared in the root "properties" block.
        // Composition-transferred properties are handled by checkRootBranchDefaultConflict.
        // A numeric property name ("1000") is an integer key of the decoded JSON: cast back for the strict comparison.
        $rootPropertyNames = array_map(strval(...), array_keys($json['properties'] ?? []));

        foreach ($this->getMatchableProperties($schema) as $property) {
            if (!in_array($property->getName(), $rootPropertyNames, true)) {
                continue;
            }

            // Collect the default of every matching pattern.
            /** @var array<string, DefaultValue> $matchingPatternDefaults */
            $matchingPatternDefaults = [];

            foreach ($json['patternProperties'] as $pattern => $patternSchema) {
                // a numeric pattern ("1") is an integer key of the decoded JSON
                $pattern = (string) $pattern;

                if (!isset($patternSchema['default'])) {
                    continue;
                }

                if (!preg_match(PcrePattern::fromSchemaPattern($pattern), $property->getName())) {
                    continue;
                }

                $matchingPatternDefaults[$pattern] = DefaultValue::fromValue($patternSchema['default']);
            }

            if (empty($matchingPatternDefaults)) {
                continue;
            }

            $agreedPatternDefault = reset($matchingPatternDefaults);
            $conflictingPatternDefaults = array_filter(
                $matchingPatternDefaults,
                static fn(DefaultValue $patternDefault): bool =>
                    !$patternDefault->declaresSameValueAs($agreedPatternDefault),
            );

            if ($conflictingPatternDefaults !== []) {
                throw new SchemaException(
                    sprintf(
                        "Conflicting default values for property '%s' from multiple"
                            . ' patternProperties patterns in file %s: %s',
                        $property->getName(),
                        $schema->getJsonSchema()->getFile(),
                        implode(', ', array_map(
                            static fn(string $patternKey, DefaultValue $patternDefault): string =>
                                "'" . $patternKey . "'=" . $patternDefault->format(),
                            array_keys($matchingPatternDefaults),
                            array_values($matchingPatternDefaults),
                        )),
                    ),
                    $property->getJsonSchema(),
                );
            }

            $existingDefault = DefaultValue::assignedTo($property);

            if ($existingDefault !== null && !$existingDefault->declaresSameValueAs($agreedPatternDefault)) {
                throw new SchemaException(
                    sprintf(
                        "Conflicting default values for property '%s' from patternProperties"
                            . " in file %s: root=%s, pattern '%s'=%s",
                        $property->getName(),
                        $schema->getJsonSchema()->getFile(),
                        $existingDefault->format(),
                        array_key_first($matchingPatternDefaults),
                        $agreedPatternDefault->format(),
                    ),
                    $property->getJsonSchema(),
                );
            }

            // The pattern default is fitted to the type of the property like the default of the property itself:
            // the stated 5.0 of an `integer` is the int 5. Taking it over as stated was rejected: the int property
            // rejected its default 5.0.
            if ($existingDefault === null) {
                $schema->withOwnedProperty(
                    $property->getName(),
                    static fn(PropertyInterface $ownedProperty) => $ownedProperty->setDefaultValue(
                        NumericLiteral::fitDefault($ownedProperty, $agreedPatternDefault),
                    ),
                );
            }
        }
    }

    /**
     * For every declared/composition-transferred property whose name matches a patternProperties
     * pattern, intersect the property's type with the pattern's type constraint.
     *
     * patternProperties applies simultaneously with properties (allOf semantics), so the
     * effective type of a matching property is the intersection. An empty intersection means the
     * schema is unsatisfiable and a SchemaException is thrown.
     *
     * Properties with no type (truly untyped) and pattern validators with no type are skipped.
     *
     * @throws SchemaException
     */
    protected function applyPatternPropertiesTypeIntersection(
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
    ): void {
        $patternPropertiesValidators = array_filter(
            $schema->getBaseValidators(),
            static fn(PropertyValidatorInterface $validator): bool => $validator instanceof PatternPropertiesValidator,
        );

        if (empty($patternPropertiesValidators)) {
            return;
        }

        $merger = new PropertyMerger($generatorConfiguration);

        foreach ($this->getMatchableProperties($schema) as $property) {
            $propertyType = $property->getType(true);

            if ($propertyType === null) {
                continue;
            }

            /** @var PatternPropertiesValidator $patternPropertiesValidator */
            foreach ($patternPropertiesValidators as $patternPropertiesValidator) {
                if (
                    !preg_match(
                        PcrePattern::fromSchemaPattern($patternPropertiesValidator->getPattern()),
                        $property->getName(),
                    )
                ) {
                    continue;
                }

                $patternType = $this->resolvePatternTypeFromJson(
                    $schema->getJsonSchema()->getJson()['patternProperties'][$patternPropertiesValidator->getPattern()],
                    $generatorConfiguration,
                );

                if ($patternType === null) {
                    continue;
                }

                // The property is typed with the name of its class, which the type 'object' of the pattern doesn't
                // match. It holds nothing but objects, so a pattern which allows objects doesn't narrow it.
                if ($property->getNestedSchema() !== null && in_array('object', $patternType->getNames(), true)) {
                    continue;
                }

                $schema->withOwnedProperty(
                    $property->getName(),
                    static fn(PropertyInterface $ownedProperty) => $merger->applyTypeConstraint(
                        $ownedProperty,
                        $patternType,
                        sprintf(
                            "Property '%s' has type %s but the matching patternProperties pattern '%s' requires type"
                                . ' %s: these constraints are contradictory, making this schema unsatisfiable',
                            $ownedProperty->getName(),
                            TypeNameFormatter::fromPhpTypes($ownedProperty->getType(true)->getNames()),
                            $patternPropertiesValidator->getPattern(),
                            TypeNameFormatter::fromPhpTypes($patternType->getNames()),
                        ),
                        $patternPropertiesValidator->getSchemaProcessor(),
                        $patternPropertiesValidator->getJsonPointer() . '/type',
                    ),
                );
            }
        }
    }

    /**
     * Resolve the PHP-side PropertyType from a raw patternProperties JSON schema entry.
     *
     * Returns null when the schema has no 'type' key or when the pattern carries a transforming
     * filter (in that case the declared property type has already been replaced by the filter's
     * output type by transferPatternPropertiesFilterToProperty, so a JSON-level type comparison
     * would produce a false conflict).
     *
     * Non-transforming filters (e.g. trim, notEmpty) do not change the PHP type and are not a
     * reason to skip the intersection check.
     */
    private function resolvePatternTypeFromJson(
        array $patternJson,
        GeneratorConfiguration $generatorConfiguration,
    ): ?PropertyType {
        if (!isset($patternJson['type'])) {
            return null;
        }

        // A transforming filter changes the PHP type of the property (e.g. string → DateTime).
        // Skip the intersection only when at least one filter in the pattern is transforming.
        if ($this->patternHasTransformingFilter($patternJson, $generatorConfiguration)) {
            return null;
        }

        /** @var string|string[] $rawType */
        $rawType = $patternJson['type'];
        $typeNames = is_array($rawType) ? $rawType : [$rawType];

        $phpTypeMap = [
            'integer' => 'int',
            'number'  => 'float',
            'boolean' => 'bool',
        ];

        $phpNames = array_map(
            static fn(string $typeName): string => $phpTypeMap[$typeName] ?? $typeName,
            array_filter($typeNames, static fn(string $typeName): bool => $typeName !== 'null'),
        );

        if (empty($phpNames)) {
            return null;
        }

        $nullable = in_array('null', $typeNames, true) ? true : null;

        return new PropertyType(array_values($phpNames), $nullable);
    }

    /**
     * Returns true if the pattern JSON contains at least one transforming filter.
     */
    private function patternHasTransformingFilter(
        array $patternJson,
        GeneratorConfiguration $generatorConfiguration,
    ): bool {
        if (!isset($patternJson['filter'])) {
            return false;
        }

        foreach (FilterProcessor::normalizeFilterList($patternJson['filter']) as $filterToken) {
            if (is_array($filterToken)) {
                $filterToken = $filterToken['filter'] ?? '';
            }

            if ($generatorConfiguration->getFilter((string) $filterToken) instanceof TransformingFilterInterface) {
                return true;
            }
        }

        return false;
    }

    /**
     * The filter of a matching pattern property applies to the declared property for every value. A property which is
     * filtered already (by its own declaration, by a branch of a composition - also only while the branch is active -
     * or by another matching pattern property) would be filtered more than once: the filters of a property have no
     * defined order, the schema is rejected.
     *
     * @throws SchemaException
     */
    private function assertNotFilteredYet(
        Schema $schema,
        PropertyInterface $property,
        string | array $patternFilter,
    ): void {
        $filterValidators = FilterValidator::of($property);

        if ($filterValidators === []) {
            return;
        }

        $patternFilterToken = FilterProcessor::normalizeFilterList($patternFilter)[0];

        throw new SchemaException(
            sprintf(
                "Property '%s' is filtered more than once ('%s', '%s') in file %s:"
                    . ' filters of the same property have no defined order',
                $property->getName(),
                $filterValidators[0]->getFilter()->getToken(),
                is_array($patternFilterToken) ? ($patternFilterToken['filter'] ?? '') : $patternFilterToken,
                $schema->getJsonSchema()->getFile(),
            ),
            $property->getJsonSchema(),
        );
    }

    /**
     * @throws SchemaException
     */
    protected function transferPatternPropertiesFilterToProperty(
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
    ): void {
        $patternPropertiesValidators = array_filter(
            $schema->getBaseValidators(),
            static fn(PropertyValidatorInterface $validator): bool => $validator instanceof PatternPropertiesValidator
        );

        if (empty($patternPropertiesValidators)) {
            return;
        }

        foreach ($this->getMatchableProperties($schema) as $property) {
            /** @var PatternPropertiesValidator $patternPropertiesValidator */
            foreach ($patternPropertiesValidators as $patternPropertiesValidator) {
                if (
                    !preg_match(
                        PcrePattern::fromSchemaPattern($patternPropertiesValidator->getPattern()),
                        $property->getName(),
                    )
                ) {
                    continue;
                }
                if (
                    !isset(
                        $schema->getJsonSchema()->getJson()
                        ['patternProperties']
                        [$patternPropertiesValidator->getPattern()]
                        ['filter'],
                    )
                ) {
                    continue;
                }

                $patternFilter = $schema->getJsonSchema()->getJson()
                    ['patternProperties']
                    [$patternPropertiesValidator->getPattern()]
                    ['filter'];

                // The owned property, not $property: a filter transferred by a previously matching pattern was added
                // to the copy of a shared property, which the check must see.
                $schema->withOwnedProperty(
                    $property->getName(),
                    function (PropertyInterface $ownedProperty) use (
                        $schema,
                        $generatorConfiguration,
                        $patternPropertiesValidator,
                        $patternFilter,
                    ): void {
                        $this->assertNotFilteredYet($schema, $ownedProperty, $patternFilter);

                        (new FilterProcessor())->process(
                            $ownedProperty,
                            $patternFilter,
                            $generatorConfiguration,
                            $schema,
                            // The property itself never declared a 'filter' keyword — it was
                            // dynamically discovered as matching the pattern — so point to the
                            // patternProperties branch that actually declared the filter.
                            $patternPropertiesValidator->getJsonPointer() . '/filter',
                        );
                    },
                );
            }
        }
    }
}
