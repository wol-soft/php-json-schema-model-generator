<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use ArrayObject;
use DateTime;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\TypeHintDecorator;
use PHPModelGenerator\SchemaProcessor\Hook\GetterHookInterface;
use PHPModelGenerator\SchemaProcessor\PostProcessor\AdditionalPropertiesAccessorPostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\BuilderClassPostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Utils\ClassReference;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

/**
 * A generated class refers to other classes by their short name. The name may be taken already: by the class itself, by
 * a class of its namespace or by another imported class.
 */
class ClassImportTest extends AbstractPHPModelGeneratorTestCase
{
    #[DataProvider('collectErrorsDataProvider')]
    public function testModelsOfDifferentNamespacesWithTheSameName(bool $collectErrors): void
    {
        $namespace = $this->generateModels('Collisions', $collectErrors);

        $catalogClass = "$namespace\\Animal\\Catalog";
        $catalog = new $catalogClass([
            // the referenced class has the name of the referencing class
            'other' => ['wheels' => 4],
            // a class of the own namespace, and a class with the same name which is referenced directly and indirectly
            'item' => ['legs' => 2],
            'garage' => ['item' => ['wheels' => 3]],
            'parked' => ['wheels' => 2],
        ]);

        $this->assertInstanceOf("$namespace\\Vehicle\\Catalog", $catalog->getOther());
        $this->assertInstanceOf("$namespace\\Animal\\Item", $catalog->getItem());
        $this->assertSame(2, $catalog->getItem()->getLegs());
        $this->assertInstanceOf("$namespace\\Vehicle\\Item", $catalog->getGarage()->getItem());
        $this->assertInstanceOf("$namespace\\Vehicle\\Item", $catalog->getParked());
        $this->assertSame('VehicleCatalog|null', $this->getReturnTypeAnnotation($catalogClass, 'getOther'));
        $this->assertSame('Item|null', $this->getReturnTypeAnnotation($catalogClass, 'getItem'));
        $this->assertSame('VehicleItem|null', $this->getReturnTypeAnnotation($catalogClass, 'getParked'));

        $this->assertInvalid(
            fn() => new $catalogClass(['item' => ['legs' => 'four']]),
            <<<'MSG'
            Invalid nested object for property 'item':
              - Invalid type for 'legs': requires 'int', got 'string'
            MSG,
        );

        // two imported classes with the same name
        $zooClass = "$namespace\\Zoo";
        $zoo = new $zooClass(['animal' => ['legs' => 4], 'vehicles' => [['wheels' => 4]]]);
        $this->assertInstanceOf("$namespace\\Animal\\Item", $zoo->getAnimal());
        $this->assertInstanceOf("$namespace\\Vehicle\\Item", $zoo->getVehicles()[0]);
        $this->assertSame('Item|null', $this->getReturnTypeAnnotation($zooClass, 'getAnimal'));
        $this->assertSame('VehicleItem[]|null', $this->getReturnTypeAnnotation($zooClass, 'getVehicles'));

        // the builder accepts the models and the builders of both classes
        $animalBuilderClass = "$namespace\\Animal\\ItemBuilder";
        $builderClass = "$namespace\\ZooBuilder";
        $vehicleClass = "$namespace\\Vehicle\\Item";
        $zoo = (new $builderClass())
            ->setAnimal((new $animalBuilderClass())->setLegs(6))
            ->setVehicles([new $vehicleClass(['wheels' => 8])])
            ->validate();
        $this->assertSame(6, $zoo->getAnimal()->getLegs());
        $this->assertSame(8, $zoo->getVehicles()[0]->getWheels());
        $this->assertSame(
            'Item|ItemBuilder|array',
            $this->getParameterTypeAnnotation($builderClass, 'setAnimal'),
        );
    }

