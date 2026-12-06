<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\PostProcessor;

use FilesystemIterator;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\BuilderClassPostProcessor;
use PHPModelGenerator\SchemaProvider\RecursiveDirectoryProvider;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\RecordingLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionUnionType;
use SplFileInfo;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Log\NullLogger;

#[ApplicableDrafts]
class BuilderClassPostProcessorTest extends AbstractPHPModelGeneratorTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new BuilderClassPostProcessor());
        };
    }

    /**
     * The post processor collects the schemas of a run to render their builders after the models. A generator
     * running several times must render the builders of the current run only: re-rendering the schemas of an earlier
     * run overwrites the builder files of that run with the configuration (e.g. the namespace) of the current run.
     * Runs in a separate process: the generated classes are loaded into the generating process.
     */
    #[RunInSeparateProcess]
    public function testReusedGeneratorRendersTheBuildersOfTheCurrentRunOnly(): void
    {
        $configuration = (new GeneratorConfiguration())->setLogger(new NullLogger());
        $generator = (new ModelGenerator($configuration))->addPostProcessor(new BuilderClassPostProcessor());

        $baseDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('ReusedBuilderGenerator', true);
        $firstDestination = $baseDirectory . DIRECTORY_SEPARATOR . 'FirstRun';
        $secondDestination = $baseDirectory . DIRECTORY_SEPARATOR . 'SecondRun';
        mkdir($firstDestination, 0777, true);
        mkdir($secondDestination, 0777, true);

        $schemaDirectory = __DIR__ . '/../Schema/BuilderClassPostProcessorTest/ReusedGenerator/';

        try {
            $configuration->setNamespacePrefix('ReusedBuilderFirst');
            $generator->generateModels(
                new RecursiveDirectoryProvider($schemaDirectory . 'FirstRun'),
                $firstDestination,
            );
            $firstBuilder = file_get_contents($firstDestination . DIRECTORY_SEPARATOR . 'PersonBuilder.php');

            $configuration->setNamespacePrefix('ReusedBuilderSecond');
            $generator->generateModels(
                new RecursiveDirectoryProvider($schemaDirectory . 'SecondRun'),
                $secondDestination,
            );

            $this->assertSame(
                $firstBuilder,
                file_get_contents($firstDestination . DIRECTORY_SEPARATOR . 'PersonBuilder.php'),
            );
            $this->assertSame(
                ['Pet.php', 'PetBuilder.php'],
                array_values(array_diff(scandir($secondDestination), ['.', '..'])),
            );

            $petBuilderClassName = 'ReusedBuilderSecond\\PetBuilder';
            $pet = (new $petBuilderClassName())->setSpecies('cat')->validate();
            $this->assertSame('cat', $pet->getSpecies());
        } finally {
            foreach ([$firstDestination, $secondDestination] as $destination) {
                array_map('unlink', glob($destination . DIRECTORY_SEPARATOR . '*.php'));
                rmdir($destination);
            }
            rmdir($baseDirectory);
        }
    }

    public function testBuilder(): void
    {
        $recordingLogger = new RecordingLogger();

        $className = $this->generateClassFromFile(
            'BasicSchema.json',
            (new GeneratorConfiguration())->setSerialization(true)->setLogger($recordingLogger),
            implicitNull: false,
        );

        $this->assertGeneratedBuilders(1);

        $builderClassName = $className . 'Builder';

        $this->assertTrue(
            $this->hasLogEntry(
                $recordingLogger->getEntries(),
                'info',
                'Rendered builder class {class}',
                ['class' => '\\' . $builderClassName],
            ),
            'Expected a "Rendered builder class" log entry for the generated builder.',
        );

        $builderObject = new $builderClassName();

        $this->assertNull($builderObject->getName());
        $this->assertNull($builderObject->getAge());

        $builderObject->setName('Albert');
        $builderObject->setAge(65);

        $this->assertSame('Albert', $builderObject->getName());
        $this->assertSame(65, $builderObject->getAge());
        $this->assertEqualsCanonicalizing(['name' => 'Albert', 'age' => 65], $builderObject->meta()->rawInput());

        $this->assertSame('string', $this->getParameterTypeAnnotation($builderObject, 'setName'));
        $this->assertSame('int', $this->getParameterTypeAnnotation($builderObject, 'setAge'));
        $this->assertSame('string|null', $this->getReturnTypeAnnotation($builderObject, 'getName'));
        $this->assertSame('int|null', $this->getReturnTypeAnnotation($builderObject, 'getAge'));

        $returnType = $this->getReturnType($builderObject, 'getName');
        $this->assertSame('string', $returnType->getName());
        $this->assertTrue($returnType->allowsNull());

        $returnType = $this->getReturnType($builderObject, 'getAge');
        $this->assertSame('int', $returnType->getName());
        $this->assertTrue($returnType->allowsNull());

        $validatedObject = $builderObject->validate();

        $this->assertInstanceOf($className, $validatedObject);
        $this->assertSame('Albert', $validatedObject->getName());
        $this->assertSame(65, $validatedObject->getAge());
        $this->assertEqualsCanonicalizing(['name' => 'Albert', 'age' => 65], $validatedObject->meta()->rawInput());
        $this->assertEqualsCanonicalizing(['name' => 'Albert', 'age' => 65], $validatedObject->toArray());
    }

    public function testPopulateBuilderClassViaConstructor(): void
    {
        $className = $this->generateClassFromFile('BasicSchema.json');

        $builderClassName = $className . 'Builder';
        $builderObject = new $builderClassName(['name' => 'Albert']);

        $this->assertSame('Albert', $builderObject->getName());
        $this->assertNull($builderObject->getAge());

        $object = $builderObject->validate();

        $this->assertSame('Albert', $object->getName());
        $this->assertNull($object->getAge());
    }
    #[DataProvider('validationMethodDataProvider')]
    public function testInvalidBuilderDataThrowsAnExceptionOnValidate(GeneratorConfiguration $configuration): void
    {
        $className = $this->generateClassFromFile('BasicSchema.json', $configuration);

        $builderClassName = $className . 'Builder';
        $builderObject = new $builderClassName();

        $builderObject->setName('Al')->setAge(-2);

        $this->expectValidationErrorRegExp(
            $configuration,
            [
                "/Value for 'name' must not be shorter than 5/",
                "/Value for 'age' must not be smaller than 0/"
            ],
        );

        $builderObject->validate();
    }

    public function testImplicitNull(): void
    {
        $className = $this->generateClassFromFile('BasicSchema.json');

        $builderClassName = $className . 'Builder';
        $builderObject = new $builderClassName();

        $this->assertSame('string', $this->getParameterTypeAnnotation($builderObject, 'setName'));
        $this->assertSame('int|null', $this->getParameterTypeAnnotation($builderObject, 'setAge'));
        $this->assertSame('string|null', $this->getReturnTypeAnnotation($builderObject, 'getName'));
        $this->assertSame('int|null', $this->getReturnTypeAnnotation($builderObject, 'getAge'));
    }

    public function testBuilderWithMultiTypeProperty(): void
    {
        $className = $this->generateClassFromFile(
            'MultiTypeProperty.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        $this->assertGeneratedBuilders(1);

        $builderClassName = $className . 'Builder';
        $builderObject = new $builderClassName();

        // Setter must accept int | string | null (union, not ?int|string which is a PHP syntax error)
        $this->assertSame('int|string|null', $this->getParameterTypeAnnotation($builderObject, 'setAge'));
        $setterType = $this->getParameterType($builderObject, 'setAge');
        $this->assertInstanceOf(ReflectionUnionType::class, $setterType);
        $this->assertEqualsCanonicalizing(
            ['int', 'string', 'null'],
            $this->getParameterTypeNames($builderObject, 'setAge'),
        );

        // Getter must return int | string | null (forceNullable=true appends null to the union)
        $this->assertSame('int|string|null', $this->getReturnTypeAnnotation($builderObject, 'getAge'));
        $returnType = $this->getReturnType($builderObject, 'getAge');
        $this->assertInstanceOf(ReflectionUnionType::class, $returnType);
        $this->assertEqualsCanonicalizing(
            ['int', 'string', 'null'],
            $this->getReturnTypeNames($builderObject, 'getAge'),
        );

        // Functional round-trip
        $builderObject->setAge(42);
        $this->assertSame(42, $builderObject->getAge());
        $validatedObject = $builderObject->validate();
        $this->assertInstanceOf($className, $validatedObject);
        $this->assertSame(42, $validatedObject->getAge());

        $builderObject->setAge('old');
        $validatedObject = $builderObject->validate();
        $this->assertSame('old', $validatedObject->getAge());
    }

    public function testNestedObject(): void
    {
        $files = $this->generateDirectory(
            'NestedObject',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('MyApp\\Namespace\\')
                ->setImplicitNull(true),
        );

        $this->assertCount(3, $files);
        $this->assertGeneratedBuilders(3);

        $namespacePrefix = $this->lastGeneratedNamespacePrefix;
        $builderClassName = "{$namespacePrefix}\\NestedObjectBuilder";
        $builderObject = new $builderClassName();

        $expectedTypeHint = "Address|AddressBuilder|array|null";
        $this->assertSame($expectedTypeHint, $this->getParameterTypeAnnotation($builderObject, 'setAddress'));
        $this->assertSame($expectedTypeHint, $this->getReturnTypeAnnotation($builderObject, 'getAddress'));

        // test generate nested object from array
        $addressArray = ['street' => 'Test street', 'number' => 10, 'building' => ['type' => 'private', 'size' => 160]];
        $builderObject->setAddress($addressArray);
        $this->assertSame($addressArray, $builderObject->getAddress());
        $this->assertSame(['address' => $addressArray], $builderObject->meta()->rawInput());
        $object = $builderObject->validate();
        $this->assertSame('Test street', $object->getAddress()->getStreet());
        $this->assertSame(10, $object->getAddress()->getNumber());
        $this->assertSame('private', $object->getAddress()->getBuilding()->getType());
        $this->assertSame(160, $object->getAddress()->getBuilding()->getSize());

        // test generate nested object from nested builder
        $addressBuilderClassName = "{$namespacePrefix}\\Dependencies\\AddressBuilder";
        $addressBuilderObject = new $addressBuilderClassName();
        $this->assertSame('string|null', $this->getParameterTypeAnnotation($addressBuilderObject, 'setStreet'));
        $this->assertSame('int|null', $this->getParameterTypeAnnotation($addressBuilderObject, 'setNumber'));
        $this->assertSame(
            'Address_Building|Address_BuildingBuilder|array|null',
            $this->getParameterTypeAnnotation($addressBuilderObject, 'setBuilding'),
        );
        $this->assertSame('string|null', $this->getReturnTypeAnnotation($addressBuilderObject, 'getStreet'));
        $this->assertSame('int|null', $this->getReturnTypeAnnotation($addressBuilderObject, 'getNumber'));
        $this->assertSame(
            'Address_Building|Address_BuildingBuilder|array|null',
            $this->getReturnTypeAnnotation($addressBuilderObject, 'getBuilding'),
        );

        $buildingBuilderClassName = "{$namespacePrefix}\\Dependencies\\Address_BuildingBuilder";
        $buildingBuilderObject = new $buildingBuilderClassName();
        $this->assertSame('string|null', $this->getParameterTypeAnnotation($buildingBuilderObject, 'setType'));
        $this->assertSame('int|null', $this->getParameterTypeAnnotation($buildingBuilderObject, 'setSize'));
        $this->assertSame('string|null', $this->getReturnTypeAnnotation($buildingBuilderObject, 'getType'));
        $this->assertSame('int|null', $this->getReturnTypeAnnotation($buildingBuilderObject, 'getSize'));

        $buildingBuilderObject->setType('private')->setSize(160);

        $addressBuilderObject->setStreet('Test street')->setNumber(10)->setBuilding($buildingBuilderObject);
        $this->assertSame($addressArray['building'], $addressBuilderObject->getBuilding()->meta()->rawInput());
        $this->assertSame($addressArray['street'], $addressBuilderObject->meta()->rawInput()['street']);
        $this->assertSame($addressArray['number'], $addressBuilderObject->meta()->rawInput()['number']);
        $builderObject->setAddress($addressBuilderObject);
        $this->assertSame($addressBuilderObject, $builderObject->getAddress());
        $object = $builderObject->validate();
        $this->assertSame('Test street', $object->getAddress()->getStreet());
        $this->assertSame(10, $object->getAddress()->getNumber());
        $this->assertSame('private', $object->getAddress()->getBuilding()->getType());
        $this->assertSame(160, $object->getAddress()->getBuilding()->getSize());

        // test add validated object
        $addressObjectClassName = "{$namespacePrefix}\\Dependencies\\Address";
        $buildingObjectClassName = "{$namespacePrefix}\\Dependencies\\Address_Building";
        $addressArray['building'] = new $buildingObjectClassName($addressArray['building']);
        $addressObject = new $addressObjectClassName($addressArray);
        $builderObject->setAddress($addressObject);
        $this->assertSame($addressObject, $builderObject->getAddress());
        $object = $builderObject->validate();
        $this->assertSame('Test street', $object->getAddress()->getStreet());
        $this->assertSame(10, $object->getAddress()->getNumber());
        $this->assertSame('private', $object->getAddress()->getBuilding()->getType());
        $this->assertSame(160, $object->getAddress()->getBuilding()->getSize());

        // check if the nested objects from a different namespace are correctly imported
        $mainFileContent = file_get_contents(str_replace('.php', 'Builder.php', $files[2]));
        $this->assertStringContainsString("use $addressObjectClassName;", $mainFileContent);
        $this->assertStringContainsString("use $addressBuilderClassName;", $mainFileContent);
    }

    public function testNestedObjectArray(): void
    {
        $className = $this->generateClassFromFile('NestedObjectArray.json');

        $this->assertGeneratedBuilders(2);

        $builderClassName = $className . 'Builder';
        $builderObject = new $builderClassName();

        $nestedObjectClassName = null;
        foreach ($this->getGeneratedFiles() as $file) {
            if (str_contains((string) $file, 'AddressListItem')) {
                $nestedObjectClassName = str_replace('.php', '', basename((string) $file));

                break;
            }
        }

        $nestedBuilderClassName = $nestedObjectClassName . 'Builder';

        $this->assertNotEmpty($nestedObjectClassName);
        $expectedTypeHint = "{$nestedObjectClassName}[]|{$nestedBuilderClassName}[]|array|null";
        $this->assertSame($expectedTypeHint, $this->getParameterTypeAnnotation($builderObject, 'setAddressList'));
        $this->assertSame($expectedTypeHint, $this->getReturnTypeAnnotation($builderObject, 'getAddressList'));

        $builderObject->setAddressList([
            ['street' => 'Test street 0', 'number' => 10],
            (new $nestedBuilderClassName())->setStreet('Test street 1')->setNumber(11),
            new $nestedObjectClassName(['street' => 'Test street 2',  'number' => 12]),
        ]);

        $object = $builderObject->validate();

        $this->assertCount(3, $object->getAddressList());

        for ($index = 0; $index <= 2; $index++) {
            $this->assertInstanceOf($nestedObjectClassName, $object->getAddressList()[$index]);
            $this->assertSame("Test street {$index}", $object->getAddressList()[$index]->getStreet());
            $this->assertSame(10 + $index, $object->getAddressList()[$index]->getNumber());
        }
    }

    private function assertGeneratedBuilders(int $expectedGeneratedBuilders): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(MODEL_TEMP_PATH, FilesystemIterator::SKIP_DOTS)
        );

        $files = [];
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), 'Builder.php')) {
                $files[] = $file->getPathname();
            }
        }

        $this->assertCount($expectedGeneratedBuilders, $files);
    }
}
