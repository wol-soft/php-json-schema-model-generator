<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PhpToken;
use ReflectionClass;

/**
 * Writes the imports of a generated file. The generated code refers to each class by its fully qualified name
 * (\App\Model\Person) and calls the global functions by their plain name. The importer reads both from the rendered
 * file, shortens the names of the classes and writes one sorted block of `use` statements.
 *
 * Classes: two classes may share a short name (two models of different namespaces, a model named like a class of the
 * library). A class of the own namespace takes precedence, followed by the classes the annotations name, as they are
 * what the user of a model sees. Any other class is imported with an alias built from its namespace
 * (`use App\Vehicle\Item as VehicleItem`). Only the complete file tells which names are taken. Therefore registering
 * the classes while a schema is processed was rejected: the property which refers to a class may be rendered into
 * several files. Rendering each name through a registry of the file was rejected as well: the code of a validator or a
 * filter may be a string which was built before, and may be provided by the user.
 *
 * The code of a post processor may contain names without the leading backslash: a qualified name, as Money::class
 * returns it, and the plain name of a class of PHP (DateTime). PHP would look for both in the namespace of the model.
 * They are read as the class they name, unless an import gives them another meaning. Any other plain name refers to the
 * class of this name the file refers to anyway (`JSONModelInterface`, a nested model of another namespace), or to a
 * class of the namespace of the model.
 *
 * Functions: PHP resolves an unqualified call inside of a namespace at runtime, first in the namespace and then in the
 * global one: it can neither evaluate the call when the file is compiled (base64_decode() of a literal) nor replace it
 * with the instruction the engine provides for functions like is_string(), array_key_exists() or count(). A list of the
 * functions the templates call was rejected: it had to be kept in sync with each template and imported functions a
 * class doesn't call. Writing the calls fully qualified (\is_string()) was rejected: the code of a custom validator
 * would still be resolved at runtime and the conditions of the generated code are harder to read.
 */
final class Importer
{
    /** The type behind a tag of a doc comment. The text behind the type isn't matched, it may hold any backslash. */
    private const string DOC_TYPE_PATTERN
        = '/@(?:var|param|return|throws|property(?:-read|-write)?|mixin)\s+((?:[^\s<]|<[^>]*>)+)/';

    /**
     * A complete name only: the text behind a tag may be the description of a schema and hold anything, eg. the path
     * C:\Users\
     */
    private const string NAME_PATTERN
        = '/(?<![\w\\\\$\x80-\xff])(?:\\\\?[a-zA-Z_\x80-\xff][\w\x80-\xff]*)++(?![\w\\\\\x80-\xff])/';

    /**
     * The names PHP permits neither for a class nor for an alias, although they are no keywords. The name Enum is
     * permitted, but read as the keyword in front of a word (`$value instanceof Enum and`)
     */
    private const array RESERVED_NAMES = [
        'bool',
        'enum',
        'false',
        'float',
        'int',
        'iterable',
        'mixed',
        'never',
        'null',
        'object',
        'parent',
        'self',
        'string',
        'true',
        'void',
    ];

    /** The tokens in front of a name which make the name the name of a member, a function or a constant */
    private const array MEMBER_AFTER = [
        T_FUNCTION,
        T_CONST,
        T_OBJECT_OPERATOR,
        T_NULLSAFE_OBJECT_OPERATOR,
        T_DOUBLE_COLON,
    ];

    /** The tokens in front of a single name which make it the name of a class. A name behind a comma isn't covered */
    private const array CLASS_AFTER = [T_NEW, T_INSTANCEOF, T_CONST];

    /** The tokens in front of a list of names which make them the names of classes */
    private const array CLASSES_AFTER = [T_EXTENDS, T_IMPLEMENTS, T_USE, T_INSTEADOF, T_ATTRIBUTE];

