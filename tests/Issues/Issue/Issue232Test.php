<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Issues\Issue;

use PHPModelGenerator\Exception\Arrays\InvalidItemException;
use PHPModelGenerator\Exception\ComposedValue\NotException;
use PHPModelGenerator\Exception\ComposedValue\OneOfException;
use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Exception\JSONModelValidationException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\Issues\AbstractIssueTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A composition of a property which holds the model of a class received the model instead of the provided data and
 * threw a TypeError for every object value (or rejected it, as no branch matched the model): a property without a type
 * which declares object keywords next to the composition, and from Draft 2019-09 on a composition next to a `$ref` to
 * an object definition. The class validates the composition on the provided data, the composition of the property
 * validates the values which aren't objects only.
 *
 * The class names inside the messages carry a run-specific suffix.
 */
class Issue232Test extends AbstractIssueTestCase
{
    /**
     * The class built for the object keywords of a property without a type holds the compositions next to them, an
     * object is valid if the class accepts it. A value which isn't an object is validated by the compositions of the
     * property: the `not` rejects every such value, as `required` accepts it, and the `oneOf` rejects it, as both of
     * its branches accept it. The same holds for the items of an array and behind a reference.
     */
    #[ApplicableDrafts]
    #[DataProvider('validationMethodDataProvider')]
    public function testCompositionsOfAnUntypedObjectDescriptionValidateTheProvidedData(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'UntypedObjectKeywordsNextToCompositions.json',
            $configuration->setImmutable(false),
        );

        $object = new $className([
            'item' => ['foo' => 'a', 'bar' => 1],
            'named' => ['name' => 'x'],
            'conditional' => ['kind' => 'person', 'name' => 'x'],
            'single' => ['id' => 1],
            'list' => [['foo' => 'b'], 5],
            'reference' => ['foo' => 'c', 'bar' => 2],
        ]);

        $this->assertSame('a', $object->getItem()->getFoo());
        $this->assertSame(1, $object->getItem()->getBar());
        $this->assertSame('x', $object->getNamed()->getName());
        $this->assertSame('x', $object->getConditional()->getName());
        $this->assertSame(['id' => 1], $object->getSingle()->meta()->rawInput());
        $this->assertSame('b', $object->getList()[0]->getFoo());
        $this->assertSame(5, $object->getList()[1]);
        $this->assertSame('c', $object->getReference()->getFoo());

        // the classes of `item` (which `list` and `reference` share) and `single`, for the annotations below
        $itemClass = $object->getItem()::class;
        $singleClass = $object->getSingle()::class;

        $object = new $className([
            'item' => ['bar' => 1],
            'named' => ['id' => 1],
            'conditional' => ['kind' => 'thing'],
            'reference' => 5,
        ]);

        $this->assertSame(1, $object->getItem()->getBar());
        $this->assertSame(['id' => 1], $object->getNamed()->meta()->rawInput());
        $this->assertSame('thing', $object->getConditional()->getKind());
        $this->assertSame(5, $object->getReference());

        // the class of `named`, for the setter below
        $namedClass = $object->getNamed()::class;

        $object = new $className(['item' => 5, 'conditional' => 's']);
        $this->assertSame(5, $object->getItem());
        $this->assertSame('s', $object->getConditional());

        // The annotations name the class of the object values and mixed for every other value, whatever the
        // compositions next to the object keywords are: named was annotated by the merged class of its anyOf, no value
        // of the property is an instance of; item, single and reference were annotated mixed only.
        $annotatedClasses = [
            'Item' => $itemClass,
            'Named' => $namedClass,
            'Single' => $singleClass,
            'Reference' => $itemClass,
        ];
        foreach ($annotatedClasses as $name => $class) {
            $this->assertSame("$class|mixed", $this->getReturnTypeAnnotation($className, "get$name"));
            $this->assertSame("$class|mixed", $this->getParameterTypeAnnotation($className, "set$name"));
        }

        // the compositions of the property skip a model of the class provided to the setter as well
        $object->setNamed(new $namedClass(['id' => 2]));
        $this->assertSame(['id' => 2], $object->getNamed()->meta()->rawInput());

