<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Filter;

use PHPModelGenerator\Filter\FilterInterface;
use PHPModelGenerator\Filter\Trim;

/**
 * Trims a string
 */
class TrimFilter implements FilterInterface
{
    /**
     * @inheritDoc
     */
    public function getToken(): string
    {
        return 'trim';
    }

    /**
     * @inheritDoc
     */
    public function getFilter(): array
    {
        return [Trim::class, 'filter'];
    }
}
