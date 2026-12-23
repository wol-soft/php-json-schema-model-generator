<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Support;

use FilesystemIterator;
use PhpToken;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;

/**
 * Checks the rules every test has to follow. The violations which existed when a rule was introduced are listed as
 * exceptions. The lists may only get shorter: a new violation fails, and so does an exception which isn't needed
 * anymore.
 */
final class TestStructureTest extends TestCase
{
    /**
     * The number of tests per class which select the draft themselves: declared drafts would override the draft which
     * is the subject of the test (the auto detection, a customized draft, a draft given by the configuration).
     */
    private const array TESTS_SELECTING_THEIR_DRAFT = [
        'ArrayContainsTest' => 1,
        'ArrayValidatorsWithNonArrayValueTest' => 2,
        'AutoDetectedDraftSubschemaTest' => 8,
        'DraftExtensibilityTest' => 6,
        'Issue186Test' => 1,
    ];

    /**
     * The number of tests per class which don't declare the drafts they apply to. Nobody has checked yet whether they
     * can run with all drafts.
     */
    private const array TESTS_WITHOUT_DECLARED_DRAFTS = [
        'ArrayItemReferenceTest' => 1,
        'ClassNameGeneratorTest' => 5,
        'ComposedAllOfAnyOfBranchDefaultTest' => 3,
        'ComposedBranchDefaultConflictTest' => 2,
        'ComposedFailedUpdateStateTest' => 4,
        'ComposedIfThenElseBranchDefaultTest' => 5,
        'ComposedNotUpdateTest' => 1,
        'ComposedObjectLevelKeywordUpdateTest' => 13,
        'ComposedObjectShapeValidationTest' => 16,
        'ComposedOneOfBranchDefaultTest' => 9,
        'ComposedPatternPropertyBranchDefaultTest' => 7,
        'CompositionAfterFailedTypeCheckTest' => 2,
        'ContentMediaStringTest' => 19,
        'DefinitionsOfAnotherFileTest' => 2,
        'DirectSerializerTest' => 5,
        'ErrorCollectionTest' => 3,
        'GeneratedCodeFormattingTest' => 13,
        'InstancePointerTest' => 5,
        'Issue129Test' => 4,
        'Issue130Test' => 2,
        'Issue133Test' => 6,
        'Issue137Test' => 4,
        'Issue167Test' => 12,
        'Issue168Test' => 4,
        'Issue169Test' => 4,
        'Issue179Test' => 1,
        'Issue189Test' => 8,
        'Issue199Test' => 3,
        'Issue72Test' => 27,
        'MergedPropertyTest' => 1,
        'NonValidationExceptionTest' => 4,
        'NumericPropertyNameTest' => 12,
        'OpenAPIv3ProviderTest' => 5,
        'PartiallyDeclaredBranchPropertyTest' => 3,
        'QuotedPatternPropertiesTest' => 1,
        'QuotedPropertyNameTest' => 8,
        'RefSiblingsTest' => 2,
        'SchemaKeywordPropertyNamesTest' => 1,
        'SetterObjectLevelValidationTest' => 5,
        'SetterUpdateRevalidationTest' => 4,
        'SingleFileProviderTest' => 5,
        'WholeFloatCountKeywordsTest' => 1,
    ];

