<?php

declare(strict_types=1);

namespace PHPModelGenerator\SchemaProcessor\PostProcessor;

use Exception;
use PHPMicroTemplate\Render;
use PHPModelGenerator\Exception\FileSystemException;
use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Exception\MessageFormatter;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Filter\TransformingFilterInterface;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Model\Validator\AbstractComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\ArrayItemValidator;
use PHPModelGenerator\Model\Validator\ConditionalPropertyValidator;
use PHPModelGenerator\Model\Validator\EnumValidator;
use PHPModelGenerator\Model\Validator\Factory\Composition\AllOfValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\NotValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\Type\CompositionTypeTransfer;
use PHPModelGenerator\Model\Validator\FilterValidator;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\PropertyProcessor\Filter\FilterProcessor;
use PHPModelGenerator\Utils\ArrayHash;
use PHPModelGenerator\Utils\JsonValue;
use PHPModelGenerator\Utils\NormalizedName;
use PHPModelGenerator\Utils\NumericLiteral;
use PHPModelGenerator\Utils\RenderFactory;
use PHPModelGenerator\Utils\RenderHelper;
use PHPModelGenerator\Utils\TypeCheck;

/**
 * Generates a PHP enum for enums from JSON schemas which are automatically mapped for properties holding the enum
 */
class EnumPostProcessor extends PostProcessor
{
    private array $generatedEnums = [];

    private readonly string $namespace;
    private readonly Render $renderer;
    private readonly string $targetDirectory;
    private readonly string $enumFilterToken;

    /**
     * @param string $targetDirectory  The directory where to put the generated PHP enums
     * @param string $namespace        The namespace for the generated enums
     * @param bool $skipNonMappedEnums By default, enums which not contain only strings and don't provide a mapping for
     *                                 the enum will throw an exception. If set to true, those enums will be skipped
     *
     * @throws Exception
     */
    public function __construct(
        string $targetDirectory,
        string $namespace,
        private readonly bool $skipNonMappedEnums = false,
    ) {
        (new ModelGenerator())->generateModelDirectory($targetDirectory);

        $this->renderer = RenderFactory::create(__DIR__ . DIRECTORY_SEPARATOR . 'Templates' . DIRECTORY_SEPARATOR);
        $this->namespace = trim($namespace, '\\');
        $this->targetDirectory = $targetDirectory;
        $this->enumFilterToken = (new EnumFilter())->getToken();
    }

    public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
    {
        $generatorConfiguration->addFilter(new EnumFilter());

        foreach ($schema->getProperties() as $property) {
            $this->processProperty($property, $schema, $generatorConfiguration);
        }
    }

    /**
     * Convert enum sub-schemas to generated PHP enum classes on this property, then recurse
     * into its composition branches and array items. After branch recursion the parent
     * property's native type is recomputed so the enum class propagates into the type union.
     *
     * @throws SchemaException
     */
    private function processProperty(
        PropertyInterface $property,
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
    ): void {
        $json = $property->getJsonSchema()->getJson();

        // Branches and array items may share underlying Property instances via $ref deduplication.
        // If the EnumFilter is already attached, the conversion was performed on this property
        // already; skip re-conversion but still recurse so deeper sub-schemas are reached.
        if (isset($json['enum']) && !$this->hasEnumFilterAlreadyApplied($property)) {
            // Filter incompatible values before validation so that e.g. a string-typed enum
            // with a stray integer value is still valid (LiteralValueValidationPostProcessor reports the integer,
            // unless the generation-time value validation is disabled).
            $json = $this->convertIntegralFloatsOfIntegerEnum($json);
            $values = $this->filterValuesByDeclaredType($json);

            if ($this->validateEnum($property, $json, $values)) {
                $this->convertEnumProperty($property, $schema, $generatorConfiguration, $json, $values);
            }
        }

        foreach ($property->getValidators() as $wrapped) {
            $validator = $wrapped->getValidator();

            if ($validator instanceof AbstractComposedPropertyValidator) {
                // `not` branches are excluded by design — a value that fails the inner
                // schema is not itself enum-typed and contributes no useful type hint.
                if ($validator->getCompositionProcessor() === NotValidatorFactory::class) {
                    continue;
                }

                foreach ($validator->getComposedProperties() as $branch) {
                    $this->processProperty($branch, $schema, $generatorConfiguration);
                }

                $this->recomputeComposedType($property, $validator);

                continue;
            }

            if ($validator instanceof ArrayItemValidator) {
                $this->processProperty($validator->getNestedProperty(), $schema, $generatorConfiguration);
            }
        }
    }

