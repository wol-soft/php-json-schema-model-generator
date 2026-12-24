<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\PostProcessor;

use BackedEnum;
use PHPModelGenerator\Exception\ComposedValue\ConditionalException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\EnumPostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;

/**
 * The enum post processor derives the type of a property with an if/then/else again to add the generated enums. The
 * result must match the values the conditional accepts, whether it contains an enum or not.
 */
class EnumPostProcessorConditionalTest extends AbstractPHPModelGeneratorTestCase
{
    /** A placeholder for the class of the generated enum, which contains a run-specific suffix */
    private const string GENERATED_ENUM = 'enum';

    /** The types of each property and values it accepts, `mixed` includes null */
    private const array PROPERTIES = [
        // the condition only selects the branch, its types aren't part of the type hint
        'nullOnlyInCondition' => ['types' => ['string'], 'values' => ['a']],
        'typeOnlyInCondition' => ['types' => ['string'], 'values' => ['a']],
        'enumInBranch' => ['types' => ['int', 'string', self::GENERATED_ENUM], 'values' => [1, 'a']],
        'enumInDeclaredBranch' => ['types' => ['string', self::GENERATED_ENUM], 'values' => ['cc', 'a']],
        // an omitted branch accepts each value
        'withoutElse' => ['types' => ['mixed', 'null'], 'values' => [1, 'a', null, true]],
        'withoutThen' => ['types' => ['mixed', 'null'], 'values' => ['a', 1]],
        'withoutBranches' => ['types' => ['mixed', 'null'], 'values' => [1, 'a', null, true]],
        'enumWithoutElse' => ['types' => ['mixed', 'null'], 'values' => ['a', 1, null, true]],
        // an omitted branch accepts each value of the declared type
        'declaredWithoutElse' => ['types' => ['int', 'string'], 'values' => [1, 'a']],
        'declaredWithoutThen' => ['types' => ['int', 'string'], 'values' => ['a', 1]],
        'declaredEnumWithoutElse' => ['types' => ['string', self::GENERATED_ENUM], 'values' => ['a', 'cc']],
        'optionalDeclaredWithoutElse' => ['types' => ['int', 'string', 'null'], 'values' => [1, 'a', null]],
    ];

    public function testTypeHintOfAConditionalMatchesTheAcceptedValues(): void
    {
        $this->modifyModelGenerator = static function (ModelGenerator $modelGenerator): void {
            $modelGenerator->addPostProcessor(
                new EnumPostProcessor(TEST_BASE_DIR . DIRECTORY_SEPARATOR . 'Enum', 'Enum'),
            );
        };

        $className = $this->generateClassFromFile(
            'ConditionalProperties.json',
            (new GeneratorConfiguration())->setImmutable(false)->setCollectErrors(false),
        );

        $validInput = array_map(static fn(array $property): mixed => $property['values'][0], self::PROPERTIES);

        foreach (self::PROPERTIES as $property => ['types' => $types, 'values' => $values]) {
            $getter = 'get' . ucfirst($property);
            $setter = 'set' . ucfirst($property);

            foreach (
                [
                    $this->getReturnTypeNames($className, $getter),
                    $this->getParameterTypeNames($className, $setter),
                ] as $typeNames
            ) {
                $this->assertEqualsCanonicalizing(
                    $types,
                    array_map(
                        static fn(string $type): string => enum_exists($type) ? self::GENERATED_ENUM : $type,
                        $typeNames,
                    ),
                    "Unexpected type hint for '$property'",
                );
            }

            foreach ($values as $value) {
                $object = new $className([...$validInput, $property => $value]);
                $this->assertSame($value, $this->getRawValue($object->$getter()));
                $this->assertSame($value, $this->getRawValue($object->$setter($value)->$getter()));
            }
        }

        // a null which is only accepted by the condition is rejected by the branch
        $this->assertInstantiationFailsWithMessage(
            $className,
            [...$validInput, 'nullOnlyInCondition' => null],
            ConditionalException::class,
            <<<'MSG'
            Invalid value for 'nullOnlyInCondition' declined by conditional composition constraint
              - Condition: Valid
              - Conditional branch failed:
                * Invalid type for 'nullOnlyInCondition': requires 'string', got 'NULL'
            MSG,
        );
    }

    private function getRawValue(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
