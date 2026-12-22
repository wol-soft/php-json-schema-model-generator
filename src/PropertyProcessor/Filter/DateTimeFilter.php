<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Filter;

use PHPModelGenerator\Filter\DateTime;
use PHPModelGenerator\Filter\TransformingFilterInterface;

/**
 * Transforms a date string into a DateTime object
 */
class DateTimeFilter implements TransformingFilterInterface
{
    /**
     * @inheritDoc
     */
    public function getToken(): string
    {
        return 'dateTime';
    }

    /**
     * @inheritDoc
     */
    public function getFilter(): array
    {
        return [DateTime::class, 'filter'];
    }

    /**
     * @inheritDoc
     */
    public function getSerializer(): array
    {
        return [DateTime::class, 'serialize'];
    }
}
