<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The validators of `items: false`, `additionalItems` and of the 2020-12 `items` next to `prefixItems` count or
 * iterate the entries of the array. A value which is no array is rejected by the type check of the property (or
 * accepted as null by an optional property): the validators must not run for it.
 */
class ArrayValidatorsWithNonArrayValueTest extends AbstractPHPModelGeneratorTestCase
{
    public static function schemaFileDataProvider(): array
    {
        return [
            'Draft 7' => ['Draft07.json'],
            'Draft 2020-12' => ['Draft2020-12.json'],
        ];
    }

    public static function absentValueDataProvider(): array
    {
        return self::combineDataProvider(self::schemaFileDataProvider(), self::validationMethodDataProvider());
    }

    /**
     * With implicit null an optional property accepts null and is null when it is not provided.
     */
    #[DataProvider('absentValueDataProvider')]
    public function testAbsentOrNullValueOfAnOptionalArrayIsValid(
        string $file,
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile($file, $configuration);

        foreach ([[], ['empty' => null, 'closedTuple' => null, 'openTuple' => null]] as $input) {
            $object = new $className($input);

            $this->assertNull($object->getEmpty());
            $this->assertNull($object->getClosedTuple());
            $this->assertNull($object->getOpenTuple());
        }
    }

    /**
     * When errors are collected, the validation continues after the failed type check.
     */
    #[DataProvider('schemaFileDataProvider')]
    public function testNonArrayValueIsOnlyRejectedByTheTypeCheck(string $file): void
    {
        $className = $this->generateClassFromFile($file, new GeneratorConfiguration(), false, false);

        $exception = $this->catchException(
            static fn() => new $className(['empty' => null, 'closedTuple' => null, 'openTuple' => null]),
        );

        $this->assertInstanceOf(ErrorRegistryException::class, $exception);
        $this->assertSame(
            <<<ERROR
            Invalid type for 'empty': requires 'array', got 'NULL'
            Invalid type for 'closedTuple': requires 'array', got 'NULL'
            Invalid type for 'openTuple': requires 'array', got 'NULL'
            ERROR,
            $exception->getMessage(),
        );

        $exception = $this->catchException(
            static fn() => new $className(['empty' => 'abc', 'closedTuple' => 'abc', 'openTuple' => 'abc']),
        );

        $this->assertInstanceOf(ErrorRegistryException::class, $exception);
        $this->assertSame(
            <<<ERROR
            Invalid type for 'empty': requires 'array', got 'string'
            Invalid type for 'closedTuple': requires 'array', got 'string'
            Invalid type for 'openTuple': requires 'array', got 'string'
            ERROR,
            $exception->getMessage(),
        );
    }
}
