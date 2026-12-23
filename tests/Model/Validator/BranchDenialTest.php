<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Model\Validator;

use PHPModelGenerator\Draft\Draft_2020_12;
use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\BranchDenial;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\PropertyDecoratorInterface;
use PHPUnit\Framework\TestCase;

class BranchDenialTest extends TestCase
{
    public function testValueIsDeniedByThePlainConditionsOfTheBranch(): void
    {
        $this->assertSame(
            '(!is_string($value))',
            (new BranchDenial(new GeneratorConfiguration()))->getCondition($this->createBranch()),
        );
    }

    /**
     * The validators of the branch check the transformed value, the provided value decides nothing.
     */
    public function testNoValueIsDeniedIfADecoratorTransformsIt(): void
    {
        $decorator = new class implements PropertyDecoratorInterface {
            public function decorate(string $input, PropertyInterface $property, bool $nestedProperty): string
            {
                return "strval($input)";
            }
        };

        $this->assertSame(
            '',
            (new BranchDenial(new GeneratorConfiguration()))->getCondition($this->createBranch($decorator)),
        );
    }

    private function createBranch(?PropertyDecoratorInterface $decorator = null): CompositionPropertyDecorator
    {
        $jsonSchema = new JsonSchema('', ['type' => 'string']);
        $property = new Property('value', new PropertyType('string'), $jsonSchema);
        $property->addValidator(
            new PropertyValidator($property, '!is_string($value)', InvalidTypeException::class, ['string']),
        );

        if ($decorator !== null) {
            $property->addDecorator($decorator);
        }

        $property->resolve();

        return new CompositionPropertyDecorator(
            'value',
            $jsonSchema,
            $property,
            (new Draft_2020_12())->getDefinition()->build(),
        );
    }
}
