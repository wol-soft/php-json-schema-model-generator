<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\BuilderClassPostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PopulatePostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;

/**
 * The values of the provided data may be PHP references (e.g. after a `foreach ($data as &$value)` of the caller). The
 * model must not share them with the caller.
 */
class InputReferenceTest extends AbstractPHPModelGeneratorTestCase
{
    public function testModelDoesNotShareTheProvidedValuesWithTheCaller(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'Properties.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        // constructor: neither side changes the other one
        $name = 'Hannes';
        $object = new $className(['name' => &$name]);
        $object->setName('Susi');
        $this->assertSame('Hannes', $name);

        $name = 'Dieter';
        $this->assertSame('Susi', $object->getName());
        $this->assertSame(['name' => 'Susi'], $object->meta()->rawInput());

        // populate
        $object->populate(['name' => &$name]);
        $object->setName('Hannes');
        $this->assertSame('Dieter', $name);

        $name = 'Susi';
        $this->assertSame(['name' => 'Hannes'], $object->meta()->rawInput());

        // nested object
        $street = 'Main Street';
        $address = (new $className(['address' => ['street' => &$street]]))->getAddress();
        $address->setStreet('Side Street');
        $this->assertSame('Main Street', $street);
    }

    public function testBuilderDoesNotShareTheProvidedValuesWithTheCaller(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new BuilderClassPostProcessor());
        };

        $className = $this->generateClassFromFile(
            'Properties.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );
        $builderClassName = $className . 'Builder';

        $name = 'Hannes';
        $builder = new $builderClassName(['name' => &$name]);
        $builder->setName('Susi');
        $this->assertSame('Hannes', $name);
        $this->assertSame('Susi', $builder->validate()->getName());

        // validate replaces nested builders by their data, also in a nested array which is provided as a reference
        $nestedBuilder = new $builderClassName(['name' => 'Hannes']);
        $list = [&$nestedBuilder];
        $builder = new $builderClassName(['list' => &$list]);
        $this->assertSame(['list' => [['name' => 'Hannes']]], $builder->validate()->meta()->rawInput());
        $this->assertInstanceOf($builderClassName, $nestedBuilder);
        $this->assertSame([$nestedBuilder], $list);
    }
}
