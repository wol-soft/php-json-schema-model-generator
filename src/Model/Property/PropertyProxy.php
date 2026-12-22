<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Property;

use PHPModelGenerator\Attributes\JsonPointer;
use PHPModelGenerator\Attributes\SchemaName;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Exception\UnresolvedPropertyException;
use PHPModelGenerator\Model\Attributes\PhpAttribute;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\SchemaDefinition\ResolvedDefinitionsCollection;
use PHPModelGenerator\Model\Validator\PropertyValidatorInterface;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\PropertyDecoratorInterface;
use PHPModelGenerator\PropertyProcessor\Decorator\TypeHint\TypeHintDecoratorInterface;

class PropertyProxy extends AbstractProperty
{
    private ?JsonSchema $overrideJsonSchema = null;
    /** @var PhpAttribute[]|null */
    private ?array $jsonPointerAttributes = null;

    /**
     * @param string $name The name must be provided separately as the name is not bound to the structure of a
     * referenced schema. Consequently, two properties with different names can refer an identical schema utilizing the
     * PropertyProxy. By providing a name to each of the proxies the resulting properties will get the correct names.
     *
     * @throws SchemaException
     */
    public function __construct(
        string $name,
        JsonSchema $jsonSchema,
        protected ResolvedDefinitionsCollection $definitionsCollection,
        protected string $key,
    ) {
        parent::__construct($name, $jsonSchema);
    }

    /**
     * A copy which no longer shares the referenced property with the other properties referencing the same
     * definition: changes to the copy (e.g. while it is transferred from a composition branch to the schema containing
     * the composition, or merged with a branch declaration) must not change the definition. A plain clone would keep
     * delegating every change to the shared property.
     *
     * A proxy referencing another proxy (a reference to a reference) is detached down to the property at the end of
     * the chain: a plain clone of the inner proxy would keep delegating every change to the shared property as well.
     *
     * A proxy of a definition which is still being created (a recursive reference) has no property to copy yet. The
     * copy is unresolved and takes its own copy of the property as soon as the proxy is resolved, changes to the copy
     * have to wait for that moment (see onResolve()). Returning a plain clone for an unresolved proxy was rejected: the
     * clone keeps delegating to the property of the definition, once it exists every change of the copy would change
     * the definition.
     */
    public function detach(): static
    {
        $copy = clone $this;

        if ($this->isResolved()) {
            $copy->definitionsCollection = new ResolvedDefinitionsCollection([$this->key => $this->detachedProperty()]);

            return $copy;
        }

        // The callbacks of the proxy belong to the proxy, they must not run again for the copy.
        $copy->onResolveCallbacks = [];
        $this->onResolve(function () use ($copy): void {
            $copy->definitionsCollection = new ResolvedDefinitionsCollection([$copy->key => $this->detachedProperty()]);
            $copy->resolve();
        });

        return $copy;
    }

    private function detachedProperty(): PropertyInterface
    {
        return self::copy($this->getProperty());
    }

    /**
     * A copy of any property which can be changed without changing the property or the definition it references, see
     * detach()
     */
    public static function copy(PropertyInterface $property): PropertyInterface
    {
        return $property instanceof self ? $property->detach() : clone $property;
    }

    /**
     * The property at the end of the proxy chain, which every proxy of the chain delegates to: two proxies sharing it
     * share its validators. An unresolved proxy delegates to nothing yet and is returned itself.
     */
    public function getProxiedProperty(): PropertyInterface
    {
        if (!$this->definitionsCollection->offsetExists($this->key)) {
            return $this;
        }

        $property = $this->getProperty();

        return $property instanceof self ? $property->getProxiedProperty() : $property;
    }

    /**
     * Get the property out of the resolved definitions collection to proxy function calls
     *
     * @throws UnresolvedPropertyException If the definition is still being created (a recursive reference)
     */
    protected function getProperty(): PropertyInterface
    {
        return $this->definitionsCollection->offsetGet($this->key) ?? throw new UnresolvedPropertyException($this);
    }

    /**
     * @inheritdoc
     */
    public function getType(bool $outputType = false): ?PropertyType
    {
        return $this->getProperty()->getType($outputType);
    }

