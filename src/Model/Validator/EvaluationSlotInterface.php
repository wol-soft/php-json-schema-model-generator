<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;

/**
 * A validator which records the items of an array it evaluated in a slot of its own (`_compositionAnnotated[<slot>]`).
 * An unevaluatedItems reads the slots of the keywords which belong to its own schema object only (see
 * AbstractUnevaluatedItemsValidator).
 */
interface EvaluationSlotInterface
{
    /**
     * The key of the slot, null if no unevaluatedItems reads the items the validator evaluated. The key is assigned
     * when the evaluation is activated by the UnevaluatedPropertiesPostProcessor.
     */
    public function getSlotKey(): ?string;

    /**
     * The schema whose keyword the validator was built from
     */
    public function getKeywordSchema(): ?JsonSchema;
}
