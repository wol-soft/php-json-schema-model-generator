<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Filter;

use PHPModelGenerator\Filter\FilterInterface;
use PHPModelGenerator\Filter\NotEmpty;

/**
 * Removes empty elements from an array
 */
class NotEmptyFilter implements FilterInterface
{
    /**
     * @inheritDoc
     */
    public function getToken(): string
    {
        return 'notEmpty';
    }

    /**
     * @inheritDoc
     */
    public function getFilter(): array
    {
        return [NotEmpty::class, 'filter'];
    }
}