    /**
     * @inheritdoc
     */
    public function setType(
        ?PropertyType $type = null,
        ?PropertyType $outputType = null,
        bool $reset = false,
    ): PropertyInterface {
        $this->getProperty()->setType($type, $outputType, $reset);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getTypeHint(bool $outputType = false, array $skipDecorators = []): string
    {
        return $this->getProperty()->getTypeHint($outputType, $skipDecorators);
    }

    /**
     * @inheritdoc
     */
    public function addTypeHintDecorator(TypeHintDecoratorInterface $typeHintDecorator): PropertyInterface
    {
        $this->getProperty()->addTypeHintDecorator($typeHintDecorator);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getTypeHintDecorators(): array
    {
        return $this->getProperty()->getTypeHintDecorators();
    }

    /**
     * @inheritdoc
     */
    public function getDescription(): string
    {
        return $this->getProperty()->getDescription();
    }

    public function getComment(): ?string
    {
        return $this->getProperty()->getComment();
    }

    public function setComment(string $comment): PropertyInterface
    {
        $this->getProperty()->setComment($comment);

        return $this;
    }

    public function getExamples(): array
    {
        return $this->getProperty()->getExamples();
    }

    public function setExamples(array $examples): PropertyInterface
    {
        $this->getProperty()->setExamples($examples);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function addValidator(
        PropertyValidatorInterface $validator,
        int $priority = 99,
        ?string $sourceKey = null,
    ): PropertyInterface {
        $this->getProperty()->addValidator($validator, $priority, $sourceKey);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getValidators(): array
    {
        return $this->getProperty()->getValidators();
    }

    /**
     * @inheritdoc
     */
    public function filterValidators(callable $filter): PropertyInterface
    {
        $this->getProperty()->filterValidators($filter);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getOrderedValidators(): array
    {
        return array_map(
            fn(PropertyValidatorInterface $propertyValidator): PropertyValidatorInterface =>
                $propertyValidator->withProperty($this),
            $this->getProperty()->getOrderedValidators(),
        );
    }

    /**
     * @inheritdoc
     */
    public function addDecorator(PropertyDecoratorInterface $decorator): PropertyInterface
    {
        $this->getProperty()->addDecorator($decorator);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function filterDecorators(callable $filter): PropertyInterface
    {
        $this->getProperty()->filterDecorators($filter);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function resolveDecorator(string $input, bool $nestedProperty): string
    {
        foreach ($this->getProperty()->getDecorators() as $decorator) {
            $input = $decorator->decorate($input, $this, $nestedProperty);
        }

        return $input;
    }

    /**
     * @inheritdoc
     */
    public function getDecorators(): array
    {
        return $this->getProperty()->getDecorators();
    }

    /**
     * @inheritdoc
     */
    public function setRequired(bool $isPropertyRequired): PropertyInterface
    {
        $this->getProperty()->setRequired($isPropertyRequired);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function isRequired(): bool
    {
        return $this->getProperty()->isRequired();
    }

    /**
     * @inheritdoc
     */
    public function setArrayItem(bool $isArrayItem): PropertyInterface
    {
        $this->getProperty()->setArrayItem($isArrayItem);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function isArrayItem(): bool
    {
        return $this->getProperty()->isArrayItem();
    }

    /**
     * @inheritdoc
     */
    public function setReadOnly(bool $isPropertyReadOnly): PropertyInterface
    {
        $this->getProperty()->setReadOnly($isPropertyReadOnly);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function isReadOnly(): bool
    {
        return $this->getProperty()->isReadOnly();
    }

    /**
     * @inheritdoc
     */
    public function setWriteOnly(bool $isPropertyWriteOnly): PropertyInterface
    {
        $this->getProperty()->setWriteOnly($isPropertyWriteOnly);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function isWriteOnly(): bool
    {
        return $this->getProperty()->isWriteOnly();
    }

    /**
     * @inheritdoc
     */
    public function setDefaultValue(?DefaultValue $defaultValue): PropertyInterface
    {
        $this->getProperty()->setDefaultValue($defaultValue);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getDefaultValue(): ?DefaultValue
    {
        return $this->getProperty()->getDefaultValue();
    }

    /**
     * @inheritdoc
     */
    public function setNestedSchema(Schema $schema): PropertyInterface
    {
        $this->getProperty()->setNestedSchema($schema);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getNestedSchema(): ?Schema
    {
        return $this->getProperty()->getNestedSchema();
    }

    /**
     * @inheritdoc
     */
    public function getJsonSchema(): JsonSchema
    {
        return $this->overrideJsonSchema ?? $this->getProperty()->getJsonSchema();
    }

    /**
     * @inheritdoc
     *
     * Stores a local override rather than delegating to the underlying property, preventing
     * mutation of a shared $ref-resolved property when only this proxy's schema must change.
     */
    public function setJsonSchema(JsonSchema $jsonSchema): static
    {
        $this->overrideJsonSchema = $jsonSchema;

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function setInternal(bool $isPropertyInternal): PropertyInterface
    {
        $this->getProperty()->setInternal($isPropertyInternal);

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function isInternal(): bool
    {
        return $this->getProperty()->isInternal();
    }

    /**
     * @inheritdoc
     *
     * The JsonPointer attributes of a proxy with its own pointers (see overrideJsonPointer()) are filtered in the
     * proxy, the property of the definition keeps its pointers.
     */
    public function filterAttributes(callable $filter): static
    {
        if ($this->jsonPointerAttributes === null) {
            $this->getProperty()->filterAttributes($filter);

            return $this;
        }

        $this->jsonPointerAttributes = array_values(array_filter($this->jsonPointerAttributes, $filter));
        $this->getProperty()->filterAttributes(
            static fn(PhpAttribute $attribute): bool => $attribute->getFqcn() === JsonPointer::class
                || $filter($attribute),
        );

        return $this;
    }

    /**
     * @inheritdoc
     *
     * A JsonPointer attribute is added to the pointers of a proxy with its own pointers (see overrideJsonPointer()).
     * A JsonPointer attribute is always enabled (PhpAttribute::ALWAYS_ENABLED_ATTRIBUTES), the enablement doesn't
     * apply to it.
     */
    public function addAttribute(
        PhpAttribute $attribute,
        ?GeneratorConfiguration $generatorConfiguration = null,
        ?int $enablementFlag = null,
    ): static {
        if ($this->jsonPointerAttributes !== null && $attribute->getFqcn() === JsonPointer::class) {
            $this->jsonPointerAttributes[] = $attribute;

            return $this;
        }

        $this->getProperty()->addAttribute($attribute, $generatorConfiguration, $enablementFlag);

        return $this;
    }

    /**
     * Every reference site has its own pointer, while the proxies of a definition share the property of the
     * definition: the proxy keeps its pointers itself from now on, also the ones added later (e.g. the pointers of the
     * composition branches declaring the property as well). Keeping the pointers of the reference site only and
     * delegating every further pointer to the property of the definition was rejected: the property of the definition
     * is shared by every reference, and the reference site pointer hid the added pointers.
     */
    public function overrideJsonPointer(PhpAttribute $attribute): static
    {
        $this->jsonPointerAttributes = [$attribute];

        return $this;
    }

    /**
     * @inheritdoc
     *
     * Replaces the SchemaName attribute from the underlying shared property with one that
     * carries the proxy's own name. Two proxies sharing the same $ref definition would
     * otherwise both report the first property's name via the shared underlying attribute.
     *
     * A proxy with its own pointers (see overrideJsonPointer()) shows them instead of the JsonPointer attributes of the
     * property of the definition.
     */
    public function getAttributes(): array
    {
        $attributes = array_map(
            fn(PhpAttribute $attribute): PhpAttribute => $attribute->getFqcn() === SchemaName::class
                ? new PhpAttribute(SchemaName::class, [$this->name])
                : $attribute,
            $this->getProperty()->getAttributes(),
        );

        if ($this->jsonPointerAttributes !== null) {
            $attributes = [
                ...array_filter(
                    $attributes,
                    static fn(PhpAttribute $attribute): bool => $attribute->getFqcn() !== JsonPointer::class,
                ),
                ...$this->jsonPointerAttributes,
            ];
        }

        return $attributes;
    }
}
