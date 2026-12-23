<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PhpToken;

/**
 * Adds a `use function` statement for every global function a generated file calls. PHP resolves an unqualified call
 * inside of a namespace at runtime, first in the namespace and then in the global one: it can neither evaluate the call
 * when the file is compiled (base64_decode() of a literal) nor replace it with the instruction the engine provides for
 * functions like is_string(), array_key_exists() or count().
 *
 * The calls are read from the rendered code, as hooks, post processors and custom validators contribute code as well.
 * A list of the functions the templates call was rejected: it had to be kept in sync with each template and imported
 * functions a class doesn't call. Writing the calls fully qualified (\is_string()) was rejected: the code of a custom
 * validator would still be resolved at runtime and the conditions of the generated code are harder to read.
 */
class FunctionImporter
{
    /** The tokens in front of a name which make the name something else than the name of a called function */
    private const array NO_FUNCTION_CALL_AFTER = [
        T_FUNCTION,
        T_NEW,
        T_OBJECT_OPERATOR,
        T_NULLSAFE_OBJECT_OPERATOR,
        T_DOUBLE_COLON,
    ];

    /** @var array<string, int>|null */
    private static ?array $internalFunctions = null;

    public static function addImports(string $code): string
    {
        // the functions of an extension the generating process doesn't load are unknown, their calls stay as they are
        self::$internalFunctions ??= array_flip(get_defined_functions()['internal']);

        $tokens = array_values(array_filter(
            PhpToken::tokenize($code),
            static fn(PhpToken $token): bool => !$token->isIgnorable(),
        ));

        $functions = [];
        $importedFunctions = [];
        $isNamespaced = false;
        $isHeader = true;
        $importPosition = 0;

        foreach ($tokens as $index => $token) {
            if ($token->is([T_CLASS, T_ENUM, T_INTERFACE, T_TRAIT, T_ATTRIBUTE])) {
                $isHeader = false;
            }

            if ($isHeader && $token->is([T_NAMESPACE, T_USE])) {
                $isNamespaced = $isNamespaced || $token->is(T_NAMESPACE);
                $importPosition = strpos($code, ';', $token->pos) + 1;

                if ($tokens[$index + 1]->is(T_FUNCTION)) {
                    $importedFunctions += self::getImportedNames($tokens, $index + 2);
                }
            }

            if (
                $token->is(T_STRING)
                && isset(self::$internalFunctions[$token->text])
                && ($tokens[$index + 1] ?? null)?->is('(')
                && !$tokens[$index - 1]->is(self::NO_FUNCTION_CALL_AFTER)
            ) {
                $functions[$token->text] = true;
            }
        }

        $functions = array_diff_key($functions, $importedFunctions);

        // code without a namespace calls the global functions already
        if (!$isNamespaced || $functions === []) {
            return $code;
        }

        ksort($functions);

        $imports = implode(
            "\n",
            array_map(static fn(string $function): string => "use function $function;", array_keys($functions)),
        );

        return substr($code, 0, $importPosition) . "\n\n" . $imports . substr($code, $importPosition);
    }

    /**
     * The names under which a statement, added by a post processor, imports functions. A second import of a name is a
     * fatal error, no matter whether the statement imports the global function or another one: it may import a function
     * of a namespace or an alias, and several functions at once.
     *
     * @param PhpToken[] $tokens
     * @param int $index The first token behind `use function`
     *
     * @return array<string, true> The names in lower case, as the names of functions are case-insensitive
     */
    private static function getImportedNames(array $tokens, int $index): array
    {
        $names = [];

        for (; !$tokens[$index]->is(';'); $index++) {
            // the last segment of a name or, if one follows, its alias
            if ($tokens[$index + 1]->is([',', '}', ';'])) {
                $segments = explode('\\', strtolower($tokens[$index]->text));
                $names[end($segments)] = true;
            }
        }

        return $names;
    }
}
