<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model;

/**
 * A method name together with the schema which reserved it (see Schema::reserveMethodName()) and the candidate it was
 * reserved for. The method may be rendered into the class of another schema, which holds it under a name of its own
 * derived from the candidate (see Schema::claimMethodName()). A method derived from it carries a suffix (see
 * withSuffix()).
 */
final class ReservedMethodName
{
    private function __construct(
        private readonly string $methodName,
        private readonly string $candidate,
        private readonly Schema $reservingSchema,
        private readonly string $suffix = '',
    ) {}

    public static function reserve(Schema $schema, string $candidate): self
    {
        return new self($schema->reserveMethodName($candidate), $candidate, $schema);
    }

    /**
     * A method derived from this one (the method of a validator bound to a property with another name, the method of
     * a subset of a composition). Its name is the name of this method in the class which renders it followed by the
     * suffix: the names of the methods of a class are unique, so the names derived from them stay apart.
     *
     * Rejected alternatives: appending the suffix to the reserved name and claiming the result as a name of its own,
     * as the class only knows the names it reserved, not the names derived from them: the subset of a composition of
     * another file got the name of the subset of a composition with the same JSON of the class itself, the class
     * rendered one method for both. Marking the derived names as taken when they are derived, as the validators bound
     * to another property are derived again whenever the validators of the property are read, also while the class
     * is rendered and names are already claimed (see PropertyProxy::getOrderedValidators()).
     */
    public function withSuffix(string $suffix): self
    {
        return new self($this->methodName, $this->candidate, $this->reservingSchema, $this->suffix . $suffix);
    }

    public function getNameIn(Schema $schema): string
    {
        return $schema->claimMethodName($this->methodName, $this->candidate, $this->reservingSchema) . $this->suffix;
    }
}
