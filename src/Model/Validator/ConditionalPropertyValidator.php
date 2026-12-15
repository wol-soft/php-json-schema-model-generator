<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use LogicException;
use PHPModelGenerator\Exception\ComposedValue\ConditionalException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Validator\Factory\Composition\IfValidatorFactory;
use PHPModelGenerator\Utils\RenderHelper;

class ConditionalPropertyValidator extends AbstractComposedPropertyValidator
{
    /** @var CompositionPropertyDecorator[] */
    private array $conditionBranches;

    private ?CompositionPropertyDecorator $thenBranch;
    private ?CompositionPropertyDecorator $elseBranch;

    public function __construct(
        GeneratorConfiguration $generatorConfiguration,
        PropertyInterface $property,
        array $composedProperties,
        array $conditionBranches,
        array $validatorVariables,
    ) {
        $this->initModifiedValuesMethod($validatorVariables['schema'], $property);
        $this->isResolved = true;

        parent::__construct(
            $generatorConfiguration,
            $property,
            DIRECTORY_SEPARATOR . 'Validator' . DIRECTORY_SEPARATOR . 'ConditionalComposedItem.phptpl',
            array_merge(
                $validatorVariables,
                // filterSourceMap is set by getCheck(), see getFilterSourceMap().
                ['modifiedValuesMethod' => $this->modifiedValuesMethod, 'filterSourceMap' => ''],
            ),
            ConditionalException::class,
            ['&$ifException', '&$thenException', '&$elseException'],
            $validatorVariables['schema'],
        );

        $this->compositionProcessor = IfValidatorFactory::class;
        $this->composedProperties = $composedProperties;
        $this->conditionBranches = $conditionBranches;
        $this->thenBranch = $validatorVariables['thenProperty'] ?? null;
        $this->elseBranch = $validatorVariables['elseProperty'] ?? null;
    }

    /**
     * Returns the then/else branches, excluding the if condition branch.
     *
     * @return CompositionPropertyDecorator[]
     */
    public function getConditionBranches(): array
    {
        return $this->conditionBranches;
    }

    /**
     * Returns the if-condition branch.
     *
     * The if branch is always present — ConditionalPropertyValidator cannot be constructed
     * without a valid if schema (IfValidatorFactory throws SchemaException otherwise).
     */
    public function getIfBranch(): CompositionPropertyDecorator
    {
        foreach ($this->composedProperties as $composedProperty) {
            if (!in_array($composedProperty, $this->conditionBranches, true)) {
                return $composedProperty;
            }
        }

        // @codeCoverageIgnoreStart
        throw new LogicException('ConditionalPropertyValidator has no if branch — this is a bug.');
        // @codeCoverageIgnoreEnd
    }

    public function getThenBranch(): ?CompositionPropertyDecorator
    {
        return $this->thenBranch;
    }

    public function getElseBranch(): ?CompositionPropertyDecorator
    {
        return $this->elseBranch;
    }

    /**
     * Registers the branch-default helper method and sets the per-branch default map
     * and the then/else component indices as template variables so that
     * ConditionalComposedItem.phptpl can apply branch defaults at runtime.
     */
    public function getCheck(): string
    {
        // Late-bind `compositionValidator` so template guards see the flags set on the current
        // clone rather than on the pre-`withJsonPointer()` original.
        $this->templateValues['compositionValidator'] = $this;
        $this->templateValues['evaluationGuard'] = $this->buildEvaluationGuard();

        $filteredKeyMap = $this->getBranchFilteredKeyMap();

        $this->setupBranchDefaultHelpers($filteredKeyMap, $this->setupFilterSourceTemplateValues());

        $thenProperty = $this->templateValues['thenProperty'] ?? null;
        $elseProperty = $this->templateValues['elseProperty'] ?? null;

        // Determine which index in $composedProperties corresponds to the then and else branches.
        // The if-branch is always at index 0; then is at 1 when present, else follows.
        $this->templateValues['thenComponentIndex'] = $thenProperty !== null
            ? (int) array_search($thenProperty, $this->composedProperties, true)
            : -1;

        $this->templateValues['elseComponentIndex'] = $elseProperty !== null
            ? (int) array_search($elseProperty, $this->composedProperties, true)
            : -1;

        $this->templateValues['publishesFilteredValues'] = $filteredKeyMap !== [];
        $this->templateValues['thenFilteredKeyLookup'] = $this->createFilteredKeyLookup(
            $filteredKeyMap,
            [$this->templateValues['thenComponentIndex']],
        );
        $this->templateValues['elseFilteredKeyLookup'] = $this->createFilteredKeyLookup(
            $filteredKeyMap,
            [$this->templateValues['elseComponentIndex']],
        );

        return parent::getCheck();
    }

    /**
     * Initialize variables required by the conditional validator.
     */
    public function getValidatorSetUp(): string
    {
        $setUp = ['$ifException = $thenException = $elseException = null;'];

        if ($this->getBranchFilteredKeyMap() !== []) {
            $setUp[] = '$publishedValues = null;';
            // A conditional is evaluated as a whole every time, all components count as evaluated.
            $setUp[] = sprintf(
                '$evaluatedComponents = %s;',
                RenderHelper::varExportArray(array_keys($this->composedProperties)),
            );

            // The producing filters of the published values, see getFilterSourceMap().
            if ($this->getFilterSourceMap() !== []) {
                $setUp[] = '$publishedSources = [];';
            }
        }

        return implode("\n", $setUp);
    }

    protected function getBranchExceptionsExpression(): string
    {
        return '[$ifException, $thenException, $elseException]';
    }
}
