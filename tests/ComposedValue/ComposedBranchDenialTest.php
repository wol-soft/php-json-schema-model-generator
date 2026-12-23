<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use PHPModelGenerator\Exception\ComposedValue\NotException;
use PHPModelGenerator\Exception\ComposedValue\OneOfException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\Hook\ConstructorBeforeValidationHookInterface;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\CountingErrorRegistryException;
use PHPModelGenerator\Tests\Fixtures\CountingFormatValidator;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

/**
 * A branch which is denied by a plain condition is only evaluated if the composition rejects the value.
 */
#[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
class ComposedBranchDenialTest extends AbstractPHPModelGeneratorTestCase
{
    public function testDeniedBranchesAreNotEvaluatedForValidValues(): void
    {
        $className = $this->generateClassFromFile(
            'Shapes.json',
            (new GeneratorConfiguration())
                ->setCollectErrors(true)
                ->setErrorRegistryClass(CountingErrorRegistryException::class),
        );

        CountingErrorRegistryException::$instances = 0;

        $rect = new $className(['shape' => ['kind' => 'rect', 'width' => 2], 'size' => 10]);
        $this->assertSame('rect', $rect->getShape()->getKind());
        $this->assertSame(10, $rect->getSize());

        $poly = new $className(['shape' => ['kind' => 'poly', 'points' => [1, 2]], 'size' => 'abc']);
        $this->assertSame([1.0, 2.0], $poly->getShape()->getPoints());

        $this->assertFalse((new $className(['excluded' => 'circle', 'size' => false]))->getSize());
        $this->assertSame(
            'square',
            (new $className(['shape' => ['kind' => 'square', 'width' => 1]]))->getShape()->getKind(),
        );

        $this->assertSame(0, CountingErrorRegistryException::$instances);

        // the rejection describes each branch in the order of the schema, whether it was denied or not
        try {
            new $className(['shape' => ['kind' => 'rect'], 'size' => 'long']);
            $this->fail('No exception thrown for the invalid values');
        } catch (CountingErrorRegistryException $registry) {
            $this->assertSame(
                <<<'MSG'
                Invalid value for 'shape' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Value for 'kind' must be "circle", got "rect"
                    * Missing required value for 'radius'
                    * Invalid type for 'radius': requires 'float', got 'NULL'
                  - Composition element #2: Failed
                    * Missing required value for 'width'
                    * Invalid type for 'width': requires 'float', got 'NULL'
                  - Composition element #3: Failed
                    * Value for 'kind' must be "poly", got "rect"
                    * Missing required value for 'points'
                    * Invalid type for 'points': requires 'array', got 'NULL'
                Invalid value for 'size' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Value for 'size' must not be longer than 3
                  - Composition element #2: Failed
                    * Invalid type for 'size': requires 'int', got 'string'
                  - Composition element #3: Failed
                    * Invalid type for 'size': requires 'bool', got 'string'
                MSG,
                $registry->getMessage(),
            );
        }
    }

    public function testRejectedValueNamesTheErrorsOfDeniedBranches(): void
    {
        $className = $this->generateClassFromFile(
            'Shapes.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        try {
            new $className(['shape' => ['kind' => 'poly', 'points' => 'none']]);
            $this->fail('No exception thrown for the invalid shape');
        } catch (OneOfException $exception) {
            $this->assertSame(0, $exception->getSucceededCompositionElements());
            $this->assertSame([0, 1, 2], array_keys($exception->getCompositionErrorCollection()));
            $this->assertSame(
                <<<'MSG'
                Invalid value for 'shape' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Value for 'kind' must be "circle", got "poly"
                  - Composition element #2: Failed
                    * Value for 'kind' must be one of ["rect","square"], got "poly"
                  - Composition element #3: Failed
                    * Invalid type for 'points': requires 'array', got 'string'
                MSG,
                $exception->getMessage(),
            );
        }

        // a missing discriminator and null are left to the branch
        foreach ([['radius' => 1], ['kind' => null, 'radius' => 1]] as $shape) {
            try {
                new $className(['shape' => $shape]);
                $this->fail('No exception thrown for the shape without a kind');
            } catch (OneOfException $exception) {
                $this->assertSame(0, $exception->getSucceededCompositionElements());
            }
        }

        $this->assertSame(
            ['kind' => 'rect', 'radius' => 1],
            (new $className(['excluded' => ['kind' => 'rect', 'radius' => 1]]))->getExcluded(),
        );

        $this->expectException(NotException::class);
        new $className(['excluded' => ['kind' => 'circle', 'radius' => 1]]);
    }

