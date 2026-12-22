<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Model\Property;

use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyProxy;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\SchemaDefinition\ResolvedDefinitionsCollection;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\NumericCastDecorator;
use PHPUnit\Framework\TestCase;

class PropertyProxyTest extends TestCase
{
    /**
     * A proxy of a definition which isn't resolved yet (a recursive definition still being processed) delegates to
     * nothing, so it is the end of the chain itself. A proxy of a proxy ends at the property they share.
     */
    public function testProxiedPropertyIsTheEndOfTheProxyChain(): void
    {
        $definitions = new ResolvedDefinitionsCollection();
        $jsonSchema = new JsonSchema('test.json', []);

        $proxy = new PropertyProxy('property', $jsonSchema, $definitions, 'definition');
        $this->assertSame($proxy, $proxy->getProxiedProperty());

        $property = new Property('property', null, $jsonSchema);
        $definitions->offsetSet('definition', $property);
        $definitions->offsetSet(
            'reference',
            new PropertyProxy('reference', $jsonSchema, $definitions, 'definition'),
        );

        $this->assertSame($property, $proxy->getProxiedProperty());
        $this->assertSame(
            $property,
            (new PropertyProxy('property', $jsonSchema, $definitions, 'reference'))->getProxiedProperty(),
        );
    }

    /**
     * A decorator added through a proxy decorates the property of the definition, which every proxy of the definition
     * delegates to. The generator itself decorates only the properties it builds (the draft modifiers run before a
     * definition is referenced), so this is the contract for code which receives a proxy as a PropertyInterface.
     */
    public function testDecoratorAddedThroughTheProxyDecoratesTheProxiedProperty(): void
    {
        $definitions = new ResolvedDefinitionsCollection();
        $jsonSchema = new JsonSchema('test.json', []);
        $property = new Property('property', null, $jsonSchema);
        $definitions->offsetSet('definition', $property);

        $proxy = new PropertyProxy('reference', $jsonSchema, $definitions, 'definition');
        $decorator = new NumericCastDecorator();

        $this->assertSame($proxy, $proxy->addDecorator($decorator));
        $this->assertSame([$decorator], $property->getDecorators());
        $this->assertSame([$decorator], $proxy->getDecorators());
    }
}
