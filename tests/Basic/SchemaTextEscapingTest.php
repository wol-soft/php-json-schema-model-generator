<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use DateTime;
use PHPModelGenerator\Exception\Arrays\UnevaluatedItemsException;
use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\ComposedValue\NotException;
use PHPModelGenerator\Exception\Dependency\InvalidPropertyDependencyException;
use PHPModelGenerator\Exception\Dependency\InvalidSchemaDependencyException;
use PHPModelGenerator\Exception\Generic\DeniedPropertyException;
use PHPModelGenerator\Exception\Generic\InvalidConstException;
use PHPModelGenerator\Exception\Object\InvalidPatternPropertiesException;
use PHPModelGenerator\Exception\Object\RequiredValueException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\BuilderClassPostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PatternPropertiesAccessorPostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PopulatePostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use ReflectionClass;
use ReflectionMethod;

/**
 * Schema-derived text (property names, patterns, descriptions) is embedded into the generated PHP code. Every
 * embedding must survive the characters which are meaningful in its target context: quotes, backslashes and `$` in
 * string literals, `*` followed by `/` in docblocks.
 */
#[ApplicableDrafts]
class SchemaTextEscapingTest extends AbstractPHPModelGeneratorTestCase
{
    public function testPropertyNamesWithPhpStringMetaCharactersAreUsedVerbatim(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator
                ->addPostProcessor(new BuilderClassPostProcessor())
                ->addPostProcessor(new PopulatePostProcessor())
                ->addPostProcessor(new PatternPropertiesAccessorPostProcessor());
        };

        $className = $this->generateClassFromFile(
            'SpecialCharacterPropertyNames.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true)->setCollectErrors(false),
        );

        $input = [
            "it's" => 'ab',
            'back\\slash' => 'b',
            'dq"uote' => 'c',
            'dollar$var' => 'd',
            'end*/comment' => 'e',
            'trailing\\' => 'f',
        ];

        // instantiation, getters and serialization use the verbatim keys
        $object = new $className($input);
        $this->assertSame('ab', $object->getItS());
        $this->assertSame('b', $object->getBackSlash());
        $this->assertSame('c', $object->getDqUote());
        $this->assertSame('d', $object->getDollarVar());
        $this->assertSame('e', $object->getEndComment());
        $this->assertSame('f', $object->getTrailing());
        // the key order follows the property registration (the schema dependency of it's registers dq"uote first),
        // only the verbatim keys and their values matter here
        $serialized = $object->toArray();
        ksort($serialized);
        $expected = $input;
        ksort($expected);
        $this->assertSame($expected, $serialized);
        $this->assertSame(['dq"uote' => 'c', 'dollar$var' => 'd'], $object->patternProperties()->get('^d'));

        // the composition branch filter applies to the property named with a single quote
        $object->setItS('  xy  ');
        $this->assertSame('xy', $object->getItS());
        $this->assertSame('  xy  ', $object->meta()->rawInput()["it's"]);

        // setters and populate update the verbatim keys of the raw input
        $object->setDqUote('changed');
        $object->populate(['trailing\\' => 'populated']);
        $this->assertSame('changed', $object->meta()->rawInput()['dq"uote']);
        $this->assertSame('populated', $object->getTrailing());

