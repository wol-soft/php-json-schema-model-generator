<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Some branches of a oneOf/anyOf of the schema itself declare a property, another branch doesn't declare it but allows
 * additional properties. While only the branch which doesn't declare the property applies, the property holds the
 * provided value of any type, so the property must not be typed by the declaring branches.
 */
class PartiallyDeclaredBranchPropertyTest extends AbstractPHPModelGeneratorTestCase
{
    #[DataProvider('validationMethodDataProvider')]
    public function testOneOfPropertyNotDeclaredByTheActiveBranchKeepsTheProvidedValue(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('OneOf.json', $configuration->setImmutable(false));

        $this->assertSame('mixed', $this->getReturnTypeAnnotation($className, 'getOwner'));
        $this->assertSame('mixed', $this->getReturnType($className, 'getOwner')->getName());
        $this->assertSame('mixed', $this->getParameterType($className, 'setOwner')->getName());

        // A branch which declares the property validates the value
        $declared = new $className(['kind' => 'a', 'owner' => 'Ann']);
        $this->assertSame('Ann', $declared->getOwner());

        // The direct exception reports the first violation of each branch only
        $rejection = $this->catchException(static fn() => new $className(['kind' => 'a', 'owner' => 5]));
        $this->assertSame(
            $configuration->collectErrors()
                ? <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid type for 'owner': requires 'string', got 'integer'
                  - Composition element #2: Failed
                    * Value for 'kind' must be "b", got "a"
                    * Invalid type for 'owner': requires 'string', got 'integer'
                  - Composition element #3: Failed
                    * Value for 'kind' must be "c", got "a"
                ERROR
                : <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid type for 'owner': requires 'string', got 'integer'
                  - Composition element #2: Failed
                    * Value for 'kind' must be "b", got "a"
                  - Composition element #3: Failed
                    * Value for 'kind' must be "c", got "a"
                ERROR,
            $rejection?->getMessage(),
        );

        // The active branch doesn't declare the property: the value stays as provided
        $undeclared = new $className(['kind' => 'c', 'owner' => 5]);
        $this->assertSame(5, $undeclared->getOwner());

        $undeclared->setOwner(['id' => 7]);
        $this->assertSame(['id' => 7], $undeclared->getOwner());
    }

    #[DataProvider('validationMethodDataProvider')]
    public function testAnyOfPropertyNotDeclaredBySucceededBranchesKeepsTheProvidedValue(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('AnyOf.json', $configuration->setImmutable(false));

        $this->assertSame('mixed', $this->getReturnTypeAnnotation($className, 'getOwner'));
        $this->assertSame('mixed', $this->getReturnType($className, 'getOwner')->getName());
        $this->assertSame('mixed', $this->getParameterType($className, 'setOwner')->getName());

        // A branch which declares the property validates the value
        $declared = new $className(['a' => 1, 'owner' => 'Ann']);
        $this->assertSame('Ann', $declared->getOwner());

        // The direct exception reports the first violation of each branch only
        $rejection = $this->catchException(static fn() => new $className(['a' => 1, 'owner' => 5]));
        $this->assertSame(
            $configuration->collectErrors()
                ? <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Invalid type for 'owner': requires 'string', got 'integer'
                  - Composition element #2: Failed
                    * Invalid type for 'owner': requires 'string', got 'integer'
                    * Missing required value for 'b'
                  - Composition element #3: Failed
                    * Missing required value for 'c'
                ERROR
                : <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Invalid type for 'owner': requires 'string', got 'integer'
                  - Composition element #2: Failed
                    * Invalid type for 'owner': requires 'string', got 'integer'
                  - Composition element #3: Failed
                    * Missing required value for 'c'
                ERROR,
            $rejection?->getMessage(),
        );

        // Only the branch which doesn't declare the property succeeds: the value stays as provided
        $undeclared = new $className(['c' => 1, 'owner' => 5]);
        $this->assertSame(5, $undeclared->getOwner());

        $undeclared->setOwner(['id' => 7]);
        $this->assertSame(['id' => 7], $undeclared->getOwner());
    }

    /**
     * The branch which doesn't declare the property doesn't allow additional properties: the property is never
     * present while only that branch applies, so the declaring branches keep the property typed.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testBranchWithoutAdditionalPropertiesKeepsThePropertyTyped(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('OneOfAdditionalPropertiesFalse.json', $configuration);

        $this->assertSame('string|null', $this->getReturnTypeAnnotation($className, 'getOwner'));

        $declared = new $className(['kind' => 'b', 'owner' => 'Ann']);
        $this->assertSame('Ann', $declared->getOwner());

        $undeclared = new $className(['kind' => 'c']);
        $this->assertNull($undeclared->getOwner());

        // The direct exception reports the first violation of each branch only. The class of the third branch is
        // named after the hash of its schema.
        $rejection = $this->catchException(static fn() => new $className(['kind' => 'c', 'owner' => 5]));
        $this->assertMessageMatchesTemplate(
            $configuration->collectErrors()
                ? <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Value for 'kind' must be "a", got "c"
                    * Invalid type for 'owner': requires 'string', got 'integer'
                  - Composition element #2: Failed
                    * Value for 'kind' must be "b", got "c"
                    * Invalid type for 'owner': requires 'string', got 'integer'
                  - Composition element #3: Failed
                    * Provided JSON for '%class%' contains not allowed additional properties ['owner']
                ERROR
                : <<<ERROR
                Invalid value for '$className' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Value for 'kind' must be "a", got "c"
                  - Composition element #2: Failed
                    * Value for 'kind' must be "b", got "c"
                  - Composition element #3: Failed
                    * Provided JSON for '%class%' contains not allowed additional properties ['owner']
                ERROR,
            (string) $rejection?->getMessage(),
        );
    }

    /**
     * The branch which doesn't declare the property doesn't allow additional properties, but its patternProperties
     * accept the name of the property with another type: while only that branch applies, the property holds the value
     * of the pattern. Counting the branch as unable to hold the property was rejected: the getter typed by the
     * declaring branch threw a TypeError for the valid value {"kind": "c", "owner": 5}. A property whose name only a
     * pattern with the schema `false` matches stays typed: the pattern rejects every value.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testBranchWithoutAdditionalPropertiesHoldsThePropertyMatchingItsPatternProperties(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('OneOfClosedBranchWithPatternProperties.json', $configuration);

        $this->assertSame('mixed', $this->getReturnTypeAnnotation($className, 'getOwner'));
        $this->assertSame('mixed', $this->getReturnType($className, 'getOwner')->getName());
        $this->assertSame('string|null', $this->getReturnTypeAnnotation($className, 'getLabel'));

        $declared = new $className(['kind' => 'a', 'owner' => 'Ann', 'label' => 'x']);
        $this->assertSame('Ann', $declared->getOwner());
        $this->assertSame('x', $declared->getLabel());

        // Only the branch which doesn't declare the property applies: its pattern accepts the integer
        $pattern = new $className(['kind' => 'c', 'owner' => 5]);
        $this->assertSame(5, $pattern->getOwner());
        $this->assertNull($pattern->getLabel());
    }
}
