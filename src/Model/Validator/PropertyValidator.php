<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Model\Property\PropertyInterface;

class PropertyValidator extends AbstractPropertyValidator
{
    public function __construct(
        PropertyInterface $property,
        protected string $check,
        string $exceptionClass,
        array $exceptionParams = [],
        protected string $providedValueCode = self::VALIDATED_VALUE_CODE,
    ) {
        $this->isResolved = true;

        parent::__construct($property, $exceptionClass, $exceptionParams);
    }

    public function getCheck(): string
    {
        return $this->check;
    }

    public function getProvidedValueCode(): string
    {
        return $this->providedValueCode;
    }

    /**
     * Whether $property already holds a validator which checks the same keyword of the same schema the same way. The
     * draft registers the range keywords for `integer` and for `number`, which judge a number by its value, so a
     * property which receives the keywords of both types (a type list, a property without a type, a `$ref` with a
     * sibling `type`) would check and report every violation twice. Keeping one validator per type was rejected: in
     * error collection mode `{"type": ["integer", "number"], "minimum": 2}` reported 1 as two identical errors.
     * A validator without a pointer matches a held validator without a pointer by its check and exception class alone.
     * The rendered checks are compared, as a subclass may render its check by the property it is bound to.
     */
    public function isDuplicateIn(PropertyInterface $property): bool
    {
        foreach ($property->getValidators() as $validator) {
            $heldValidator = $validator->getValidator();

            if (
                $heldValidator::class === static::class
                && $heldValidator->getJsonPointer() === $this->jsonPointer
                && $heldValidator->getCheck() === $this->getCheck()
                && $heldValidator->getExceptionClass() === $this->exceptionClass
            ) {
                return true;
            }
        }

        return false;
    }
}
