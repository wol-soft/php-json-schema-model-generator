<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

/**
 * The regular expression of a JSON Schema pattern (`pattern`, the keys of `patternProperties`) for the preg functions.
 */
final class PcrePattern
{
    /**
     * Wraps the pattern with the delimiter `/` and escapes the slashes of the pattern, which would end the expression.
     *
     * A slash the author escaped already (`\/`, valid in a JSON Schema pattern) is kept. Escaping every slash with
     * addcslashes() was rejected: `\/` became `\\/`, an escaped backslash followed by the end of the expression, and
     * a valid schema was rejected as invalid pattern. The escaped characters are skipped pair by pair, so the slash
     * behind an escaped backslash (`\\/`) is escaped.
     */
    public static function fromSchemaPattern(string $pattern): string
    {
        return '/' . preg_replace('~\\\\.(*SKIP)(*FAIL)|/~s', '\\/', $pattern) . '/';
    }
}
