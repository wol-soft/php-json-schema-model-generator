<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests;

use Closure;
use Exception;
use FilesystemIterator;
use PHPModelGenerator\Attributes\JsonPointer;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Exception\JSONModelValidationException;
use PHPModelGenerator\Exception\RenderException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Interfaces\JSONModelInterface;
use PHPModelGenerator\Logger\EchoLogger;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProvider\OpenAPIv3Provider;
use PHPModelGenerator\SchemaProvider\RecursiveDirectoryProvider;
use PHPModelGenerator\Tests\CodeQuality\GeneratedCodeAuditor;
use PHPModelGenerator\Tests\Support\DraftRunContext;
use PHPModelGenerator\Utils\ClassNameGenerator;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Throwable;

abstract class AbstractPHPModelGeneratorTestCase extends TestCase
{
    protected const EXTERNAL_JSON_DIRECTORIES = [];

    protected $modifyModelGenerator;

    private array $names = [];

    private array $generatedFiles = [];

    protected string $lastGeneratedNamespacePrefix = '';

    /**
     * Destination directories copyExternalJSON() has written outside TEST_BASE_DIR (see its
     * docblock), tracked so registerExternalJsonCleanup()'s shutdown function can remove them.
     *
     * @var array<string, true>
     */
    private static array $externalJsonCopyRoots = [];

    private static bool $externalJsonCleanupRegistered = false;

    /**
     * Set up an empty directory for the tests
     */
    public function setUp(): void
    {
        parent::setUp();

        if (DraftRunContext::shouldSkipMethod(static::class, $this->name())) {
            $this->markTestSkipped('Not applicable for the requested JSON Schema draft.');
        }

        (new ModelGenerator())->generateModelDirectory(TEST_BASE_DIR);
        @mkdir(TEST_BASE_DIR . '/Models');
    }

    /**
     * Check if the test has failed. In this case move all JSON files and generated classes in a directory for debugging
     *
     * Additionally clear the test folder so the next test starts in an empty environment
     */
    public function tearDown(): void
    {
        parent::tearDown();

        if ($this->status()->isFailure() || $this->status()->isError()) {
            $failedResultDir = FAILED_CLASSES_PATH . preg_replace('/[^a-z0-9]+/i', '-', $this->name());
            $dir = TEST_BASE_DIR;

            $failedDirIterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            );
            foreach ($failedDirIterator as $item) {
                $file = (string) $item;
                $nestedDir = dirname(str_replace($dir, '', $file));

                if (!is_dir($failedResultDir . $nestedDir)) {
                    @mkdir($failedResultDir . $nestedDir, 0755, true);
                }

                copy(
                    $file,
                    $failedResultDir . $nestedDir . DIRECTORY_SEPARATOR . basename($file),
                );
            }
        }

        if (GeneratedCodeAuditor::isEnabled()) {
            GeneratedCodeAuditor::collect(TEST_BASE_DIR . '/Models', static::class . '::' . $this->name());
        }