        // required checks look up the verbatim key
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['dq"uote' => 'c'],
            RequiredValueException::class,
            "Missing required value for 'it's'",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ["it's" => 'ab'],
            RequiredValueException::class,
            "Missing required value for 'dq\"uote'",
        );

        // property dependencies of and on the special keys
        $this->assertInstantiationFailsWithMessage(
            $className,
            ["it's" => 'ab', 'dq"uote' => 'c', 'back\\slash' => 'b'],
            InvalidPropertyDependencyException::class,
            <<<'MSG'
            Missing required attributes which are dependants of 'back\slash':
              - 'trailing\'
            MSG,
        );

        // the schema dependency of the property named with a single quote
        $this->assertInstantiationFailsWithMessage(
            $className,
            ["it's" => 'ab', 'dq"uote' => ''],
            InvalidSchemaDependencyException::class,
            <<<'MSG'
            Invalid schema which is dependant on 'it's':
              - Value for 'dq"uote' must not be shorter than 1
            MSG,
        );

        // the setter of a dependant validates the dependencies of the other properties
        $object = new $className(["it's" => 'ab', 'dq"uote' => 'c', 'trailing\\' => 'f', 'end*/comment' => 'e']);
        $object->setBackSlash('b');
        $this->assertSame('b', $object->getBackSlash());

        // the builder reads and writes the verbatim keys
        $builderClassName = $className . 'Builder';
        $builder = (new $builderClassName())->setItS('ab')->setDqUote('c');
        $this->assertSame('ab', $builder->getItS());
        $this->assertSame(["it's" => 'ab', 'dq"uote' => 'c'], $builder->validate()->meta()->rawInput());
    }

    public function testSchemaDependencyOfHyphenatedPropertyGeneratesAValidClassName(): void
    {
        $className = $this->generateClassFromFile('HyphenatedSchemaDependency.json');

        $object = new $className(['credit-card' => '1234', 'billing-address' => 'Street 1']);
        $this->assertSame('1234', $object->getCreditCard());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['credit-card' => '1234'],
            InvalidSchemaDependencyException::class,
            <<<'MSG'
            Invalid schema which is dependant on 'credit-card':
              - Missing required value for 'billing-address'
            MSG,
        );
    }

    public function testPresenceChecksMatchPropertyNamesContainingDoubleQuotes(): void
    {
        $className = $this->generateClassFromFile(
            'DoubleQuotePresenceChecks.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
            false,
            false,
        );

        $object = new $className(['con"st' => 'fixed', 'no"t' => 1, 'any"Of' => 2]);
        $this->assertSame('fixed', $object->getConSt());
        $this->assertSame(1, $object->getNoT());
        $this->assertSame(2, $object->getAnyOf());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['con"st' => 'other'],
            InvalidConstException::class,
            "Value for 'con\"st' must be \"fixed\", got \"other\"",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['den"ied' => 'any'],
            DeniedPropertyException::class,
            "Value for 'den\"ied' is not allowed",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['no"t' => 'string'],
            NotException::class,
            <<<'MSG'
            Invalid value for 'no"t' declined by composition constraint
              Requires to match none composition element but matched 1 element
              - Composition element #1: Valid
            MSG,
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['any"Of' => 'string'],
            AnyOfException::class,
            <<<'MSG'
            Invalid value for 'any"Of' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * Invalid type for 'any"Of': requires 'int', got 'string'
            MSG,
        );
    }

    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    public function testArrayEvaluationTrackingWithQuotedPropertyName(): void
    {
        $className = $this->generateClassFromFile(
            'QuotedArrayPropertyName.json',
            (new GeneratorConfiguration())->setImmutable(false)->setSerialization(true)->setCollectErrors(false),
        );

        // items matched by contains are evaluated, unevaluatedItems rejects the others
        $object = new $className(["it's" => [1, 2], "tuple's" => ['a', '2025-01-01']]);
        $this->assertSame([1, 2], $object->getItS());
        $this->assertInstanceOf(DateTime::class, $object->getTupleS()[1]);
        $this->assertSame(['a', '2025-01-01T00:00:00+0000'], $object->toArray()["tuple's"]);

        $this->assertInstantiationFailsWithMessage(
            $className,
            ["it's" => [1, 'x']],
            UnevaluatedItemsException::class,
            "Provided JSON for 'it's' contains not allowed unevaluated items [#1]",
        );

        // a setter call starts a new evaluation pass for the property
        $object->setItS([3]);
        $this->assertSame([3], $object->getItS());
    }

    public function testPatternPropertiesWithQuotesAndBackslashes(): void
    {
        $className = $this->generateClassFromFile(
            'QuotesAndBackslashesInPatterns.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // the pattern ^c\\d$ matches the key c\d, which therefore is no additional property
        $object = new $className(['c\\d' => 'value']);
        $this->assertSame(['c\\d' => 'value'], $object->meta()->rawInput());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ["it's" => 1],
            InvalidPatternPropertiesException::class,
            <<<'MSG'
            Provided JSON for '%class%' contains invalid pattern properties
              - invalid property 'it's' matching pattern '^it's$'
                * Value for 'it's' is not allowed
            MSG,
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['a\\b' => 1],
            InvalidPatternPropertiesException::class,
            <<<'MSG'
            Provided JSON for '%class%' contains invalid pattern properties
              - invalid property 'a\b' matching pattern '^a\\b$'
                * Value for 'a\b' is not allowed
            MSG,
        );
    }

    /**
     * The empty pattern matches every key, so no key is an additional property, and every key is validated against
     * the subschema of the empty pattern. The patterns are joined into a single regex for the additionalProperties
     * check, which is an empty string for the empty pattern alone: the check must depend on the declared patterns,
     * not on the joined regex being non-empty. The subschema of the empty pattern is addressed by an empty JSON
     * pointer token, which must not be dropped when resolving it.
     */
    public function testEmptyPatternPropertyCoversEveryKeyForAdditionalProperties(): void
    {
        $className = $this->generateClassFromFile(
            'EmptyPatternProperty.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className(['any' => 'value', 'other key' => 'value']);
        $this->assertSame(['any' => 'value', 'other key' => 'value'], $object->meta()->rawInput());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['any' => 1],
            InvalidPatternPropertiesException::class,
            <<<'MSG'
            Provided JSON for '%class%' contains invalid pattern properties
              - invalid property 'any' matching pattern ''
                * Invalid type for 'pattern property': requires 'string', got 'integer'
            MSG,
        );
    }

    public function testDocBlockTerminatorInSchemaTextIsEscaped(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new BuilderClassPostProcessor());
        };

        $className = $this->generateClassFromFile(
            'DocBlockTerminator.json',
            (new GeneratorConfiguration())->setImmutable(false),
        );

        $object = new $className(['end*/name' => 'value']);
        $this->assertSame('value', $object->getEndName());

        $this->assertStringContainsString(
            'Matches a/*\/b globs *\/ like this',
            (new ReflectionClass($className))->getDocComment(),
        );

        $getterDocBlock = (new ReflectionMethod($className, 'getEndName'))->getDocComment();
        $this->assertStringContainsString('Get the value of end*\/name.', $getterDocBlock);
        $this->assertStringContainsString('Closes *\/ early', $getterDocBlock);
        $this->assertStringContainsString('Also *\/ here', $getterDocBlock);
        $this->assertStringContainsString('@example x *\/ y', $getterDocBlock);

        $this->assertStringContainsString(
            'Closes *\/ early',
            (new ReflectionMethod($className . 'Builder', 'setEndName'))->getDocComment(),
        );
    }
}
