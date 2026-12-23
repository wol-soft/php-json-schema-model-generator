<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\NumericCastDecorator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\ObjectInstantiationDecorator;
use PHPModelGenerator\SchemaProcessor\Hook\SchemaHookResolver;
use PHPModelGenerator\Utils\PlainCondition;
use PHPModelGenerator\Utils\RenderHelper;

/**
 * Renders the condition which decides that a branch of a composition rejects a value without evaluating the branch.
 * The condition doesn't have to detect every rejected value, the other values are decided by the branch itself.
 */
class BranchDenial
{
    public function __construct(private readonly GeneratorConfiguration $generatorConfiguration)
    {}

    /**
     * @return string The condition, empty if no value can be denied
     */
    public function getCondition(CompositionPropertyDecorator $branch): string
    {
        $valueCondition = $this->getValidatorCondition($branch);

        if ((new RenderHelper($this->generatorConfiguration))->resolvePropertyDecorator($branch) === '') {
            return $valueCondition === '' ? '' : "($valueCondition)";
        }

        // Only the decorators which are known to leave each value which is no array as it is: a branch never casts a
        // number, the instantiation of a nested object expects an array.
        foreach ($branch->getDecorators() as $decorator) {
            if (!$decorator instanceof NumericCastDecorator && !$decorator instanceof ObjectInstantiationDecorator) {
                return '';
            }
        }

        $nestedSchema = $branch->getNestedSchema();
        $discriminatorCondition = $nestedSchema === null ? '' : $this->getDiscriminatorCondition($nestedSchema);

        return match (true) {
            $discriminatorCondition === '' && $valueCondition === '' => '',
            $discriminatorCondition === '' => "!is_array(\$value) && ($valueCondition)",
            $valueCondition === '' => "is_array(\$value) && ($discriminatorCondition)",
            default => "(is_array(\$value) ? ($discriminatorCondition) : ($valueCondition))",
        };
    }

    /**
     * The conditions of the validators which reject the value itself (the type, the keywords of a scalar, ...). A
     * validator which may write the value ends the list, the validators behind it depend on its result. The other
     * validators which aren't a plain condition (e.g. a format, which executes the code of the user) are left to the
     * evaluation of the branch.
     */
    private function getValidatorCondition(PropertyInterface $property): string
    {
        $conditions = [];

        foreach ($property->getOrderedValidators() as $validator) {
            if (!PlainCondition::isUsedBy($validator)) {
                break;
            }

            if ($validator instanceof PropertyValidator && $validator->getValidatorSetUp() === '') {
                $conditions[] = $validator->getCheck();
            }
        }

        return $this->joinConditions($conditions);
    }

    /**
     * An object which provides another value than the one a property of the branch is restricted to: the branches of a
     * oneOf are usually told apart by a const. Only strings, whose comparison doesn't depend on their notation, and
     * only provided values: a missing property and null may be valid.
     */
    private function getDiscriminatorCondition(Schema $schema): string
    {
        // The code of the hook may change the data before the class validates it, the provided value decides nothing.
        if ((new SchemaHookResolver($schema))->resolveConstructorBeforeValidationHook() !== '') {
            return '';
        }

        $conditions = [];

        foreach ($schema->getProperties() as $property) {
            $validators = $property->isInternal() ? [] : $property->getOrderedValidators();

            foreach ($validators as $validator) {
                if (!PlainCondition::isUsedBy($validator)) {
                    break;
                }

                $allowedValues = match (true) {
                    $validator instanceof ConstValidator => [$validator->getConst()],
                    $validator instanceof EnumValidator => $validator->getSchemaValues(),
                    default => [],
                };

                if ($allowedValues === [] || array_filter($allowedValues, is_string(...)) !== $allowedValues) {
                    continue;
                }

                $providedValue = '$value[' . RenderHelper::exportScalar($property->getName()) . ']';

                $conditions[] = "isset($providedValue) && " . (count($allowedValues) === 1
                    ? "$providedValue !== " . RenderHelper::exportScalar(reset($allowedValues))
                    : "!in_array($providedValue, " . RenderHelper::varExportArray($allowedValues) . ', true)');
            }
        }

        return $this->joinConditions($conditions);
    }

    /**
     * @param string[] $conditions
     */
    private function joinConditions(array $conditions): string
    {
        return count($conditions) < 2 ? implode('', $conditions) : '(' . implode(') || (', $conditions) . ')';
    }
}