    /**
     * Each model is named like a class the generated code uses: the model keeps its name, the used class gets an alias.
     */
    #[DataProvider('collectErrorsDataProvider')]
    public function testModelsNamedLikeClassesTheGeneratedCodeUses(bool $collectErrors): void
    {
        $namespace = $this->generateModels('LibraryNames', $collectErrors);

        foreach (glob(__DIR__ . '/../Schema/ClassImportTest/LibraryNames/*.json') as $file) {
            $className = "$namespace\\" . basename($file, '.json');
            $nestedClassName = $namespace . ($className === "$namespace\\Meta" ? '\ValidationException' : '\Meta');

            $input = ['name' => 'Hans', 'created' => '2020-12-12', 'items' => [1, 2], 'nested' => ['name' => 'Anna']];
            $object = new $className($input);
            $this->assertInstanceOf($nestedClassName, $object->getNested(), $className);
            $this->assertInstanceOf(DateTime::class, $object->getCreated(), $className);
            $this->assertSame('Anna', $object->toArray()['nested']['name'], $className);
            $this->assertSame($input, $object->meta()->rawInput(), $className);
            $this->assertSame(1, $object->additionalProperties()->set('extra', 1)->get('extra'), $className);

            $builderClass = "{$className}Builder";
            $this->assertInstanceOf($className, (new $builderClass())->setName('Hans')->validate());

            $this->assertInvalid(
                fn() => new $className(['items' => [1, 1.0]]),
                "Items of array 'items' are not unique",
            );
            $this->assertInvalid(
                fn() => new $className(['name' => 1]),
                "Invalid type for 'name': requires 'string', got 'integer'",
            );
        }

        // only classes without a namespace, which provide no alias, are written with their fully qualified name
        $unshortened = [];
        foreach (glob(MODEL_TEMP_PATH . '/*.php') as $file) {
            preg_match_all('/[^\w\'\\\\](\\\\[A-Z][\w\\\\]*)/', file_get_contents($file), $matches);
            $unshortened = [...$unshortened, ...$matches[1]];
        }
        $unshortened = array_values(array_unique($unshortened));
        sort($unshortened);
        $this->assertSame(['\DateTime', '\Exception'], $unshortened);
    }

