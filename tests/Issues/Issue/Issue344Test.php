<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Issues\Issue;

use PHPModelGenerator\Exception\Dependency\InvalidPropertyDependencyException;
use PHPModelGenerator\Exception\Dependency\InvalidSchemaDependencyException;
use PHPModelGenerator\Exception\Generic\EnumException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\EnumPostProcessor;
use PHPModelGenerator\Tests\Issues\AbstractIssueTestCase;

class Issue344Test extends AbstractIssueTestCase
{
    /**
     * The dependency of a property doesn't result from a keyword which constrains the value, so the filter which maps
     * the value to the enum must not move it. It is validated next to the enum exactly like without the post processor.
     */
    public function testDependenciesOfAnEnumPropertyAreValidated(): void
    {
        $this->installEnumPostProcessor();

        $className = $this->generateClassFromFile(
            'enumPropertyWithDependencies.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        // the values are mapped if the dependencies are fulfilled
        $object = new $className(
            ['typed' => 'a', 'untyped' => 'c', 'withoutRequirement' => 'd', 'withSchema' => 'e', 'other' => 10],
        );
        $this->assertSame(
            ['a', 'c', 'd', 'e'],
            [
                $object->getTyped()->value,
                $object->getUntyped()->value,
                $object->getWithoutRequirement()->value,
                $object->getWithSchema()->value,
            ],
        );

        // no trigger is provided, a dependency without required properties is always fulfilled
        $this->assertNull((new $className([]))->getTyped());
        $this->assertSame('d', (new $className(['withoutRequirement' => 'd']))->getWithoutRequirement()->value);

        // violated property dependencies
        foreach (['typed' => 'a', 'untyped' => 'c'] as $trigger => $value) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$trigger => $value],
                InvalidPropertyDependencyException::class,
                <<<MSG
                Missing required attributes which are dependants of '$trigger':
                  - 'other'
                MSG,
            );
        }

        // a violated schema dependency
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['withSchema' => 'e', 'other' => 9],
            InvalidSchemaDependencyException::class,
            <<<'MSG'
            Invalid schema which is dependant on 'withSchema':
              - Value for 'other' must not be smaller than 10
            MSG,
        );

        // a value which is no value of the enum is rejected before the dependency is validated
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['typed' => 'x'],
            EnumException::class,
            'Value for \'typed\' must be one of ["a","b",null], got "x"',
        );

        // the setter validates the dependency for a raw value and for the enum
        foreach (['b', (new $className(['typed' => 'b', 'other' => 1]))->getTyped()] as $value) {
            $this->assertSame('b', (new $className(['other' => 1]))->setTyped($value)->getTyped()->value);

            try {
                (new $className([]))->setTyped($value);
                $this->fail('Expected an InvalidPropertyDependencyException for a violated dependency');
            } catch (InvalidPropertyDependencyException $exception) {
                $this->assertSame(
                    <<<'MSG'
                    Missing required attributes which are dependants of 'typed':
                      - 'other'
                    MSG,
                    $exception->getMessage(),
                );
            }
        }
    }

    private function installEnumPostProcessor(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $modelGenerator): void {
            $modelGenerator->addPostProcessor(
                new EnumPostProcessor(TEST_BASE_DIR . DIRECTORY_SEPARATOR . 'Enum', 'Enum'),
            );
        };
    }
}