    private const array NAMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_ARRAY, T_STATIC];

    /** @var array<string, int>|null */
    private static ?array $internalFunctions = null;

    /** @var PhpToken[] The tokens without comments and whitespace */
    private array $tokens = [];

    private string $namespace = '';

    /** @var array{class: string[], function: string[], const: string[]} The statements of the file */
    private array $imports = ['class' => [], 'function' => [], 'const' => []];

    /** @var array<string, true> The lower case names of the imported functions */
    private array $importedFunctions = [];

    /** @var array<string, string> The class a name refers to, both in lower case */
    private array $classes = [];

    /** @var array<string, string> The name of each class in the file, indexed by the lower case class */
    private array $names = [];

    /** @var array<string, true> The lower case names which are imported or declared by the rendered code */
    private array $definedNames = [];

    /** @var array<int, string> The fully qualified names of the classes in the file, indexed by their position */
    private array $references = [];

    /** @var array<int, string> The names of classes which are referred to without a namespace, indexed by their position */
    private array $plainNames = [];

    /** @var array<int, string> The fully qualified names of functions and constants which lack the backslash */
    private array $completedNames = [];

    /** @var array<int, int> The length of each name to replace, indexed by its position */
    private array $lengths = [];

    /** @var array<string, true> The lower case names of the classes the annotations name */
    private array $annotatedClasses = [];

    /** The position in the code behind the namespace (or the opening tag), where the imports are placed */
    private int $headerEnd = 5;

    /** The position in the code behind the last import of the rendered code */
    private int $bodyStart = 5;

    private function __construct(private readonly string $code)
    {}

    public static function import(string $code): string
    {
        return (new self($code))->render();
    }

    private function render(): string
    {
        $docComments = [];

        foreach (PhpToken::tokenize($this->code) as $token) {
            if (!$token->isIgnorable()) {
                $this->tokens[] = $token;
            } elseif ($token->is(T_DOC_COMMENT)) {
                $docComments[] = $token;
            }
        }

        $bodyIndex = $this->readHeader();
        $this->readDeclaration($bodyIndex);
        $this->definedNames = array_fill_keys(array_keys($this->classes), true);

        foreach ($docComments as $docComment) {
            $this->readDocComment($docComment);
        }

        $this->readBody($bodyIndex);
        $this->resolvePlainNames();
        $this->nameClasses();

        $names = $this->completedNames + array_map(
            fn(string $class): string => $this->names[self::normalize($class)] ?? $class,
            $this->references,
        );
        ksort($names);

        $body = '';
        $position = $this->bodyStart;

        foreach ($names as $namePosition => $name) {
            $body .= substr($this->code, $position, $namePosition - $position) . $name;
            $position = $namePosition + $this->lengths[$namePosition];
        }

        return substr($this->code, 0, $this->headerEnd) . $this->renderImports()
            . $body . substr($this->code, $position);
    }

    /**
     * Read the namespace and the imports the rendered code contains already: the classes a post processor registered
     * with Schema::addUsedClass()
     *
     * @return int The index of the first token behind them
     */
    private function readHeader(): int
    {
        for ($index = 0; $this->tokens[$index]->is([T_DECLARE, T_NAMESPACE, T_USE]); $index++) {
            $keyword = $this->tokens[$index];
            $statement = [];

            while (!$this->tokens[++$index]->is(';')) {
                $statement[] = $this->tokens[$index];
            }

            $this->bodyStart = $this->tokens[$index]->pos + 1;

            if ($keyword->is(T_USE)) {
                $this->readImports($statement);

                continue;
            }

            $this->headerEnd = $this->bodyStart;

            if ($keyword->is(T_NAMESPACE)) {
                $this->namespace = $statement[0]->text;
            }
        }

        return $index;
    }

    /**
     * The name of the class the file declares refers to this class, also if PHP has a class of the same name
     */
    private function readDeclaration(int $bodyIndex): void
    {
        for ($index = $bodyIndex; $index < count($this->tokens) - 1; $index++) {
            if (
                $this->tokens[$index]->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])
                && $this->tokens[$index + 1]->is(T_STRING)
            ) {
                $this->takeName($this->tokens[$index + 1]->text);

                return;
            }
        }
    }

    /**
     * Read a statement, which may import several names (`use A, B\{C, D as E}`)
     *
     * @param PhpToken[] $statement The tokens between `use` and the semicolon
     */
    private function readImports(array $statement): void
    {
        $type = match (true) {
            $statement[0]->is(T_FUNCTION) => 'function',
            $statement[0]->is(T_CONST) => 'const',
            default => 'class',
        };

        $prefix = $name = $alias = '';
        $isAlias = false;

        foreach ([...array_slice($statement, $type === 'class' ? 0 : 1), null] as $token) {
            if ($token?->is('{')) {
                [$prefix, $name] = [$name, ''];
            } elseif ($token === null || $token->is([',', '}'])) {
                if ($name !== '') {
                    $this->addImport($type, ltrim($prefix . $name, '\\'), $alias);
                }

                $name = $alias = '';
                $isAlias = false;
            } elseif ($token->is(T_AS)) {
                $isAlias = true;
            } elseif ($isAlias) {
                $alias = $token->text;
            } else {
                $name .= $token->text;
            }
        }
    }

    private function addImport(string $type, string $imported, string $alias = ''): void
    {
        $name = $alias ?: ClassReference::getShortName($imported);

        if ($type === 'class') {
            $this->classes[strtolower($name)] ??= strtolower($imported);
            $this->names[strtolower($imported)] ??= $name;

            // the class is found without an import. An import of a class without a namespace has no effect in code
            // without a namespace and raises a warning. A class of the own namespace which is named like a class of PHP
            // is imported to tell which of them the name refers to
            if (
                strtolower($imported) === $this->qualify($name)
                && ($this->namespace === '' || !$this->isClassOfPhp($name))
            ) {
                return;
            }
        } elseif ($type === 'function') {
            $this->importedFunctions[strtolower($name)] = true;
        }

        $this->imports[$type][] = $imported . (strcasecmp($name, ClassReference::getShortName($imported)) === 0
            ? ''
            : " as $name");
    }

    private function readDocComment(PhpToken $comment): void
    {
        preg_match_all(self::DOC_TYPE_PATTERN, $comment->text, $types, PREG_OFFSET_CAPTURE);

        foreach ($types[1] as [$type, $typePosition]) {
            preg_match_all(self::NAME_PATTERN, $type, $names, PREG_OFFSET_CAPTURE);

            foreach ($names[0] as [$name, $namePosition]) {
                $class = $this->completeName($name);
                $this->annotatedClasses[self::normalize($class)] = true;

                str_starts_with($class, '\\')
                    ? $this->addReference($name, $class, $comment->pos + $typePosition + $namePosition)
                    : $this->plainNames[$comment->pos + $typePosition + $namePosition] = $name;
            }
        }
    }

    private function readBody(int $bodyIndex): void
    {
        // the functions of an extension the generating process doesn't load are unknown, their calls stay as they are
        self::$internalFunctions ??= array_flip(get_defined_functions()['internal']);

        $functions = [];

        for ($index = $bodyIndex; $index < count($this->tokens); $index++) {
            $token = $this->tokens[$index];

            if (
                !$token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                || $this->tokens[$index - 1]->is(self::MEMBER_AFTER)
                // the type of a constant stands between the keyword and the name
                && !($this->tokens[$index - 1]->is(T_CONST) && !$this->tokens[$index + 1]->is('='))
            ) {
                continue;
            }

            $name = $this->completeName($token->text);

            if (str_starts_with($name, '\\') && $this->isClass($index)) {
                $this->addReference($token->text, $name, $token->pos);
            } elseif ($token->is(T_NAME_QUALIFIED) && $name !== $token->text) {
                $this->completedNames[$token->pos] = $name;
                $this->lengths[$token->pos] = strlen($token->text);
            } elseif ($token->is(T_STRING) && $this->isClass($index)) {
                $this->plainNames[$token->pos] = $name;
            } elseif (
                $this->tokens[$index + 1]->is('(')
                && isset(self::$internalFunctions[$token->text])
                && !isset($this->importedFunctions[$token->text])
            ) {
                $functions[$token->text] = $token->text;
            }
        }

        // code without a namespace calls the global functions already
        if ($this->namespace !== '') {
            array_push($this->imports['function'], ...array_values($functions));
        }
    }

    /**
     * Add the leading backslash to a qualified name and to the plain name of a class of PHP. Any other plain name may
     * be a class of the own namespace, and stays as it is like the names the rendered code defines.
     */
    private function completeName(string $name): string
    {
        if (str_starts_with($name, '\\') || isset($this->definedNames[strtolower(strtok($name, '\\'))])) {
            return $name;
        }

        return str_contains($name, '\\') || $this->isClassOfPhp($name) ? "\\$name" : $name;
    }

    private function isClassOfPhp(string $name): bool
    {
        return (class_exists($name, false) || interface_exists($name, false))
            && (new ReflectionClass($name))->isInternal();
    }

    private function addReference(string $name, string $class, int $position): void
    {
        $this->references[$position] = $class;
        $this->lengths[$position] = strlen($name);
    }

    /**
     * A plain name (Person) keeps its meaning: no other class gets the name
     */
    private function takeName(string $name): void
    {
        if (!isset($this->classes[strtolower($name)])) {
            $this->classes[strtolower($name)] = $this->qualify($name);
            $this->names[$this->qualify($name)] ??= $name;
        }
    }

    /**
     * A plain name refers to the class of this name the file refers to by its fully qualified name, if there is exactly
     * one and none of the own namespace. It would refer to a class nobody declared otherwise, which PHP doesn't report
     * for an `instanceof`.
     */
    private function resolvePlainNames(): void
    {
        $candidates = [];

        foreach ($this->references as $class) {
            $candidates[strtolower(ClassReference::getShortName($class))][self::normalize($class)] = $class;
        }

        foreach ($this->plainNames as $position => $name) {
            $classes = $candidates[strtolower($name)] ?? [];

            if (
                count($classes) === 1
                && !isset($classes[$this->qualify($name)])
                && !isset($this->definedNames[strtolower($name)])
            ) {
                $this->addReference($name, reset($classes), $position);
            } else {
                $this->takeName($name);
            }
        }
    }

    /**
     * A name may be the name of a function or a constant as well. A plain name is expected to be a class unless its
     * position rules it out: a constant doesn't share the name of a class. A fully qualified name stays as it is if it
     * can't be told to be the name of a class. Looking up the class was rejected: it loads the class, and a model which
     * isn't written yet is unknown.
     */
    private function isClass(int $index): bool
    {
        if (
            $this->tokens[$index + 1]->is([T_DOUBLE_COLON, T_VARIABLE, T_ELLIPSIS])
            || $this->tokens[$index - 1]->is(self::CLASS_AFTER)
        ) {
            return true;
        }

        if ($this->tokens[$index]->is(T_STRING)) {
            // the alias of a method of a trait: `_method as private _alias`
            $isAlias = $this->tokens[$index - 1]->is(T_AS) || ($this->tokens[$index - 2] ?? null)?->is(T_AS);

            return !$isAlias
                && !$this->tokens[$index + 1]->is(['(', ':', T_AS])
                && !($this->tokens[$index - 1]->is(T_CASE) && $this->tokens[$index + 1]->is(['=', ';']));
        }

        // the first name of a list or a union
        for ($start = $index - 1; $this->tokens[$start]->is([...self::NAMES, ',', '|', '?']); $start--);

        if (
            $this->tokens[$start]->is(self::CLASSES_AFTER)
            || $this->tokens[$start]->is('(') && $this->tokens[$start - 1]->is(T_CATCH)
        ) {
            return true;
        }

        if ($this->tokens[$index + 1]->is('(')) {
            return false;
        }

        // the last name of a union
        for ($end = $index + 1; $this->tokens[$end]->is([...self::NAMES, '|']); $end++);

        return $this->tokens[$end]->is([T_VARIABLE, T_ELLIPSIS]) && $this->tokens[$end - 1]->is(self::NAMES)
            || $this->isReturnTypeSeparator($start);
    }

    /**
     * Whether the token is the colon between the parameters of a function and its return type, and not the one of a
     * ternary operator: `function name(int $parameter) use ($variable): \App\Person`
     */
    private function isReturnTypeSeparator(int $index): bool
    {
        if (!$this->tokens[$index]->is(':')) {
            return false;
        }

        for ($depth = 0, $index--; $this->tokens[$index]->is(')') || $depth > 0; $index--) {
            $depth += match ($this->tokens[$index]->text) {
                ')' => 1,
                '(' => -1,
                default => 0,
            };

            if ($depth === 0 && $this->tokens[$index - 1]->is(T_USE)) {
                $index--;
            }
        }

        return $this->tokens[$index]->is([T_FN, T_FUNCTION]) || $this->tokens[$index - 1]->is(T_FUNCTION);
    }

    private function nameClasses(): void
    {
        $classes = [];

        foreach ($this->references as $reference) {
            $classes[self::normalize($reference)] ??= ltrim($reference, '\\');
        }

        $classes = array_diff_key($classes, $this->names);
        ksort($classes);

        $getRank = fn(string $class): int => match (true) {
            strtolower($class) === $this->qualify(ClassReference::getShortName($class)) => 0,
            isset($this->annotatedClasses[strtolower($class)]) => 1,
            default => 2,
        };

        // the sorting is stable, classes with the same rank stay in alphabetical order
        uasort($classes, static fn(string $first, string $second): int => $getRank($first) <=> $getRank($second));

        foreach ($classes as $class) {
            $name = $this->findFreeName($class);

            if ($name !== null) {
                $this->addImport('class', $class, $name);
            }
        }
    }

    /**
     * The short name or, if it is taken or reserved, an alias which starts with the closest segments of the namespace.
     * A class without (further) segments keeps its fully qualified name.
     */
    private function findFreeName(string $class): ?string
    {
        $name = '';

        foreach (array_reverse(explode('\\', $class)) as $segment) {
            $name = ($name === '' ? $segment : ucfirst($segment)) . $name;

            if (!isset($this->classes[strtolower($name)]) && self::isPermittedName($name)) {
                return $name;
            }
        }

        return null;
    }

    private static function isPermittedName(string $name): bool
    {
        return PhpToken::tokenize("<?php $name")[1]->is(T_STRING)
            && !in_array(strtolower($name), self::RESERVED_NAMES, true);
    }

    private function renderImports(): string
    {
        $blocks = [];

        foreach (['class' => 'use ', 'function' => 'use function ', 'const' => 'use const '] as $type => $keyword) {
            $imports = array_unique($this->imports[$type]);
            sort($imports);

            if ($imports !== []) {
                $blocks[] = "\n\n$keyword" . implode(";\n$keyword", $imports) . ';';
            }
        }

        return implode('', $blocks);
    }

    /**
     * The class a plain name refers to if nothing is imported by this name
     */
    private function qualify(string $name): string
    {
        return self::normalize("$this->namespace\\$name");
    }

    private static function normalize(string $class): string
    {
        return strtolower(ltrim($class, '\\'));
    }
}
