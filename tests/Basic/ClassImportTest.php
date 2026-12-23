<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

class ClassImportTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * The models are named like classes of the library which the generated code uses: JsonValue refers to its own class
     * and to the model InvalidTypeException by the short names, the classes of the library keep their full names.
     */
    #[DataProvider('collectErrorsDataProvider')]
    public function testModelsNamedLikeClassesOfTheLibrary(bool $collectErrors): void
    {
        $this->generateDirectory(
            'LibraryNames',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('ClassImport' . ($collectErrors ? 'Collect' : 'Direct'))
                ->setCollectErrors($collectErrors),
        );

        $className = $this->lastGeneratedNamespacePrefix . '\JsonValue';
        $otherClassName = $this->lastGeneratedNamespacePrefix . '\InvalidTypeException';

        $object = new $className(['items' => [1, 2], 'other' => ['name' => 'Hans', 'items' => ['a']]]);
        $this->assertSame([1, 2], $object->getItems());
        $this->assertInstanceOf($otherClassName, $object->getOther());
        $this->assertSame('Hans', $object->getOther()->getName());

        foreach (
            [
                [$className, ['items' => [1, 1.0]], "Items of array 'items' are not unique"],
                [$otherClassName, ['name' => 1], "Invalid type for 'name': requires 'string', got 'integer'"],
            ] as [$class, $input, $message]
        ) {
            try {
                new $class($input);
                $this->fail('No exception thrown for the invalid value');
            } catch (ErrorRegistryException | ValidationException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }

        // only the names which are taken are still written completely
        $this->assertSame(
            ['\PHPModelGenerator\Exception\Generic\InvalidTypeException', '\PHPModelGenerator\Utils\JsonValue'],
            $this->getFullyQualifiedNames($className),
        );
        $this->assertSame(
            ['\PHPModelGenerator\Exception\Generic\InvalidTypeException'],
            $this->getFullyQualifiedNames($otherClassName),
        );
    }

    public static function collectErrorsDataProvider(): array
    {
        return [
            'Direct Exception' => [false],
            'Error Collection' => [true],
        ];
    }

    /**
     * @return string[]
     */
    private function getFullyQualifiedNames(string $className): array
    {
        preg_match_all(
            '/\\\\PHPModelGenerator\\\\[\w\\\\]+/',
            file_get_contents((new ReflectionClass($className))->getFileName()),
            $matches,
        );

        return array_values(array_unique($matches[0]));
    }
}
