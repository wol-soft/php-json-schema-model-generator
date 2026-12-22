<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Evaluation;

/**
 * The result of validating a value against a property at generation time (see PropertyValueEvaluator): valid,
 * violated (with the description of the violated constraint, e.g. `'minLength' 2`) or undecided, when a validator
 * which could reject the value can't be executed at generation time.
 */
final class ValueEvaluation
{
    private function __construct(private readonly ?bool $valid, private readonly ?string $violation = null)
    {}

    public static function valid(): self
    {
        return new self(true);
    }

    public static function undecided(): self
    {
        return new self(null);
    }

    public static function violated(string $violation): self
    {
        return new self(false, $violation);
    }

    public function isValid(): bool
    {
        return $this->valid === true;
    }

    public function isViolated(): bool
    {
        return $this->valid === false;
    }

    public function isUndecided(): bool
    {
        return $this->valid === null;
    }

    /**
     * The violated constraint, e.g. `'minLength' 2`; null unless the value is violated
     */
    public function getViolation(): ?string
    {
        return $this->violation;
    }
}