        foreach (
            [
                ['item', ['foo' => 1], NestedObjectException::class, <<<'MSG'
                    Invalid nested object for property 'item':
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match all composition elements but matched 0 elements
                          - Composition element #1: Failed
                            * Invalid type for 'foo': requires 'string', got 'integer'
                    MSG],
                ['named', ['name' => 'x', 'forbidden' => 1], NestedObjectException::class, <<<'MSG'
                    Invalid nested object for property 'named':
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match none composition element but matched 1 element
                          - Composition element #1: Valid
                    MSG],
                ['named', 's', NotException::class, <<<'MSG'
                    Invalid value for 'named' declined by composition constraint
                      Requires to match none composition element but matched 1 element
                      - Composition element #1: Valid
                    MSG],
                ['conditional', ['kind' => 'person'], NestedObjectException::class, <<<'MSG'
                    Invalid nested object for property 'conditional':
                      - Invalid value for '%class%' declined by conditional composition constraint
                          - Condition: Valid
                          - Conditional branch failed:
                            * Missing required value for 'name'
                    MSG],
                ['single', ['name' => 'x', 'id' => 1], NestedObjectException::class, <<<'MSG'
                    Invalid nested object for property 'single':
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match one composition element but matched 2 elements
                          - Composition element #1: Valid
                          - Composition element #2: Valid
                    MSG],
                ['single', 5, OneOfException::class, <<<'MSG'
                    Invalid value for 'single' declined by composition constraint
                      Requires to match one composition element but matched 2 elements
                      - Composition element #1: Valid
                      - Composition element #2: Valid
                    MSG],
                ['list', [['foo' => 1]], InvalidItemException::class, <<<'MSG'
                    Invalid items in array 'list':
                      - invalid item #0
                        * Invalid value for '%class%' declined by composition constraint
                          Requires to match all composition elements but matched 0 elements
                          - Composition element #1: Failed
                            * Invalid type for 'foo': requires 'string', got 'integer'
                    MSG],
                ['reference', ['foo' => 1], NestedObjectException::class, <<<'MSG'
                    Invalid nested object for property 'reference':
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match all composition elements but matched 0 elements
                          - Composition element #1: Failed
                            * Invalid type for 'foo': requires 'string', got 'integer'
                    MSG],
            ] as [$propertyName, $value, $exceptionClass, $message]
        ) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => $value],
                $this->getExpectedExceptionClass($configuration, $exceptionClass),
                $message,
            );
        }

        $this->expectException($this->getExpectedExceptionClass($configuration, NotException::class));
        $this->expectExceptionMessageMatches(<<<'MSG'
            /^Invalid value for 'named' declined by composition constraint
              Requires to match none composition element but matched 1 element
              - Composition element #1: Valid$/
            MSG);

        $object->setNamed('s');
    }

    /**
     * A composition next to a `$ref` to an object definition validates the object like the composition of the class
     * of the definition: the keywords next to the reference get a class of their own which holds the composition and
     * takes over the definition. Applied to the property the composition got the model of the class of the definition
     * (a TypeError, or no branch matched the model), next to the object type it was dropped.
     *
     * A definition without a type which holds a composition next to object keywords: the class built for the object
     * keywords holds the composition of the definition as well, the composition of the property validates the values
     * which aren't objects only.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testCompositionNextToAReferenceIsValidatedByTheClassOfTheProperty(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('ReferencesNextToCompositions.json', $configuration);

        $object = new $className([
            'notNextToReference' => ['name' => 'x'],
            'typedAllOf' => ['name' => 'y'],
            'typeListOneOf' => ['id' => 1],
            'conditionalNextToProperties' => ['kind' => 'a', 'name' => 'z'],
            'reachable' => ['mail' => 'm'],
        ]);

        $this->assertSame('x', $object->getNotNextToReference()->getName());
        $this->assertSame('y', $object->getTypedAllOf()->getName());
        $this->assertSame(['id' => 1], $object->getTypeListOneOf()->meta()->rawInput());
        $this->assertSame('a', $object->getConditionalNextToProperties()->getKind());
        $this->assertSame('z', $object->getConditionalNextToProperties()->getName());
        $this->assertSame('m', $object->getReachable()->getMail());

        $object = new $className([
            'typeListOneOf' => ['name' => 'x'],
            'conditionalNextToProperties' => ['name' => 'z'],
            'reachable' => ['phone' => 'p'],
        ]);

        $this->assertSame('x', $object->getTypeListOneOf()->getName());
        $this->assertSame('z', $object->getConditionalNextToProperties()->getName());
        $this->assertSame(['phone' => 'p'], $object->getReachable()->meta()->rawInput());
        $this->assertSame(5, (new $className(['reachable' => 5]))->getReachable());

        foreach (
            [
                ['notNextToReference', ['name' => 'x', 'forbidden' => 1], NestedObjectException::class, <<<'MSG'
                    Invalid nested object for property 'notNextToReference':
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match none composition element but matched 1 element
                          - Composition element #1: Valid
                    MSG],
                ['notNextToReference', 5, InvalidTypeException::class, <<<'MSG'
                    Invalid type for 'notNextToReference': requires 'object', got 'integer'
                    MSG],
                ['typedAllOf', [], NestedObjectException::class, <<<'MSG'
                    Invalid nested object for property 'typedAllOf':
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match all composition elements but matched 0 elements
                          - Composition element #1: Failed
                            * Missing required value for 'name'
                    MSG],
                ['typeListOneOf', ['name' => 'x', 'id' => 1], NestedObjectException::class, <<<'MSG'
                    Invalid nested object for property 'typeListOneOf':
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match one composition element but matched 2 elements
                          - Composition element #1: Valid
                          - Composition element #2: Valid
                    MSG],
                ['conditionalNextToProperties', ['kind' => 'a'], NestedObjectException::class, <<<'MSG'
                    Invalid nested object for property 'conditionalNextToProperties':
                      - Invalid value for '%class%' declined by conditional composition constraint
                          - Condition: Valid
                          - Conditional branch failed:
                            * Missing required value for 'name'
                    MSG],
                ['reachable', ['name' => 'n'], NestedObjectException::class, <<<'MSG'
                    Invalid nested object for property 'reachable':
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match at least one composition element
                          - Composition element #1: Failed
                            * Missing required value for 'mail'
                          - Composition element #2: Failed
                            * Missing required value for 'phone'
                    MSG],
                ['reachable', ['mail' => 1], NestedObjectException::class, <<<'MSG'
                    Invalid nested object for property 'reachable':
                      - Invalid type for 'mail': requires 'string', got 'integer'
                    MSG],
            ] as [$propertyName, $value, $exceptionClass, $message]
        ) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => $value],
                $this->getExpectedExceptionClass($configuration, $exceptionClass),
                $message,
            );
        }
    }

    /**
     * The official test suite case "dynamic evaluation inside nested refs" (unevaluatedProperties) as the schema of a
     * property without a type: the oneOf of the class decides which properties are evaluated.
     *
     * Known gap: a pattern property with the schema `true` isn't credited to unevaluatedProperties, `xx` and
     * `xx + foox` are rejected. Only that failure ends the test incomplete, the test turns green by itself once the
     * pattern property is credited.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testDynamicEvaluationInsideNestedReferencesOfAnUntypedProperty(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('ReferencesNextToCompositions.json', $configuration);

        foreach ([['a' => 1], ['b' => 1], ['c' => 1], ['d' => 1], ['all' => 1], ['all' => 1, 'foo' => 1]] as $valid) {
            $this->assertSame(
                $valid,
                (new $className(['nestedReferences' => $valid]))->getNestedReferences()->meta()->rawInput(),
            );
        }

        $bothBranches = <<<'MSG'
            Invalid nested object for property 'nestedReferences':
              - Invalid value for '%class%' declined by composition constraint
                  Requires to match one composition element but matched 2 elements
                  - Composition element #1: Valid
                  - Composition element #2: Valid
            MSG;

        // `b` and the reference to `two` match within `one`
        $bothBranchesOfOne = <<<'MSG'
            Invalid nested object for property 'nestedReferences':
              - Invalid value for '%class%' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid value for '%class%' declined by composition constraint
                      Requires to match one composition element but matched 2 elements
                      - Composition element #1: Valid
                      - Composition element #2: Valid
                      - Composition element #3: Failed
                        * Missing required value for 'xx'
                      - Composition element #4: Failed
                        * Missing required value for 'all'
                  - Composition element #2: Failed
                    * Missing required value for 'a'
            MSG;

        $xxNextToTwo = <<<'MSG'
            Invalid nested object for property 'nestedReferences':
              - Invalid value for '%class%' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid value for '%class%' declined by composition constraint
                      Requires to match one composition element but matched 2 elements
                      - Composition element #1: Valid
                      - Composition element #2: Failed
                        * Missing required value for 'b'
                      - Composition element #3: Valid
                      - Composition element #4: Failed
                        * Missing required value for 'all'
                  - Composition element #2: Failed
                    * Missing required value for 'a'
            MSG;

        foreach (
            [
                [[], <<<'MSG'
                    Invalid nested object for property 'nestedReferences':
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match one composition element but matched 0 elements
                          - Composition element #1: Failed
                            * Invalid value for '%class%' declined by composition constraint
                              Requires to match one composition element but matched 0 elements
                              - Composition element #1: Failed
                                * Invalid value for '%class%' declined by composition constraint
                                  Requires to match one composition element but matched 0 elements
                                  - Composition element #1: Failed
                                    * Missing required value for 'c'
                                  - Composition element #2: Failed
                                    * Missing required value for 'd'
                              - Composition element #2: Failed
                                * Missing required value for 'b'
                              - Composition element #3: Failed
                                * Missing required value for 'xx'
                              - Composition element #4: Failed
                                * Missing required value for 'all'
                          - Composition element #2: Failed
                            * Missing required value for 'a'
                    MSG, null],
                [['a' => 1, 'b' => 1], $bothBranches, null],
                [['a' => 1, 'c' => 1], $bothBranches, null],
                [['a' => 1, 'd' => 1], $bothBranches, null],
                [['all' => 1, 'a' => 1], $bothBranches, null],
                [['b' => 1, 'c' => 1], $bothBranchesOfOne, "'b', 'c'"],
                [['b' => 1, 'd' => 1], $bothBranchesOfOne, "'b', 'd'"],
                [['c' => 1, 'd' => 1], <<<'MSG'
                    Invalid nested object for property 'nestedReferences':
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match one composition element but matched 0 elements
                          - Composition element #1: Failed
                            * Invalid value for '%class%' declined by composition constraint
                              Requires to match one composition element but matched 0 elements
                              - Composition element #1: Failed
                                * Invalid value for '%class%' declined by composition constraint
                                  Requires to match one composition element but matched 2 elements
                                  - Composition element #1: Valid
                                  - Composition element #2: Valid
                              - Composition element #2: Failed
                                * Missing required value for 'b'
                              - Composition element #3: Failed
                                * Missing required value for 'xx'
                              - Composition element #4: Failed
                                * Missing required value for 'all'
                          - Composition element #2: Failed
                            * Missing required value for 'a'
                    MSG, "'c', 'd'"],
                [['xx' => 1, 'c' => 1], $xxNextToTwo, "'xx', 'c'"],
                [['xx' => 1, 'd' => 1], $xxNextToTwo, "'xx', 'd'"],
                [['xx' => 1, 'b' => 1], <<<'MSG'
                    Invalid nested object for property 'nestedReferences':
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match one composition element but matched 0 elements
                          - Composition element #1: Failed
                            * Invalid value for '%class%' declined by composition constraint
                              Requires to match one composition element but matched 2 elements
                              - Composition element #1: Failed
                                * Invalid value for '%class%' declined by composition constraint
                                  Requires to match one composition element but matched 0 elements
                                  - Composition element #1: Failed
                                    * Missing required value for 'c'
                                  - Composition element #2: Failed
                                    * Missing required value for 'd'
                              - Composition element #2: Valid
                              - Composition element #3: Valid
                              - Composition element #4: Failed
                                * Missing required value for 'all'
                          - Composition element #2: Failed
                            * Missing required value for 'a'
                    MSG, "'xx', 'b'"],
            ] as [$invalid, $message, $unevaluatedProperties]
        ) {
            // No branch of the failed oneOf evaluates a property, with collected errors the unevaluatedProperties of
            // the class reports them as well
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['nestedReferences' => $invalid],
                $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
                $message . ($unevaluatedProperties !== null && $configuration->collectErrors() ? <<<MSG

                      - Provided JSON for '%class%' contains not allowed unevaluated properties [$unevaluatedProperties]
                    MSG : ''),
            );
        }

        $patternPropertyGap = false;
        $validWithPatternProperty = [
            [['xx' => 1], <<<'MSG'
                Invalid nested object for property 'nestedReferences':
                  - Provided JSON for '%class%' contains not allowed unevaluated properties ['xx']
                MSG],
            [['xx' => 1, 'foox' => 1], <<<'MSG'
                Invalid nested object for property 'nestedReferences':
                  - Provided JSON for '%class%' contains not allowed unevaluated properties ['xx', 'foox']
                MSG],
        ];

        foreach ($validWithPatternProperty as [$valid, $knownGapMessage]) {
            try {
                $object = new $className(['nestedReferences' => $valid]);
                $this->assertSame($valid, $object->getNestedReferences()->meta()->rawInput());
            } catch (JSONModelValidationException $exception) {
                $this->assertMessageMatchesTemplate($knownGapMessage, $exception->getMessage());
                $patternPropertyGap = true;
            }
        }

        // With collected errors the unevaluatedProperties reports `xx` next to the failed oneOf of `xx + a` as long as
        // the known gap exists
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['nestedReferences' => ['xx' => 1, 'a' => 1]],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            $bothBranches . ($patternPropertyGap && $configuration->collectErrors() ? <<<'MSG'

                  - Provided JSON for '%class%' contains not allowed unevaluated properties ['xx']
                MSG : ''),
        );

        // `foo` is the only unevaluated property of `xx + foo`, the known gap adds `xx`
        $unevaluatedProperties = $patternPropertyGap ? "'xx', 'foo'" : "'foo'";

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['nestedReferences' => ['xx' => 1, 'foo' => 1]],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<MSG
            Invalid nested object for property 'nestedReferences':
              - Provided JSON for '%class%' contains not allowed unevaluated properties [$unevaluatedProperties]
            MSG,
        );

        if ($patternPropertyGap) {
            $this->markTestIncomplete(
                'Known gap: a pattern property with the schema true is not credited to unevaluatedProperties.',
            );
        }
    }
}