    /**
     * The `if` of a conditional only selects the branch, so its type is no part of the type of the property. An omitted
     * `then` or `else` accepts every value: deriving the type from the existing branch alone was rejected, the getter
     * threw a TypeError for a valid value of the omitted branch.
     */
    private function recomputeComposedType(
        PropertyInterface $property,
        AbstractComposedPropertyValidator $validator,
    ): void {
        $isConditional = $validator instanceof ConditionalPropertyValidator;
        $branches = $isConditional ? $validator->getConditionBranches() : $validator->getComposedProperties();

        // a conditional without then and else doesn't constrain the property
        if ($branches === []) {
            return;
        }

        (new CompositionTypeTransfer())->transfer(
            $property,
            $branches,
            $validator->getCompositionProcessor() === AllOfValidatorFactory::class,
            hasOmittedBranch: $isConditional && count($branches) === 1,
        );
    }

    /**
     * Apply the enum-class conversion to a single property whose JSON schema declares an enum.
     *
     * @param array $values Enum values after filterValuesByDeclaredType has removed
     *                      type-incompatible entries.
     */
    private function convertEnumProperty(
        PropertyInterface $property,
        Schema $schema,
        GeneratorConfiguration $generatorConfiguration,
        array $json,
        array $values,
    ): void {
        $this->checkForExistingTransformingFilter($property);

        // Resolved before the enum is rendered, so a default without a case fails the generation before the enum file
        // is written.
        $assignedDefault = DefaultValue::assignedTo($property);
        $enumValueOfDefault = $assignedDefault !== null
            ? [$this->getEnumValueOfDefault($property, $assignedDefault, $json, $values)]
            : [];

        $enumSignature = ArrayHash::hash($json, ['enum', 'enum-map', 'title', '$id', 'type']);
        $enumName = $json['title']
            ?? basename($json['$id'] ?? $schema->getClassName() . ucfirst($property->getName()));

        $location = $property->getJsonSchema()->getFile() . $property->getJsonSchema()->getPointer();

        if (!isset($this->generatedEnums[$enumSignature])) {
            $this->generatedEnums[$enumSignature] = [
                'location' => $location,
                'name' => $enumName,
                'fqcn' => $this->renderEnum(
                    $generatorConfiguration,
                    $property->getJsonSchema(),
                    $enumName,
                    $values,
                    $json['enum-map'] ?? null,
                ),
            ];
        } elseif ($this->generatedEnums[$enumSignature]['location'] !== $location) {
            // The very same location is no duplicate worth a notice: each of the differently named references to a
            // definition converts a property of its own (see SchemaDefinition::resolveReference()).
            $generatorConfiguration->getLogger()->notice(
                'Duplicated signature {signature} for enum {enum}. Redirecting to {redirectEnum}',
                [
                    'signature' => $enumSignature,
                    'enum' => $enumName,
                    'redirectEnum' => $this->generatedEnums[$enumSignature]['name'],
                ],
            );
        }

        $fqcn = $this->generatedEnums[$enumSignature]['fqcn'];
        $name = substr((string) $fqcn, strrpos((string) $fqcn, "\\") + 1);

        $inputType = $property->getType();

        (new FilterProcessor())->process(
            $property,
            ['filter' => (new EnumFilter())->getToken(), 'fqcn' => $fqcn],
            $generatorConfiguration,
            $schema,
            // This synthetic filter converts an already-validated scalar into the generated
            // enum-backed class; conceptually it's part of the enum keyword's contract.
            $property->getJsonSchema()->getPointer() . '/enum',
        );
        $this->convertNumbersToCaseValues($property, $values);

        $schema->addUsedClass($fqcn);
        $property->setType($inputType, new PropertyType($name, !$property->isRequired()), true);

        foreach ($enumValueOfDefault as $enumValue) {
            $caseName = $this->getCaseName($json['enum-map'] ?? null, $enumValue, $property->getJsonSchema());
            $property->setDefaultValue(DefaultValue::fromCode("$name::$caseName"));
        }

        // TransformingFilterOutputTypePostProcessor runs before user post-processors and
        // therefore never sees the FilterValidator added above. Call the extension directly
        // so that any TypeCheckValidator added by a "type" keyword is wrapped into a
        // PassThroughTypeCheckValidator that accepts already-transformed enum instances.
        TypeCheck::extendTypeCheckValidatorToAllowTransformedValue($property, [$name]);

        // remove the enum validator as the validation is performed by the PHP enum
        $property->filterValidators(
            static fn(Validator $validator): bool => !is_a($validator->getValidator(), EnumValidator::class),
        );

        // if an enum value is provided the transforming filter will add a value pass through. As the filter doesn't
        // know the exact enum type the pass through allows every UnitEnum instance. Consequently add a validator to
        // avoid wrong enums by validating against the generated enum
        $schema->addUsedClass($fqcn);
        $property->addValidator(
            new class ($property, $name) extends PropertyValidator {
                public function __construct(PropertyInterface $property, string $enumName)
                {
                    parent::__construct(
                        $property,
                        sprintf('$value instanceof UnitEnum && !($value instanceof %s)', $enumName),
                        InvalidTypeException::class,
                        [$enumName],
                    );
                }
            },
            0,
        );
    }

