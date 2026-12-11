<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model;

/**
 * A method name together with the schema which reserved it (see Schema::reserveMethodName()) and the candidate it was
 * reserved for. The method may be rendered into the class of another schema, which holds it under a name of its own
 * derived from the candidate (see Schema::claimMethodName()).
 */
final class ReservedMethodName
{
    private function __construct(
        private readonly string $methodName,
        private readonly string $candidate,
        private readonly Schema $reservingSchema,
    ) {}

    public static function reserve(Schema $schema, string $candidate): self
    {
        return new self($schema->reserveMethodName($candidate), $candidate, $schema);
    }

    /**
     * A method derived from this one (the method of a validator bound to a property with another name, the method of
     * a subset of a composition): the suffix is appended to the reserved name and to the candidate.
     */
    public function withSuffix(string $suffix): self
    {
        return new self($this->methodName . $suffix, $this->candidate . $suffix, $this->reservingSchema);
    }

    public function getNameIn(Schema $schema): string
    {
        return $schema->claimMethodName($this->methodName, $this->candidate, $this->reservingSchema);
    }
}
