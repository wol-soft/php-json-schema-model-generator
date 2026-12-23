<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\PostProcessor;

use PHPModelGenerator\Attributes\SchemaName;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\Internal\DirectSerializerMethod;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\NameSerializerTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A model serializes its properties by generated code. A class which extends the model uses the generic serialization
 * of the SerializableTrait, so it provides the expected result.
 */
class DirectSerializerTest extends AbstractPHPModelGeneratorTestCase
{
    #[DataProvider('implicitNullDataProvider')]
    public function testSerializationMatchesTheGenericSerialization(bool $implicitNull): void
    {
        $className = $this->generateClassFromFile(
            'AllBags.json',
            (new GeneratorConfiguration())->setSerialization(true)->setCollectErrors(false)->setImmutable(false),
            implicitNull: $implicitNull,
        );
        $this->assertTrue(method_exists($className, DirectSerializerMethod::GENERIC_METHOD));

        $subClassName = "{$className}Generic";
        eval("class $subClassName extends $className {}");

        $data = [
            'product_id' => 1,
            '1000' => 'numeric',
            'created' => '2026-01-02T03:04:05+0000',
            'secret' => 'hidden',
            'owner' => ['name' => 'Hans', 'tags' => ['a', 'b']],
            'matrix' => [[['x' => 1.5], []], []],
            'any' => ['nested' => [1, null]],
            'p_1' => ['y' => 1],
            'other' => ['z' => 1],
            '2000' => [],
        ];

        foreach ([$data, ['product_id' => 1], ['product_id' => 1, 'owner' => [], 'any' => null]] as $input) {
            $model = new $className($input);
            $genericModel = new $subClassName($input);

            foreach ([1, 2, 3, 512] as $depth) {
                $this->assertSame($genericModel->toArray([], $depth), $model->toArray([], $depth));
            }

            $this->assertSame($genericModel->toJSON(), $model->toJSON());
            $this->assertEquals($genericModel->jsonSerialize(), $model->jsonSerialize());
            $this->assertSame($genericModel->toArray(['name', 'other']), $model->toArray(['name', 'other']));
        }

        $model = new $className($data);
        if (!$implicitNull) {
            unset($data['secret']);
            $this->assertEquals($data + ['label' => 'none'], $model->toArray());
        }

        // the properties are read for each call
        $this->assertSame(2, $model->setProductId(2)->toArray()['product_id']);
    }

    public static function implicitNullDataProvider(): array
    {
        return [
            'implicit null' => [true],
            'no implicit null' => [false],
        ];
    }

    public function testSubclassMayAddPropertiesAndSerializers(): void
    {
        $className = $this->generateClassFromFile(
            'AllBags.json',
            (new GeneratorConfiguration())->setSerialization(true),
            implicitNull: false,
        );

        $attribute = SchemaName::class;
        $subClassName = "{$className}Extended";
        eval(<<<PHP
            class $subClassName extends $className {
                #[\\$attribute('extra')]
                protected \$extra = 'added';

                protected function _serializeProductId(): string
                {
                    return 'product-' . \$this->productId;
                }
            }
            PHP);

        $this->assertSame(['product_id' => 1, 'label' => 'none'], (new $className(['product_id' => 1]))->toArray());
        $this->assertEquals(
            ['product_id' => 'product-1', 'label' => 'none', 'extra' => 'added'],
            (new $subClassName(['product_id' => 1]))->toArray(),
        );
    }

    /**
     * The name of the serializer of such a property is the name of the serializer of a bag of the trait.
     */
    public function testPropertyNamedLikeABagUsesTheGenericSerialization(): void
    {
        $className = $this->generateClassFromFile(
            'NamedLikeABag.json',
            (new GeneratorConfiguration())->setSerialization(true),
        );

        $this->assertFalse(method_exists($className, DirectSerializerMethod::GENERIC_METHOD));
    }

    /**
     * The merged class of the branches declares the content as a float, the second branch assigns an object: the value
     * decides how it is serialized, not the type of the property.
     */
    public function testObjectOfABranchIsSerializedIndependentOfTheTypeOfTheProperty(): void
    {
        $className = $this->generateClassFromFile(
            'ObjectOfABranch.json',
            (new GeneratorConfiguration())->setSerialization(true),
        );

        $data = ['value' => ['content' => ['name' => 'Hans']]];

        $this->assertSame($data, (new $className($data))->toArray());
    }

    /**
     * A post processor may change a schema while it processes another one, after the serializer of the schema was added.
     */
    public function testTraitAddedWhileAnotherSchemaIsProcessedMayBringASerializer(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new class extends PostProcessor {
                /** @var Schema[] */
                private array $processedSchemas = [];

                public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
                {
                    foreach ($this->processedSchemas as $processedSchema) {
                        $processedSchema->addTrait(NameSerializerTrait::class);
                    }

                    $this->processedSchemas[] = $schema;
                }
            });
        };

        $className = $this->generateClassFromFile(
            'TwoNestedObjects.json',
            (new GeneratorConfiguration())->setSerialization(true),
        );

        $data = ['owner' => ['name' => 'Hans'], 'buyer' => ['name' => 'Eva', 'age' => 42]];

        $this->assertSame('serialized Hans', (new $className($data))->toArray()['owner']['name']);
    }
}