    /**
     * JSON Schema compares numbers by their value, while the enum maps a value to its case strictly (the `===` of the
     * from() of an enum without backing, the typed from() of a backed enum). A property may hold a number in the other
     * PHP type than the enum value it equals: an `int | float` property stores the input 1.0 as provided, a `number`
     * casts the input 1 to the float 1.0. Such a number is handed to the enum as the enum value it equals. A number
     * identical to an enum value is handed over as it is, as an enum may hold both 1 and 1.0.
     *
     * Matching the numbers by value in the from() of the enum was rejected: a backed enum can't override from(), and
     * the from() of an int-backed enum rejects a float. Backing an enum of ints only if the property holds ints only
     * was rejected as well: the same enum values generated a backed enum for one property and an enum without backing
     * for another. Converting the number with a decorator of the property was rejected: a setter validates the value
     * without the decorators of the property.
     */
    private function convertNumbersToCaseValues(PropertyInterface $property, array $values): void
    {
        $arms = [];

        foreach ($values as $value) {
            foreach (NumericLiteral::withEqualNumbers([$value]) as $equalNumber) {
                if (!in_array($equalNumber, $values, true)) {
                    $arms[] = sprintf(
                        '$value === %s => %s',
                        RenderHelper::varExportArray($equalNumber),
                        RenderHelper::varExportArray($value),
                    );
                }
            }
        }

        if ($arms === []) {
            return;
        }

        $conversion = sprintf(
            '(static fn(mixed $value): mixed => match (true) { %s, default => $value })($value)',
            implode(', ', array_unique($arms)),
        );

        foreach ($property->getValidators() as $wrapped) {
            $validator = $wrapped->getValidator();

            if (
                !$validator instanceof FilterValidator
                || $validator->getFilter()->getToken() !== $this->enumFilterToken
            ) {
                continue;
            }

            // every filter of a property has a priority of its own, so the converting filter keeps its position
            $property->filterValidators(static fn(Validator $candidate): bool => $candidate !== $wrapped);
            $property->addValidator(
                $validator->withInputConversion($conversion),
                $wrapped->getPriority(),
                $wrapped->getSourceKey(),
            );
        }
    }

