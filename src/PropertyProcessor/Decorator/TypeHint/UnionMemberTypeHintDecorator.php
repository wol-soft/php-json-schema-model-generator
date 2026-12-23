<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Decorator\TypeHint;

use PHPModelGenerator\Model\Property\PropertyInterface;

/**
 * Annotates the members of a union type by the properties which declare them, e.g. the array of the type list
 * ["array", "string"] by its items ("int[]|string"). The members are read from the current type of the property when
 * the hint is rendered: members which are added or replaced after the decorator was attached (a filter's output type,
 * a number narrowed to int, the type of another composition branch) are kept as they are.
 *
 * Rendering the hints of the declaring properties once when the decorator is attached was rejected: the later
 * changes of the type were dropped from the annotation ("string|int|null" above "getCreated(): ?DateTime").
 */
class UnionMemberTypeHintDecorator implements TypeHintDecoratorInterface
{
    /**
     * @param PropertyInterface $property The property whose type the members belong to
     * @param array<string, PropertyInterface> $memberProperties Name of a member => the property declaring it
     */
    public function __construct(private PropertyInterface $property, private array $memberProperties)
    {}

    /**
     * @inheritdoc
     */
    public function decorate(string $input, bool $outputType = false): string
    {
        $members = explode('|', $input);

        // A nullable type carries null as a flag, not as a member. The hint of the items of an array has no other
        // place to announce the null a declared null member allows ("string[]|null[]").
        if (isset($this->memberProperties['null']) && $this->property->getType($outputType)?->isNullable()) {
            $members[] = 'null';
        }

        return implode(
            '|',
            array_unique(
                array_map(
                    fn(string $member): string => isset($this->memberProperties[$member])
                        ? $this->memberProperties[$member]->getTypeHint($outputType)
                        : $member,
                    $members,
                ),
            ),
        );
    }
}
