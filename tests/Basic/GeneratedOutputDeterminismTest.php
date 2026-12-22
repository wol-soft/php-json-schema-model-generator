<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use FilesystemIterator;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\ReservedMethodName;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProvider\RecursiveDirectoryProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Generated code is committed by users, so regenerating an unchanged schema must reproduce it
 * byte for byte - regardless of which other schemas are generated in the same run. Extracted
 * method names (the `_validate*_*` and `_getModifiedValues_*` families) are the generator's only
 * source of per-validator disambiguation and must therefore not depend on object identity or on
 * the processing order of unrelated schema files.
 */
class GeneratedOutputDeterminismTest extends TestCase
{
    private string $workDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'PHPModelGeneratorDeterminism_' . uniqid();
        mkdir($this->workDirectory, 0777, true);
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->workDirectory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($this->workDirectory);

        parent::tearDown();
    }

    /**
     * @param string[] $schemaFiles fixture file names to copy into the run's input directory
     *
     * @return array<string, string> generated file contents keyed by file name
     */
    private function generate(string $runName, array $schemaFiles): array
    {
        $inputDirectory = $this->workDirectory . DIRECTORY_SEPARATOR . $runName . '_in';
        $outputDirectory = $this->workDirectory . DIRECTORY_SEPARATOR . $runName . '_out';
        mkdir($inputDirectory);
        mkdir($outputDirectory);

        foreach ($schemaFiles as $schemaFile) {
            copy(
                __DIR__ . '/../Schema/GeneratedOutputDeterminismTest/' . $schemaFile,
                $inputDirectory . DIRECTORY_SEPARATOR . $schemaFile,
            );
        }

        // The generator loads every class it renders, so each run needs a namespace of its own;
        // the prefix is normalised away before the runs are compared.
        $namespacePrefix = 'Determinism' . ucfirst(str_replace('_', '', $runName));

        $generatedFiles = (new ModelGenerator(
            (new GeneratorConfiguration())
                ->setNamespacePrefix($namespacePrefix)
                ->setLogger(new NullLogger()),
        ))->generateModels(new RecursiveDirectoryProvider($inputDirectory), $outputDirectory);

        $contents = [];
        foreach ($generatedFiles as $generatedFile) {
            $contents[basename($generatedFile)] = str_replace(
                $namespacePrefix,
                'Determinism',
                file_get_contents($generatedFile),
            );
        }
        ksort($contents);

        return $contents;
    }

    /**
     * Two separate generation runs over the same schema set produce identical files.
     */
    public function testRegeneratingTheSameSchemasIsByteIdentical(): void
    {
        $firstRun = $this->generate('first', ['Primary.json', 'AAAUnrelated.json', 'SharedDefinitions.json']);
        $secondRun = $this->generate('second', ['Primary.json', 'AAAUnrelated.json', 'SharedDefinitions.json']);

        $this->assertNotEmpty($firstRun);
        $this->assertSame($firstRun, $secondRun);
    }

    /**
     * A derived class name which another class already took gets a hash of the schema appended. The references of the
     * schema enter the hash by the schema they point to, which must not depend on the directory the schemas are
     * generated from: each run generates from a directory of its own.
     */
    public function testHashedClassNamesDoNotDependOnTheDirectoryOfTheSchemas(): void
    {
        $firstRun = $this->generate('first', ['HashedClassName.json']);
        $secondRun = $this->generate('second', ['HashedClassName.json']);

        $hashedClassFiles = preg_grep('/^HashedClassName_Owner[0-9a-f]{32}\.php$/', array_keys($firstRun));
        $this->assertCount(1, $hashedClassFiles);
        $this->assertSame(array_keys($firstRun), array_keys($secondRun));
        $this->assertSame($firstRun, $secondRun);
    }

    /**
     * Adding an unrelated schema file - processed before the primary one - allocates objects and
     * shifts every object identity that follows. The primary schema's generated classes must not
     * notice: a name derived from object identity would rename its extracted methods and show up
     * as a spurious diff in users' committed code. The unrelated schema also refers to the twin
     * (same JSON) of the definition of a shared file the primary schema refers to: the shared file
     * numbers the names of the twins in the order the schemas refer to them, the primary class must
     * not take over that number.
     */
    public function testAddingAnUnrelatedSchemaDoesNotChangeOtherGeneratedClasses(): void
    {
        $alone = $this->generate('alone', ['Primary.json', 'SharedDefinitions.json']);
        $withUnrelated = $this->generate(
            'with_unrelated',
            ['AAAUnrelated.json', 'Primary.json', 'SharedDefinitions.json'],
        );

        $this->assertNotEmpty($alone);

        foreach ($alone as $fileName => $contents) {
            $this->assertArrayHasKey($fileName, $withUnrelated);
            $this->assertSame($contents, $withUnrelated[$fileName], "Generated file $fileName changed");
        }
    }

    /**
     * Method names are reserved per generated class: the first request for a name keeps it
     * unchanged, later requests for the same name get a numeric suffix, and reservations in one
     * class never influence another.
     */
    public function testMethodNameReservationIsScopedToTheSchemaAndOrderedByRequest(): void
    {
        $firstSchema = $this->createSchema();
        $secondSchema = $this->createSchema();

        $this->assertSame(
            '_validateTags_ArrayItem_abc',
            $firstSchema->reserveMethodName('_validateTags_ArrayItem_abc'),
        );
        $this->assertSame(
            '_validateTags_ArrayItem_abc_2',
            $firstSchema->reserveMethodName('_validateTags_ArrayItem_abc'),
        );
        $this->assertSame(
            '_validateTags_ArrayItem_abc_3',
            $firstSchema->reserveMethodName('_validateTags_ArrayItem_abc'),
        );
        $this->assertSame(
            '_validateTags_ArrayItem_other',
            $firstSchema->reserveMethodName('_validateTags_ArrayItem_other'),
        );

        $this->assertSame(
            '_validateTags_ArrayItem_abc',
            $secondSchema->reserveMethodName('_validateTags_ArrayItem_abc'),
        );
    }

    /**
     * A class renders methods whose names were reserved by other classes (the validators of a definition of another
     * file). Each schema reserves its names on its own, so the methods of two schemas may share a name. The class
     * gives the method of another schema the first name derived from the candidate the method was reserved for which
     * is neither reserved by the class itself nor claimed by another method.
     */
    public function testMethodNamesReservedByOtherSchemasAreClaimedUnderAFreeNameOfTheRenderingClass(): void
    {
        $renderingSchema = $this->createSchema();
        $firstReservingSchema = $this->createSchema();
        $secondReservingSchema = $this->createSchema();

        $renderingSchema->reserveMethodName('_validateTags_ArrayItem_abc');
        $renderingSchema->reserveMethodName('_validateTags_ArrayItem_abc');

        // the names reserved by the class itself are kept
        $this->assertSame(
            '_validateTags_ArrayItem_abc_2',
            $renderingSchema->claimMethodName(
                '_validateTags_ArrayItem_abc_2',
                '_validateTags_ArrayItem_abc',
                $renderingSchema,
            ),
        );

        // a name reserved by the class itself is never given to another schema
        $this->assertSame(
            '_validateTags_ArrayItem_abc_3',
            $renderingSchema->claimMethodName(
                '_validateTags_ArrayItem_abc',
                '_validateTags_ArrayItem_abc',
                $firstReservingSchema,
            ),
        );
        $this->assertSame(
            '_validateTags_ArrayItem_abc_4',
            $renderingSchema->claimMethodName(
                '_validateTags_ArrayItem_abc',
                '_validateTags_ArrayItem_abc',
                $secondReservingSchema,
            ),
        );
        // a method claimed again gets the same name
        $this->assertSame(
            '_validateTags_ArrayItem_abc_3',
            $renderingSchema->claimMethodName(
                '_validateTags_ArrayItem_abc',
                '_validateTags_ArrayItem_abc',
                $firstReservingSchema,
            ),
        );

        // the first method claiming a free name keeps it
        $this->assertSame(
            '_validateTags_ArrayItem_other',
            $renderingSchema->claimMethodName(
                '_validateTags_ArrayItem_other',
                '_validateTags_ArrayItem_other',
                $secondReservingSchema,
            ),
        );
        $this->assertSame(
            '_validateTags_ArrayItem_other_2',
            $renderingSchema->claimMethodName(
                '_validateTags_ArrayItem_other',
                '_validateTags_ArrayItem_other',
                $firstReservingSchema,
            ),
        );

        // The name derives from the candidate, not from the name the other schema reserved: a file holding two
        // definitions with the same JSON numbers them in the order the schemas of the run refer to them.
        $sharedSchema = $this->createSchema();
        $classSchema = $this->createSchema();
        ReservedMethodName::reserve($sharedSchema, '_validateContacts_ArrayItem_abc');
        $secondDefinitionMethod = ReservedMethodName::reserve($sharedSchema, '_validateContacts_ArrayItem_abc');

        $this->assertSame('_validateContacts_ArrayItem_abc', $secondDefinitionMethod->getNameIn($classSchema));
        // a derived method (bound to a property with another name) derives from the candidate as well
        $this->assertSame(
            '_validateContacts_ArrayItem_abc_1a2b3c4d',
            $secondDefinitionMethod->withSuffix('_1a2b3c4d')->getNameIn($classSchema),
        );
        // the shared schema renders its own methods under the names it reserved
        $this->assertSame('_validateContacts_ArrayItem_abc_2', $secondDefinitionMethod->getNameIn($sharedSchema));

        // A derived method of another schema follows the name of its method in the class, it never takes the name of a
        // derived method of the class itself (the subsets of compositions with the same JSON split around a filter).
        $ownMethod = ReservedMethodName::reserve($classSchema, '_validateValue_ComposedProperty_abc');
        $foreignMethod = ReservedMethodName::reserve($sharedSchema, '_validateValue_ComposedProperty_abc');

        $this->assertSame(
            '_validateValue_ComposedProperty_abc_pre_filter',
            $ownMethod->withSuffix('_pre_filter')->getNameIn($classSchema),
        );
        $this->assertSame(
            '_validateValue_ComposedProperty_abc_2_pre_filter',
            $foreignMethod->withSuffix('_pre_filter')->getNameIn($classSchema),
        );
        $this->assertSame(
            '_validateValue_ComposedProperty_abc_2_post_filter',
            $foreignMethod->withSuffix('_post_filter')->getNameIn($classSchema),
        );
    }

    private function createSchema(): Schema
    {
        return new Schema(
            $this->workDirectory . DIRECTORY_SEPARATOR . 'SchemaClassName.php',
            'SchemaClassNamespace',
            'SchemaClassName',
            new JsonSchema('schema.json', []),
        );
    }
}
