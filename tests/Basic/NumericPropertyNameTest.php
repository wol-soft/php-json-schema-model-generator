<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\ComposedValue\AllOfException;
use PHPModelGenerator\Exception\ComposedValue\OneOfException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\Generic\DeniedPropertyException;
use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Exception\Object\AdditionalPropertiesException;
use PHPModelGenerator\Exception\Object\InvalidAdditionalPropertiesException;
use PHPModelGenerator\Exception\Object\InvalidPatternPropertiesException;
use PHPModelGenerator\Exception\Object\RequiredValueException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\AdditionalPropertiesAccessorPostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PopulatePostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\UnevaluatedPropertiesAccessorPostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use ReflectionClass;

/**
 * PHP stores the numeric string key "1000" of a decoded JSON object as the integer key 1000: in the property maps of
 * the schema as well as in the model data. The generator has to cast the names back where it compares them strictly
 * or passes them to a string parameter, the generated code must not merge model data with a function which
 * renumbers integer keys.
 */
class NumericPropertyNameTest extends AbstractPHPModelGeneratorTestCase
{
    public function testPropertyDependencyOfNumericPropertyName(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'PropertyDependency.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        // the dependency of name on 1000 is satisfied by the provided numeric key
        $object = new $className(['name' => 'Hannes', '1000' => 'thousand', 'other' => 'value']);
        $this->assertSame('thousand', $object->get1000());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['name' => 'Hannes', 'other' => 'value'],
            ErrorRegistryException::class,
            <<<'MSG'
            Missing required attributes which are dependants of 'name':
              - '1000'
            MSG,
        );

