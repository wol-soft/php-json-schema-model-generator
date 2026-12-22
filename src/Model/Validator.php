<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model;

use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\AbstractPropertyValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;

class Validator
{
    private ?string $sourceKey = null;

    public function __construct(protected PropertyValidatorInterface $validator, protected int $priority)
    {}

    public function getValidator(): PropertyValidatorInterface
    {
        return $this->validator;
    }

    public function getPriority(): int
    {
        return $this->priority;
    }

    public function setPriority(int $priority): void
    {
        $this->priority = $priority;
    }

    /**
     * The schema keyword (e.g. 'pattern', 'minimum') that caused this validator to be added,
     * as determined by the Draft modifier registry. Null for validators not produced by a
     * Draft AbstractValidatorFactory (e.g. TypeCheckValidator).
     */
    public function getSourceKey(): ?string
    {
        return $this->sourceKey;
    }

    public function setSourceKey(?string $sourceKey): void
    {
        $this->sourceKey = $sourceKey;
    }

    /**
     * Records the keyword a draft modifier built the validator from: the key on this wrapper, the schema holding the
     * keyword on the validator, which keeps it when it is transferred to another property (the wrapper isn't). A
     * validator which already knows its schema (one the modifier took over from another property) keeps it.
     */
    public function setSource(string $sourceKey, JsonSchema $keywordSchema): void
    {
        $this->sourceKey = $sourceKey;

        if ($this->validator instanceof AbstractPropertyValidator && $this->validator->getKeywordSchema() === null) {
            $this->validator->setKeywordSchema($keywordSchema);
        }
    }
}
