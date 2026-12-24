<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;

/**
 * A property which is derived from the branches of a composition accepts null in its type hints exactly if the
 * validation accepts null. Only a required property shows the difference, the getter of an optional property is
 * nullable anyway.
 */
#[ApplicableDrafts]
class CompositionNullabilityTest extends AbstractPHPModelGeneratorTestCase
{
    /** A valid value and the types of each property except null, grouped by whether the property accepts null */
    private const array PROPERTIES_ACCEPTING_NULL = [
        'anyOfTypeList' => ['value' => 'a', 'types' => ['int', 'string']],
        'anyOfEnum' => ['value' => 'a', 'types' => ['int', 'string']],
        'anyOfNestedComposition' => ['value' => 'a', 'types' => ['string']],
        'anyOfReference' => ['value' => 'a', 'types' => ['int', 'string']],
        'anyOfArrayOrNull' => ['value' => 'a', 'types' => ['array', 'string']],
        'oneOfTypeList' => ['value' => 'a', 'types' => ['int', 'string']],
        'thenAndElseTypeList' => ['value' => 'a', 'types' => ['int', 'string']],
        'declaredNullWithUntypedBranches' => ['value' => 'ab', 'types' => ['string']],
        'anyOfNullBranch' => ['value' => 'a', 'types' => ['int', 'string']],
    ];

    private const array PROPERTIES_REJECTING_NULL = [
        'declaredTypeExcludesNull' => ['value' => 'a', 'types' => ['string']],
        'branchesExcludeNull' => ['value' => 'a', 'types' => ['string', 'int', 'bool']],
    ];

    public function testTypeHintOfARequiredPropertyContainsNullIfABranchAcceptsNull(): void
    {
        $className = $this->generateClassFromFile(
            'RequiredProperties.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $validInput = array_map(
            static fn(array $property): string => $property['value'],
            [...self::PROPERTIES_ACCEPTING_NULL, ...self::PROPERTIES_REJECTING_NULL],
        );

        foreach (self::PROPERTIES_ACCEPTING_NULL as $property => ['value' => $value, 'types' => $types]) {
            $getter = 'get' . ucfirst($property);
            $setter = 'set' . ucfirst($property);

            $this->assertEqualsCanonicalizing([...$types, 'null'], $this->getReturnTypeNames($className, $getter));
            $this->assertEqualsCanonicalizing([...$types, 'null'], $this->getParameterTypeNames($className, $setter));

            // the constructor and the setter accept null, the getter returns it
            $object = new $className([...$validInput, $property => null]);
            $this->assertNull($object->$getter());
            $this->assertSame($value, $object->$setter($value)->$getter());
            $this->assertNull($object->$setter(null)->$getter());
        }

        // neither a null the declared type excludes nor branches without null make the property nullable
        foreach (self::PROPERTIES_REJECTING_NULL as $property => ['types' => $types]) {
            $getter = 'get' . ucfirst($property);
            $setter = 'set' . ucfirst($property);

            $this->assertEqualsCanonicalizing($types, $this->getReturnTypeNames($className, $getter));
            $this->assertEqualsCanonicalizing($types, $this->getParameterTypeNames($className, $setter));
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            [...$validInput, 'declaredTypeExcludesNull' => null],
            InvalidTypeException::class,
            "Invalid type for 'declaredTypeExcludesNull': requires 'string', got 'NULL'",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            [...$validInput, 'branchesExcludeNull' => null],
            AnyOfException::class,
            <<<'MSG'
            Invalid value for 'branchesExcludeNull' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Value for 'branchesExcludeNull' must be one of ["a","b"], got null
              - Composition element #2: Failed
                * Invalid value for 'branchesExcludeNull' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid type for 'branchesExcludeNull': requires 'int', got 'NULL'
                  - Composition element #2: Failed
                    * Invalid type for 'branchesExcludeNull': requires 'bool', got 'NULL'
            MSG,
        );
    }
}