        // the dependencies of the numeric property itself
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['name' => 'Hannes', '1000' => 'thousand'],
            ErrorRegistryException::class,
            <<<'MSG'
            Missing required attributes which are dependants of '1000':
              - 'other'
            MSG,
        );

        // populate keeps the numeric key of the stored model data
        $object->populate(['1000' => 'updated']);
        $this->assertSame('updated', $object->get1000());
        $this->assertSame(['name' => 'Hannes', 1000 => 'updated', 'other' => 'value'], $object->meta()->rawInput());

        // the dependency of name on 1000 is validated against the stored model data
        $object->populate(['name' => 'Dieter']);
        $this->assertSame('Dieter', $object->getName());

        $object->setName('Hans');
        $this->assertSame('Hans', $object->getName());
        $this->assertSame(['name' => 'Hans', 1000 => 'updated', 'other' => 'value'], $object->meta()->rawInput());

        /*
         * The setter of 1000 validates the dependencies of the other properties (name depends on 1000) but not the
         * dependencies of 1000 itself a second time: the violated dependency is reported once.
         */
        $object = new $className([]);

        try {
            $object->set1000('thousand');
            $this->fail('Expected the dependency of 1000 to be violated');
        } catch (ErrorRegistryException $exception) {
            $this->assertSame(
                <<<'MSG'
                Missing required attributes which are dependants of '1000':
                  - 'other'
                MSG,
                $exception->getMessage(),
            );
        }
    }

    /**
     * The setter of a property validates the dependencies of the other properties only if one of them depends on the
     * updated property. The dependencies of the numeric property itself must not count as the dependencies of another
     * property (the integer key of the dependency map doesn't equal the name strictly).
     */
    public function testSetterOfNumericPropertyDoesNotValidateItsOwnDependenciesAsForeignDependencies(): void
    {
        $className = $this->generateClassFromFile(
            'OwnDependency.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $object = new $className(['1000' => 'thousand', 'other' => 'value']);
        $object->set1000('updated');
        $this->assertSame('updated', $object->get1000());

        $source = file_get_contents((new ReflectionClass($className))->getFileName());

        $this->assertMatchesRegularExpression('/function set1000\(.*?\n    }\n/s', $source);
        preg_match('/function set1000\(.*?\n    }\n/s', $source, $setter);
        $this->assertStringNotContainsString('_executeDependencyValidators', $setter[0]);

        // the setter of other is the one which has to validate the dependency of 1000 on other
        preg_match('/function setOther\(.*?\n    }\n/s', $source, $setter);
        $this->assertStringContainsString('_executeDependencyValidators', $setter[0]);
    }

    public function testSchemaDependencyRequiringNumericPropertyName(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'SchemaDependency.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        $object = new $className(['name' => 'Hannes', '1000' => 'thousand']);
        $this->assertSame('thousand', $object->get1000());

        // the schema dependency is validated against the stored model data
        $object->setName('Dieter');
        $this->assertSame('Dieter', $object->getName());

        /*
         * An update of 1000 validates the schema dependency of name with the updated value of 1000, not with the
         * stored one: the update must not lose the numeric key when it is merged with the stored model data.
         */
        $object->set1000('updated');
        $this->assertSame('updated', $object->get1000());

        foreach (
            [
                'setter' => static fn() => $object->set1000('ab'),
                'populate' => static fn() => $object->populate(['1000' => 'ab']),
            ] as $update => $performUpdate
        ) {
            try {
                $performUpdate();
                $this->fail("Expected the $update to violate the schema dependency");
            } catch (ErrorRegistryException $exception) {
                $this->assertSame(
                    <<<'MSG'
                    Invalid schema which is dependant on 'name':
                      - Value for '1000' must not be shorter than 3
                    MSG,
                    $exception->getMessage(),
                );
            }

            $this->assertSame('updated', $object->get1000());
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['name' => 'Hannes'],
            ErrorRegistryException::class,
            <<<'MSG'
            Invalid schema which is dependant on 'name':
              - Missing required value for '1000'
            MSG,
        );
    }

    public function testMergedCompositionsWithNumericPropertyNames(): void
    {
        $className = $this->generateClassFromFile(
            'Composition.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $object = new $className(['1000' => 'thousand', 'nested' => ['2000' => ' padded ', 'label' => 'label']]);
        $this->assertSame('thousand', $object->get1000());

        // the filtered value of the nested object keeps its numeric key
        $this->assertSame('padded', $object->getNested()->get2000());
        $this->assertSame('label', $object->getNested()->getLabel());

        // the filtered value of a branch is merged into the data of the merged anyOf object by its numeric key
        $object->setMerged(['2000' => ' padded ', 'label' => 'label']);
        $this->assertSame('padded', $object->getMerged()->get2000());
        $this->assertSame('label', $object->getMerged()->getLabel());

        // the composition requiring 1000 is validated against the stored model data merged with the update
        $object->set1000('updated');
        $this->assertSame('updated', $object->get1000());
        $this->assertSame(1000, array_key_first($object->meta()->rawInput()));

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['nested' => []],
            AllOfException::class,
            <<<'MSG'
            Invalid value for '%class%' declined by composition constraint
              Requires to match all composition elements but matched 0 elements
              - Composition element #1: Failed
                * Missing required value for '1000'
            MSG,
        );
    }

    public function testFilteredBranchCompositionsWithNumericPropertyNames(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'FilteredBranchCompositions.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        // the oneOf branch which requires 2 must not match the data without 2, the filtered value is handed over
        $object = new $className(['1' => ' padded ', '3' => 'three']);
        $this->assertSame('padded', $object->get1());
        $this->assertSame('three', $object->get3());

        $object->set1(' updated ');
        $this->assertSame('updated', $object->get1());

        $object->populate(['1' => ' populated ', '4' => 'four']);
        $this->assertSame('populated', $object->get1());
        $this->assertSame('four', $object->get4());
        $this->assertSame([1 => ' populated ', 3 => 'three', 4 => 'four'], $object->meta()->rawInput());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['1' => 'one', '2' => 2],
            OneOfException::class,
            <<<'MSG'
            Invalid value for '%class%' declined by composition constraint
              Requires to match one composition element but matched 2 elements
              - Composition element #1: Valid
              - Composition element #2: Valid
            MSG,
        );
    }

    /**
     * The property 1 is not part of the update which switches the active branch, it is validated again with the raw
     * value from the stored model data merged with the update: only the trimmed branch trims the value.
     */
    public function testUpdateSwitchingTheActiveBranchRevalidatesNumericPropertyName(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'BranchSwitch.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $object = new $className(['kind' => 'trimmed', '1' => ' value ']);
        $this->assertSame('value', $object->get1());

        $object->populate(['kind' => 'raw']);
        $this->assertSame(' value ', $object->get1());

        $object->setKind('trimmed');
        $this->assertSame('value', $object->get1());
    }

    /**
     * Adding an additional property switches the active branch (maxProperties/minProperties): the numeric property
     * which is not part of the update is validated again with its raw value.
     */
    public function testAddedAdditionalPropertySwitchingTheActiveBranchRevalidatesNumericPropertyName(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new AdditionalPropertiesAccessorPostProcessor(true));
        };

        $className = $this->generateClassFromFile(
            'BranchSwitchByAdditionalProperty.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $object = new $className(['1' => ' value ']);
        $this->assertSame('value', $object->get1());

        $object->additionalProperties()->set('20', 'additional');
        $this->assertSame(' value ', $object->get1());
        $this->assertSame([1 => ' value ', 20 => 'additional'], $object->meta()->rawInput());
    }

    /**
     * Like the additional property above, an added unevaluated property switches the active branch. The unevaluated
     * properties of a populate are determined from the stored model data merged with the update: a renumbered key
     * would be an unevaluated property which violates the unevaluatedProperties schema.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testAddedUnevaluatedPropertySwitchingTheActiveBranchRevalidatesNumericPropertyName(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator
                ->addPostProcessor(new UnevaluatedPropertiesAccessorPostProcessor())
                ->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'BranchSwitchByUnevaluatedProperty.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $object = new $className(['1' => ' value ']);
        $this->assertSame('value', $object->get1());

        $object->unevaluatedProperties()->set('20', 20);
        $this->assertSame(' value ', $object->get1());

        $object->populate(['1' => ' populated ']);
        $this->assertSame(' populated ', $object->get1());
        $this->assertSame([1 => ' populated ', 20 => 20], $object->meta()->rawInput());
    }

    public function testObjectKeywordsWithNumericPropertyNames(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new AdditionalPropertiesAccessorPostProcessor());
        };

        $className = $this->generateClassFromFile(
            'ObjectKeywords.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false)->setSerialization(true),
        );

        $object = new $className(['10' => 'ten', '19' => 19, '30' => 'thirty']);
        $this->assertSame('ten', $object->get10());
        $this->assertSame('thirty', $object->additionalProperties()->get('30'));

        $object->additionalProperties()->set('31', 'thirty-one');
        $this->assertSame(['30' => 'thirty', '31' => 'thirty-one'], $object->additionalProperties()->getAll());

        // the serialization keeps the numeric keys of the properties, pattern properties and additional properties
        $serialized = $object->toArray();
        ksort($serialized);
        $this->assertSame(
            [10 => 'ten', 19 => 19, 30 => 'thirty', 31 => 'thirty-one', 'nested' => null],
            $serialized,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            [],
            RequiredValueException::class,
            "Missing required value for '10'",
        );

        /*
         * A nested object whose keys are 0 to n-1 in order can't be told apart from a list: json_decode() returns the
         * same PHP array for {"0": "zero"} and ["zero"]. Any other key makes the array an object.
         */
        $object = new $className(['10' => 'ten', 'nested' => ['0' => 'zero', 'key' => 'value']]);
        $this->assertSame('zero', $object->getNested()->get0());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['10' => 'ten', 'nested' => ['0' => 'zero']],
            InvalidTypeException::class,
            "Invalid type for 'nested': requires 'object', got 'array'",
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['10' => 'ten', '20' => 'twenty'],
            DeniedPropertyException::class,
            "Value for '20' is not allowed",
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['10' => 'ten', '19' => 'nineteen'],
            InvalidPatternPropertiesException::class,
            <<<'MSG'
            Provided JSON for '%class%' contains invalid pattern properties
              - invalid property '19' matching pattern '9'
                * Invalid type for 'pattern property': requires 'int', got 'string'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['10' => 'ten', '30' => 30],
            InvalidAdditionalPropertiesException::class,
            <<<'MSG'
            Provided JSON for '%class%' contains invalid additional properties
              - invalid additional property '30'
                * Invalid type for 'additional property': requires 'string', got 'integer'
            MSG,
        );
    }

    public function testNoAdditionalPropertiesWithNumericPropertyNames(): void
    {
        $className = $this->generateClassFromFile(
            'NoAdditionalProperties.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className(['1' => 'one', 'x2' => 'pattern']);
        $this->assertSame('one', $object->get1());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['1' => 'one', '2' => 'two'],
            AdditionalPropertiesException::class,
            "Provided JSON for '%class%' contains not allowed additional properties ['2']",
        );
    }

    /**
     * The additional properties of a schema with `additionalProperties: true` are collected without validation, the
     * keys matching a pattern are pattern properties and are not collected.
     */
    public function testCollectedAdditionalPropertiesWithNumericPropertyNames(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator
                ->addPostProcessor(new AdditionalPropertiesAccessorPostProcessor())
                ->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'AdditionalPropertiesTrue.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $object = new $className(['name' => 'Hannes', '10' => 'pattern', '20' => 'additional']);
        $this->assertSame([20 => 'additional'], $object->additionalProperties()->getAll());

        $object->populate(['11' => 'pattern', '21' => 'additional']);
        $this->assertSame([20 => 'additional', 21 => 'additional'], $object->additionalProperties()->getAll());
    }

    /**
     * A declared property matching a pattern with a default value receives the default of the pattern.
     */
    public function testPatternDefaultIsAppliedToNumericPropertyName(): void
    {
        $className = $this->generateClassFromFile('PatternDefault.json');

        $this->assertSame('pattern default', (new $className([]))->get10());
        $this->assertSame('provided', (new $className(['10' => 'provided']))->get10());
    }

    public function testConflictingDefaultsOfNumericPatternsAreRejected(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Conflicting default values for property '10' from multiple patternProperties patterns in file .+:"
                . " '1'='\\\\'first\\\\'', '0'='\\\\'second\\\\''\\. at line \\d+, column \\d+$/",
        );

        $this->generateClassFromFile('PatternDefaultConflict.json');
    }
}