    /**
     * Evaluating all branches again to collect the errors doubled the effort with each level of the nesting.
     */
    public function testBranchesOfANestedCompositionAreEvaluatedOnce(): void
    {
        $className = $this->generateClassFromFile(
            'Tree.json',
            (new GeneratorConfiguration())
                ->setCollectErrors(false)
                ->addFormat('counted', new CountingFormatValidator()),
        );

        CountingFormatValidator::reset();

        try {
            new $className(['tree' => [[[[['valid', 1]]]]]]);
            $this->fail('No exception thrown for the invalid leaf');
        } catch (OneOfException) {
            $this->assertSame(['valid'], CountingFormatValidator::getValidatedValues());
        }
    }

    public function testHookWhichChangesTheDiscriminatorIsExecutedForEachBranch(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new class () extends PostProcessor {
                public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
                {
                    $schema->addSchemaHook(new class () implements ConstructorBeforeValidationHookInterface {
                        public function getCode(): string
                        {
                            return <<<'CODE'
                                if (($rawModelDataInput['kind'] ?? null) === 'round') {
                                    $rawModelDataInput['kind'] = 'circle';
                                }
                                CODE;
                        }
                    });
                }
            });
        };

        $className = $this->generateClassFromFile(
            'Shapes.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className(['shape' => ['kind' => 'round', 'radius' => 1]]);
        $this->assertSame('circle', $object->getShape()->getKind());

        // a not would accept the value if the provided discriminator denied the branch
        $this->expectException(NotException::class);
        new $className(['excluded' => ['kind' => 'round', 'radius' => 1]]);
    }

    /**
     * The state only holds whether a branch accepted the data. The errors of a rejected branch are created again for an
     * update which is rejected by the composition, also if the update doesn't affect the branch.
     */
    #[DataProvider('collectErrorsDataProvider')]
    public function testStateOfAMutableModelHoldsNoErrors(bool $collectErrors): void
    {
        $className = $this->generateClassFromFile(
            'ShapeObject.json',
            (new GeneratorConfiguration())
                ->setImmutable(false)
                ->setCollectErrors($collectErrors)
                ->setErrorRegistryClass(CountingErrorRegistryException::class),
        );

        CountingErrorRegistryException::$instances = 0;

        // the first branch is denied by its const, the second one by its validation
        $object = new $className(['kind' => 'rect', 'width' => 50]);
        $this->assertSame(0, CountingErrorRegistryException::$instances);
        $this->assertSame([false, true], $this->getBranchStates($object));

        $object->setLabel('door');
        $object->setWidth(60);
        $this->assertSame([false, true], $this->getBranchStates($object));

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $object->setWidth(200);
                $this->fail('No exception thrown for the invalid width');
            } catch (OneOfException | CountingErrorRegistryException $exception) {
                $collectedErrors = $collectErrors
                    ? <<<'MSG'

                            * Missing required value for 'radius'
                            * Invalid type for 'radius': requires 'float', got 'NULL'
                        MSG
                    : '';

                $this->assertSame(
                    <<<MSG
                    Invalid value for '$className' declined by composition constraint
                      Requires to match one composition element but matched 0 elements
                      - Composition element #1: Failed
                        * Value for 'kind' must be "circle", got "rect"$collectedErrors
                      - Composition element #2: Failed
                        * Value for 'width' must not be larger than 100
                    MSG,
                    $exception->getMessage(),
                );
            }

            $this->assertSame(60, $object->getWidth());
            $this->assertSame([false, true], $this->getBranchStates($object));
        }

        $circle = new $className(['kind' => 'circle', 'radius' => 1]);
        $this->assertSame([true, false], $this->getBranchStates($circle));
        $this->assertSame(2, $circle->setRadius(2)->getRadius());
        $this->assertSame([true, false], $this->getBranchStates($circle));
    }

    public static function collectErrorsDataProvider(): array
    {
        return [
            'direct exception' => [false],
            'collect errors' => [true],
        ];
    }

    private function getBranchStates(object $model): array
    {
        return (new ReflectionProperty($model, '_propertyValidationState'))->getValue($model)[0];
    }
}
