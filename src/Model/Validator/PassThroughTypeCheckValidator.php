<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Utils\ClassReference;
use PHPModelGenerator\Utils\TypeCheck;

class PassThroughTypeCheckValidator extends PropertyValidator implements TypeCheckInterface
{
    /** @var string[] */
    protected array $types;

    /**
     * @param string[] $passThroughTypeNames  PHP type names of the transformed output
     *                                        (e.g. ['\DateTime'] or ['\DateTime', '\App\Date'])
     */
    public function __construct(
        array $passThroughTypeNames,
        PropertyInterface $property,
        TypeCheckValidator|MultiTypeCheckValidator $typeCheckValidator,
    ) {
        $this->types = array_values(array_unique(array_merge($typeCheckValidator->getTypes(), $passThroughTypeNames)));

        // Condition for throwing: value is neither the transformed type nor the original type.
        $passThroughCheck = TypeCheck::buildNegatedCompound($passThroughTypeNames);

        parent::__construct(
            $property,
            sprintf('%s && %s', $passThroughCheck, $typeCheckValidator->getCheck()),
            InvalidTypeException::class,
            [[self::describeTypes($passThroughTypeNames), self::describeTypes($typeCheckValidator->getTypes())]],
        );
    }

    /**
     * The message of the exception names a class without its namespace
     *
     * @param string[] $typeNames
     */
    private static function describeTypes(array $typeNames): string
    {
        return implode(' | ', array_map(ClassReference::getShortName(...), $typeNames));
    }

    /**
     * @inheritDoc
     */
    public function getTypes(): array
    {
        return $this->types;
    }
}
