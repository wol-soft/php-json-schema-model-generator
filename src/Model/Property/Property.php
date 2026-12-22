<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Property;

use PHPModelGenerator\Attributes\Internal;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Model\Attributes\PhpAttribute;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\PropertyDecoratorInterface;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\TypeHintDecoratorInterface;
use PHPModelGenerator\Utils\ResolvableInterface;
use PHPModelGenerator\Utils\TypeCheck;

class Property extends AbstractProperty
{
    /** @var PropertyType|null */
    protected $outputType;
    /** @var bool */
    protected $isPropertyRequired = true;
    /** @var bool */
    protected $isPropertyArrayItem = false;
    /** @var bool */
    protected $isPropertyReadOnly = false;
    /** @var bool */
    protected $isPropertyWriteOnly = false;
    /** @var bool */
    protected $isPropertyInternal = false;
    /** @var string|null */
    protected $comment = null;
    /** @var array */
    protected $examples = [];
    protected ?DefaultValue $defaultValue = null;

    /** @var Validator[] */
    protected $validators = [];
    /** @var Schema */
    protected $nestedSchema;
    /** @var PropertyDecoratorInterface[] */
    public $decorators = [];
    /** @var TypeHintDecoratorInterface[] */
    public $typeHintDecorators = [];

    private array $renderedTypeHints = [];
    /** Track the amount of unresolved dependencies, see resolveAfter() */
    private int $pendingDependencies = 0;

    /**
     * @throws SchemaException
     */
    public function __construct(
        string $name,
        protected ?PropertyType $type,
        JsonSchema $jsonSchema,
        protected string $description = '',
    ) {
        parent::__construct($name, $jsonSchema);

        $this->resolve();
    }

    /**
     * @inheritdoc
     */
    public function getType(bool $outputType = false): ?PropertyType
    {
        // If the output type differs from the input type (transforming filter case), return a union
        // so the setter can express that it accepts either the raw input or the already-transformed value.
        if (
            !$outputType
            && $this->type
            && $this->outputType
            && $this->outputType->getNames() !== $this->type->getNames()
        ) {
            return new PropertyType(
                array_merge($this->type->getNames(), $this->outputType->getNames()),
                $this->type->isNullable() ?? $this->outputType->isNullable(),
            );
        }

        return $outputType && $this->outputType !== null ? $this->outputType : $this->type;
    }

