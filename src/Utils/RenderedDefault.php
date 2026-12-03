<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PHPModelGenerator\Exception\MessageFormatter;
use Throwable;

/**
 * A default value as the generated class assigns it: rendered as PHP code (see PropertyInterface::getDefaultValue()).
 */
class RenderedDefault
{
    /**
     * The value of the rendered default
     *
     * @throws Throwable when the rendered code isn't a value which can be evaluated on its own
     */
    public static function evaluate(string $renderedDefault): mixed
    {
        return eval("return $renderedDefault;");
    }

    /**
     * Formats the rendered default for a message like every other value (see MessageFormatter). Printing the PHP code
     * was rejected: it differs from the format of every other value in a message (a string in single quotes, the
     * float 5.0 for the default 5 of a number). A rendered default which can't be evaluated is printed as it is.
     */
    public static function format(string $renderedDefault): string
    {
        try {
            return MessageFormatter::format(self::evaluate($renderedDefault));
        } catch (Throwable) {
            return $renderedDefault;
        }
    }
}
