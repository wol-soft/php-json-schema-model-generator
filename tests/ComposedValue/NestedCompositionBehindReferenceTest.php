<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\ComposedValue;

use PHPModelGenerator\Exception\ComposedValue\AllOfException;
use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

/**
 * The composition of a definition without a type which is referenced as a branch of a composition of an object (a class
 * root or a property which is typed as an object) is enforced. The validation of a nested composition of a branch is
 * dropped if the branch has a generated class of its own, which validates the nested composition on instantiation.
 *
 * A branch which is a reference to a definition without a type has no such class in Draft 7, it validates the nested
 * composition itself. Since Draft 2019-09 the branch inherits the object type next to the reference, so it has a class:
 * the class has to hold the composition of the definition. An allOf definition whose branches all declare an object
 * type is routed into a class of its own as a whole, which is why the allOf definition uses untyped branches.
 */
#[ApplicableDrafts]
class NestedCompositionBehindReferenceTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * A oneOf definition as the only branch of the composition of a class root.
     */
    #[DataProvider('rootCompositionKeywordProvider')]
    public function testNestedCompositionBehindAReferenceIsEnforcedAtTheClassRoot(
        string $keyword,
        string $expectedException,
        string $expectedRequirement,
    ): void {
        $className = $this->generateClassFromFileTemplate('RootCompositionReferencingUntypedOneOf.json', [$keyword]);

        $this->assertSame(['name' => 'Hannes'], (new $className(['name' => 'Hannes']))->meta()->rawInput());

        $this->expectException($expectedException);
        $this->expectExceptionMessageMatches(
            // the class of the branch contains a hash
            <<<REGEX
            /^Invalid value for '\w+' declined by composition constraint
              $expectedRequirement
              - Composition element #1: Failed
                \* Invalid value for '\w+' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    \* Invalid type for 'name': requires 'string', got 'integer'
                  - Composition element #2: Failed
                    \* Missing required value for 'code'$/
            REGEX,
        );

        // the name is no string
        new $className(['name' => 1]);
    }

    public static function rootCompositionKeywordProvider(): array
    {
        return [
            'oneOf definition as branch of the allOf of a class root' => [
                'allOf',
                AllOfException::class,
                'Requires to match all composition elements but matched 0 elements',
            ],
            'oneOf definition as branch of the anyOf of a class root' => [
                'anyOf',
                AnyOfException::class,
                'Requires to match at least one composition element',
            ],
        ];
    }

    /**
     * Both definitions are the only branch of the anyOf of a property which is typed as an object. Each property is
     * violated on its own, so the inputs tell which of the two compositions is not enforced.
     */
    public function testNestedCompositionBehindAReferenceIsEnforcedForAnObjectProperty(): void
    {
        $className = $this->generateClassFromFile('PropertyCompositionsReferencingUntypedDefinitions.json');

        $object = new $className([
            'choiceProperty' => ['name' => 'Hannes'],
            'bothProperty' => ['name' => 'Hannes', 'code' => 1],
        ]);
        $this->assertSame(['name' => 'Hannes'], $object->getChoiceProperty()->meta()->rawInput());
        $this->assertSame(['name' => 'Hannes', 'code' => 1], $object->getBothProperty()->meta()->rawInput());

        // a oneOf definition: the name is no string
        $this->assertPropertyRejected(
            $className,
            ['choiceProperty' => ['name' => 1]],
            <<<'REGEX'
            /^Invalid nested object for property 'choiceProperty':
              - Invalid value for '\w+' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    \* Invalid value for '\w+' declined by composition constraint
                      Requires to match one composition element but matched 0 elements
                      - Composition element #1: Failed
                        \* Invalid type for 'name': requires 'string', got 'integer'
                      - Composition element #2: Failed
                        \* Missing required value for 'code'$/
            REGEX,
        );

        // an allOf definition of untyped branches: the code is missing
        $this->assertPropertyRejected(
            $className,
            ['bothProperty' => ['name' => 'Hannes']],
            <<<'REGEX'
            /^Invalid nested object for property 'bothProperty':
              - Invalid value for '\w+' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    \* Invalid value for '\w+' declined by composition constraint
                      Requires to match all composition elements but matched 1 element
                      - Composition element #1: Valid
                      - Composition element #2: Failed
                        \* Missing required value for 'code'$/
            REGEX,
        );
    }

    /**
     * The root references a definition whose allOf contains a not. The root asserts an object, so the untyped branch of
     * the allOf gets the object type handed down and a class of its own, which validates the not.
     */
    public function testNestedCompositionOfADefinitionReferencedByTheRootIsEnforced(): void
    {
        $className = $this->generateClassFromFile('RootReferenceToANotInAComposition.json');
        $shortClassName = (new ReflectionClass($className))->getShortName();

        $this->assertSame(['name' => 'Hannes'], (new $className(['name' => 'Hannes']))->meta()->rawInput());

        $this->expectException(AllOfException::class);
        $this->expectExceptionMessageMatches(
            // the class of the branch contains a hash
            <<<REGEX
            /^Invalid value for '$shortClassName' declined by composition constraint
              Requires to match all composition elements but matched 0 elements
              - Composition element #1: Failed
                \* Invalid value for '{$shortClassName}_\w+' declined by composition constraint
                  Requires to match none composition element but matched 1 element
                  - Composition element #1: Valid$/
            REGEX,
        );

        new $className(['blocked' => true]);
    }

    private function assertPropertyRejected(string $className, array $data, string $expectedMessagePattern): void
    {
        try {
            new $className($data);
            $this->fail('Violated nested composition accepted: ' . json_encode($data));
        } catch (NestedObjectException $exception) {
            $this->assertMatchesRegularExpression($expectedMessagePattern, $exception->getMessage());
        }
    }
}
