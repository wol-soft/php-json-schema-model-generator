<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Utils\ArrayItemsCoverage;
use PHPModelGenerator\Utils\RenderHelper;

/**
 * Shared scaffolding for the two unevaluatedItems validator flavours: the `false`-form
 * (`NoUnevaluatedItemsValidator`) and the `<schema>`-form (`UnevaluatedItemsValidator`).
 *
 * Both emit a template that calls `$this->collectUnevaluatedIndices(...)` from
 * `CompositionEvaluationTrait` with the array property's name and a list of slot keys
 * identifying the sibling composition validators whose annotations should contribute.
 * Both checks only apply to a list. `is_array()` alone was rejected: a JSON object is a PHP array as well, its keys
 * are no indices, and the keyword has no effect on an object.
 *
 * The slot-key list is resolved at `getCheck()` time because the owning property's
 * composition validators receive their slot keys during the post-processor pass that runs
 * after the validator is constructed.
 */
abstract class AbstractUnevaluatedItemsValidator extends PropertyTemplateValidator
{
    private PropertyInterface $parentProperty;

    /**
     * @param ArrayItemsCoverage[] $siblingCoverages    What the positional keywords of the schema objects next to the
     *                                                  keyword evaluate: the schema of the property and, for a `$ref`
     *                                                  next to the keyword (Draft 2019-09 on), the definitions along
     *                                                  the chain of references (see siblingItemsCoverage())
     * @param string[]             $siblingLocations    The locations of these schema objects (see
     *                                                  JsonSchema::getLocation())
     * @param array<string, mixed> $extraTemplateValues Subclass-specific template values merged
     *                                                  on top of the shared set.
     */
    public function __construct(
        PropertyInterface $property,
        array $siblingCoverages,
        private readonly array $siblingLocations,
        string $templatePath,
        string $exceptionClass,
        array $exceptionParams,
        array $extraTemplateValues = [],
    ) {
        $this->parentProperty = $property;

        [$siblingTupleItemsCount, $siblingCoversTail] = $this->siblingItemsCoverage($siblingCoverages);

        parent::__construct(
            $property,
            $templatePath,
            $extraTemplateValues + [
                'arrayPropertyName' => $property->getName(),
                'arrayPropertyNameLiteral' => RenderHelper::exportScalar($property->getName()),
                'compositionSlotKeys' => '[]',
                'siblingTupleItemsCount' => $siblingTupleItemsCount,
                'siblingCoversTail' => $siblingCoversTail ? 'true' : 'false',
            ],
            $exceptionClass,
            $exceptionParams,
        );
    }

    /**
     * The compositions are looked up on the property the validator is bound to. Keeping the property the validator was
     * created for was rejected: a definition reached through a chain of references next to other keywords is merged
     * into the property of every reference, and only the compositions of the last one are rendered and have slots.
     */
    public function withProperty(PropertyInterface $property): PropertyValidatorInterface
    {
        $clone = parent::withProperty($property);
        $clone->parentProperty = $property;

        return $clone;
    }

    /**
     * Positional index coverage of the schema objects next to the keyword. A tuple evaluates the
     * indices [0, count); a claimed trailing keyword of the same schema object then evaluates every
     * index past that tuple; a schema-form or `true` `items` without a tuple evaluates every index.
     * Each schema object counts on its own: a trailing keyword doesn't extend the tuple of another
     * object (see CompositionPropertyDecorator::branchClaimsAllIndices()).
     *
     * A schema-form `items` of the property itself never reaches this point, the factory suppresses
     * the keyword as dead code; the one of a referenced definition does.
     *
     * @param ArrayItemsCoverage[] $siblingCoverages
     *
     * @return array{0: int, 1: bool} [tuple length, whether every index past the tuple is covered]
     */
    private function siblingItemsCoverage(array $siblingCoverages): array
    {
        $tupleItemsCount = 0;

        foreach ($siblingCoverages as $coverage) {
            if ($coverage->claimsEveryIndex()) {
                return [0, true];
            }

            $tupleItemsCount = max($tupleItemsCount, $coverage->getTupleLength());
        }

        return [$tupleItemsCount, false];
    }

    /**
     * The key of the evaluated indices of the array: the name of the property which owns the validator
     */
    public function getArrayPropertyName(): string
    {
        return $this->templateValues['arrayPropertyName'];
    }

    public function getCheck(): string
    {
        $slotKeys = [];

        foreach ($this->parentProperty->getOrderedValidators() as $validator) {
            if (!$validator instanceof AbstractComposedPropertyValidator || !$this->isSibling($validator)) {
                continue;
            }

            $slotKey = $validator->getSlotKey();

            if ($slotKey !== null) {
                $slotKeys[] = $slotKey;
            }
        }

        $this->templateValues['compositionSlotKeys'] = RenderHelper::varExportArray($slotKeys);

        return parent::getCheck();
    }

    /**
     * Whether the composition is written next to the keyword or in a definition referenced next to the keyword. The
     * property may hold further compositions: if a `$ref` to a definition has sibling keywords, the keywords of the
     * definition are merged into the property of the siblings. The unevaluatedItems of the definition only sees what
     * the definition evaluates, not what the keywords next to the reference do. Crediting every composition of the
     * property was rejected: `{"$ref": <closed tuple>, "anyOf": [<longer tuple>]}` accepted the longer array.
     */
    private function isSibling(AbstractComposedPropertyValidator $validator): bool
    {
        return in_array($validator->getKeywordSchema()?->getLocation(), $this->siblingLocations, true);
    }
}
