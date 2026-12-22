<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Utils\ResolvableTrait;

abstract class AbstractPropertyValidator implements PropertyValidatorInterface
{
    use ResolvableTrait;

    /** The code of the value which a validator provides to its exception unless it compares another representation */
    public const string VALIDATED_VALUE_CODE = '$value ?? null';

    protected string $jsonPointer = '';

    private ?JsonSchema $keywordSchema = null;

    public function __construct(
        protected PropertyInterface $property,
        protected string $exceptionClass,
        protected array $exceptionParams = [],
    ) {}

    /**
     * @inheritDoc
     */
    public function withProperty(PropertyInterface $property): PropertyValidatorInterface
    {
        $clone = clone $this;
        $clone->property = $property;

        return $clone;
    }

    /**
     * @inheritDoc
     */
    public function getExceptionClass(): string
    {
        return $this->exceptionClass;
    }

    public function withJsonPointer(string $jsonPointer): static
    {
        $clone = clone $this;
        $clone->jsonPointer = $jsonPointer;

        // If the original is not yet resolved (e.g. ArrayItemValidator waiting on a recursive
        // $ref), the SchemaDefinition resolution chain holds a reference to the original, not
        // the clone. Forward resolution so the clone resolves when the original does — otherwise
        // the property that received the clone never decrements its pending-validator count and
        // finalizeMultiTypeProperty never fires.
        if (!$this->isResolved) {
            $this->onResolve(static function () use ($clone): void {
                $clone->resolve();
            });
        }

        return $clone;
    }

    public function getJsonPointer(): string
    {
        return $this->jsonPointer;
    }

    /**
     * The schema whose keyword the validator was built from. A validator transferred to another property or rebuilt for
     * a merged type keeps it (e.g. the definition of a `$ref` with sibling keywords), while the schema of the property
     * holding the validator may not contain the keyword.
     */
    public function getKeywordSchema(): ?JsonSchema
    {
        return $this->keywordSchema;
    }

    public function setKeywordSchema(JsonSchema $keywordSchema): void
    {
        $this->keywordSchema = $keywordSchema;
    }

    /**
     * Whether $property already holds a validator which was built from the same keyword of the same schema. The
     * origin of the validators is compared, not their checks: a check rendered from a template may consist of further
     * properties (the items of an array) which are not resolved yet while the schema is processed. A validator which
     * wasn't built from a keyword of its own (the content validator of a media type) doesn't know its schema, so it is
     * never a duplicate.
     */
    public function isDuplicateIn(PropertyInterface $property): bool
    {
        if ($this->keywordSchema === null) {
            return false;
        }

        foreach ($property->getValidators() as $validator) {
            $heldValidator = $validator->getValidator();

            if (
                $heldValidator instanceof self
                && $heldValidator::class === static::class
                && $heldValidator->getJsonPointer() === $this->jsonPointer
                && $heldValidator->getKeywordSchema()?->getFile() === $this->keywordSchema->getFile()
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @inheritDoc
     */
    public function getExceptionParams(): array
    {
        return array_merge([$this->property->getName(), $this->jsonPointer], $this->exceptionParams);
    }

    /**
     * By default the validated value is provided to the exception
     */
    public function getProvidedValueCode(): string
    {
        return self::VALIDATED_VALUE_CODE;
    }

    public function validatesGeneratedClass(): bool
    {
        return $this->property instanceof BaseProperty;
    }

    /**
     * By default a validator doesn't require a set up
     */
    public function getValidatorSetUp(): string
    {
        return '';
    }

    /**
     * Helper function to remove a RequiredPropertyValidator
     */
    protected function removeRequiredPropertyValidator(PropertyInterface $property): void
    {
        $property->onResolve(static function () use ($property): void {
            $property->filterValidators(static fn(Validator $validator): bool =>
                !is_a($validator->getValidator(), RequiredPropertyValidator::class));
        });
    }
}
