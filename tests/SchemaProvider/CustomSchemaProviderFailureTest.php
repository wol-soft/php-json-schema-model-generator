<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\SchemaProvider;

use Closure;
use Exception;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProvider\SchemaProviderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;

/**
 * A custom schema provider loads a referenced file in its own way (e.g. from a network behind an authorization), so it
 * may fail with any exception. The failure is reported as a SchemaException which names the reference.
 */
class CustomSchemaProviderFailureTest extends TestCase
{
    private const string OUTPUT_DIRECTORY = TEST_BASE_DIR . '/CustomSchemaProviderFailureTest';

    protected function setUp(): void
    {
        @mkdir(self::OUTPUT_DIRECTORY, 0777, true);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob(self::OUTPUT_DIRECTORY . '/*'));
        rmdir(self::OUTPUT_DIRECTORY);
    }

    #[DataProvider('referenceProvider')]
    public function testFailureToLoadAReferencedFileIsAnUnresolvedReference(array $property): void
    {
        $failure = new RuntimeException('HTTP 500');

        $exception = $this->generateWithProvider($property, static fn(): never => throw $failure);

        $this->assertSame(
            'Unresolved Reference external.json#/definitions/item in file /schemas/Main.json',
            $exception->getMessage(),
        );

        $previous = $exception->getPrevious();
        $this->assertInstanceOf(SchemaException::class, $previous);
        $this->assertSame(
            "Failed to load referenced JSON-Schema file 'external.json' from '/schemas/Main.json': HTTP 500",
            $previous->getMessage(),
        );
        $this->assertSame($failure, $previous->getPrevious());
    }

    public static function referenceProvider(): array
    {
        $reference = ['$ref' => 'external.json#/definitions/item'];

        return [
            'reference of a property' => [$reference],
            'reference of an array item' => [['type' => 'array', 'items' => $reference]],
            'reference of a composition branch' => [['anyOf' => [['type' => 'string'], $reference]]],
        ];
    }

    /**
     * The referenced file is loaded, but an extension of the generator (here the logger) fails while the file is
     * processed: such a failure is reported like a failure to load the file.
     */
    public function testFailureWhileProcessingAReferencedFileIsAnUnresolvedReference(): void
    {
        $failure = new RuntimeException('Log unavailable');

        $exception = $this->generateWithProvider(
            ['$ref' => 'external.json#/definitions/item'],
            static fn(): JsonSchema => new JsonSchema(
                '/schemas/external.json',
                [
                    'type' => 'object',
                    'properties' => ['condition' => ['if' => ['type' => 'string']]],
                    'definitions' => ['item' => ['type' => 'string']],
                ],
            ),
            new class ($failure) extends AbstractLogger {
                public function __construct(private readonly Exception $failure)
                {
                }

                public function log($level, string | Stringable $message, array $context = []): void
                {
                    if (str_starts_with((string) $message, "'if' for property")) {
                        throw $this->failure;
                    }
                }
            },
        );

        $this->assertSame(
            'Unresolved Reference external.json#/definitions/item in file /schemas/Main.json',
            $exception->getMessage(),
        );
        $this->assertSame($failure, $exception->getPrevious());
    }

    /**
     * @param callable(): JsonSchema $loadReference
     */
    private function generateWithProvider(
        array $property,
        callable $loadReference,
        LoggerInterface $logger = new NullLogger(),
    ): SchemaException {
        $provider = new class ($property, $loadReference(...)) implements SchemaProviderInterface {
            public function __construct(private readonly array $property, private readonly Closure $loadReference)
            {
            }

            public function getSchemas(): iterable
            {
                yield new JsonSchema(
                    '/schemas/Main.json',
                    ['type' => 'object', 'properties' => ['value' => $this->property]],
                );
            }

            public function getBaseDirectory(): string
            {
                return '/schemas';
            }

            public function getRef(string $currentFile, ?string $id, string $ref): JsonSchema
            {
                return ($this->loadReference)();
            }
        };

        try {
            (new ModelGenerator((new GeneratorConfiguration())->setLogger($logger)))
                ->generateModels($provider, self::OUTPUT_DIRECTORY);
        } catch (SchemaException $exception) {
            return $exception;
        }

        $this->fail('Expected a SchemaException for a referenced file which cannot be used');
    }
}
