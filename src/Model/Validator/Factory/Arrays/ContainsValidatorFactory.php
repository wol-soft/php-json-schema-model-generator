<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Factory\Arrays;

use PHPModelGenerator\Exception\Arrays\ContainsException;
use PHPModelGenerator\Exception\Arrays\MaxContainsException;
use PHPModelGenerator\Exception\Arrays\MinContainsException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\ArrayContainsValidator;
use PHPModelGenerator\Model\Validator\Factory\AbstractValidatorFactory;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\PropertyProcessor\PropertyFactory;
use PHPModelGenerator\SchemaProcessor\SchemaProcessor;

class ContainsValidatorFactory extends AbstractValidatorFactory
{
    /**
     * @param bool $supportMinMaxContains minContains and maxContains are keywords of the draft (from Draft 2019-09 on)
     * @param bool $evaluatesItems the items the subschema matches count as evaluated for unevaluatedItems (from
     *                             Draft 2020-12 on; Draft 2019-09 gives `contains` no annotation)
     */
    public function __construct(
        private readonly bool $supportMinMaxContains = true,
        private readonly bool $evaluatesItems = false,
    ) {}

    public function evaluatesItems(): bool
    {
        return $this->evaluatesItems;
    }

    /**
     * @throws SchemaException
     */
    public function modify(
        SchemaProcessor $schemaProcessor,
        Schema $schema,
        PropertyInterface $property,
        JsonSchema $propertySchema,
    ): void {
        $json = $propertySchema->getJson();

        if (!isset($json[$this->key])) {
            return;
        }

        $countMatches = $this->supportMinMaxContains &&
            (array_key_exists('minContains', $json) || array_key_exists('maxContains', $json));

        if ($countMatches) {
            $this->checkMatchCountBounds($property, $propertySchema);
        }

        // minContains is unknown before Draft 2019-09: there `minContains: 0` doesn't lift the requirement of one
        // matching item
        $allowsNoMatch = $this->supportMinMaxContains && ($json['minContains'] ?? 1) === 0;

        if (is_bool($json[$this->key])) {
            if ($json[$this->key] === false) {
                $this->addFalseContainsValidator($schemaProcessor, $property, $propertySchema, $allowsNoMatch);
                return;
            }

            $propertySchema = $propertySchema->withJson(
                array_merge($json, [$this->key => []]),
            );
        }

        $nestedProperty = (new PropertyFactory())
            ->create(
                $schemaProcessor,
                $schema,
                $property->getName(),
                $propertySchema->navigate($this->key),
                isArrayItem: true,
            );

        $property->addValidator(
            (new ArrayContainsValidator(
                $property,
                $nestedProperty,
                $schema,
                $schemaProcessor->getGeneratorConfiguration(),
                $countMatches,
                $allowsNoMatch,
                $this->evaluatesItems,
            ))->withJsonPointer($propertySchema->getPointer() . '/contains'),
        );

        if (!$countMatches) {
            return;
        }

        if (array_key_exists('minContains', $json)) {
            $property->addValidator(
                (new PropertyValidator(
                    $property,
                    "is_array(\$value) && \$containsMatches < {$json['minContains']}",
                    MinContainsException::class,
                    [$json['minContains'], '&$containsMatches'],
                ))->withJsonPointer($propertySchema->getPointer() . '/minContains'),
            );
        }

        if (array_key_exists('maxContains', $json)) {
            $property->addValidator(
                (new PropertyValidator(
                    $property,
                    "is_array(\$value) && \$containsMatches > {$json['maxContains']}",
                    MaxContainsException::class,
                    [$json['maxContains'], '&$containsMatches'],
                ))->withJsonPointer($propertySchema->getPointer() . '/maxContains'),
            );
        }
    }

    /**
     * No item matches `contains: false`, so the count of matches is always 0: with `minContains: 0` every array is
     * valid (any maxContains is at least 0, see checkMatchCountBounds()) and nothing is validated, otherwise every
     * array fails. Returning before the minContains handling was rejected: `{"contains": false, "minContains": 0}`
     * rejected every array.
     */
    private function addFalseContainsValidator(
        SchemaProcessor $schemaProcessor,
        PropertyInterface $property,
        JsonSchema $propertySchema,
        bool $allowsNoMatch,
    ): void {
        if ($allowsNoMatch) {
            return;
        }

        $schemaProcessor->getGeneratorConfiguration()->getLogger()->warning(
            "contains: false for property '{property}' can never be satisfied; any array will fail",
            ['property' => $property->getName()],
        );

        $property->addValidator(
            (new PropertyValidator(
                $property,
                'is_array($value)',
                ContainsException::class,
            ))->withJsonPointer($propertySchema->getPointer() . '/contains'),
        );
    }

    /**
     * Rejects a minContains or maxContains which isn't a non-negative integer, and a maxContains below the effective
     * minContains, for a contains schema and for `contains: false` alike.
     *
     * @throws SchemaException
     */
    private function checkMatchCountBounds(PropertyInterface $property, JsonSchema $propertySchema): void
    {
        $json = $propertySchema->getJson();

        foreach (['minContains', 'maxContains'] as $keyword) {
            if (array_key_exists($keyword, $json) && (!is_int($json[$keyword]) || $json[$keyword] < 0)) {
                throw new SchemaException(
                    sprintf(
                        "Invalid %s %s for property '%s' in file %s",
                        $keyword,
                        str_replace("\n", '', var_export($json[$keyword], true)),
                        $property->getName(),
                        $propertySchema->getFile(),
                    ),
                );
            }
        }

        // An absent minContains defaults to 1, so maxContains: 0 without minContains: 0 contradicts itself:
        // contains requires one match while maxContains allows none. Comparing only explicit values would
        // generate a class which rejects every array.
        $effectiveMinContains = $json['minContains'] ?? 1;

        if (isset($json['maxContains']) && $effectiveMinContains > $json['maxContains']) {
            throw new SchemaException(
                sprintf(
                    "minContains (%s) must not be larger than maxContains (%s) for property '%s' in file %s",
                    $effectiveMinContains,
                    $json['maxContains'],
                    $property->getName(),
                    $propertySchema->getFile(),
                ),
            );
        }
    }
}
