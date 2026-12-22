<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Utils;

use PHPModelGenerator\Utils\CompositionBranchPosition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CompositionBranchPositionTest extends TestCase
{
    #[DataProvider('pointerDataProvider')]
    public function testPosition(
        string $pointer,
        bool $expectedCompositionBranch,
        bool $expectedDirectNonAllOfBranch,
        ?string $expectedEnclosingNonAllOfBranch,
    ): void {
        $this->assertSame($expectedCompositionBranch, CompositionBranchPosition::isCompositionBranch($pointer));
        $this->assertSame(
            $expectedDirectNonAllOfBranch,
            CompositionBranchPosition::isDirectNonAllOfBranch($pointer),
        );
        $this->assertSame(
            $expectedEnclosingNonAllOfBranch,
            CompositionBranchPosition::getEnclosingNonAllOfBranch($pointer),
        );
    }

    /**
     * A schema below a branch of an anyOf, oneOf, not, if, then or else - directly, through allOf branches, or through
     * the properties and items of an object or array schema in the branch - only makes that branch dead, so the
     * innermost such branch encloses it. Stopping at a property was rejected: a property of an object inside a oneOf
     * variant which can never be valid failed the generation with "can never be valid", although the other variants
     * still accept the property. A definition starts over: it is checked on its own, wherever it is referenced.
     */
    public static function pointerDataProvider(): array
    {
        return [
            'schema root' => ['', false, false, null],
            'property' => ['/properties/property', false, false, null],
            'allOf branch' => ['/properties/property/allOf/0', true, false, null],
            'anyOf branch' => ['/properties/property/anyOf/1', true, true, '/properties/property/anyOf/1'],
            'not' => ['/properties/property/not', true, true, '/properties/property/not'],
            'then' => ['/properties/property/then', true, true, '/properties/property/then'],
            'allOf inside an anyOf branch' => [
                '/properties/property/anyOf/0/allOf/1',
                true,
                true,
                '/properties/property/anyOf/0',
            ],
            'anyOf inside an allOf branch' => [
                '/properties/property/allOf/0/anyOf/1',
                true,
                true,
                '/properties/property/allOf/0/anyOf/1',
            ],
            'property of an object in a root oneOf branch' => ['/oneOf/0/properties/kind', false, false, '/oneOf/0'],
            'items of an array in an anyOf branch' => [
                '/properties/property/anyOf/0/items',
                false,
                false,
                '/properties/property/anyOf/0',
            ],
            'tuple item of an array in an anyOf branch' => [
                '/properties/property/anyOf/0/items/1',
                false,
                false,
                '/properties/property/anyOf/0',
            ],
            'innermost branch' => [
                '/anyOf/0/properties/inner/oneOf/2/properties/kind',
                false,
                false,
                '/anyOf/0/properties/inner/oneOf/2',
            ],
            'property named like a composition keyword' => ['/properties/anyOf/allOf/0', true, false, null],
            'property named like a keyed keyword' => [
                '/properties/properties/anyOf/0',
                true,
                true,
                '/properties/properties/anyOf/0',
            ],
            'property with an empty name' => ['/properties//anyOf/0', true, true, '/properties//anyOf/0'],
            'definition' => ['/$defs/definition', false, false, null],
            'definition below a branch' => ['/anyOf/0/$defs/definition', false, false, null],
            'branch of a definition' => [
                '/definitions/definition/oneOf/0',
                true,
                true,
                '/definitions/definition/oneOf/0',
            ],
        ];
    }
}
