<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Arrays\ContainsException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\ReservedMethodName;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Utils\RenderHelper;

/**
 * Validates the `contains` keyword: at least one item in the array must satisfy the
 * embedded subschema. Optionally counts matches when minContains / maxContains are used,
 * and optionally exports the per-index match map into a local accumulator so a surrounding
 * composition branch can credit the matched indices to its evaluated set.
 *
 * The validators of the schema are rendered into a method of their own (see RenderHelper::renderExtractedValidators()),
 * the schema may reference the array owning the keyword. Rendering the whole validator into a method (like the
 * ExtractedMethodValidator does) was rejected: the match counter is shared with the minContains and maxContains
 * validators following this one, the match map with the composition body of a tracked branch, both live in the
 * scope around the closure.
 */
class ArrayContainsValidator extends PropertyTemplateValidator implements EvaluationSlotInterface
{
    private ?string $slotKey = null;

    public function __construct(
        PropertyInterface $property,
        private readonly PropertyInterface $nestedProperty,
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
        bool $countMatches,
        bool $allowNoMatch,
        private readonly bool $evaluatesItems = false,
    ) {
        parent::__construct(
            $property,
            DIRECTORY_SEPARATOR . 'Validator' . DIRECTORY_SEPARATOR . 'ArrayContains.phptpl',
            [
                'property' => $nestedProperty,
                'schema' => $schema,
                'countMatches' => $countMatches,
                'allowNoMatch' => $allowNoMatch,
                'trackBranchMatches' => false,
                'slotKeyLiteral' => null,
                'validationMethod' => ReservedMethodName::reserve(
                    $schema,
                    RenderHelper::extractedMethodNameCandidate($property, 'ContainedItem'),
                ),
                'capturedVariables' => '',
                'viewHelper' => new RenderHelper($generatorConfiguration),
                'generatorConfiguration' => $generatorConfiguration,
            ],
            ContainsException::class,
        );

        // The validator is resolved with the property of its schema: a property is not resolved before all of its
        // validators are, and a multi-type property is only completed (type check, validators) once it is resolved.
        $nestedProperty->onResolve(function (): void {
            $this->resolve();
        });
    }

    /**
     * The property which validates each item of the array. Exposed so post processors can recurse into it - mirrors
     * ArrayItemValidator::getNestedProperty().
     */
    public function getNestedProperty(): PropertyInterface
    {
        return $this->nestedProperty;
    }

    /**
     * Whether the matched items count as evaluated for unevaluatedItems. From Draft 2020-12 on `contains` annotates
     * the indices it matched; Draft 2019-09 gives the keyword no annotation, its unevaluatedItems only sees items,
     * additionalItems and unevaluatedItems. The draft decides by the factory it registers (see Draft_2020_12).
     */
    public function evaluatesItems(): bool
    {
        return $this->evaluatesItems;
    }

    /**
     * Enable the per-index match map: the rendered IIFE captures `$branchContainsMatches`
     * by reference from its surrounding scope and writes `true` at each matched index. The
     * composition template in a tracked branch sets up the accumulator and unions it into
     * the branch's evaluated index set on success.
     */
    public function setTrackBranchMatches(bool $trackBranchMatches): void
    {
        $this->templateValues['trackBranchMatches'] = $trackBranchMatches;
    }

    /**
     * Enable direct-sibling index crediting: the rendered IIFE writes the matched indices into the slot, an
     * unevaluatedItems of the same schema object reads it.
     *
     * Recording the matched indices together with the ones the unevaluatedItems evaluated
     * (`_evaluatedItemIndices[<property>]`) was rejected: the unevaluatedItems of a definition saw the items matched by
     * a contains next to the reference, and the serializer of a filter of the unevaluatedItems was applied to them.
     */
    public function setSlotKey(string $slotKey): void
    {
        $this->slotKey = $slotKey;
        $this->templateValues['slotKeyLiteral'] = RenderHelper::exportScalar($slotKey);
    }

    public function getSlotKey(): ?string
    {
        return $this->slotKey;
    }

    /**
     * The variables the closure shares with its surrounding scope depend on the tracking which is enabled after the
     * validator was created. The model data is always captured: the validators of the schema which are rendered into
     * a method (tuples, items, compositions, ...) are called with it.
     */
    public function getCheck(): string
    {
        $capturedVariables = array_filter([
            $this->templateValues['countMatches'] ? '&$containsMatches' : null,
            $this->templateValues['trackBranchMatches'] ? '&$branchContainsMatches' : null,
            '$modelData',
        ]);

        $this->templateValues['capturedVariables'] = ' use (' . implode(', ', $capturedVariables) . ')';

        return parent::getCheck();
    }

    public function getValidatorSetUp(): string
    {
        return $this->templateValues['countMatches'] ? '$containsMatches = 0;' : '';
    }
}