    /** Groups of data providers with the same code */
    private const array IDENTICAL_DATA_PROVIDERS = [
        [
            'PatternPropertiesTest::invalidTypedPatternPropertyDataProvider',
            'StringPropertyTest::invalidPropertyTypeDataProvider',
        ],
        [
            'PatternPropertiesTest::validTypedPatternPropertyDataProvider',
            'StringPropertyTest::invalidStringFormatDataProvider',
        ],
        [
            'ComposedAllOfTest::validEmptyAllOfDataProvider',
            'ComposedNotTest::emptyNotDataProvider',
        ],
        [
            'ComposedAllOfTest::composedPropertyWithReferencedSchemaDataProvider',
            'ComposedOneOfTest::composedPropertyWithReferencedSchemaDataProvider',
        ],
        [
            'ComposedAllOfTest::referencedPersonDataProvider',
            'ComposedOneOfTest::referencedPersonDataProvider',
        ],
        [
            'ComposedAllOfTest::validComposedObjectDataProvider',
            'ComposedAnyOfTest::validComposedObjectDataProvider',
        ],
        [
            'ComposedAllOfTest::validComposedObjectWithRequiredPropertiesDataProvider',
            'ComposedAnyOfTest::validComposedObjectWithRequiredPropertiesDataProvider',
            'ComposedOneOfTest::validComposedObjectWithRequiredPropertiesDataProvider',
        ],
        [
            'ComposedAnyOfTest::validEmptyAnyOfDataProvider',
            'ComposedOneOfTest::validEmptyOneOfDataProvider',
        ],
        [
            'ComposedAnyOfTest::validPropertyTypeDataProvider',
            'ComposedOneOfTest::validPropertyTypeDataProvider',
        ],
        [
            'ComposedAnyOfTest::invalidPropertyTypeDataProvider',
            'ComposedOneOfTest::invalidPropertyTypeDataProvider',
        ],
        [
            'ComposedAnyOfTest::nullDataProvider',
            'ComposedOneOfTest::nullDataProvider',
        ],
        [
            'ComposedAnyOfTest::invalidObjectPropertyWithReferencedPersonSchemaDataProvider',
            'ComposedOneOfTest::invalidObjectPropertyWithReferencedPersonSchemaDataProvider',
        ],
        [
            'ComposedAnyOfTest::validComposedObjectDataProviderRequired',
            'ComposedOneOfTest::validComposedObjectDataProvider',
        ],
        [
            'ArrayContainsTest::validArrayContainsDataProvider',
            'ArrayPropertyTest::validArrayContainsDataProvider',
        ],
        [
            'ArrayContainsTest::invalidArrayContainsDataProvider',
            'ArrayPropertyTest::invalidArrayContainsDataProvider',
        ],
        [
            'FilterConfigurationTest::invalidCustomFilterDataProvider',
            'TransformingFilterTest::invalidCustomFilterDataProvider',
        ],
    ];

    /**
     * The schema files of a test are found by the short name of its class. Two generating classes with the same short
     * name would silently share a directory, and a directory without a class is left over from a removed or renamed
     * test. A unit test may have the name of a generating test, as it finds no files by its name.
     */
    public function testEverySchemaDirectoryBelongsToExactlyOneTestClass(): void
    {
        $classesByShortName = [];
        foreach ($this->getTestClasses() as $class) {
            $classesByShortName[$class->getShortName()][] = $class;
        }

        $violations = [];
        foreach ($this->getDirectoryNames(TEST_SCHEMA_DIR) as $directory) {
            $classes = $classesByShortName[preg_replace('/_external$/', '', $directory)] ?? [];
            $generatingClasses = array_filter(
                $classes,
                static fn(ReflectionClass $class): bool =>
                    $class->isSubclassOf(AbstractPHPModelGeneratorTestCase::class),
            );

            if ($directory !== 'Issues' && ($classes === [] || count($generatingClasses) > 1)) {
                $violations["tests/Schema/$directory"] = array_map(
                    static fn(ReflectionClass $class): string => $class->getName(),
                    $classes,
                );
            }
        }

        // an issue may have a second class for a regression, both use the directory of the issue
        foreach ($this->getDirectoryNames(TEST_SCHEMA_DIR . '/Issues') as $directory) {
            $issue = preg_replace('/_external$/', '', $directory);

            if (
                !isset($classesByShortName["Issue{$issue}Test"])
                && !isset($classesByShortName["RegressionIssue{$issue}Test"])
            ) {
                $violations["tests/Schema/Issues/$directory"] = [];
            }
        }

        $this->assertSame([], $violations, 'Each schema directory must belong to exactly one test class');
    }