    /**
     * @inheritdoc
     */
    public function setType(
        ?PropertyType $type = null,
        ?PropertyType $outputType = null,
        bool $reset = false,
    ): PropertyInterface {
        if ($reset) {
            $this->typeHintDecorators = [];
        }

        $this->type = $type;
        $this->outputType = $outputType;

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getTypeHint(bool $outputType = false, array $skipDecorators = []): string
    {
        if (isset($this->renderedTypeHints[$outputType])) {
            return $this->renderedTypeHints[$outputType];
        }

        static $skipDec = [];

        $additionalSkips = array_diff($skipDecorators, $skipDec);
        $skipDec = array_merge($skipDec, $additionalSkips);

        $input = [$outputType && $this->outputType !== null ? $this->outputType : $this->type];

        // If the output type differs from an input type also accept the output type
        if (!$outputType && $this->outputType !== null && $this->outputType !== $this->type) {
            $input = [$this->type, $this->outputType];
        }

        $input = join(
            '|',
            array_filter(array_map(function (?PropertyType $input) use ($outputType, $skipDec): string {
                // Every type of a union, not only the first one: the decorators refine the members of the union
                // (e.g. the items of an array), the other members are kept.
                $typeHint = $input ? implode('|', $input->getNames()) : '';

                $filteredDecorators = array_filter(
                    $this->typeHintDecorators,
                    static fn(TypeHintDecoratorInterface $decorator): bool => !in_array($decorator::class, $skipDec),
                );

                foreach ($filteredDecorators as $decorator) {
                    $typeHint = $decorator->decorate($typeHint, $outputType);
                }

                // Each type separately: the output type of a transforming filter, which the setter accepts next to the
                // input type, keeps its own members although the decorators describe the input type only
                return $input ? $this->restrictToType($typeHint, $input) : $typeHint;
            }, $input)),
        );

        $skipDec = array_diff($skipDec, $additionalSkips);

        // The members which name no specific type come last, each once: null, which each type part may name (a type
        // list declaring null), and mixed, which an untyped composition branch adds before the merged class of its
        // composition (`Merged|mixed`, like the class of the object keywords of an untyped property)
        $members = array_unique(explode('|', $input ?: 'mixed'));
        $trailingMembers = array_intersect(['mixed', 'null'], $members);

        return $this->renderedTypeHints[$outputType] = implode(
            '|',
            [...array_diff($members, $trailingMembers), ...$trailingMembers],
        );
    }

    /**
     * The type hint refines the type of the property (an array by its items, an object by its class), it never names a
     * type the type of the property excludes, e.g. the type of a composition branch the declared type rules out. The
     * type hint decorators assemble the hint from the declarations of the property, which needn't agree with its final
     * type: a composition, a type list or a merge may narrow the type after a declaration was taken over. A hint which
     * names none of the types falls back to the types.
     *
     * Rejected: restricting the hint in each decorator (every source of a hint would need the same rules); adding the
     * types the hint omits (the type may be wider than the values: a getter shares the union of a composition with its
     * setter, while its hint names the converted values only).
     */
    private function restrictToType(string $typeHint, PropertyType $type): string
    {
        $typeNames = $type->getNames();

        $members = array_filter(
            explode('|', $typeHint),
            static fn(string $member): bool => match (true) {
                // null is a flag of a nullable type, not one of its names: it is left to the nullability of the
                // annotation
                $member === 'null' => true,
                // an untyped branch of a typed property accepts the types of the property only
                $member === 'mixed' => false,
                str_ends_with($member, '[]') => in_array('array', $typeNames, true),
                TypeCheck::isPrimitive($member) => in_array($member, $typeNames, true),
                default => in_array($member, $typeNames, true) || in_array('object', $typeNames, true),
            },
        );

        if (array_diff($members, ['null']) || in_array('null', $typeNames, true)) {
            return implode('|', $members);
        }

        return implode('|', array_unique([...$typeNames, ...$members]));
    }

    /**
     * @inheritdoc
     */
    public function addTypeHintDecorator(TypeHintDecoratorInterface $typeHintDecorator): PropertyInterface
    {
        $this->typeHintDecorators[] = $typeHintDecorator;
        $this->renderedTypeHints = [];

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getDescription(): string
    {
        return $this->description;
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function setComment(string $comment): PropertyInterface
    {
        $this->comment = $comment;

        return $this;
    }

    public function getExamples(): array
    {
        return $this->examples;
    }

    public function setExamples(array $examples): PropertyInterface
    {
        $this->examples = $examples;

        return $this;
    }

    /**
     * The property isn't resolved before the given dependency: a validator, or the property of a definition it takes
     * over.
     */
    public function resolveAfter(ResolvableInterface $dependency): void
    {
        if ($dependency->isResolved()) {
            return;
        }

        $this->isResolved = false;
        $this->pendingDependencies++;

        $dependency->onResolve(function (): void {
            if (--$this->pendingDependencies === 0) {
                $this->resolve();
            }
        });
    }

    /**
     * @inheritdoc
     */
    public function addValidator(
        PropertyValidatorInterface $validator,
        int $priority = 99,
        ?string $sourceKey = null,
    ): PropertyInterface {
        $this->resolveAfter($validator);

        $wrapper = new Validator($validator, $priority);
        if ($sourceKey !== null) {
            $wrapper->setSourceKey($sourceKey);
        }

        $this->validators[] = $wrapper;

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getValidators(): array
    {
        return $this->validators;
    }

    /**
     * @inheritdoc
     */
    public function filterValidators(callable $filter): PropertyInterface
    {
        $this->validators = array_filter($this->validators, $filter);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getOrderedValidators(): array
    {
        usort(
            $this->validators,
            static fn(Validator $validator, Validator $comparedValidator): int =>
                $validator->getPriority() <=> $comparedValidator->getPriority(),
        );

        return array_map(
            static fn(Validator $validator): PropertyValidatorInterface => $validator->getValidator(),
            $this->validators,
        );
    }

    /**
     * @inheritdoc
     */
    public function addDecorator(PropertyDecoratorInterface $decorator): PropertyInterface
    {
        $this->decorators[] = $decorator;

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function filterDecorators(callable $filter): PropertyInterface
    {
        $this->decorators = array_values(array_filter($this->decorators, $filter));

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function resolveDecorator(string $input, bool $nestedProperty): string
    {
        foreach ($this->decorators as $decorator) {
            $input = $decorator->decorate($input, $this, $nestedProperty);
        }

        return $input;
    }

    /**
     * @inheritdoc
     */
    public function getDecorators(): array
    {
        return $this->decorators;
    }

    /**
     * @inheritdoc
     */
    public function setRequired(bool $isPropertyRequired): PropertyInterface
    {
        $this->isPropertyRequired = $isPropertyRequired;

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function setArrayItem(bool $isArrayItem): PropertyInterface
    {
        $this->isPropertyArrayItem = $isArrayItem;

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function isArrayItem(): bool
    {
        return $this->isPropertyArrayItem;
    }

    /**
     * @inheritdoc
     */
    public function setReadOnly(bool $isPropertyReadOnly): PropertyInterface
    {
        $this->isPropertyReadOnly = $isPropertyReadOnly;

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function setWriteOnly(bool $isPropertyWriteOnly): PropertyInterface
    {
        $this->isPropertyWriteOnly = $isPropertyWriteOnly;

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function setDefaultValue(?DefaultValue $defaultValue): PropertyInterface
    {
        $this->defaultValue = $defaultValue;

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getDefaultValue(): ?DefaultValue
    {
        return $this->defaultValue;
    }

    /**
     * @inheritdoc
     */
    public function isRequired(): bool
    {
        return $this->isPropertyRequired || $this->isPropertyArrayItem;
    }

    /**
     * @inheritdoc
     */
    public function isReadOnly(): bool
    {
        return $this->isPropertyReadOnly;
    }

    /**
     * @inheritdoc
     */
    public function isWriteOnly(): bool
    {
        return $this->isPropertyWriteOnly;
    }

    /**
     * @inheritdoc
     */
    public function setNestedSchema(Schema $schema): PropertyInterface
    {
        $this->nestedSchema = $schema;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getNestedSchema(): ?Schema
    {
        return $this->nestedSchema;
    }

    /**
     * @inheritdoc
     */
    public function setInternal(bool $isPropertyInternal): PropertyInterface
    {
        // Internal is a one-way flag: once set to true the #[Internal] attribute has been
        // added to the property's attribute list and cannot be removed. Subsequent calls
        // with false (or repeated calls with true) are therefore silently ignored.
        if ($isPropertyInternal && !$this->isPropertyInternal) {
            $this->isPropertyInternal = true;
            $this->addAttribute(new PhpAttribute(Internal::class));
        }

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function isInternal(): bool
    {
        return $this->isPropertyInternal;
    }
}
