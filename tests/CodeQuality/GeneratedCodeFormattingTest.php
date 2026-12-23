<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\CodeQuality;

use DateTime;
use PHPModelGenerator\Draft\Draft_2019_09;
use PHPModelGenerator\Filter\FilterInterface;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\Hook\SetterBeforeValidationHookInterface;
use PHPModelGenerator\SchemaProcessor\PostProcessor\AdditionalPropertiesAccessorPostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\BuilderClassPostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\EnumPostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PopulatePostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPModelGenerator\Utils\FunctionImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

/**
 * Runs the dedicated generated-code PHPCS ruleset (tests/generated_code_phpcs.xml) against classes generated
 * from schemas exercising allOf composition, pattern/additional properties, array tuples/items/contains,
 * if/then/else composition, propertyNames, schema dependencies and builder classes, to guard the formatting of
 * the generated PHP code itself.
 */
class GeneratedCodeFormattingTest extends AbstractPHPModelGeneratorTestCase
{
    public function testComposedPropertyGeneratesCodeMatchingTheCodingStandard(): void
    {
        $this->generateClassFromFile(
            'ComposedVehicle.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setImmutable(false)
                ->setCollectErrors(true),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    /**
     * A composition directly on the schema root (as opposed to a nested property like ComposedVehicle's "specs")
     * combined with setImmutable(false) activates RenderHelper::isMutableBaseValidator(), which wraps
     * ComposedItem.phptpl's shared per-composition-element validation body in an extra "} else {" for a
     * cache-check - a real nesting level deeper than the non-mutable-base-validator case covered above. Both
     * collectErrors states are covered since ComposedItemBody.phptpl also branches on collectErrors() internally.
     * Regression guard for the fix that extracted the shared body into its own ComposedItemBody.phptpl, rendered
     * once per composition element and indented to the correct depth depending on isMutableBaseValidator, instead
     * of relying on one literal indentation to be correct for both.
     */
    public function testRootLevelMutableCompositionGeneratesCodeMatchingTheCodingStandard(): void
    {
        $this->generateClassFromFile(
            'RootLevelMutableComposition.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setImmutable(false)
                ->setCollectErrors(true),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    public function testRootLevelMutableCompositionWithoutCollectErrorsGeneratesCodeMatchingTheCodingStandard(): void
    {
        $this->generateClassFromFile(
            'RootLevelMutableComposition.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setImmutable(false)
                ->setCollectErrors(false),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    /**
     * Generating without a namespace prefix is an intentionally supported configuration (setNamespacePrefix() is
     * optional), which tests/generated_code_phpcs.xml accounts for by excluding
     * PSR1.Classes.ClassDeclaration.MissingNamespace. Exercise that case explicitly so the exclusion is proven
     * necessary and correct, rather than trusting it was added for the right reason.
     */
    public function testComposedPropertyWithoutNamespaceGeneratesCodeMatchingTheCodingStandard(): void
    {
        $this->generateClassFromFile(
            'ComposedVehicle.json',
            (new GeneratorConfiguration())
                ->setImmutable(false)
                ->setCollectErrors(true),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    /**
     * PHP resolves a function call without an import at runtime, first in the namespace of the class. Every kind of
     * generated file (model, companion class of an accessor, builder, enum) has to import the functions it calls.
     */
    public function testGeneratedFilesImportTheFunctionsTheyCall(): void
    {
        $enumDirectory = TEST_BASE_DIR . DIRECTORY_SEPARATOR . 'Enum';
        $this->modifyModelGenerator = static function (ModelGenerator $generator) use ($enumDirectory): void {
            $generator
                ->addPostProcessor(new EnumPostProcessor($enumDirectory, '\\GeneratedCodeFormattingTest\\Enum'))
                ->addPostProcessor(new AdditionalPropertiesAccessorPostProcessor(true))
                ->addPostProcessor(new BuilderClassPostProcessor());
        };

        $this->generateClassFromFile(
            'FunctionImports.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setImmutable(false)
                ->setCollectErrors(true),
        );

        $files = array_merge(
            glob(MODEL_TEMP_PATH . DIRECTORY_SEPARATOR . '*.php'),
            glob($enumDirectory . DIRECTORY_SEPARATOR . '*.php'),
        );
        $this->assertCount(4, $files);

        foreach ($files as $file) {
            $code = file_get_contents($file);
            $this->assertSame($code, FunctionImporter::addImports($code), $file);
        }

        $model = file_get_contents($this->getGeneratedFiles()[0]);
        $this->assertStringContainsString("use function array_key_exists;\n", $model);
        $this->assertStringContainsString("use function is_string;\n", $model);

        $report = $this->runPhpcs($files);
        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    /**
     * Covers the indentLevel wiring of PatternProperties, AdditionalProperties, ArrayTuple, ArrayItem,
     * ArrayContains, ConditionalComposedItem (if/then/else), PropertyNames, SchemaDependency, a forbidden
     * (patternProperties: false) pattern, a writeOnly property's serialization-exclusion hook and
     * PopulatePostProcessor's populate() method in one generation pass, since each construct is an independent
     * top-level schema keyword/property/post-processor that doesn't interact with the others.
     * setSerialization(true) is required for the writeOnly exclusion hook to be generated at all.
     *
     * Also asserts the exact getter/setter docblock content for the "tags" property (which carries a
     * description, a $comment and an example) and the "config" property (which carries none of them), and the
     * exact blank-line spacing between declared properties (both schema properties, and a schema property
     * followed by an always-present internal one). phpcs's ruleset doesn't flag a blank docblock line missing
     * its "*" prefix, a run of several blank "*" lines in a row, or missing blank lines between properties, so
     * a phpcs-only assertion would not catch any of these regressing - only an exact string comparison does.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testComprehensivePropertyTypesGenerateCodeMatchingTheCodingStandard(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'ComprehensiveFormatting.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setImmutable(false)
                ->setCollectErrors(true)
                ->setSerialization(true),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));

        $classContent = file_get_contents(
            (new ReflectionClass('\\GeneratedCodeFormattingTest\\' . $className))->getFileName(),
        );

        // the nested item class name carries a per-run uniqid suffix, so match it as a wildcard instead of
        // asserting an exact, unpredictable class name
        $this->assertMatchesRegularExpression(
            '/' . preg_quote(
                <<<'DOCBLOCK'
                    /**
                     * Get the value of tags.
                     *
                     * The tags associated with this record
                     *
                     * internal: sourced from the tagging service
                     * @example ["urgent"]
                     *
                     * @return
                DOCBLOCK,
                '/',
            ) . ' \S+\[\]\|null' . preg_quote("\n     */", '/') . '/',
            $classContent,
        );

        $this->assertStringContainsString(
            <<<'DOCBLOCK'
                /**
                 * Get the value of config.
                 *
                 * @return mixed
                 */
            DOCBLOCK,
            $classContent,
        );

        // exactly one blank line between each declared property, before the next property's own attributes -
        // both between two schema properties and between a schema property and an always-present internal one
        $this->assertStringContainsString(
            <<<'PROPERTIES'
                protected $tags;

                #[JsonPointer('/dependencies/tags/properties/category')]
            PROPERTIES,
            $classContent,
        );
        $this->assertStringContainsString(
            <<<'PROPERTIES'
                protected array $_rawModelDataInput = [];

                #[Internal]
                /** @var Meta|null */
                private ?Meta $_metaAccessor = null;
            PROPERTIES,
            $classContent,
        );
    }

    /**
     * SchemaDependency.phptpl's and Populate.phptpl's shared validation bodies each sit at a different real
     * nesting depth depending on whether collectErrors() wraps them in a bare block or a try {} - the
     * collectErrors(true) case above never exercised the collectErrors(false) shape for either. Regression guard
     * for the fix that extracted both shared bodies into their own sub-templates (SchemaDependencyBody.phptpl,
     * PopulateBody.phptpl), rendered once each and indented to the correct depth for each branch, instead of
     * relying on one literal indentation to be correct for both.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testSchemaDependencyAndPopulateWithoutCollectErrorsGenerateCodeMatchingTheCodingStandard(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $this->generateClassFromFile(
            'ComprehensiveFormatting.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setImmutable(false)
                ->setCollectErrors(false)
                ->setSerialization(true),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    /**
     * A filter chain where a filter runs after a transforming filter (here: dateTime followed by a custom
     * stripTime filter) renders Filter.phptpl with skipTransformedValuesCheck populated ("!$transformationFailed
     * &&" prefixing the check), a branch the other tests never exercise since their filters aren't chained after
     * a transforming filter. That branch previously left a stray blank line ahead of the check whenever
     * skipTransformedValuesCheck was empty (the dateTime filter itself, first in the chain) - both states of the
     * same template need coverage since the fix could regress either independently.
     */
    public function testFilterChainGeneratesCodeMatchingTheCodingStandard(): void
    {
        $this->generateClassFromFile(
            'FilterChain.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->addFilter($this->getStripTimeFilter()),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    private function getStripTimeFilter(): FilterInterface
    {
        // getFilter() is embedded verbatim as a literal class reference in the generated code, so it must name a
        // real, non-anonymous class - self::class inside the anonymous FilterInterface wrapper below would
        // resolve to the anonymous class itself, producing an unreferenceable "class@anonymous..." name.
        return new class implements FilterInterface {
            public function getToken(): string
            {
                return 'stripTime';
            }

            public function getFilter(): array
            {
                return [GeneratedCodeFormattingTest::class, 'stripTimeFilter'];
            }
        };
    }

    public static function stripTimeFilter(?DateTime $value): ?DateTime
    {
        return $value?->setTime(0, 0);
    }

    /**
     * AdditionalPropertiesAccessorPostProcessor's additionalProperties() method is rendered through
     * RenderedMethod, which renders with autoIndent enabled (like every other rendering path in this library),
     * dedenting a standalone {% if %}'s body by one level before it is embedded.
     * AdditionalPropertiesAccessorMethod.phptpl previously wrote the "not immutable" branch's body at the same
     * column as the {% if %} tag itself instead of one level deeper as that convention requires, so the dedent
     * stripped real indentation instead of a no-op decorative level, under-indenting the setter/remover
     * arguments by one level. This only surfaces with setImmutable(false), since the whole branch is empty
     * otherwise.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testAdditionalPropertiesAccessorGeneratesCodeMatchingTheCodingStandard(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new AdditionalPropertiesAccessorPostProcessor());
        };

        $this->generateClassFromFile(
            'ComprehensiveFormatting.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setImmutable(false)
                ->setCollectErrors(true),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    /**
     * The validators of the items of an array and of the values of an object are rendered into methods of their own
     * (additional items, unevaluated items, contained items, additional, pattern and unevaluated properties). Both
     * error handling variants render the call inside a different amount of nesting levels.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testElementValidationMethodsGenerateCodeMatchingTheCodingStandard(
        GeneratorConfiguration $configuration,
    ): void {
        $this->generateClassFromFile(
            'ElementValidationMethods.json',
            $configuration
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setDraft(new Draft_2019_09()),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    /**
     * When two or more properties both match a patternProperties pattern, PatternPropertiesPostProcessor emits a
     * constructor hook with one "$this->_patternProperties[...][...] = &$this->...;" line per matching property.
     * Model.phptpl previously interpolated that hook's code with a raw {{ }} (no indent() wrapping), so only the
     * hook's first line inherited the template's ambient indentation - every subsequent line rendered at column
     * 0, since the hook itself concatenates its lines with no per-line indentation of its own. A single matching
     * property never exercised this, since the hook body was only ever one line.
     */
    public function testPatternPropertyMatchingObjectPropertyGeneratesCodeMatchingTheCodingStandard(): void
    {
        $this->generateClassFromFile(
            'PatternPropertyMatchingObjectProperty.json',
            (new GeneratorConfiguration())->setNamespacePrefix('\\GeneratedCodeFormattingTest'),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    /**
     * ComprehensiveFormatting.json's patternProperties always registers an internal
     * SetterBeforeValidationHookInterface hook (ExtendObjectPropertiesMatchingPatternPropertiesPostProcessor)
     * that returns '' for every property not matching a pattern - which is every property in this schema.
     * SchemaHookResolver::resolveHook() previously joined all hooks' code with "\n\n" unconditionally, so mixing
     * that empty hook with a second, real hook (registered below) left a stray "\n\n" in the joined result,
     * pushing the real hook's code onto its own line at column 0 regardless of the embedding template's ambient
     * indentation - a single-hook schema never exercised this, since join() of one element is a no-op.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testMultipleSetterHooksWithAnEmptyHookGenerateCodeMatchingTheCodingStandard(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new class () extends PostProcessor {
                public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
                {
                    $schema->addSchemaHook(new class () implements SetterBeforeValidationHookInterface {
                        public function getCode(PropertyInterface $property, bool $batchUpdate = false): string
                        {
                            return '// setter hook';
                        }
                    });
                }
            });
        };

        $this->generateClassFromFile(
            'ComprehensiveFormatting.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setImmutable(false)
                ->setCollectErrors(true)
                ->setSerialization(true),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    /**
     * The serializers of filtered array items are generated as one method per nested array level and are called by
     * the serializers of the array property and of the arrays held by additional and pattern properties. Covers
     * nested schema-form and tuple-form items, a recursive array (a level which calls itself, combined with a guarded
     * filter in the same slot) and the arrays held by pattern and additional properties.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    public function testNestedFilteredArrayItemSerializersGenerateCodeMatchingTheCodingStandard(): void
    {
        $this->generateClassFromFile(
            'NestedFilteredArrayItems.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setImmutable(false)
                ->setCollectErrors(true)
                ->setSerialization(true),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    /**
     * The validation of an element of a container (the items, a tuple index, the additional items, the contained
     * item and the unevaluated item of an array, the values of pattern and unevaluated properties) is rendered in an
     * evaluation scope with a try/finally block when the element is an array with unevaluatedItems. Covers every
     * container template, with and without collected errors.
     */
    #[DataProvider('collectErrorsDataProvider')]
    public function testEvaluationScopeOfNestedArraysGeneratesCodeMatchingTheCodingStandard(bool $collectErrors): void
    {
        $this->generateClassFromFile(
            'NestedUnevaluatedItems.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setImmutable(false)
                ->setCollectErrors($collectErrors),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    /**
     * The validators of a composition branch which carries an unevaluatedItems keyword are rendered in an evaluation
     * scope with a try/finally block. Covers the branches of allOf, anyOf, oneOf, not and the condition, then and else
     * branches of a conditional, and a composition nested in such a branch, with and without collected errors.
     */
    #[DataProvider('collectErrorsDataProvider')]
    public function testEvaluationScopeOfCompositionBranchesGeneratesCodeMatchingTheCodingStandard(
        bool $collectErrors,
    ): void {
        $this->generateClassFromFile(
            'BranchEvaluationScopes.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setImmutable(false)
                ->setCollectErrors($collectErrors),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    public static function collectErrorsDataProvider(): array
    {
        return [
            'direct exception' => [false],
            'collect errors' => [true],
        ];
    }

    public function testBuilderClassGeneratesCodeMatchingTheCodingStandard(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new BuilderClassPostProcessor());
        };

        $this->generateClassFromFile(
            'ComposedVehicle.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setCollectErrors(true),
        );

        // BuilderClassPostProcessor writes its Builder class directly to disk next to the main class file -
        // it never registers with ModelGenerator::generateModels(), so getGeneratedFiles() alone would miss it
        $builderFiles = array_map(
            static fn(string $file): string => str_replace('.php', 'Builder.php', $file),
            $this->getGeneratedFiles(),
        );

        $report = $this->runPhpcs([...$this->getGeneratedFiles(), ...$builderFiles]);

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    /**
     * The comparison of an enum and a const with object and array values is embedded into the validation of the
     * property (the property of an object, the value of the schema root) in both modes of the error handling.
     */
    #[DataProvider('enumAndConstOfObjectValuesDataProvider')]
    public function testEnumAndConstOfObjectValuesGenerateCodeMatchingTheCodingStandard(
        string $file,
        bool $collectErrors,
    ): void {
        $this->generateClassFromFile(
            $file,
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setImmutable(false)
                ->setCollectErrors($collectErrors),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    public static function enumAndConstOfObjectValuesDataProvider(): array
    {
        return self::combineDataProvider(
            [
                'properties' => ['EnumAndConstOfObjectValues.json'],
                'schema root' => ['RootLevelConstOfObject.json'],
            ],
            [
                'direct exception' => [false],
                'collect errors' => [true],
            ],
        );
    }

    /**
     * The check of a not composition of an optional property starts with the check whether the property is provided.
     */
    #[DataProvider('collectErrorsDataProvider')]
    public function testNotCompositionOfOptionalPropertiesGeneratesCodeMatchingTheCodingStandard(
        bool $collectErrors,
    ): void {
        $this->generateClassFromFile(
            'NotOfOptionalProperties.json',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('\\GeneratedCodeFormattingTest')
                ->setImmutable(false)
                ->setCollectErrors($collectErrors),
        );

        $report = $this->runPhpcs($this->getGeneratedFiles());

        $this->assertSame([], $this->collectMessages($report), $this->formatReport($report));
    }

    /**
     * @param string[] $files
     */
    private function runPhpcs(array $files): array
    {
        // phpcs writes its "Time: ...; Memory: ..." summary to stderr even for machine-readable reports, so
        // stderr must stay separate from stdout - merging it would corrupt the JSON report on stdout
        $command = sprintf(
            '%s --standard=%s --report=json %s',
            escapeshellarg(__DIR__ . '/../../vendor/bin/phpcs'),
            escapeshellarg(__DIR__ . '/../generated_code_phpcs.xml'),
            implode(' ', array_map('escapeshellarg', $files)),
        );

        $output = shell_exec($command);
        $report = json_decode($output ?? '', true);

        $this->assertIsArray($report, "phpcs didn't return a valid JSON report:\n" . $output);

        return $report;
    }

    /**
     * @return array{type: string, source: string, line: int, message: string}[]
     */
    private function collectMessages(array $report): array
    {
        $messages = [];

        foreach ($report['files'] as $file => $fileReport) {
            foreach ($fileReport['messages'] as $message) {
                $messages[] = [
                    'file' => $file,
                    'line' => $message['line'],
                    'type' => $message['type'],
                    'source' => $message['source'],
                    'message' => $message['message'],
                ];
            }
        }

        return $messages;
    }

    private function formatReport(array $report): string
    {
        $lines = ["phpcs found {$report['totals']['errors']} error(s) and {$report['totals']['warnings']} warning(s):"];

        foreach ($this->collectMessages($report) as $message) {
            $lines[] = sprintf(
                '%s:%d [%s] %s (%s)',
                basename($message['file']),
                $message['line'],
                $message['type'],
                $message['message'],
                $message['source'],
            );
        }

        return implode("\n", $lines);
    }
}