    /**
     * Without declared drafts a test runs with the default draft only, also if all drafts are requested, and nothing
     * shows whether that is intended.
     */
    public function testEveryGeneratingTestDeclaresItsDrafts(): void
    {
        $violations = [];
        foreach ($this->getTestClasses() as $class) {
            if ($class->isAbstract() || !$class->isSubclassOf(AbstractPHPModelGeneratorTestCase::class)) {
                continue;
            }

            $undeclaredTests = array_filter(
                $class->getMethods(ReflectionMethod::IS_PUBLIC),
                static fn(ReflectionMethod $method): bool => str_starts_with($method->getName(), 'test')
                    && ApplicableDrafts::forMethod($class->getName(), $method->getName()) === null,
            );

            if ($undeclaredTests) {
                $violations[$class->getShortName()] = count($undeclaredTests);
            }
        }

        $exceptions = self::TESTS_SELECTING_THEIR_DRAFT + self::TESTS_WITHOUT_DECLARED_DRAFTS;
        ksort($exceptions);
        ksort($violations);

        $this->assertSame(
            $exceptions,
            $violations,
            'The number of tests without declared drafts has changed. More: add the attribute #[ApplicableDrafts] to'
                . ' the class or to the new tests. Less: adjust the exceptions',
        );
    }

    public function testDataProvidersAreNotCopied(): void
    {
        $providersByCode = [];
        foreach ($this->getTestClasses() as $class) {
            foreach ($this->getDeclaredDataProviders($class) as $method) {
                $providersByCode[$this->getNormalizedCode($method)][] =
                    $class->getShortName() . '::' . $method->getName();
            }
        }

        $violations = [];
        foreach ($providersByCode as $providers) {
            if (count($providers) > 1) {
                sort($providers);
                $violations[] = $providers;
            }
        }

        $exceptions = self::IDENTICAL_DATA_PROVIDERS;
        sort($exceptions);
        sort($violations);

        $this->assertSame(
            $exceptions,
            $violations,
            'The identical data providers have changed. More: use the provider of AbstractPHPModelGeneratorTestCase or'
                . ' move the provider to a place both tests can use. Less: adjust the exceptions',
        );
    }

    /**
     * @return array<ReflectionClass<TestCase>> the test classes and the abstract test cases
     */
    private function getTestClasses(): array
    {
        $testDirectory = dirname(TEST_SCHEMA_DIR);
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($testDirectory, FilesystemIterator::SKIP_DOTS),
        );

        $classes = [];
        foreach ($files as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($testDirectory) + 1));

            if (!str_starts_with($path, 'Schema/') && preg_match('/^(.*(?:Test|TestCase))\.php$/', $path, $matches)) {
                $classes[] = new ReflectionClass('PHPModelGenerator\\Tests\\' . str_replace('/', '\\', $matches[1]));
            }
        }

        return $classes;
    }

    /**
     * @return string[]
     */
    private function getDirectoryNames(string $directory): array
    {
        return array_map(basename(...), glob($directory . '/*', GLOB_ONLYDIR));
    }

    /**
     * The providers used by an attribute, and by their name also those which are only combined to another provider.
     *
     * The file of a method decides whether the class declares it. The declaring class of a trait method is the class
     * which uses the trait: a provider shared by a trait would be reported as copied.
     *
     * @return ReflectionMethod[]
     */
    private function getDeclaredDataProviders(ReflectionClass $class): array
    {
        $usedProviders = [];
        foreach ($class->getMethods() as $method) {
            foreach ($method->getAttributes(DataProvider::class) as $attribute) {
                $usedProviders[$attribute->getArguments()[0]] = true;
            }
        }

        return array_filter(
            $class->getMethods(ReflectionMethod::IS_STATIC),
            static fn(ReflectionMethod $method): bool => $method->getFileName() === $class->getFileName()
                && !$method->isAbstract()
                && (isset($usedProviders[$method->getName()]) || str_ends_with($method->getName(), 'Provider')),
        );
    }

    /**
     * The code of the method body, regardless of its formatting and comments.
     */
    private function getNormalizedCode(ReflectionMethod $method): string
    {
        $lines = array_slice(
            file($method->getFileName()),
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        );
        $code = join('', $lines);
        $tokens = array_filter(
            PhpToken::tokenize('<?php ' . substr($code, strpos($code, '{'))),
            static fn(PhpToken $token): bool => !$token->isIgnorable(),
        );

        return join(' ', array_map(static fn(PhpToken $token): string => $token->text, $tokens));
    }
}
