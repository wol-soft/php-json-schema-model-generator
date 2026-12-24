<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PHPModelGenerator\Exception\ErrorRegistryExceptionInterface;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\PropertyValidationMethod;
use PHPModelGenerator\Model\ReservedMethodName;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\Validator\AbstractComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\ContentValidator;
use PHPModelGenerator\Model\Validator\ExtractedMethodValidator;
use PHPModelGenerator\Model\Validator\FilterValidator;
use PHPModelGenerator\Model\Validator\FormatValidator;
use PHPModelGenerator\Model\Validator\PropertyTemplateValidator;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\DefaultArrayToEmptyArrayDecorator;

class RenderHelper
{
    private const string CONTROL_CHARACTERS_PATTERN = '/[\x00-\x1f\x7f]+/';

    public function __construct(protected GeneratorConfiguration $generatorConfiguration)
    {}

    public function ucfirst(string $value): string
    {
        return ucfirst($value);
    }

    public function isNull(mixed $value): bool
    {
        return $value === null;
    }

    /**
     * The code of the default the generated class assigns to the property, null if it assigns none (a null default
     * isn't assigned: a property which isn't provided is null anyway)
     */
    public function getAssignedDefaultValue(PropertyInterface $property): ?string
    {
        return DefaultValue::assignedTo($property)?->getCode();
    }

    /**
     * The condition under which the generated class stores the empty array of an optional array property with
     * setDefaultArraysToEmptyArray() enabled without processing the value, null for any other property: a missing
     * value (unless the schema states a default, which replaces it and is processed like a provided value) and a
     * provided null. The empty array stands for an absent value, which the optional property accepts, so it is neither
     * filtered nor validated, also when the array has a filter of its own (a transforming filter of the array then
     * holds the empty array instead of its output for an absent value).
     *
     * Rejected alternatives:
     * - Processing it like a provided value: a keyword rejecting the empty array (e.g. a minItems) made the optional
     *   property required.
     * - Processing it only for an array with a filter: the minItems of a filtered array would still reject it.
     * - Running only the filters of the array on it: needs a second rendering path executing the filter validators
     *   without the other validators.
     */
    public function getEmptyArrayFallbackCondition(PropertyInterface $property): ?string
    {
        if (!DefaultArrayToEmptyArrayDecorator::isAppliedTo($property)) {
            return null;
        }

        $name = self::exportScalar($property->getName());
        $statedDefault = DefaultValue::assignedTo($property);

        return $statedDefault !== null && $statedDefault->isStatedBySchema()
            ? "array_key_exists($name, \$modelData) && \$modelData[$name] === null"
            : "(\$modelData[$name] ?? null) === null";
    }

