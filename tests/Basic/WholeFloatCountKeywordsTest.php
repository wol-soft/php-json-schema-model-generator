<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\Arrays\MaxContainsException;
use PHPModelGenerator\Exception\Arrays\MaxItemsException;
use PHPModelGenerator\Exception\Arrays\MinContainsException;
use PHPModelGenerator\Exception\Arrays\MinItemsException;
use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\Object\MinPropertiesException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Exception\String\MaxLengthException;
use PHPModelGenerator\Exception\String\MinLengthException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\AdditionalPropertiesAccessorPostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;

/**
 * The value of a keyword which counts (`minLength`, `maxItems`, ...) is a non-negative integer. JSON Schema decides by
 * the value whether a number is an integer, so `2.0` is the same limit as `2`.
 */
class WholeFloatCountKeywordsTest extends AbstractPHPModelGeneratorTestCase
{
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testWholeFloatIsAppliedLikeTheInteger(): void
    {
        $className = $this->generateClassFromFile(
            'CountKeywords.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $validValues = [
            'string' => 'ab',
            'array' => [1, 2, 3],
            'contains' => ['a', 1, 2],
            'optionalContains' => ['a'],
            'noMatch' => [1],
            'object' => ['a' => 1],
            'branch' => [1],
            // The keyword in a value is data
            'constant' => ['maxLength' => 2.0],
        ];
        $this->assertSame($validValues, (new $className($validValues))->meta()->rawInput());

        $rejections = [
            ['string', 'a', MinLengthException::class, "Value for 'string' must not be shorter than 2"],
            ['string', 'abcd', MaxLengthException::class, "Value for 'string' must not be longer than 3"],
            ['array', [1], MinItemsException::class, "Array 'array' must not contain less than 2 items"],
            ['array', [1, 2, 3, 4], MaxItemsException::class, "Array 'array' must not contain more than 3 items"],
            [
                'contains',
                ['a', 1],
                MinContainsException::class,
                "Array 'contains' must not contain less than 2 items matching the contains constraint,"
                    . ' 1 matching items provided',
            ],
            [
                'contains',
                [1, 2, 3, 4],
                MaxContainsException::class,
                "Array 'contains' must not contain more than 3 items matching the contains constraint,"
                    . ' 4 matching items provided',
            ],
            [
                'object',
                [],
                NestedObjectException::class,
                <<<'MSG'
                Invalid nested object for property 'object':
                  - Provided object for '%class%' must not contain less than 1 properties
                MSG,
            ],
            [
                'object',
                ['a' => 1, 'b' => 2, 'c' => 3],
                NestedObjectException::class,
                <<<'MSG'
                Invalid nested object for property 'object':
                  - Provided object for '%class%' must not contain more than 2 properties
                MSG,
            ],
            [
                'branch',
                [1, 2],
                AnyOfException::class,
                <<<'MSG'
                Invalid value for 'branch' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Invalid type for 'branch': requires 'string', got 'array'
                  - Composition element #2: Failed
                    * Array 'branch' must not contain more than 1 items
                MSG,
            ],
        ];

        foreach ($rejections as [$property, $value, $exceptionClass, $message]) {
            $this->assertInstantiationFailsWithMessage($className, [$property => $value], $exceptionClass, $message);
        }
    }

    /**
     * The accessor for the additional properties counts the properties which are left on its own.
     */
    public function testWholeFloatMinPropertiesIsAppliedWhenAnAdditionalPropertyIsRemoved(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new AdditionalPropertiesAccessorPostProcessor(true));
        };

        $className = $this->generateClassFromFile(
            'ObjectWithAdditionalProperties.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $object = new $className(['a' => 1, 'b' => 2, 'c' => 3]);
        $object->additionalProperties()->remove('c');
        $this->assertSame(['a' => 1, 'b' => 2], $object->meta()->rawInput());

        $this->expectException(MinPropertiesException::class);
        $this->expectExceptionMessageMatches(
            "/^Provided object for '\w+' must not contain less than 2 properties$/",
        );

        $object->additionalProperties()->remove('b');
    }
}
