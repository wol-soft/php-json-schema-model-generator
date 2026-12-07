<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator\Evaluation;

use Closure;
use ErrorException;
use PHPModelGenerator\Exception\MessageFormatter;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Validator\AbstractComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\AbstractPropertyValidator;
use PHPModelGenerator\Model\Validator\ArrayItemValidator;
use PHPModelGenerator\Model\Validator\ConditionalPropertyValidator;
use PHPModelGenerator\Model\Validator\Factory\Composition\AllOfValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\AnyOfValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\NotValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\OneOfValidatorFactory;
use PHPModelGenerator\Model\Validator\FilterValidator;
use PHPModelGenerator\Model\Validator\PropertyTemplateValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\Model\Validator\TypeCheckInterface;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\DefaultArrayToEmptyArrayDecorator;
use PHPModelGenerator\Utils\JsonSchema as JsonSchemaUtil;
use PHPModelGenerator\Utils\TypeNameFormatter;
use Throwable;

/**
 * Validates a value against a property at generation time with the property's own decorators and validators - the
 * code the generated class runs for the value - instead of a second implementation of the keywords, which would drift
 * from the generated checks and miss the validators of custom drafts and formats.
 *
 * - A validator rendered as an expression (type checks, enum, const, string / number keywords, formats, ...) is
 *   executed with the value. A check which can't be executed on its own (it uses `$this`, a class which is generated
 *   later, ...) leaves the value undecided.
 * - allOf / anyOf / oneOf / not and if / then / else are evaluated by validating the value against their branches and
 *   combining the results like the keyword does; array items by validating every item against the item property.
 * - A filter changes the value in a way not evaluated here (running filter callables at generation time was rejected:
 *   they are user code, and a transforming filter changes what the following validators see), so every validator
 *   after it is undecided. Any other validator rendered from a template is undecided.
 *
 * Only a violated value is certain to be rejected by the generated class; an undecided one may or may not be.
 */
class PropertyValueEvaluator
{
    /** @var array<string, Closure|null> the compiled expressions, null for an expression which can't be compiled */
    private array $compiledExpressions = [];

    public function evaluate(PropertyInterface $property, mixed $value): ValueEvaluation
    {
        // An object value becomes an instance of a class which is generated later, a list stays a list (and is
        // rejected by the object type check).
        if (
            $property->getNestedSchema() !== null
            && is_array($value)
            && (!array_is_list($value) || $value === [])
        ) {
            return ValueEvaluation::undecided();
        }

        // The generated class stores a null of an array defaulting to the empty array as the empty array without
        // validating it (RenderHelper::getEmptyArrayFallbackCondition()), so null is accepted. Evaluating null as the
        // empty array the decorator turns it into was rejected: it reported a const null as violating the const null.
        if ($value === null && DefaultArrayToEmptyArrayDecorator::isAppliedTo($property)) {
            return ValueEvaluation::valid();
        }

        $decoratedValue = $property->resolveDecorator('$value', true);

        if ($decoratedValue !== '$value') {
            try {
                $value = $this->execute($decoratedValue, $value, $property);
            } catch (Throwable) {
                return ValueEvaluation::undecided();
            }
        }

        $undecided = false;

        foreach ($property->getOrderedValidators() as $validator) {
            if ($validator instanceof FilterValidator) {
                return ValueEvaluation::undecided();
            }

            $evaluation = $this->evaluateValidator($property, $validator, $value);

            if ($evaluation->isViolated()) {
                return $evaluation;
            }

            $undecided = $undecided || $evaluation->isUndecided();
        }

        return $undecided ? ValueEvaluation::undecided() : ValueEvaluation::valid();
    }