    /**
     * Returns true when the EnumFilter is already attached to the property (e.g. because the
     * property was reached previously through another composition branch sharing the same
     * underlying $ref-resolved Property instance).
     */
    private function hasEnumFilterAlreadyApplied(PropertyInterface $property): bool
    {
        foreach ($property->getValidators() as $wrapped) {
            $validator = $wrapped->getValidator();

            if (
                $validator instanceof FilterValidator
                && $validator->getFilter()->getToken() === $this->enumFilterToken
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws SchemaException
     */
    private function checkForExistingTransformingFilter(PropertyInterface $property): void
    {
        foreach ($property->getValidators() as $validator) {
            $validator = $validator->getValidator();

            if (
                $validator instanceof FilterValidator
                && $validator->getFilter() instanceof TransformingFilterInterface
            ) {
                throw new SchemaException(
                    sprintf(
                        "Can't apply enum filter to an already transformed value on property %s in file %s",
                        $property->getName(),
                        $property->getJsonSchema()->getFile(),
                    ),
                    $property->getJsonSchema(),
                );
            }
        }
    }

    public function postProcess(): void
    {
        $this->generatedEnums = [];

        parent::postProcess();
    }

    /**
     * @throws SchemaException
     */
    private function validateEnum(PropertyInterface $property, array $json, array $values): bool
    {
        $throw = function (string $message) use ($property): void {
            throw new SchemaException(
                sprintf(
                    $message,
                    $property->getName(),
                    $property->getJsonSchema()->getFile(),
                ),
                $property->getJsonSchema(),
            );
        };

        $types = $this->getArrayTypes($values);

        // the enum must contain either only string values or provide a value map to resolve the values
        if ($types !== ['string'] && !isset($json['enum-map'])) {
            if ($this->skipNonMappedEnums) {
                return false;
            }

            $throw('Unmapped enum %s in file %s');
        }

        if (
            isset($json['enum-map'])
            && (
                !is_array($json['enum-map'])
                || $this->getArrayTypes(array_keys($json['enum-map'])) !== ['string']
                || !$this->mapsEveryValueOnce($json['enum-map'], $json['enum'], $values)
            )
        ) {
            $throw('invalid enum map %s in file %s');
        }

        return true;
    }

    /**
     * The enum-map maps every value of the enum to exactly one case: each entry maps a value of the enum, no value is
     * mapped twice and each of the $values (the values of the enum which fit the declared type) is mapped. An entry may
     * map a value of the enum which doesn't fit the declared type: the value is removed from the enum (see
     * filterValuesByDeclaredType()), its entry is never used. The values are compared strictly, the loosely equal 1,
     * '1' and true are values of their own.
     *
     * Rejected alternatives: intersecting the map with the values by array_uintersect() with a comparator which only
     * tells equal from unequal, as array_uintersect() sorts both arrays by the comparator, which is no ordering: the
     * intersection missed values depending on the order of the entries, a valid map of mixed values was rejected in one
     * order and accepted in another, a map with too many entries was rejected only by chance. Comparing the number of
     * entries with the number of $values, as it rejected the entry of a value removed for its type.
     */
    private function mapsEveryValueOnce(array $enumMap, array $enumValues, array $values): bool
    {
        $mappedValues = [];

        foreach ($enumMap as $mappedValue) {
            if (in_array($mappedValue, $mappedValues, true) || !in_array($mappedValue, $enumValues, true)) {
                return false;
            }

            $mappedValues[] = $mappedValue;
        }

        foreach ($values as $value) {
            if (!in_array($value, $mappedValues, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * JSON Schema compares numbers by their value, so the integral float 1.0 is the value 1 of an integer property,
     * which the generated class holds as the int 1. The enum values and the values of the enum-map are therefore
     * converted to int when the property only accepts integers. Leaving 1.0 out of the enum as a value which can't be
     * an integer was rejected: the input 1 was no valid backing value of the enum, and the value was dropped silently
     * (the literal value check accepts 1.0 for an integer property).
     */
    private function convertIntegralFloatsOfIntegerEnum(array $json): array
    {
        $declaredTypes = (array) ($json['type'] ?? []);

        if (!in_array('integer', $declaredTypes, true) || in_array('number', $declaredTypes, true)) {
            return $json;
        }

        $convert = static fn(mixed $value): mixed => is_float($value)
            ? NumericLiteral::toInteger($value) ?? $value
            : $value;

        $json['enum'] = array_map($convert, $json['enum']);

        if (is_array($json['enum-map'] ?? null)) {
            $json['enum-map'] = array_map($convert, $json['enum-map']);
        }

        return $json;
    }

    /**
     * Return the enum values restricted to those compatible with the declared "type" keyword.
     * Removes values that can never satisfy the type constraint and emits a warning for each
     * removed value so the developer is aware at generation time.
     */
    private function filterValuesByDeclaredType(array $json): array
    {
        $values = $json['enum'];

        if (!isset($json['type'])) {
            return $values;
        }

        $declaredTypes = is_array($json['type']) ? $json['type'] : [$json['type']];

        // Map JSON Schema type names to PHP gettype() return values
        $phpTypeMap = [
            'string'  => ['string'],
            'integer' => ['integer'],
            'number'  => ['integer', 'double'],
            'boolean' => ['boolean'],
            'null'    => ['NULL'],
            'array'   => ['array'],
            'object'  => ['object'],
        ];

        $allowedPhpTypes = [];
        foreach ($declaredTypes as $declaredType) {
            if (isset($phpTypeMap[$declaredType])) {
                $allowedPhpTypes = array_merge($allowedPhpTypes, $phpTypeMap[$declaredType]);
            }
        }

        if (empty($allowedPhpTypes)) {
            return $values;
        }

        // The values which can't have a declared type are left out of the enum. They are not reported here:
        // LiteralValueValidationPostProcessor already reported every enum value the property can never accept (with
        // the generation-time value validation disabled they are left out silently, the generated class rejects them).
        $compatibleValues = array_values(array_filter(
            $values,
            static fn(mixed $value): bool => in_array(gettype($value), $allowedPhpTypes, true),
        ));

        return $compatibleValues;
    }

    private function getArrayTypes(array $array): array
    {
        return array_unique(array_map(
            static fn($item): string => gettype($item),
            $array,
        ));
    }

    private function renderEnum(
        GeneratorConfiguration $generatorConfiguration,
        JsonSchema $jsonSchema,
        string $name,
        array $values,
        ?array $map,
    ): string {
        $cases = [];
        $name = ucfirst((string) preg_replace('/\W/', '', ucwords($name, '_-. ')));

        foreach ($values as $value) {
            $cases[$this->getCaseName($map, $value, $jsonSchema)] = RenderHelper::varExportArray($value);
        }

        $backedType = null;
        switch ($this->getArrayTypes($values)) {
            case ['string']:
                $backedType = 'string';
                break;
            case ['integer']:
                $backedType = 'int';
                break;
        }

        // make sure different enums with an identical name don't overwrite each other
        while (in_array("$this->namespace\\$name", array_column($this->generatedEnums, 'fqcn'))) {
            $name .= '_1';
        }

        $result = file_put_contents(
            $filename = $this->targetDirectory . DIRECTORY_SEPARATOR . $name . '.php',
            RenderHelper::finalizeCode(
                $this->renderer->renderTemplate(
                    'Enum.phptpl',
                    [
                        'namespace' => $this->namespace,
                        'name' => $name,
                        'cases' => $cases,
                        'backedType' => $backedType,
                    ],
                ),
            )
        );

        $fqcn = "$this->namespace\\$name";

        if ($result === false) {
            // @codeCoverageIgnoreStart
            throw new FileSystemException("Can't write enum $fqcn.");
            // @codeCoverageIgnoreEnd
        }

        require $filename;

        $generatorConfiguration->getLogger()->info('Rendered enum {enum}', ['enum' => $fqcn]);

        return $fqcn;
    }

    /**
     * The enum value the default stands for. JSON Schema compares numbers by their value, so the default 2 is the enum
     * value 2.0 (and the default 1.0 the int 1 of an integer enum, see convertIntegralFloatsOfIntegerEnum()). Naming
     * the case after the default as written in the schema was rejected: the strict lookup in the enum map missed the
     * case of an equal number of another PHP type. An identical value is preferred, as an enum may hold e.g. both 2
     * and 2.0.
     *
     * The default is the one the property holds, not the `default` of its schema: a matching pattern property may apply
     * a default to a property whose schema declares none. Reading the schema of the property was rejected for that
     * reason: such a default was reported as violating the enum.
     *
     * @throws SchemaException if the default is no value of the enum
     */
    private function getEnumValueOfDefault(
        PropertyInterface $property,
        DefaultValue $assignedDefault,
        array $json,
        array $values,
    ): mixed {
        $default = $assignedDefault->getDeclaredValue();

        foreach ($values as $value) {
            if (JsonValue::equals($value, $default)) {
                return $value;
            }
        }

        foreach ($values as $value) {
            if (NumericLiteral::isSameJsonValue($value, $default)) {
                return $value;
            }
        }

        // LiteralValueValidationPostProcessor rejects such a default with the same message already, unless the
        // generation-time value validation is disabled. Treating it as unreachable was rejected for that reason: the
        // default has no case to be rendered with.
        throw new SchemaException(
            sprintf(
                "Invalid default value %s for property '%s' in file %s: it violates 'enum' %s",
                MessageFormatter::format($default),
                $property->getName(),
                $property->getJsonSchema()->getFile(),
                MessageFormatter::format($json['enum']),
            ),
            $property->getJsonSchema(),
        );
    }

    private function getCaseName(?array $map, mixed $value, JsonSchema $jsonSchema): string
    {
        $caseName = ucfirst(NormalizedName::from($map ? array_search($value, $map, true) : $value, $jsonSchema));

        if (preg_match('/^\d/', $caseName) === 1) {
            return "_$caseName";
        }

        return $caseName;
    }
}
