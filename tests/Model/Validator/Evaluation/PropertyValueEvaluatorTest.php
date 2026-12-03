<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Model\Validator\Evaluation;

use PHPModelGenerator\Exception\Generic\InvalidConstException;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\AbstractComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\Evaluation\PropertyValueEvaluator;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\PropertyDecoratorInterface;
use PHPUnit\Framework\TestCase;

/**
 * The fallbacks of PropertyValueEvaluator for generated code which can't be executed at generation time: such a value
 * is undecided and never reported (the generation-time checks only report a value which is certain to be rejected).
 */
class PropertyValueEvaluatorTest extends TestCase
{
    /**
     * A check which isn't a valid PHP expression on its own, one which raises a warning (here: an undefined variable,
     * standing for state of the model the check reads) and one which throws are undecided.
     */
    public function testCheckWhichCantBeExecutedLeavesTheValueUndecided(): void
    {
        foreach (['$value ===', '$undefinedVariable === 1', 'intdiv($value, 0) === 1'] as $check) {
            $property = $this->createProperty(['const' => 1]);
            $property->addValidator(new PropertyValidator($property, $check, InvalidConstException::class));

            $this->assertTrue(
                (new PropertyValueEvaluator())->evaluate($property, 1)->isUndecided(),
                "Expected the check '$check' to leave the value undecided",
            );
        }
    }

    /**
     * A decorator whose code can't be executed leaves the value undecided: the validators would see another value
     * than the generated class does.
     */
    public function testDecoratorWhichCantBeExecutedLeavesTheValueUndecided(): void
    {
        $property = $this->createProperty([]);
        $property->addDecorator(new class implements PropertyDecoratorInterface {
            public function decorate(string $input, PropertyInterface $property, bool $nestedProperty): string
            {
                return "intdiv($input, 0)";
            }
        });

        $this->assertTrue((new PropertyValueEvaluator())->evaluate($property, 1)->isUndecided());
    }

    /**
     * A violation names the keyword of the validator, the last token of its JSON pointer, with the value of the keyword
     * in the schema. Without the keyword in the schema only the keyword is named, without a pointer the schema.
     */
    public function testViolationNamesTheKeywordOfTheValidator(): void
    {
        $cases = [
            ['/properties/property/minimum', ['minimum' => 5], "'minimum' 5"],
            ['/properties/property/custom', [], "'custom'"],
            ['', [], 'the schema of the property'],
        ];

        foreach ($cases as [$pointer, $json, $expectedViolation]) {
            $property = $this->createProperty($json);
            $validator = new PropertyValidator($property, '$value < 5', InvalidConstException::class);
            $property->addValidator($validator->withJsonPointer($pointer));

            $this->assertSame(
                $expectedViolation,
                (new PropertyValueEvaluator())->evaluate($property, 1)->getViolation(),
            );
        }
    }

    /**
     * A composition built by a factory the evaluator doesn't know (e.g. one of a custom draft) is undecided: combining
     * its branches like a oneOf was rejected, a value matching one branch was valid although the keyword of the custom
     * factory may combine the branches differently.
     */
    public function testCompositionOfAnUnknownFactoryLeavesTheValueUndecided(): void
    {
        $property = $this->createProperty([]);
        $composition = $this->createStub(AbstractComposedPropertyValidator::class);
        $composition->method('getCompositionProcessor')->willReturn('Custom\\CompositionValidatorFactory');
        $composition->method('getComposedProperties')->willReturn([$this->createProperty([])]);
        $property->addValidator($composition);

        $this->assertTrue((new PropertyValueEvaluator())->evaluate($property, 1)->isUndecided());
    }

    private function createProperty(array $json): Property
    {
        return new Property('property', null, new JsonSchema('test.json', $json, '/properties/property'));
    }
}
