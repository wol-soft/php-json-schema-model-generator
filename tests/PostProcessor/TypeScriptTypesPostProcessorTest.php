<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\PostProcessor;

use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\TypeScriptTypesPostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;

#[ApplicableDrafts]
class TypeScriptTypesPostProcessorTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * Each class is imported by its short name and only once, also a class which is used by several properties or only
     * as the item of an array. The enum holds the values of the PHP enum: 1.0 is the value 1 of an integer property.
     */
    public function testTypesAndEnumsAreRendered(): void
    {
        $targetDirectory = TEST_BASE_DIR . DIRECTORY_SEPARATOR . 'TypeScript';

        $this->modifyModelGenerator = static function (ModelGenerator $generator) use ($targetDirectory): void {
            $generator->addPostProcessor(new TypeScriptTypesPostProcessor($targetDirectory));
        };

        $this->generateDirectory('Types', (new GeneratorConfiguration())->setNamespacePrefix('TypeScript'));

        $this->assertSame(
            <<<'TS'
            import { Person_Address } from './Person_Address';
            import { Person_PetsItem } from './Person_PetsItem';
            import { PersonColor } from './PersonColor';
            import { PersonLevel } from './PersonLevel';

            export type Person = {
              name: string;
              age: number;
              active: boolean;
              tags: string[];
              nameOrId: string | number;
              untyped: any;
              homeAddress: Person_Address;
              workAddress: Person_Address;
              pets: Person_PetsItem[];
              color: PersonColor;
              level: PersonLevel;
            }
            TS,
            trim(file_get_contents($targetDirectory . DIRECTORY_SEPARATOR . 'Person.ts')),
        );

        $this->assertSame(
            <<<'TS'
            export enum PersonLevel {
              Low = 1,
              High = 2,
            }
            TS,
            trim(file_get_contents($targetDirectory . DIRECTORY_SEPARATOR . 'PersonLevel.ts')),
        );
    }
}