        $this->names = [];
        $this->generatedFiles = [];
    }

    /**
     * Copy given external JSON schema files into the tmp directory to make them available during
     * model generation.
     *
     * The destination must sit one level above TEST_BASE_DIR, not inside it: an
     * EXTERNAL_JSON_DIRECTORIES entry (e.g. "../SomeTest_external") is relative to the fixture's
     * schema directory, which is also how the fixture's own `$ref` keywords reference it -
     * resolved at generation time relative to TEST_BASE_DIR, where generateClass() writes the
     * temporary schema file.
     *
     * That destination sits outside TEST_BASE_DIR, so bootstrap.php's shutdown cleanup never
     * touches it - left alone it accumulates forever in the shared system temp directory. Each
     * copy is therefore (a) preceded by clearing any pre-existing content at the destination, and
     * (b) tracked in self::$externalJsonCopyRoots for registerExternalJsonCleanup() to remove at
     * process exit. Known residual gap: the destination name is not session-unique (it can't be,
     * without also rewriting every fixture's `$ref` strings), so two fully concurrent test-suite
     * processes can still collide - accepted, since this only closes the never-cleaned
     * accumulation a single/sequential run hits.
     */
    private function copyExternalJSON(): void
    {
        $copyBaseDir = __DIR__ . "/Schema/{$this->getStaticClassName()}/";

        foreach (static::EXTERNAL_JSON_DIRECTORIES as $directory) {
            $sourceRoot = realpath($copyBaseDir . $directory);

            if ($sourceRoot === false) {
                continue;
            }

            $destinationRoot = dirname(TEST_BASE_DIR) . DIRECTORY_SEPARATOR . basename($sourceRoot);

            self::$externalJsonCopyRoots[$destinationRoot] = true;
            self::registerExternalJsonCleanup();
            self::removeDirectoryRecursively($destinationRoot);

            $sourceIterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($sourceRoot, FilesystemIterator::SKIP_DOTS),
            );

            foreach ($sourceIterator as $file) {
                $destination = $destinationRoot . DIRECTORY_SEPARATOR
                    . substr((string) $file, strlen($sourceRoot) + 1);

                @mkdir(dirname($destination), 0777, true);
                @copy((string) $file, $destination);
            }
        }
    }

    /**
     * Registers, at most once per process, a shutdown function that removes every destination
     * copyExternalJSON() has recorded. Warnings inside must stay suppressed (@-operators in
     * removeDirectoryRecursively()): this runs after the last test finishes, with no TestCase on
     * the call stack, so an unsuppressed warning would crash the run via PHPUnit's
     * NoTestCaseObjectOnCallStackException instead of just leaving the directory behind.
     */
    private static function registerExternalJsonCleanup(): void
    {
        if (self::$externalJsonCleanupRegistered) {
            return;
        }

        self::$externalJsonCleanupRegistered = true;

        register_shutdown_function(static function (): void {
            foreach (array_keys(self::$externalJsonCopyRoots) as $destinationRoot) {
                self::removeDirectoryRecursively($destinationRoot);
            }
        });
    }

    /**
     * A no-op when $directory does not exist.
     */
    private static function removeDirectoryRecursively(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            $file->isDir() ? @rmdir($file->getRealPath()) : @unlink($file->getRealPath());
        }

        @rmdir($directory);
    }

    /**
     * Generate a class from a given JSON schema file and return the FQCN
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    protected function generateClassFromFile(
        string $file,
        ?GeneratorConfiguration $generatorConfiguration = null,
        bool $originalClassNames = false,
        bool $implicitNull = true,
        string $schemaProviderClass = RecursiveDirectoryProvider::class,
    ): string {
        return $this->generateClass(
            file_get_contents($this->getSchemaFilePath($file)),
            $generatorConfiguration,
            $originalClassNames,
            $implicitNull,
            $schemaProviderClass,
        );
    }

    /**
     * Generate a class from a file template and apply all $values via sprintf to the template
     *
     * @param string[]                    $values
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    protected function generateClassFromFileTemplate(
        string $file,
        array $values,
        ?GeneratorConfiguration $generatorConfiguration = null,
        bool $escape = true,
        bool $implicitNull = true,
        string $schemaProviderClass = RecursiveDirectoryProvider::class,
        bool $originalClassNames = false,
    ): string {
        return $this->generateClass(
            sprintf(
                file_get_contents($this->getSchemaFilePath($file)),
                ...array_map(
                    static fn(string $item): string =>
                        $escape ? str_replace("'", '"', addcslashes($item, '"\\')) : $item,
                    $values,
                )
            ),
            $generatorConfiguration,
            $originalClassNames,
            $implicitNull,
            $schemaProviderClass,
        );
    }

    /**
     * The file://localhost URL of a local path. Appending the path to 'file://localhost' as it is works for a Unix
     * path only: a Windows path (C:\Users\...) gives no URL at all, so a schema using it as $id silently resolves its
     * references against the document instead. The path of the URL needs forward slashes and a slash in front of the
     * drive letter (file://localhost/C:/Users/...), which the file stream wrapper of PHP opens on Windows.
     */
    protected function getLocalFileUrl(string $path): string
    {
        $urlPath = str_replace('\\', '/', $path);

        return 'file://localhost' . (str_starts_with($urlPath, '/') ? '' : '/') . $urlPath;
    }

    /**
     * Generate a class from a given JSON schema string and return the FQCN
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    protected function generateClass(
        string $jsonSchema,
        ?GeneratorConfiguration $generatorConfiguration = null,
        bool $originalClassNames = false,
        bool $implicitNull = true,
        string $schemaProviderClass = RecursiveDirectoryProvider::class,
    ): string {
        $generatorConfiguration = clone (
            $generatorConfiguration ?? (new GeneratorConfiguration())
                ->setCollectErrors(false)
        );
        $generatorConfiguration->setImplicitNull($implicitNull);

        $draft = DraftRunContext::getDraftForDataName(static::class, $this->name(), (string) $this->dataName());
        if ($draft !== null) {
            $generatorConfiguration->setDraft($draft->createDraftInstance());
        }

        $this->silenceDefaultLogger($generatorConfiguration);

        $baseDir = TEST_BASE_DIR;

        $baseDirIterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($baseDirIterator as $item) {
            unlink((string) $item);
        }

        $className = $this->getClassName();

        if (!$originalClassNames) {
            // extend the class name generator to attach a uniqid as multiple test executions use identical title
            // properties which would lead to name collisions
            $generatorConfiguration->setClassNameGenerator(new class extends ClassNameGenerator {
                public function getClassName(
                    string $propertyName,
                    JsonSchema $schema,
                    bool $isMergeClass,
                    string $currentClassName = '',
                ): string {
                    return parent::getClassName($propertyName, $schema, $isMergeClass, $currentClassName) .
                        ($currentClassName ? uniqid() : '');
                }
            });

            // generate an object ID for valid JSON schema files to avoid class name collisions in the testing process
            $jsonSchemaArray = json_decode($jsonSchema, true);
            if ($jsonSchemaArray) {
                $jsonSchemaArray['title'] = $className;

                if (isset($jsonSchemaArray['components']['schemas'])) {
                    $counter = 0;
                    foreach ($jsonSchemaArray['components']['schemas'] as &$schema) {
                        $schema['title'] = $className . '_' . $counter++;
                    }
                }

                // Keep the zero fraction of a float literal (`1.0`): without the flag it is written as the int `1`,
                // and the generator would see another schema than the fixture states.
                $jsonSchema = json_encode($jsonSchemaArray, JSON_PRESERVE_ZERO_FRACTION);
            }
        }

        $mainFile = $baseDir . DIRECTORY_SEPARATOR . $className . '.json';
        file_put_contents($mainFile, $jsonSchema);
        $this->copyExternalJSON();

        switch ($schemaProviderClass) {
            case RecursiveDirectoryProvider::class:
                $schemaProvider = new RecursiveDirectoryProvider($baseDir);
                break;
            case OpenAPIv3Provider::class:
                $schemaProvider = new OpenAPIv3Provider($mainFile);
                break;
            default:
                throw new Exception("Schema provider $schemaProviderClass not supported");
        }

        $generator = new ModelGenerator($generatorConfiguration);
        if (is_callable($this->modifyModelGenerator)) {
            ($this->modifyModelGenerator)($generator);
        }

        $generatedFiles = $generator->generateModels(
            $schemaProvider,
            $baseDir . DIRECTORY_SEPARATOR . 'Models' . DIRECTORY_SEPARATOR,
        );

        foreach ($generatedFiles as $path) {
            $this->generatedFiles[] = $path;
        }

        return $className;
    }

    /**
     * Keeps the test suite silent by default without clobbering a logger a test explicitly
     * injected (e.g. a RecordingLogger to assert on emitted log entries) — only swaps out the
     * untouched default EchoLogger.
     */
    private function silenceDefaultLogger(GeneratorConfiguration $generatorConfiguration): void
    {
        if ($generatorConfiguration->getLogger() instanceof EchoLogger) {
            $generatorConfiguration->setLogger(new NullLogger());
        }
    }

    /**
     * Generate objects for all JSON-Schema files in the given directory
     *
     * @throws FileSystemException
     * @throws RenderException
     * @throws SchemaException
     */
    protected function generateDirectory(string $directory, GeneratorConfiguration $configuration): array
    {
        $configuration = clone $configuration;

        $draft = DraftRunContext::getDraftForDataName(static::class, $this->name(), (string) $this->dataName());
        if ($draft !== null) {
            $configuration->setDraft($draft->createDraftInstance());
            $draftSuffix = preg_replace('/[^a-zA-Z0-9]/', '', $draft->label());
            $baseNamespace = $configuration->getNamespacePrefix();
            $newNamespace = $baseNamespace !== ''
                ? $baseNamespace . '_' . $draftSuffix
                : $draftSuffix;
            $configuration->setNamespacePrefix($newNamespace);
        }

        $this->lastGeneratedNamespacePrefix = $configuration->getNamespacePrefix();
        $this->silenceDefaultLogger($configuration);

        $generator = new ModelGenerator($configuration);
        if (is_callable($this->modifyModelGenerator)) {
            ($this->modifyModelGenerator)($generator);
        }

        $generatedClasses = $generator->generateModels(
            new RecursiveDirectoryProvider(__DIR__ . '/Schema/' . $this->getStaticClassName() . '/' . $directory),
            MODEL_TEMP_PATH,
        );

        foreach ($generatedClasses as $path) {
            $this->generatedFiles[] = $path;
        }

        return $generatedClasses;
    }

    /**
     * Combine two data providers
     */
    protected static function combineDataProvider(array $dataProvider1, array $dataProvider2): array
    {
        $result = [];
        foreach ($dataProvider1 as $dp1Key => $dp1Value) {
            foreach ($dataProvider2 as $dp2Key => $dp2Value) {
                $result["$dp1Key - $dp2Key"] = array_merge($dp1Value, $dp2Value);
            }
        }

        return $result;
    }

    /**
     * Expect a validation error based on the given configuration
     */
    protected function expectValidationError(GeneratorConfiguration $configuration, array | string $messages): void
    {
        if (!is_array($messages)) {
            $messages = [$messages];
        }

        if ($configuration->collectErrors()) {
            $this->expectException(ErrorRegistryException::class);
            $this->expectExceptionMessage(join("\n", $messages));
        } else {
            $this->expectException(ValidationException::class);
            $this->expectExceptionMessage($messages[0]);
        }
    }

    /**
     * Expect a validation error based on the given configuration matching the given message(s)
     */
    protected function expectValidationErrorRegExp(
        GeneratorConfiguration $configuration,
        array | string $messages,
    ): void {
        if (!is_array($messages)) {
            $messages = [$messages];
        }

        if ($configuration->collectErrors()) {
            $this->expectException(ErrorRegistryException::class);
            $this->expectExceptionMessageMatches(str_replace("/\n/", "\n", join("\n", $messages)));
        } else {
            $this->expectException(ValidationException::class);
            $this->expectExceptionMessageMatches($messages[0]);
        }
    }

    /**
     * Execute the callable and return the exception it throws (null if it doesn't throw). Unlike expectException()
     * the test continues afterwards, e.g. to assert the model state after a rejected update. Unlike a try/catch around
     * the call followed by $this->fail(), the AssertionFailedError of a missing exception isn't caught as the
     * exception under test.
     */
    protected function catchException(Closure $callable): ?Throwable
    {
        try {
            $callable();
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }

    /**
     * Set up an ErrorRegistryException containing the given messages
     */
    protected function getErrorRegistryException(array $messages): ErrorRegistryException
    {
        $errorRegistry = new ErrorRegistryException();

        foreach ($messages as $message) {
            $errorRegistry->addError($message);
        }

        return $errorRegistry;
    }

    /**
     * Checks whether any entry recorded by a RecordingLogger matches the given level, message
     * template, and (optionally) a subset of expected context values.
     *
     * @param array<int, array{level: string, message: string, context: array}> $entries
     */
    protected function hasLogEntry(array $entries, string $level, string $message, array $expectedContext = []): bool
    {
        foreach ($entries as $entry) {
            if ($entry['level'] !== $level || $entry['message'] !== $message) {
                continue;
            }

            if (array_intersect_key($entry['context'], $expectedContext) === $expectedContext) {
                return true;
            }
        }

        return false;
    }

    /**
     * Asserts that $file is the schema file the last generation of this test wrote into TEST_BASE_DIR,
     * e.g. the file a generation-time warning names. The file name contains the unique class name of
     * the test run, so only its location and extension are predictable.
     */
    protected function assertSchemaFileOfThisTest(?string $file): void
    {
        $this->assertIsString($file, 'Expected the schema file to be named');
        $this->assertStringEndsWith('.json', $file);
        $this->assertSame(realpath(TEST_BASE_DIR), realpath(dirname($file)));
    }

    /**
     * Asserts the complete message of a validation failure. The template is the full expected message in
     * which every generated class name (unique per test run and therefore unpredictable) is written as
     * the %class% placeholder; everything else must match literally.
     */
    protected function assertMessageMatchesTemplate(string $template, string $actualMessage): void
    {
        $pattern = '/^' . str_replace(preg_quote('%class%', '/'), '[A-Za-z0-9_]+', preg_quote($template, '/')) . '$/';

        $this->assertMatchesRegularExpression($pattern, $actualMessage);
    }

    /**
     * The exception a model throws for a violation: with collected errors every violation is part of an
     * ErrorRegistryException, otherwise the exception of the violation itself is thrown.
     *
     * @param class-string<ValidationException> $exceptionClass
     *
     * @return class-string<JSONModelValidationException>
     */
    protected function getExpectedExceptionClass(
        GeneratorConfiguration $configuration,
        string $exceptionClass,
    ): string {
        return $configuration->collectErrors() ? ErrorRegistryException::class : $exceptionClass;
    }

    /**
     * Asserts that instantiating the generated class with the given input fails with the given exception
     * class and complete message (see assertMessageMatchesTemplate for the %class% placeholder).
     *
     * @param class-string<JSONModelValidationException> $expectedException
     */
    protected function assertInstantiationFailsWithMessage(
        string $className,
        array $input,
        string $expectedException,
        string $messageTemplate,
    ): void {
        try {
            new $className($input);
        } catch (JSONModelValidationException $exception) {
            $this->assertInstanceOf($expectedException, $exception);
            $this->assertMessageMatchesTemplate($messageTemplate, $exception->getMessage());

            return;
        }

        $this->fail('Expected ' . $expectedException . ' for input ' . json_encode($input));
    }

    /**
     * Check if the given error registry exception contains the requested exception.
     *
     * @throws AssertionFailedError
     */
    protected function assertErrorRegistryContainsException(
        ErrorRegistryException $registryException,
        string $expectedException,
    ): ValidationException {
        foreach ($registryException->getErrors() as $error) {
            if ($error instanceof $expectedException) {
                return $error;
            }
        }

        $this->fail("Error exception $expectedException not found in error registry exception");
    }

    protected function assertClassHasJsonPointer(JSONModelInterface $object, string $expectedPointer): void
    {
        $this->assertJsonPointer(new ReflectionClass($object), $expectedPointer);
    }

    protected function assertPropertyHasJsonPointer(
        JSONModelInterface $object,
        string $property,
        string $expectedPointer,
    ): void {
        $this->assertJsonPointer(new ReflectionClass($object)->getProperty($property), $expectedPointer);
    }

    private function assertJsonPointer(ReflectionClass | ReflectionProperty $target, string $expectedPointer): void
    {
        $attributes = $target->getAttributes(JsonPointer::class);
        $this->assertCount(1, $attributes);
        $this->assertCount(1, $attributes[0]->getArguments());
        $this->assertSame($expectedPointer, $attributes[0]->getArguments()[0]);
    }

    public static function validationMethodDataProvider(): array
    {
        return [
            'Error Collection' => [new GeneratorConfiguration()],
            'Direct Exception' => [(new GeneratorConfiguration())->setCollectErrors(false)],
        ];
    }

    public static function implicitNullDataProvider(): array
    {
        return [
            'implicit null enabled' => [true],
            'implicit null disabled' => [false],
        ];
    }

    /**
     * Both settings of setImplicitObjectComposition(), for behaviour that must not depend on it.
     */
    public static function implicitObjectCompositionDataProvider(): array
    {
        return [
            'implicit object composition denied' => [new GeneratorConfiguration()],
            'implicit object composition allowed' => [
                (new GeneratorConfiguration())->setImplicitObjectComposition(true),
            ],
        ];
    }

    public static function namespaceDataProvider(): array
    {
        return [
            'No namespace' => [''],
            'Custom namespace' => ['\MyApp\Model\\'],
        ];
    }

    /**
     * Get the annotated type for an object property
     */
    protected function getPropertyTypeAnnotation(string | object $object, string $property): string
    {
        $matches = [];
        preg_match(
            '/@var\s+([^\s]+)\s/',
            (new ReflectionClass($object))->getProperty($property)->getDocComment(),
            $matches,
        );

        return $matches[1];
    }

    /**
     * Get the annotated return type for an object method
     */
    protected function getReturnTypeAnnotation(string | object $object, string $method): string
    {
        $matches = [];
        preg_match(
            '/@return\s+([^\s]+)\s/',
            (new ReflectionClass($object))->getMethod($method)->getDocComment(),
            $matches,
        );

        return $matches[1] ?? '';
    }

    /**
     * Get the annotated parameter type for an object method
     */
    protected function getParameterTypeAnnotation(string | object $object, string $method, int $parameter = 0): string
    {
        $matches = [];
        preg_match_all(
            '/@param\s+([^\s]*)\s?\$/',
            (new ReflectionClass($object))->getMethod($method)->getDocComment(),
            $matches,
        );

        return $matches[1][$parameter];
    }

    protected function getParameterType($object, string $method, int $parameter = 0): ?ReflectionType
    {
        return (new ReflectionClass($object))->getMethod($method)->getParameters()[$parameter]->getType();
    }

    protected function getReturnType($object, string $method): ?ReflectionType
    {
        return (new ReflectionClass($object))->getMethod($method)->getReturnType();
    }

    /**
     * Returns all type names from a native PHP return type hint.
     * Handles both ReflectionNamedType (single type) and ReflectionUnionType (union type).
     * Null is represented as the string 'null'. Returns [] if no type hint exists.
     */
    protected function getReturnTypeNames($object, string $method): array
    {
        return $this->reflectionTypeToNames($this->getReturnType($object, $method));
    }

    /**
     * Returns all type names from a native PHP parameter type hint.
     * Handles both ReflectionNamedType (single type) and ReflectionUnionType (union type).
     * Null is represented as the string 'null'. Returns [] if no type hint exists.
     */
    protected function getParameterTypeNames($object, string $method, int $parameter = 0): array
    {
        return $this->reflectionTypeToNames($this->getParameterType($object, $method, $parameter));
    }

    /**
     * Returns the native PHP type of a property declaration via Reflection.
     */
    protected function getPropertyType($object, string $property): ?ReflectionType
    {
        return (new ReflectionClass($object))->getProperty($property)->getType();
    }

    /**
     * Returns all type names from a native PHP property declaration type hint.
     * Handles both ReflectionNamedType (single type) and ReflectionUnionType (union type).
     * Null is represented as the string 'null'. Returns [] if no type hint exists.
     */
    protected function getPropertyTypeNames($object, string $property): array
    {
        return $this->reflectionTypeToNames($this->getPropertyType($object, $property));
    }

    private function reflectionTypeToNames(?ReflectionType $type): array
    {
        if (!$type) {
            return [];
        }

        if ($type instanceof ReflectionUnionType) {
            return array_map(
                static fn(ReflectionNamedType $namedType): string => $namedType->getName(),
                $type->getTypes(),
            );
        }

        /** @var ReflectionNamedType $type */
        $names = [$type->getName()];
        if ($type->allowsNull() && $type->getName() !== 'null') {
            $names[] = 'null';
        }

        return $names;
    }

    protected function getGeneratedFiles(): array
    {
        return $this->generatedFiles;
    }

    /**
     * Resolves the names of classes the generator emitted alongside a parent class — i.e.
     * files whose basename starts with the parent class name followed by an underscore. This
     * is the naming pattern the generator applies to nested schemas produced by properties,
     * composition branches, and `patternProperties` / `additionalProperties` value-subschemas.
     * The expected count is asserted so a change in the generator's naming scheme surfaces as
     * a clear failure rather than a downstream regex mismatch.
     *
     * Returns a plain string when exactly one nested class is expected (the ergonomic common
     * case for exception-message assertions); returns a list of names otherwise.
     *
     * @return string|string[]
     */
    protected function resolveNestedClassName(string $parentClassName, int $expectedCount = 1): string | array
    {
        $prefix = $parentClassName . '_';
        $nestedFiles = array_values(array_filter(
            $this->generatedFiles,
            static fn(string $path): bool => str_starts_with(basename($path), $prefix),
        ));

        $this->assertCount(
            $expectedCount,
            $nestedFiles,
            sprintf('expected %d nested class file(s) for %s', $expectedCount, $parentClassName),
        );

        $classNames = array_map(
            static fn(string $path): string => str_replace('.php', '', basename($path)),
            $nestedFiles,
        );

        return $expectedCount === 1 ? $classNames[0] : $classNames;
    }

    protected function getSchemaFilePath(string $file): string
    {
        return __DIR__ . '/Schema/' . $this->getStaticClassName() . '/' . $file;
    }

    /**
     * Generate a unique name for a class
     */
    private function getClassName(): string
    {
        // include the static class name to avoid collisions from loaded classes from multiple tests
        $name = $this->getStaticClassName() . '_' . uniqid();

        while (in_array($name, $this->names)) {
            $name .= '1';
        }

        $this->names[] = $name;

        return $name;
    }

    protected function getStaticClassName(): string
    {
        $parts = explode('\\', static::class);

        return end($parts);
    }
}
