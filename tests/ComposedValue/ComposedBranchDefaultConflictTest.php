<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Verifies the generation-time conflict detection rules for branch-level defaults:
 *
 * - allOf / anyOf cross-branch: two branches with the same property and differing defaults
 *   throw SchemaException (both branches can match simultaneously).
 * - Root × branch: a root property default that disagrees with a branch default throws
 *   SchemaException regardless of composition keyword.
 * - Root × branch same value: identical root and branch defaults are allowed; the default
 *   applies without error.
 */
class ComposedBranchDefaultConflictTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function conflictingDefaultSchemaProvider(): array
    {
        return [
            // allOf: both branches always match simultaneously — disagreement is unresolvable.
            'allOf cross-branch' => [
                'AllOfCrossBranchConflict.json',
                "#^Conflicting default values for property 'timeout' under allOf composition"
                . " in file .+\\.json: allOf/0=30, allOf/1=60 at line \\d+, column \\d+$#",
            ],
            // anyOf: multiple branches can match simultaneously — disagreement is unresolvable.
            'anyOf cross-branch' => [
                'AnyOfCrossBranchConflict.json',
                "#^Conflicting default values for property 'timeout' under anyOf composition"
                . " in file .+\\.json: anyOf/0=30, anyOf/1=60 at line \\d+, column \\d+$#",
            ],
            // Root default is unconditional — any branch default that disagrees conflicts.
            'root × oneOf branch' => [
                'RootBranchConflictOneOf.json',
                "#^Conflicting default values for property 'timeout' under oneOf composition"
                . " in file .+\\.json: root=30, oneOf/1=60 at line \\d+, column \\d+$#",
            ],
            'root × allOf branch' => [
                'RootBranchConflictAllOf.json',
                "#^Conflicting default values for property 'timeout' under allOf composition"
                . " in file .+\\.json: root=30, allOf/0=60 at line \\d+, column \\d+$#",
            ],
            'root × anyOf branch' => [
                'RootBranchConflictAnyOf.json',
                "#^Conflicting default values for property 'timeout' under anyOf composition"
                . " in file .+\\.json: root=30, anyOf/1=60 at line \\d+, column \\d+$#",
            ],
            'root × if/then branch' => [
                'RootBranchConflictIfThen.json',
                "#^Conflicting default values for property 'timeout' under if/then/else composition"
                . " in file .+\\.json: root=30, then=60 at line \\d+, column \\d+$#",
            ],
        ];
    }

    #[DataProvider('conflictingDefaultSchemaProvider')]
    public function testConflictingBranchDefaultsThrowSchemaException(
        string $schemaFile,
        string $expectedMessagePattern,
    ): void {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches($expectedMessagePattern);

        $this->generateClassFromFile(
            $schemaFile,
            (new GeneratorConfiguration())->setCollectErrors(false),
        );
    }

    /**
     * When the root property and a oneOf branch both declare the same default value, they
     * agree and no conflict is raised. The default must be applied as normal.
     */
    public function testRootBranchWithIdenticalDefaultsDoNotConflict(): void
    {
        $className = $this->generateClassFromFile(
            'RootBranchSameValueNoConflict.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // Both branches must be constructible; timeout defaults to 30 regardless of branch.
        $branchA = new $className(['kind' => 'A']);
        $this->assertSame(30, $branchA->getTimeout());

        $branchB = new $className(['kind' => 'B']);
        $this->assertSame(30, $branchB->getTimeout());
    }

    /**
     * Defaults stating the same number don't conflict, although the default of a `number` is the float 30.0 and the
     * default of an `integer` the int 30. Comparing the code of the defaults was rejected: it reported the same number
     * of an `integer` and a `number` declaration as conflicting defaults.
     */
    public function testSameNumberDefaultsOfDifferentTypesDoNotConflict(): void
    {
        $className = $this->generateClassFromFile(
            'RootBranchSameNumberOfDifferentTypesNoConflict.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $this->assertSame(30, (new $className())->getTimeout());
        $this->assertSame(10, (new $className(['timeout' => 10]))->getTimeout());
    }

    /**
     * A null default is no conflict with a branch default: the class doesn't assign a null default, so it doesn't
     * block the default of a matching branch either. Treating it like an assigned default was rejected: the root null
     * default next to a branch default and a null branch default next to the default of another branch failed the
     * generation as conflicting defaults.
     */
    public function testNullDefaultDoesNotConflictWithBranchDefaults(): void
    {
        $className = $this->generateClassFromFile(
            'NullDefaultNextToBranchDefaults.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // The branch stating null defaults matches: nothing is assigned
        $branchA = new $className(['kind' => 'A']);
        $this->assertNull($branchA->getTimeout());
        $this->assertNull($branchA->getRetries());

        // The branch with assigned defaults matches: they replace the root null default
        $branchB = new $className(['kind' => 'B']);
        $this->assertSame(30, $branchB->getTimeout());
        $this->assertSame(3, $branchB->getRetries());
    }
}