    /**
     * A custom post processor may still register a class and refer to it by its short name. A class of the generated
     * code with the same short name (the JsonPointer attribute) gets out of the way.
     */
    public function testClassRegisteredByAPostProcessorKeepsItsShortName(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new class extends PostProcessor {
                public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
                {
                    $schema
                        ->addUsedClass('App\Text\JsonPointer')
                        ->addUsedClass(ArrayObject::class)
                        ->addSchemaHook(new class implements GetterHookInterface {
                            public function getCode(PropertyInterface $property): string
                            {
                                return 'return JsonPointer::class . (new ArrayObject([1, 2]))->count();';
                            }
                        });
                }
            });
        };

        $className = $this->generateClass(
            '{"type": "object", "properties": {"name": {"type": "string"}}}',
            (new GeneratorConfiguration())->setNamespacePrefix('ClassImportRegistered'),
        );
        $className = "ClassImportRegistered\\$className";

        $this->assertSame('App\Text\JsonPointer2', (new $className([]))->getName());
    }

    /**
     * The names of classes are passed on as Name::class returns them
     */
    public function testNamesOfClassesInAPostProcessorRequireNoLeadingBackslash(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new class extends PostProcessor {
                public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
                {
                    foreach ($schema->getProperties() as $property) {
                        $property
                            ->setType($property->getType(), new PropertyType([ClassReference::class, DateTime::class]))
                            ->addTypeHintDecorator(new TypeHintDecorator([ClassReference::class, DateTime::class]));
                    }

                    $schema->addSchemaHook(new class implements GetterHookInterface {
                        public function getCode(PropertyInterface $property): string
                        {
                            return sprintf(
                                'return new %s(%s::getShortName("2020-01-01"));',
                                DateTime::class,
                                ClassReference::class,
                            );
                        }
                    });
                }
            });
        };

        $className = $this->generateClass(
            '{"type": "object", "properties": {"name": {"type": "string"}}}',
            (new GeneratorConfiguration())->setNamespacePrefix('ClassImportNames'),
        );
        $className = "ClassImportNames\\$className";

        $this->assertEquals(new DateTime('2020-01-01'), (new $className([]))->getName());
        $this->assertSame(
            ['ClassReference', 'DateTime', 'null'],
            array_map(
                static fn(string $type): string => ClassReference::getShortName($type),
                $this->getReturnTypeNames($className, 'getName'),
            ),
        );
    }

    /**
     * A hook may use a class the model imports by its short name, and extend a type which contains the class already
     */
    public function testHookUsesTheClassesOfTheModelByTheirShortName(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new class extends PostProcessor {
                public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
                {
                    foreach ($schema->getProperties() as $property) {
                        $property->setType(
                            $property->getType(),
                            new PropertyType([...$property->getType(true)->getNames(), 'DateTime', 'bool']),
                        );
                    }

                    $schema->addSchemaHook(new class implements GetterHookInterface {
                        public function getCode(PropertyInterface $property): string
                        {
                            return 'return $this instanceof JSONModelInterface;';
                        }
                    });
                }
            });
        };

        $className = $this->generateClass(
            '{"type": "object", "properties": {"date": {"type": "string", "filter": "dateTime"}}}',
            (new GeneratorConfiguration())->setNamespacePrefix('ClassImportShortNames'),
        );
        $className = "ClassImportShortNames\\$className";

        $this->assertTrue((new $className([]))->getDate());
        $this->assertEqualsCanonicalizing(
            ['DateTime', 'bool', 'null'],
            $this->getReturnTypeNames($className, 'getDate'),
        );
    }

    /**
     * The type of a property is part of the builder as well
     */
    public function testRegisteredClassIsImportedIntoTheBuilder(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator
                ->addPostProcessor(new class extends PostProcessor {
                    public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
                    {
                        $schema->addUsedClass(ClassReference::class);

                        foreach ($schema->getProperties() as $property) {
                            $property->setType(new PropertyType('ClassReference'), new PropertyType('ClassReference'));
                        }
                    }
                })
                ->addPostProcessor(new BuilderClassPostProcessor());
        };

        $className = $this->generateClass(
            '{"type": "object", "properties": {"name": {}}}',
            (new GeneratorConfiguration())->setNamespacePrefix('ClassImportBuilder')->setImmutable(false),
        );

        foreach (["ClassImportBuilder\\$className", "ClassImportBuilder\\{$className}Builder"] as $class) {
            $this->assertSame([ClassReference::class, 'null'], $this->getReturnTypeNames($class, 'getName'));
            $this->assertSame([ClassReference::class, 'null'], $this->getParameterTypeNames($class, 'setName'));
        }
    }

    /**
     * A description is part of the annotations, a tag in its text may be followed by anything
     */
    public function testDescriptionWithTagsWhichNameNoClass(): void
    {
        $className = $this->generateClassFromFile('DescriptionWithTags.json');

        $this->assertSame('Hannes', (new $className(['name' => 'Hannes']))->getName());
        $this->assertStringContainsString(
            'Stored below @var C:\Users\ as a @return \List of names',
            (new ReflectionClass($className))->getMethod('getName')->getDocComment(),
        );
    }

    public static function collectErrorsDataProvider(): array
    {
        return [
            'Direct Exception' => [false],
            'Error Collection' => [true],
        ];
    }

    private function generateModels(string $directory, bool $collectErrors): string
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator
                ->addPostProcessor(new AdditionalPropertiesAccessorPostProcessor(true))
                ->addPostProcessor(new BuilderClassPostProcessor());
        };

        $this->generateDirectory(
            $directory,
            (new GeneratorConfiguration())
                ->setNamespacePrefix("ClassImport$directory" . ($collectErrors ? 'Collect' : 'Direct'))
                ->setSerialization(true)
                ->setImmutable(false)
                ->setCollectErrors($collectErrors),
        );

        return $this->lastGeneratedNamespacePrefix;
    }

    private function assertInvalid(callable $validation, string $message): void
    {
        try {
            $validation();
            $this->fail('No exception thrown for the invalid value');
        } catch (ErrorRegistryException | ValidationException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }
}
