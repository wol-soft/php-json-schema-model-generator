<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Evaluation;

/**
 * Why a schema can never be valid, see LiteralValueValidationPostProcessor: through a contradiction (e.g. a const
 * violating the type) or through a denial, a schema accepting no value by design (`false`, the `not` of a schema
 * accepting every value). A denial is how a property is denied, so a composition whose every branch is a denial is
 * left to the warning of the composition factory; only a contradiction among the dead branches fails the generation.
 */
final class UnsatisfiableReason
{
    private function __construct(private readonly string $reason, private readonly bool $denial)
    {}

    public static function contradiction(string $reason): self
    {
        return new self($reason, false);
    }

    public static function denial(string $reason): self
    {
        return new self($reason, true);
    }

    /**
     * The description of the reason, e.g. `its const 1 violates 'type' 'string'`
     */
    public function getReason(): string
    {
        return $this->reason;
    }

    public function isDenial(): bool
    {
        return $this->denial;
    }
}