    private function evaluateValidator(
        PropertyInterface $property,
        PropertyValidatorInterface $validator,
        mixed $value,
    ): ValueEvaluation {
        // The generated class doesn't run such a composition for null, so neither does the evaluation: evaluating
        // null through the branches was rejected, the branches of an optional property accept the implicit null as
        // well, so null matched two oneOf branches and was reported although the generated class accepts it.
        if (
            $value === null
            && $validator instanceof AbstractComposedPropertyValidator
            && $validator->isSkippedForNull()
        ) {
            return ValueEvaluation::valid();
        }

        return match (true) {
            $validator instanceof ConditionalPropertyValidator => $this->evaluateConditional($validator, $value),
            $validator instanceof AbstractComposedPropertyValidator => $this->evaluateComposition($validator, $value),
            $validator instanceof ArrayItemValidator => $this->evaluateArrayItems($validator, $value),
            $validator instanceof PropertyTemplateValidator => ValueEvaluation::undecided(),
            default => $this->evaluateExpression($property, $validator, $value),
        };
    }

    private function evaluateExpression(
        PropertyInterface $property,
        PropertyValidatorInterface $validator,
        mixed $value,
    ): ValueEvaluation {
        try {
            $rejected = (bool) $this->execute($validator->getCheck(), $value, $property);
        } catch (Throwable) {
            return ValueEvaluation::undecided();
        }

        return $rejected
            ? ValueEvaluation::violated($this->describeViolation($property, $validator))
            : ValueEvaluation::valid();
    }

    private function evaluateComposition(AbstractComposedPropertyValidator $validator, mixed $value): ValueEvaluation
    {
        $evaluations = array_map(
            fn(PropertyInterface $branch): ValueEvaluation => $this->evaluate($branch, $value),
            array_values($validator->getComposedProperties()),
        );

        $valid = count(array_filter($evaluations, static fn(ValueEvaluation $result): bool => $result->isValid()));
        $undecided = count(array_filter(
            $evaluations,
            static fn(ValueEvaluation $result): bool => $result->isUndecided(),
        ));

        $compositionProcessor = $validator->getCompositionProcessor();

        // Matched like the SchemaProcessor matches the factories, so the factory of a custom draft extending one is
        // evaluated like the keyword it extends. Any other factory is undecided: treating it as a oneOf was rejected,
        // its keyword may combine the branches differently.
        return match (true) {
            is_a($compositionProcessor, AllOfValidatorFactory::class, true) => self::combineAllOf(
                $evaluations,
                $undecided > 0,
            ),
            is_a($compositionProcessor, AnyOfValidatorFactory::class, true) => match (true) {
                $valid > 0 => ValueEvaluation::valid(),
                $undecided > 0 => ValueEvaluation::undecided(),
                default => ValueEvaluation::violated("'anyOf' (no branch matches)"),
            },
            is_a($compositionProcessor, OneOfValidatorFactory::class, true) => match (true) {
                $valid > 1 => ValueEvaluation::violated("'oneOf' ($valid branches match)"),
                $undecided > 0 => ValueEvaluation::undecided(),
                $valid === 1 => ValueEvaluation::valid(),
                default => ValueEvaluation::violated("'oneOf' (no branch matches)"),
            },
            is_a($compositionProcessor, NotValidatorFactory::class, true) => match (true) {
                $valid > 0 => ValueEvaluation::violated("'not'"),
                $undecided > 0 => ValueEvaluation::undecided(),
                default => ValueEvaluation::valid(),
            },
            default => ValueEvaluation::undecided(),
        };
    }

    /**
     * @param ValueEvaluation[] $evaluations
     */
    private static function combineAllOf(array $evaluations, bool $undecided): ValueEvaluation
    {
        foreach ($evaluations as $index => $evaluation) {
            if ($evaluation->isViolated()) {
                return ValueEvaluation::violated(
                    sprintf('%s in allOf branch #%d', $evaluation->getViolation(), $index + 1),
                );
            }
        }

        return $undecided ? ValueEvaluation::undecided() : ValueEvaluation::valid();
    }

