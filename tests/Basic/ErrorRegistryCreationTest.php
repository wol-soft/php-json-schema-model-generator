<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\ComposedValue\AllOfException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\CountingErrorRegistryException;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;

/**
 * An error registry is an exception, PHP builds its stack trace when it is created: a generated class creates it with
 * the first error only.
 */
class ErrorRegistryCreationTest extends AbstractPHPModelGeneratorTestCase
{
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    public function testValidDataCreatesNoErrorRegistry(): void
    {
        $className = $this->generateClassFromFile(
            'AllValidators.json',
            (new GeneratorConfiguration())
                ->setCollectErrors(true)
                ->setImmutable(false)
                ->setErrorRegistryClass(CountingErrorRegistryException::class),
        );

        CountingErrorRegistryException::$instances = 0;

        $object = new $className([
            'name' => 'Hans',
            'owner' => ['age' => 42],
            'tags' => ['mark', 'ab'],
            'point' => [1, 2],
            'rating' => 3,
            'address' => ['street' => 'Main street', 'number' => 1],
        ]);
        $object->setRating(4)->setName('Hans')->setTags(['mark']);

        $this->assertSame(0, CountingErrorRegistryException::$instances);

        // The exception of a composition describes each branch by a registry, a valid branch by an empty one.
        try {
            $object->setRating(6);
            $this->fail('No exception thrown for the invalid rating');
        } catch (CountingErrorRegistryException $registry) {
            $this->assertSame(
                <<<'MSG'
                Invalid value for 'rating' declined by composition constraint
                  Requires to match all composition elements but matched 1 element
                  - Composition element #1: Valid
                  - Composition element #2: Failed
                    * Value for 'rating' must not be larger than 5
                MSG,
                $registry->getMessage(),
            );

            $exception = $registry->getErrors()[0];
            $this->assertInstanceOf(AllOfException::class, $exception);
            $this->assertContainsOnlyInstancesOf(
                CountingErrorRegistryException::class,
                $exception->getCompositionErrorCollection(),
            );
            $this->assertSame([], $exception->getCompositionErrorCollection()[0]->getErrors());
        }

        // the errors of a rejected update don't reject the next one, also if it is answered from the known state
        $this->assertSame(4, $object->getRating());
        $object->setRating(5);
        $this->assertSame(5, $object->getRating());
        $object->setRating(3)->setName('Hannes');
        $this->assertSame(3, $object->getRating());
        $this->assertSame('Hannes', $object->getName());
    }
}
