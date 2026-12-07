<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PHPModelGenerator\Exception\ErrorRegistryExceptionInterface;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\Validator\AbstractUnevaluatedItemsValidator;
use PHPModelGenerator\Model\Validator\ExtractedMethodValidator;
use PHPModelGenerator\Model\Validator\FilterValidator;
use PHPModelGenerator\Model\Validator\PropertyTemplateValidator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\Model\Validator\UnevaluatedItemsValidator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\DefaultArrayToEmptyArrayDecorator;

class RenderHelper
{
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

        $name = var_export($property->getName(), true);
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
     * The statement which applies the decorators of the property to $value, empty if the property has none
     */
    public function resolvePropertyDecorator(
        PropertyInterface $property,
        bool $nestedProperty = false,
        int $indentLevel = 0,
    ): string {
        if (!$property->getDecorators()) {
            return '';
        }

        return self::indent(
            '$value = ' . $property->resolveDecorator('$value', $nestedProperty) . ';',
            $indentLevel,
        );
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
     * The statement which reports a failed validation: added to the error registry with error collection, thrown
     * otherwise
     */
    public function validationError(PropertyValidatorInterface $validator): string
    {
        $exceptionConstructor = sprintf(
            'new \%s($value ?? null, ...%s)',
            $validator->getExceptionClass(),
            preg_replace('/\'&(\$\w+)\'/i', '$1', self::varExportArray($validator->getExceptionParams())),
        );

        if ($this->generatorConfiguration->collectErrors()) {
            return "\$this->_errorRegistry->addError($exceptionConstructor);";
        }

        return "throw $exceptionConstructor;";
    }

    /**
     * The type of the catch blocks of the generated code which evaluate the result of a validation: a validation error,
     * or the error registry which collects them. Any other exception (a format validator which breaks its contract to
     * return a bool, a schema hook) is no validation result and leaves the model unchanged.
     *
     * Catching \Exception was rejected: wherever the result of a validation is negated or only counted (not, the if
     * condition, contains, anyOf, oneOf) the exception of a crashing validator turned into a validation verdict, a not
     * even accepted the value. Converting such an exception into a validation error was rejected as well, it hides a
     * defect of the validator behind a message which blames the provided value.
     */
    public function validationResultExceptions(): string
    {
        return '\\' . ValidationException::class . ' | \\' . ErrorRegistryExceptionInterface::class;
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

        // Single type — preserve ?Type shorthand. `null` and `mixed` contain null already, and PHP rejects them
        // marked as nullable (`?null` is a fatal error when the class is loaded), e.g. the optional property of a
        // null const.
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

            $code = ($setUp !== '' ? "{$setUp}\n" : '')
                . 'if ' . self::formatCondition($validator->getCheck(), 0)
                . " {\n    {$this->validationError($validator)}\n}";

            return self::indent($code, $indentLevel);
        }

        if (!$schema->hasMethod($validator->getExtractedMethodName())) {
            $schema->addMethod($validator->getExtractedMethodName(), $validator->getMethod());
        }

        return "\$this->{$validator->getExtractedMethodName()}(\$value, \$modelData);";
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
     * True when the property carries an unevaluatedItems validator of either form among its own
     * validators, or when a branch of one of its compositions carries one.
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
     * The validators of the property itself match the shared base class, not the schema-form
     * subclass: `unevaluatedItems: false` produces a `NoUnevaluatedItemsValidator`, a sibling of
     * `UnevaluatedItemsValidator` rather than a subclass of it, and it reads the very same slot.
     * Testing for the schema form alone leaves the `false` form — the more common spelling —
     * without a reset.
     *
     * The branch scan matches the schema form only, and does not need the base class: a branch
     * declaring `unevaluatedItems` next to anything that claims indices is refused at generation
     * time, so the `false` form can only survive in a branch where nothing writes the slot — and
     * the `false` form never writes it itself. There is no credit left to leak into a later pass.
     */
    public function hasUnevaluatedItemsValidator(PropertyInterface $property): bool
    {
        foreach ($property->getValidators() as $propertyValidator) {
            if ($propertyValidator->getValidator() instanceof AbstractUnevaluatedItemsValidator) {
                return true;
            }
        }

        foreach (ArrayItemFilterScope::declarationsOf($property, true) as $declaration) {
            if ($declaration->validator instanceof UnevaluatedItemsValidator) {
                return true;
            }
        }

        return false;
    }

    /**
     * Render $value as a PHP literal suitable for embedding directly in generated code: short-array ([...]) syntax
     * for arrays (recursively, preserving string keys for associative arrays), plain var_export() for everything
     * else. var_export() alone always emits the old array (...) syntax for arrays, which - unlike its output for
     * scalars - is genuinely multi-line and needs the caller to account for indentation; routing every array value
     * embedded in generated code through this method avoids that.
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
            $entries[] = $isList ? $exportedValue : var_export($key, true) . ' => ' . $exportedValue;
        }

        return '[' . implode(', ', $entries) . ']';
    }

    /**
     * var_export(null, true) returns the string "NULL" - unlike its output for true/false, which is already
     * lowercase "true"/"false" - so it's the one scalar case PSR-12's lowercase-constant rule always rejects.
     */
    private static function exportScalar(mixed $value): string
    {
        return $value === null ? 'null' : var_export($value, true);
    }

    /**
     * Returns a PHP array literal whose values are each raw $patterns entry wrapped with `/`
     * delimiters and with any embedded `/` characters escaped so they cannot terminate the
     * delimiter early. The result is ready for direct `preg_match` use at runtime.
     *
     * @param string[] $rawPatterns Raw patternProperties regexes from a JSON Schema.
     */
    public static function varExportPcrePatterns(array $rawPatterns): string
    {
        return self::varExportArray(
            array_map(
                static fn(string $rawPattern): string => '/' . addcslashes($rawPattern, '/') . '/',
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
            $keyed['/' . addcslashes((string) $rawPattern, '/') . '/'] = $value;
        }

        return var_export($keyed, true);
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
     * The template engine only removes {% %} tags themselves, not the surrounding whitespace/newline of the line
     * they occupy, so a tag placed alone on its own line (the common case for {% if %}/{% foreach %}) leaves a
     * whitespace-only line behind in the rendered output. Normalize those away instead of restructuring every
     * template to avoid a tag ever sitting alone on a line, which would make the templates themselves far less
     * readable. Also drops blank lines directly after an opening brace or directly before a closing one, which
     * PSR-12 disallows regardless of how they got there.
     *
     * Shared by every renderer that writes a class file to disk (the main RenderJob, and the
     * Builder/Companion/Enum post processors), since every one of them renders through the same templating engine
     * and is subject to the same artifact.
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
