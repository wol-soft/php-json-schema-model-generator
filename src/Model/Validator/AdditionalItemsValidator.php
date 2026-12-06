<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Arrays\InvalidAdditionalTupleItemsException;

class AdditionalItemsValidator extends AdditionalPropertiesValidator
{
    protected const PROPERTY_NAME = 'additional item';

    protected const PROPERTIES_KEY = 'items';
    protected const ADDITIONAL_PROPERTIES_KEY = 'additionalItems';

    protected const EXCEPTION_CLASS = InvalidAdditionalTupleItemsException::class;

    /**
     * The additional properties of an object are taken from the model data, which is always an array. The value of an
     * array property may be anything (null for an optional property with implicit null, any other type when errors are
     * collected after a failed type check): only an array has items to validate.
     */
    public function getCheck(): string
    {
        return 'is_array($value) && ' . parent::getCheck();
    }
}