    public function exportValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: var_export($value, true);
    }

    /**
     * Neutralise the docblock terminator in schema-provided text (descriptions, comments, examples, property names)
     * which is rendered into a generated docblock: a verbatim "*" followed by "/" would close the docblock early and
     * turn the remaining text into PHP code. Nothing else is rewritten, so the text stays as documented.
     */
    public static function escapeDocBlockText(string $text): string
    {
        return str_replace('*/', '*\/', $text);
    }

    public function getSimpleClassName(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts);
    }

    public function joinClassNames(array $fqcns): string
    {
        return join(', ', array_map([$this, 'getSimpleClassName'], $fqcns));
    }

    /**
     * The statements which use the traits of a class. A trait with adaptations needs a statement of its own.
     */
    public function renderTraits(Schema $schema): string
    {
        $statements = [];
        $traitsWithoutAdaptation = array_filter(
            $schema->getTraits(),
            static fn(string $trait): bool => $schema->getTraitAdaptations($trait) === [],
        );

        if ($traitsWithoutAdaptation !== []) {
            $statements[] = 'use ' . $this->joinClassNames($traitsWithoutAdaptation) . ';';
        }

        foreach (array_diff($schema->getTraits(), $traitsWithoutAdaptation) as $trait) {
            $statements[] = 'use ' . $this->getSimpleClassName($trait) . " {\n    "
                . join(";\n    ", $schema->getTraitAdaptations($trait)) . ";\n}";
        }

        return join("\n", $statements);
    }

    /**
     * Resolve all associated decorators of a property. Nothing is rendered if the decorators leave the value as it is:
     * a decorator may decide by the type of the property, which is final at render time only (the numeric cast of a
     * property which holds no number). Rendering the assignment was rejected: `$value = $value;` in every such place.
     */
    public function resolvePropertyDecorator(
        PropertyInterface $property,
        bool $nestedProperty = false,
        int $indentLevel = 0,
    ): string {
        if (!$property->getDecorators()) {
            return '';
        }

        $decoratedValue = $property->resolveDecorator('$value', $nestedProperty);

        if ($decoratedValue === '$value') {
            return '';
        }

        return self::indent('$value = ' . $decoratedValue . ';', $indentLevel);
    }

    /**
     * Applies $expression, which reads the variable `$value`, to $input: the operand of a decorator, whose input is the
     * expression of the previous decorator of the property.
     *
     * The first decorator transforms the variable itself and needs no call. It is parenthesized as the next decorator
     * may nest it into a ternary. Any other input is handed to a closure, which evaluates it once. Replacing `$value`
     * inside of the expression by the input was rejected: the expression reads the value several times, a nested object
     * would be instantiated for each of them.
     */
    public static function applyToValue(string $expression, string $input): string
    {
        return $input === '$value'
            ? "($expression)"
            : "(static fn(mixed \$value): mixed => $expression)($input)";
    }

    /**
     * Whether validating the items of an array by the given properties may write to the items: a filter, an object
     * instantiation or a cast replaces the item, an array or a composition may do so for its own items. Only the checks
     * known to read the value are excluded, any other validator (e.g. one added by a custom post processor) counts as
     * writing.
     *
     * Listing the writing validators instead was rejected: a validator missing in the list would write into the
     * variable of a caller who provides an item as reference.
     *
     * @param PropertyInterface|PropertyInterface[] $itemProperties
     */
    public function mayModifyItems(PropertyInterface | array $itemProperties): bool
    {
        foreach (is_array($itemProperties) ? $itemProperties : [$itemProperties] as $itemProperty) {
            if ($this->resolvePropertyDecorator($itemProperty) !== '') {
                return true;
            }

            foreach ($itemProperty->getValidators() as $validator) {
                $validator = $validator->getValidator();

                if (
                    !$validator instanceof PropertyValidator
                    && !$validator instanceof FormatValidator
                    && !$validator instanceof ContentValidator
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Indent every line of $code but the first by $indentLevel additional levels of 4 spaces. The first line is
     * left untouched as it directly follows the calling context's own leading whitespace, which already puts it at
     * the correct column - only the continuation lines of a multi-line snippet need to be shifted to match.
     */
    public static function indent(string $code, int $indentLevel): string
    {
        if ($indentLevel === 0 || $code === '') {
            return $code;
        }

        return str_replace("\n", "\n" . str_repeat('    ', $indentLevel), $code);
    }

    /**
     * Wrap $check in parentheses for use as an if-condition. PSR-12 requires a multi-line condition's first
     * expression to start on the line after the opening parenthesis, with the closing parenthesis back at the
     * condition's own column - a single-line check keeps the compact "(check)" form instead, since that rule only
     * applies once a condition already spans multiple lines. $indentLevel is the level the "if" keyword itself sits
     * at (0 if it starts its own line/string), used to align the closing parenthesis under it and the check one
     * level deeper.
     */
    public static function formatCondition(string $check, int $indentLevel): string
    {
        if (!str_contains($check, "\n")) {
            return "($check)";
        }

        return "(\n" . str_repeat('    ', $indentLevel + 1) . self::indent($check, $indentLevel + 1)
            . "\n" . str_repeat('    ', $indentLevel) . ')';
    }

    /**
     * A double quoted string literal of the given value. Control characters are written as escape sequences;
     * addcslashes() was rejected, it writes the bell and the backspace as `\a` and `\b`, which a PHP string doesn't
     * know (the backslash and the letter would become part of the value).
     */
    private static function exportDoubleQuoted(string $value): string
    {
        return '"' . preg_replace_callback(
            '/[\x00-\x1f\x7f"\\\\$]/',
            static fn(array $match): string => match ($match[0]) {
                "\n" => '\n',
                "\r" => '\r',
                "\t" => '\t',
                "\v" => '\v',
                "\f" => '\f',
                "\e" => '\e',
                '"', '\\', '$' => '\\' . $match[0],
                default => sprintf('\x%02X', ord($match[0])),
            },
            $value,
        ) . '"';
    }

    /**
     * The expression for the error registry a validation error is added to. The registry is created with the first
     * error: it is an exception, PHP builds its stack trace when it is created. Creating it before a value is validated
     * was rejected: a valid model paid for the trace of each scope which collects errors (the model, each item of an
     * array, each branch of a composition) and kept the registry, which holds the trace.
     */
    public function errorRegistry(): string
    {
        return sprintf(
            '($this->_errorRegistry ??= new %s())',
            $this->getSimpleClassName($this->generatorConfiguration->getErrorRegistryClass()),
        );
    }

    /**
     * The code which reports a failed validation: the exception is added to the error registry with error collection,
     * thrown otherwise. The exception of a composition is preceded by the code which locates the errors of its
     * branches (AbstractComposedPropertyValidator::getBranchErrorLocationCode()).
     */
    public function validationError(PropertyValidatorInterface $validator): string
    {
        $providedValue = $validator->getProvidedValueCode();
        $exceptionParams = preg_replace(
            '/\'&(\$\w+)\'/i',
            '$1',
            self::varExportArray($validator->getExceptionParams()),
        );

        // PSR-12: the arguments of a call which spans multiple lines are placed on a line of their own
        $exceptionConstructor = str_contains($providedValue, "\n")
            ? sprintf(
                "new \\%s(\n    %s,\n    ...%s\n)",
                $validator->getExceptionClass(),
                self::indent($providedValue, 1),
                $exceptionParams,
            )
            : sprintf('new \%s(%s, ...%s)', $validator->getExceptionClass(), $providedValue, $exceptionParams);

        // The validators of a generated class itself receive the name of the class as property name. The exception
        // is marked, otherwise the class name becomes a segment of its instance pointer (and of the pointers of the
        // exceptions nested below it). An exception which isn't a ValidationException of the library (the exception
        // of a custom validator) has no instance pointer and doesn't provide the marker.
        if (
            $validator->validatesGeneratedClass()
            && is_subclass_of($validator->getExceptionClass(), ValidationException::class)
        ) {
            $exceptionConstructor = "($exceptionConstructor)->withPlaceholderPropertyName()";
        }

        $branchErrorLocation = $validator instanceof AbstractComposedPropertyValidator
            ? $validator->getBranchErrorLocationCode()
            : '';

        return ($branchErrorLocation === '' ? '' : "$branchErrorLocation\n\n")
            . ($this->generatorConfiguration->collectErrors()
                ? "{$this->errorRegistry()}->addError($exceptionConstructor);"
                : "throw $exceptionConstructor;");
    }

    /**
     * The type of the catch blocks of the generated code which evaluate the result of a validation: the error registry
     * with error collection, a validation error otherwise. Any other exception (a format validator which breaks its
     * contract to return a bool, a schema hook) is no validation result and leaves the model unchanged.
     *
     * Catching both types in both modes was rejected: no validation produces the type of the other mode, and the
     * exceptions of the collections can't handle an error registry as the error of an item. Only the instantiation of a
     * nested object has to expect a single validation error next to the registry, see
     * ObjectInstantiationDecorator.phptpl.
     *
     * Catching \Exception was rejected: wherever the result of a validation is negated or only counted (not, the if
     * condition, contains, anyOf, oneOf) the exception of a crashing validator turned into a validation verdict, a not
     * even accepted the value. Converting such an exception into a validation error was rejected as well, it hides a
     * defect of the validator behind a message which blames the provided value.
     */
    public function validationResultExceptions(): string
    {
        return '\\' . ($this->generatorConfiguration->collectErrors()
            ? ErrorRegistryExceptionInterface::class
            : ValidationException::class);
    }

    /**
     * check if the property may contain/accept null
     * - if the property is required the property may never contain null (if it's a null property null is already
     *   contained in the property type hints)
     * - if the output type is requested null may be contained (if the property was not set)
     *   if implicitNull is enabled null may be set for the property
     * - except the property contains a default value and implicit null is disabled. in this case null is not
     *   possible
     */
    public function isPropertyNullable(PropertyInterface $property, bool $outputType = false): bool
    {
        $implicitNullAllowed = $this->generatorConfiguration->isImplicitNullAllowed();

        return !$property->isRequired()
            && ($outputType || $implicitNullAllowed)
            && !(DefaultValue::assignedTo($property) !== null && !$implicitNullAllowed);
    }

    public function getType(PropertyInterface $property, bool $outputType = false, bool $forceNullable = false): string
    {
        $type = $property->getType($outputType);

        if (!$type) {
            return 'mixed';
        }

        $nullable = ($type->isNullable() ?? $this->isPropertyNullable($property, $outputType)) || $forceNullable;
        $names = $type->getNames();

        if ($type->isUnion()) {
            if ($nullable) {
                $names[] = 'null';
            }
            return implode(' | ', array_unique($names));
        }

        // Single type — preserve ?Type shorthand, except for `null` and `mixed`: they contain null already and PHP
        // rejects them marked as nullable (`?null` is a fatal error when the class is loaded), e.g. the optional
        // property of a null const. Dropping the shorthand here covers every declaration (getter, setter, builder,
        // accessors of additional properties) and every source of the nullability (optional, implicit null, a forced
        // nullable type). Clearing the type of a null const/enum (as the null type of a schema does) was rejected: the
        // getters of a required null const would lose their `null` declaration and each source producing a null-only
        // type would need the same special handling.
        return ($nullable && !in_array($names[0], ['null', 'mixed'], true) ? '?' : '') . $names[0];
    }

    public function getTypeHintAnnotation(
        PropertyInterface $property,
        bool $outputType = false,
        bool $forceNullable = false,
    ): string {
        $typeHint = $property->getTypeHint($outputType);
        $hasDefinedNullability = ($type = $property->getType($outputType)) && $type->isNullable() !== null;

        $nullable = ($hasDefinedNullability && $type->isNullable())
            || (!$hasDefinedNullability && $this->isPropertyNullable($property, $outputType))
            || $forceNullable;

        $parts = array_unique(explode('|', $typeHint));

        if ($nullable && !in_array('mixed', $parts, true) && !in_array('null', $parts, true)) {
            $parts[] = 'null';
        }

        // The annotation follows the nullability of the declaration (getType()), also when the hint names null: a
        // required string whose composition branch declares the type list ["string", "null"] is no `string|null`.
        // Dropping null from the hint of the property was rejected: the hint of the items of an array keeps the null
        // its items allow (`string[]|null[]`), and the nullability of a declaration depends on the configuration
        // (implicit null), which only the render helper knows.
        if (!$nullable && $type && !array_intersect(['null', 'mixed'], $type->getNames())) {
            $parts = array_diff($parts, ['null']);
        }

        return implode('|', $parts);
    }

    public function renderValidator(PropertyValidatorInterface $validator, Schema $schema, int $indentLevel = 0): string
    {
        // scoping of the validator might be required as validators from a composition might be transferred to a
        // different schema
        if ($validator instanceof PropertyTemplateValidator) {
            $validator->setScope($schema);
        }

        if ($validator instanceof FilterValidator && !$validator->isExecuted()) {
            return '';
        }

        if (!$validator instanceof ExtractedMethodValidator) {
            $setUp = $validator->getValidatorSetUp();

            $check = $validator->getCheck();
            $error = $this->validationError($validator);

            $code = ($setUp !== '' ? "{$setUp}\n" : '')
                // a validator which rejects every value (e.g. of the schema `false`) needs no condition
                . ($check === 'true'
                    ? $error
                    : 'if ' . self::formatCondition($check, 0) . " {\n    " . self::indent($error, 1) . "\n}");

            return self::indent($code, $indentLevel);
        }

        $methodName = $validator->getMethodNameIn($schema);

        if (!$schema->hasMethod($methodName)) {
            $schema->addMethod($methodName, $validator->getMethod($schema));
        }

        return "\$this->$methodName(\$value, \$modelData);";
    }

    /**
     * Every rendered method's own getCode() output is self-contained, built relative to its own first line sitting
     * at column 0 - the same convention every other multi-line snippet in this class follows. Concatenating several
     * methods together means only the very first one could ever inherit a "free" ambient column from the calling
     * template (and only if it happened to be first), so every method here - including the first - is explicitly
     * indented one full level (matching the class body) instead of relying on template-side ambient indentation.
     */
    public function renderMethods(Schema $schema): string
    {
        $renderedMethods = '';

        // don't change to a foreach loop as the render process of a method might add additional methods
        for ($methodIndex = 0; $methodIndex < count($schema->getMethods()); $methodIndex++) {
            $code = $schema->getMethods()[array_keys($schema->getMethods())[$methodIndex]]->getCode();

            // A method may only be required depending on other classes, which are known once rendered
            if (trim($code) === '') {
                continue;
            }

            $renderedMethods .= '    ' . self::indent($code, 1) . "\n\n";
        }

        return $renderedMethods;
    }

    public function isMutableBaseValidator(GeneratorConfiguration $generatorConfiguration, bool $isBaseValidator): bool
    {
        return !$generatorConfiguration->isImmutable() && $isBaseValidator;
    }

    /**
     * True when the property or a branch of one of its compositions carries an unevaluatedItems validator (the
     * schema-form, which writes the indices, as well as the `false`-form, which reads them).
     *
     * `_evaluatedItemIndices[$propertyName]` must be reset to an empty array before this
     * property's validator chain runs (ahead of any composition validator, which may credit
     * indices into the same slot during this same pass) — otherwise indices credited by a
     * previous, unrelated validation pass (e.g. an earlier setter call) would incorrectly count
     * as "already evaluated" for a completely different array value, silently skipping both
     * validation and any transforming filter for that index. The validator of a branch credits
     * into the slot of the property in the same way, also when the branch is a `not` branch or
     * the condition of an if/then/else.
     *
     * The validators match the shared base class, not the schema-form subclass:
     * `unevaluatedItems: false` produces a `NoUnevaluatedItemsValidator`, a sibling of
     * `UnevaluatedItemsValidator` rather than a subclass of it, and it reads the very same slot.
     * Testing for the schema form alone leaves the `false` form — the more common spelling —
     * without a reset.
     */
    public function hasUnevaluatedItemsValidator(PropertyInterface $property): bool
    {
        return EvaluatedItemsScope::isTracked($property);
    }

    /**
     * Renders the validators of the property which validates one element of a container (the items of an array, the
     * value of an additional property, ...).
     *
     * An element which carries an unevaluatedItems validator is validated in an evaluation scope of its own: the
     * element starts without any evaluated indices and hands the indices of the enclosing arrays back untouched. The
     * indices are tracked by the name of an array property, and the element shares that name with its siblings (all
     * inner arrays of an outer array), with the enclosing array (the schema-form items carry the name of the
     * enclosing property) or, as a recursive reference, with the definition it refers to.
     *
     * The scope covers all tracked arrays, not the key of the element: the validators of a recursive reference were
     * created for the property of the definition and track the name of that property, the element carries the name of
     * its position (`tuple item #0 of array ...`). Scoping the name of the element was rejected: from the second level
     * of a recursion on, the element and its validators disagree on the key and the indices a nested level evaluated
     * were credited to the level enclosing it. Nothing outside of the element reads the indices while it is
     * validated, an empty set for every array is the state the element has to start with.
     *
     * The slots in which the compositions and the contains of the element record the items they evaluated belong to the
     * scope as well: the levels of a recursion are validated by the same validators, so a nested node
     * writes the slots of the node enclosing it. If the nested node is validated between the compositions of the
     * enclosing node and its unevaluatedItems (the nested node is an item of a second composition) the enclosing node
     * would read what the nested node evaluated. The slots are not reset: a validator writes its slot whenever it
     * is evaluated, before the slot is read.
     *
     * The scope is restored in a `finally` block, a failing element (the exception is collected by the caller) and a
     * `continue` of the caller must not leave the credits of the element behind. Resetting the set without restoring
     * it was rejected: the set of the enclosing array holds the indices the unevaluatedItems of a definition evaluated
     * before the elements are validated, a following unevaluatedItems check next to the reference would lose them.
     * Separate keys per element were rejected as well: the element index is not available to the validators of the
     * element (extracted methods and closures) and a reference cycle validates the same location on several levels at
     * once.
     */
    public function renderValidators(PropertyInterface $property, Schema $schema, int $indentLevel = 0): string
    {
        $renderedValidators = array_filter(
            array_map(
                fn(PropertyValidatorInterface $validator): string => $this->renderValidator($validator, $schema),
                $property->getOrderedValidators(),
            ),
            static fn(string $renderedValidator): bool => $renderedValidator !== '',
        );

        $code = implode("\n", $renderedValidators);

        $openScope = [];
        $closeScope = [];

        if ($this->hasUnevaluatedItemsValidator($property)) {
            $openScope[] = '$savedEvaluatedItemIndices = $this->_evaluatedItemIndices;';
            $openScope[] = '$this->_evaluatedItemIndices = [];';
            $closeScope[] = '    $this->_evaluatedItemIndices = $savedEvaluatedItemIndices;';
        }

        if (EvaluatedItemsScope::writesEvaluationSlot($property)) {
            $openScope[] = '$savedCompositionAnnotated = $this->_compositionAnnotated;';
            $closeScope[] = '    $this->_compositionAnnotated = $savedCompositionAnnotated;';
        }

        if ($openScope !== []) {
            $code = implode(
                "\n",
                [
                    ...$openScope,
                    'try {',
                    '    ' . self::indent($code, 1),
                    '} finally {',
                    ...$closeScope,
                    '}',
                ],
            );
        }

        return self::indent($code, $indentLevel);
    }

    /**
     * Renders the validation of one element of a container (see renderValidators()) as a call of a method of its own.
     *
     * The validators of the element are rendered into the method, not into the validators of the container: an element
     * which references the schema owning the container (a tree whose additional items are trees again) renders the
     * container, which renders the element again. The method is registered before its body is rendered, so the
     * recursive occurrence renders the call of the method instead. As a side effect the nested validators of an
     * element run in a scope of their own: the variables a validator shares with its closure (error lists, counters)
     * can't collide with the variables of a validator of the same kind validating the container.
     *
     * Extracting only the elements which are part of a reference cycle was rejected: the cycle is only known once every
     * reference is resolved and the rendering would need a global state tracking the properties being rendered.
     *
     * @param ReservedMethodName $method Reserved by the validator of the container (see
     *                                   extractedMethodNameCandidate()), all clones of the validator bound to other
     *                                   properties call the same method.
     */
    public function renderExtractedValidators(
        PropertyInterface $property,
        Schema $schema,
        ReservedMethodName $method,
        int $indentLevel = 0,
    ): string {
        if (!$property->getOrderedValidators()) {
            return '';
        }

        $methodName = $method->getNameIn($schema);

        if (!$schema->hasMethod($methodName)) {
            $schema->addMethod(
                $methodName,
                new PropertyValidationMethod($methodName, $property, $schema, $this->generatorConfiguration),
            );
        }

        return self::indent("\$this->$methodName(\$value, \$modelData);", $indentLevel);
    }

    /**
     * The name of a method extracted for the validator of the property: derived from the attribute and the schema of
     * the property only, so it is stable between generation runs. The caller reserves the name in the schema which
     * creates the validator (Schema::reserveMethodName()) as validators of identical properties share the candidate.
     * The class which renders the validator claims the name (Schema::claimMethodName()): the validators of identical
     * definitions of different files share the candidate as well.
     *
     * Mixing the identity of the validator or of the property into the name was rejected: it shifts with unrelated
     * schemas processed earlier in the run and renames the methods of classes which did not change.
     */
    public static function extractedMethodNameCandidate(PropertyInterface $property, string $kind): string
    {
        return sprintf(
            '_validate%s_%s_%s',
            str_replace(' ', '', ucfirst($property->getAttribute())),
            $kind,
            md5(json_encode($property->getJsonSchema()->getJson())),
        );
    }

    /**
     * Render $value as a PHP literal suitable for embedding directly in generated code: short-array ([...]) syntax
     * for arrays (recursively, preserving string keys for associative arrays), plain var_export() for everything
     * else. var_export() alone always emits the old array (...) syntax for arrays, which - unlike its output for
     * scalars - is genuinely multi-line and needs the caller to account for indentation; routing every array value
     * embedded in generated code through this method avoids that. The literal never spans multiple lines: a string
     * with a control character is written as a double quoted string with escape sequences (see exportScalar()).
     */
    public static function varExportArray(mixed $values): string
    {
        if (!is_array($values)) {
            return self::exportScalar($values);
        }

        $isList = array_is_list($values);

        $entries = [];
        foreach ($values as $key => $value) {
            $exportedValue = is_array($value) ? self::varExportArray($value) : self::exportScalar($value);
            $entries[] = $isList ? $exportedValue : self::exportScalar($key) . ' => ' . $exportedValue;
        }

        return '[' . implode(', ', $entries) . ']';
    }

    /**
     * The PHP literal of a scalar, the way every text of the schema (a property name, a pattern, a JSON pointer, ...)
     * is embedded into the generated code: the complete literal including its quotes, so the caller never escapes on
     * its own.
     *
     * var_export(null, true) returns the string "NULL" - unlike its output for true/false, which is already
     * lowercase "true"/"false" - so it's the one scalar case PSR-12's lowercase-constant rule always rejects.
     *
     * var_export() writes a control character of a string as it is: a line break would split the literal over two
     * lines of the generated code, and the indentation of the generated code would become part of the value (the
     * presence check of a property named "line\nbreak" looked up a different key). Such a string is written as a
     * double quoted string with escape sequences instead. Escaping the value for the use inside of a single quoted
     * string written by the caller was rejected: every caller had to know about the quotes, and a control character
     * required closing the string and concatenating a double quoted one.
     */
    public static function exportScalar(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_string($value) && preg_match(self::CONTROL_CHARACTERS_PATTERN, $value) === 1
                => self::exportDoubleQuoted($value),
            default => var_export($value, true),
        };
    }

    /**
     * Returns a PHP array literal whose values are each raw $patterns entry as regular expression
     * for direct `preg_match` use at runtime, see PcrePattern::fromSchemaPattern().
     *
     * @param string[] $rawPatterns Raw patternProperties regexes from a JSON Schema.
     */
    public static function varExportPcrePatterns(array $rawPatterns): string
    {
        return self::varExportArray(
            array_map(
                PcrePattern::fromSchemaPattern(...),
                $rawPatterns,
            ),
        );
    }

    /**
     * Returns a PHP array literal keyed by each raw pattern wrapped for direct `preg_match`
     * use. Distinct from varExportPcrePatterns because the caller needs the values (not the
     * numeric indices) so a per-pattern piece of metadata such as a JSON pointer can be looked
     * up at runtime by the matched pattern.
     *
     * @param array<string, mixed> $rawPatternMap Keyed by raw regex; value is preserved verbatim.
     */
    public static function varExportPcrePatternMap(array $rawPatternMap): string
    {
        $keyed = [];
        foreach ($rawPatternMap as $rawPattern => $value) {
            $keyed[PcrePattern::fromSchemaPattern((string) $rawPattern)] = $value;
        }

        return self::varExportArray($keyed);
    }

    public static function filterClassImports(array $imports, string $namespace): array
    {
        // filter out non-compound uses and uses which link to the current namespace
        return array_filter(
            $imports,
            static fn($classPath): bool =>
                strstr(trim(str_replace("$namespace", '', $classPath), '\\'), '\\')
                    || (!str_contains($classPath, '\\') && !empty($namespace)),
        );
    }

    /**
     * The code of a generated file as it is written to the disk. Shared by every renderer which writes a file (the
     * RenderJob and the builder, companion and enum post processors), all of them render through the same template
     * engine.
     */
    public static function finalizeCode(string $code): string
    {
        return FunctionImporter::addImports(self::collapseBlankLines($code));
    }

    /**
     * The template engine only removes {% %} tags themselves, not the surrounding whitespace/newline of the line
     * they occupy, so a tag placed alone on its own line (the common case for {% if %}/{% foreach %}) leaves a
     * whitespace-only line behind in the rendered output. Normalize those away instead of restructuring every
     * template to avoid a tag ever sitting alone on a line, which would make the templates themselves far less
     * readable. Also drops blank lines directly after an opening brace or directly before a closing one, which
     * PSR-12 disallows regardless of how they got there.
     */
    public static function collapseBlankLines(string $code): string
    {
        $code = preg_replace('/^[ \t]+$/m', '', $code);
        $code = preg_replace('/\n{3,}/', "\n\n", $code);
        $code = preg_replace('/\{\n\n+/', "{\n", $code);
        $code = preg_replace('/\n\n+([ \t]*\})/', "\n$1", $code);

        return $code;
    }
}
