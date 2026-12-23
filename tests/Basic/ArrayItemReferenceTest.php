<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;

class ArrayItemReferenceTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * An item may be a PHP reference (e.g. after a `foreach ($items as &$item)` of the caller). A validation which
     * replaces the item must neither change the variable of the caller nor the raw input.
     */
    public function testReplacedItemsAreNotWrittenIntoTheVariableOfTheCaller(): void
    {
        $className = $this->generateClassFromFile(
            'ModifiedItems.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        $number = 1;
        $data = ['name' => 'Hannes'];
        $text = ' Hannes ';
        $input = ['numbers' => [&$number], 'objects' => [&$data], 'nested' => [[&$text]], 'composed' => [&$data]];
        $expectedInput = [
            'numbers' => [1],
            'objects' => [['name' => 'Hannes']],
            'nested' => [[' Hannes ']],
            'composed' => [['name' => 'Hannes']],
        ];

        $object = new $className($input);

        // the items were replaced by a cast, an instantiated object, the filter of a nested array and a composition
        $this->assertSame([1.0], $object->getNumbers());
        $this->assertSame('Hannes', $object->getObjects()[0]->getName());
        $this->assertSame([['Hannes']], $object->getNested());
        $this->assertSame('Hannes', $object->getComposed()[0]->getName());

        $this->assertSame($expectedInput, $input);
        $this->assertSame($expectedInput, $object->meta()->rawInput());

        // setters
        $object = new $className([]);
        $object->setNumbers([&$number]);
        $object->setNested([[&$text]]);
        $this->assertSame([1.0], $object->getNumbers());
        $this->assertSame([['Hannes']], $object->getNested());
        $this->assertSame(1, $number);
        $this->assertSame(' Hannes ', $text);
    }
}
