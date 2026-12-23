<?php

declare(strict_types=1);

namespace PHPModelGenerator\SchemaProcessor\PostProcessor\Internal;

use PHPModelGenerator\Attributes\SchemaName;
use PHPModelGenerator\Model\Attributes\PhpAttribute;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\MethodInterface;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\SchemaProcessor\Hook\SchemaHookResolver;
use PHPModelGenerator\SchemaProcessor\PostProcessor\RenderedMethod;
use PHPModelGenerator\Traits\CompositionEvaluationTrait;
use PHPModelGenerator\Traits\SerializableTrait;
use PHPModelGenerator\Utils\RenderHelper;

/**
 * Serializes the properties of a model without interpreting them at runtime: the generic serialization of the
 * SerializableTrait looks up the name, the exclusion and the serializer of each property for each call.
 *
 * The properties are resolved when the method is rendered, after all post processors changed the schema.
 */
class DirectSerializerMethod implements MethodInterface
{
    /** The name under which the class uses the serialization of the trait */
    public const string GENERIC_METHOD = '_getValuesGeneric';

    public function __construct(
        private readonly Schema $schema,
        private readonly GeneratorConfiguration $generatorConfiguration,
    ) {}

    /**
     * Whether everything the generic serialization finds at runtime is known when the class is generated. A trait which
     * isn't one of the runtime library may bring properties and serializers along. A property may be named like one of
     * the bags of the trait (e.g. additionalProperties), the generic serialization decides which serializer it uses.
     */
    public static function isApplicableTo(Schema $schema): bool
    {
        $properties = self::getSerializedProperties($schema);

        if (
            $properties === []
            || array_diff($schema->getTraits(), [SerializableTrait::class, CompositionEvaluationTrait::class]) !== []
        ) {
            return false;
        }

        foreach ($properties as $property) {
            if (method_exists(SerializableTrait::class, self::getSerializerName($property))) {
                return false;
            }
        }

        return true;
    }

    public function getCode(): string
    {
        // a post processor may have changed the schema since the method was added, while it processed another schema
        $isDirect = self::isApplicableTo($this->schema);

        $attributes = array_map(
            static fn(PropertyInterface $property): string => $property->getAttribute(true),
            $this->schema->getProperties(),
        );

        return RenderedMethod::renderPart(
            $this->schema,
            $this->generatorConfiguration,
            'Serialization/DirectSerializer.phptpl',
            [
                'isDirect' => $isDirect,
                'genericMethod' => self::GENERIC_METHOD,
                'serializedProperties' => array_map(
                    fn(PropertyInterface $property): array => [
                        'name' => RenderHelper::exportScalar($property->getName()),
                        'value' => $this->getValueCode($property),
                        'skippable' => !$this->generatorConfiguration->isImplicitNullAllowed()
                            && !$property->isRequired()
                            && $property->getDefaultValue() === null,
                    ],
                    self::getSerializedProperties($this->schema),
                ),
                'hasAdditionalProperties' => in_array('_additionalProperties', $attributes, true),
                'hasPatternProperties' => in_array('_patternProperties', $attributes, true),
                'hasUnevaluatedProperties' => in_array('_unevaluatedProperties', $attributes, true),
                'hasHook' => (new SchemaHookResolver($this->schema))->resolveSerializationHook() !== '',
            ],
        );
    }

    /**
     * A scalar is used as it is. Whether the property holds one is decided by its value: deciding it by the type of the
     * property was rejected, a composition may assign the object of a branch to a property which is declared as a
     * scalar.
     */
    private function getValueCode(PropertyInterface $property): string
    {
        $serializers = array_change_key_case($this->schema->getMethods());
        $serializer = self::getSerializerName($property);

        if (isset($serializers[strtolower($serializer)])) {
            return "\$this->_getSerializedValue(\$this->$serializer(), \$depth, \$except, \$emptyObjectsAsStdClass)";
        }

        $value = '$this->' . $property->getAttribute(true);

        return "is_array($value) || is_object($value)\n"
            . "    ? \$this->_getSerializedValue($value, \$depth, \$except, \$emptyObjectsAsStdClass)\n"
            . "    : $value";
    }

    private static function getSerializerName(PropertyInterface $property): string
    {
        return '_serialize' . ucfirst($property->getAttribute(true));
    }

    /**
     * @return PropertyInterface[]
     */
    private static function getSerializedProperties(Schema $schema): array
    {
        return array_values(array_filter(
            $schema->getProperties(),
            static fn(PropertyInterface $property): bool => array_filter(
                $property->getAttributes(),
                static fn(PhpAttribute $attribute): bool => $attribute->getFqcn() === SchemaName::class,
            ) !== [],
        ));
    }
}