    private function evaluateConditional(ConditionalPropertyValidator $validator, mixed $value): ValueEvaluation
    {
        $condition = $this->evaluate($validator->getIfBranch(), $value);

        if ($condition->isUndecided()) {
            return ValueEvaluation::undecided();
        }

        [$branch, $branchName] = $condition->isValid()
            ? [$validator->getThenBranch(), 'then']
            : [$validator->getElseBranch(), 'else'];

        if ($branch === null) {
            return ValueEvaluation::valid();
        }

        $evaluation = $this->evaluate($branch, $value);

        return $evaluation->isViolated()
            ? ValueEvaluation::violated(sprintf('%s in the %s branch', $evaluation->getViolation(), $branchName))
            : $evaluation;
    }

    private function evaluateArrayItems(ArrayItemValidator $validator, mixed $value): ValueEvaluation
    {
        // a value which is no list is rejected (or accepted) by the type check, not by the items
        if (!is_array($value) || !array_is_list($value)) {
            return ValueEvaluation::valid();
        }

        $undecided = false;

        foreach ($value as $index => $item) {
            $evaluation = $this->evaluate($validator->getNestedProperty(), $item);

            if ($evaluation->isViolated()) {
                return ValueEvaluation::violated(sprintf('%s of item #%d', $evaluation->getViolation(), $index + 1));
            }

            $undecided = $undecided || $evaluation->isUndecided();
        }

        return $undecided ? ValueEvaluation::undecided() : ValueEvaluation::valid();
    }

    /**
     * Executes a generated expression (a check or a decorated value) with $value. `$modelData` holds the value under
     * the name of the property, as the constructor provides it. A warning or notice raised by the expression is turned
     * into an exception, which the callers treat as undecided.
     *
     * @throws Throwable
     */
    private function execute(string $expression, mixed $value, PropertyInterface $property): mixed
    {
        if (!array_key_exists($expression, $this->compiledExpressions)) {
            $this->compiledExpressions[$expression] = $this->compile($expression);
        }

        $compiledExpression = $this->compiledExpressions[$expression]
            ?? throw new ErrorException("Can't compile $expression");

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            return $compiledExpression($value, [$property->getName() => $value]);
        } finally {
            restore_error_handler();
        }
    }

    private function compile(string $expression): ?Closure
    {
        try {
            // Static, so an expression using $this fails instead of reaching into this evaluator. An expression which
            // isn't valid PHP on its own throws a ParseError.
            return eval("return static function (\$value, array \$modelData) { return ($expression); };");
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Names the keyword of the validator with its value in the schema the validator was built from, e.g.
     * `'minLength' 2`. The keyword is the last token of the JSON pointer of the validator.
     */
    private function describeViolation(PropertyInterface $property, PropertyValidatorInterface $validator): string
    {
        // A type check names the types it checks, which differ from the declared `type` where the generator replaced
        // it (e.g. by the output type of a filter, or int | float for a retyped number).
        if ($validator instanceof TypeCheckInterface) {
            return "'type' " . TypeNameFormatter::fromPhpTypes($validator->getTypes());
        }

        if (!$validator instanceof AbstractPropertyValidator || $validator->getJsonPointer() === '') {
            return 'the schema of the property';
        }

        $tokens = explode('/', $validator->getJsonPointer());
        $keyword = JsonSchemaUtil::decodePointer((string) end($tokens));

        // The keyword is read from the schema the validator was built from, falling back to the schema of the evaluated
        // property for a validator not built by a draft modifier. Reading it from the evaluated property only was
        // rejected: a `$ref` with sibling keywords holds the siblings only, so a keyword of the definition was named
        // without its value, and one of the same name among the siblings would have lent it the value of the sibling.
        $json = ($validator->getKeywordSchema() ?? $property->getJsonSchema())->getJson();

        if (array_key_exists($keyword, $json)) {
            return sprintf("'%s' %s", $keyword, MessageFormatter::format($json[$keyword]));
        }

        return "'$keyword'";
    }
}
