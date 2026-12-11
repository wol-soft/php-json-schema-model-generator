<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model;

/**
 * A method name together with the schema which reserved it (see Schema::reserveMethodName()). The method may be
 * rendered into the class of another schema, which holds it under a name of its own (see Schema::claimMethodName()).
 */
final class ReservedMethodName
{
    private function __construct(
        private readonly string $methodName,
        private readonly Schema $reservingSchema,
    ) {}

    public static function reserve(Schema $schema, string $candidate): self
    {
        return new self($schema->reserveMethodName($candidate), $schema);
    }

    public function getNameIn(Schema $schema): string
    {
        return $schema->claimMethodName($this->methodName, $this->reservingSchema);
    }
}
