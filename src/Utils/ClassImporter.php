<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PhpToken;

/**
 * Imports the classes a generated file refers to by their fully qualified name (\PHPModelGenerator\Utils\JsonValue) and
 * shortens the references. A class whose short name is taken in the file keeps its fully qualified name, which is valid
 * regardless of the imports: a model may be named like a class of the library, or refer to such a model.
 *
 * The references are read from the rendered code, as only the complete file tells which names are taken. Registering
 * the class where its code is created (Schema::addUsedClass()) was rejected: the import of a taken name is a fatal
 * error or makes the file use the wrong class, and a validator doesn't know the files it is rendered into.
 */
class ClassImporter
{
    /** The tags of a doc comment which are followed by the names of classes */
    private const string CLASS_TAGS = '/@(?:var|param|return|throws|property\S*|method|mixin)\s([^\n]*)/';

    /** The tokens in front of a name which make the name the name of a class */
    private const array CLASS_AFTER = [T_NEW, T_INSTANCEOF, T_EXTENDS, T_IMPLEMENTS, T_ATTRIBUTE];

    /** The tokens in front of a name which make the name the name of a member or of a function */
    private const array NO_CLASS_AFTER = [
        T_FUNCTION,
        T_CONST,
        T_OBJECT_OPERATOR,
        T_NULLSAFE_OBJECT_OPERATOR,
        T_DOUBLE_COLON,
    ];

    private string $namespace = '';

    /** @var array<string, string> The name each imported class has in the file, indexed by the lower case class */
    private array $importedClasses = [];

    /** @var array<string, true> The lower case names which are taken by an import */
    private array $importedNames = [];

    /** @var array<string, true> The lower case names which refer to a class of the namespace, or may do so */
    private array $usedNames = [];

    /** @var string[] */
    private array $newImports = [];

    private bool $hasImports = false;

    /** The position in the code behind the last import, or behind the namespace if there is none */
    private int $importPosition = 0;

    private function __construct(private readonly string $code)
    {}

    public static function addImports(string $code): string
    {
        return (new self($code))->import();
    }

    private function import(): string
    {
        $tokens = [];

        foreach (PhpToken::tokenize($this->code) as $token) {
            if (!$token->isIgnorable()) {
                $tokens[] = $token;
            } elseif ($token->is(T_DOC_COMMENT)) {
                $this->readDocComment($token->text);
            }
        }

        $bodyIndex = $this->readHeader($tokens);
        $references = [];

        for ($index = $bodyIndex; $index < count($tokens); $index++) {
            if (
                $tokens[$index]->is([T_STRING, T_NAME_QUALIFIED])
                && !$tokens[$index - 1]->is(self::NO_CLASS_AFTER)
            ) {
                $this->usedNames[strtolower(strtok($tokens[$index]->text, '\\'))] = true;
            } elseif ($tokens[$index]->is(T_NAME_FULLY_QUALIFIED) && self::isClass($tokens, $index)) {
                $references[] = $tokens[$index];
            }
        }

        $body = '';
        $position = $this->importPosition;

        foreach ($references as $reference) {
            $body .= substr($this->code, $position, $reference->pos - $position) . $this->getName($reference->text);
            $position = $reference->pos + strlen($reference->text);
        }

        return substr($this->code, 0, $this->importPosition) . $this->renderNewImports()
            . $body . substr($this->code, $position);
    }

    /**
     * Read the namespace and the imports of the file
     *
     * @param PhpToken[] $tokens
     *
     * @return int The index of the first token behind them
     */
    private function readHeader(array $tokens): int
    {
        $index = 0;

        while (isset($tokens[$index]) && $tokens[$index]->is([T_DECLARE, T_NAMESPACE, T_USE])) {
            $statement = [];
            for ($start = $index; !$tokens[$index]->is(';'); $index++) {
                $statement[] = $tokens[$index];
            }

            $isClassImport = $tokens[$start]->is(T_USE) && !$tokens[$start + 1]->is([T_FUNCTION, T_CONST]);

            if ($isClassImport) {
                $this->readImports(array_slice($statement, 1));
            } elseif ($tokens[$start]->is(T_NAMESPACE)) {
                $this->namespace = $tokens[$start + 1]->text;
            }

            if ($isClassImport || !$tokens[$start]->is(T_USE)) {
                $this->hasImports = $isClassImport;
                $this->importPosition = $tokens[$index]->pos + 1;
            }

            $index++;
        }

        return $index;
    }

    /**
     * Read the classes of a statement, which may import several classes (`use A, B\{C, D as E}`)
     *
     * @param PhpToken[] $statement
     */
    private function readImports(array $statement): void
    {
        $prefix = $class = $alias = '';

        foreach ([...$statement, null] as $token) {
            if ($token?->is('{')) {
                [$prefix, $class] = [$class, ''];
            } elseif ($token === null || $token->is([',', '}'])) {
                if ($class !== '') {
                    $this->addImport(ltrim($prefix . $class, '\\'), $alias);
                }

                $prefix = $token?->is(',') ? $prefix : '';
                $class = $alias = '';
            } elseif ($token->is(T_AS)) {
                $alias = null;
            } elseif ($alias === null) {
                $alias = $token->text;
            } else {
                $class .= $token->text;
            }
        }
    }

    private function addImport(string $class, string $alias = ''): string
    {
        $name = $alias === '' ? self::getShortName($class) : $alias;

        $this->importedNames[strtolower($name)] = true;

        return $this->importedClasses[strtolower($class)] = $name;
    }

    /**
     * A class of the namespace may be named in a comment only
     */
    private function readDocComment(string $comment): void
    {
        preg_match_all(self::CLASS_TAGS, $comment, $tags);
        preg_match_all('/(?<![\\\\$\w])\w+/', implode(' ', $tags[1]), $names);

        $this->usedNames += array_fill_keys(array_map(strtolower(...), $names[0]), true);
    }

    /**
     * A fully qualified name may be the name of a function or a constant as well. A name which can't be told to be the
     * name of a class stays as it is.
     *
     * @param PhpToken[] $tokens
     */
    private static function isClass(array $tokens, int $index): bool
    {
        if ($tokens[$index - 1]->is(self::CLASS_AFTER) || $tokens[$index + 1]->is([T_DOUBLE_COLON, T_VARIABLE])) {
            return true;
        }

        $class = $tokens[$index]->text;

        return !$tokens[$index + 1]->is('(') && (class_exists($class) || interface_exists($class));
    }

    /**
     * The name by which the file refers to the class
     */
    private function getName(string $reference): string
    {
        $class = ltrim($reference, '\\');
        $importedName = $this->importedClasses[strtolower($class)] ?? null;

        if ($importedName !== null) {
            return $importedName;
        }

        $name = self::getShortName($class);

        if (isset($this->importedNames[strtolower($name)])) {
            return $reference;
        }

        // the name refers to the class without an import
        if (strcasecmp($class, ltrim("$this->namespace\\$name", '\\')) === 0) {
            return $name;
        }

        if (isset($this->usedNames[strtolower($name)])) {
            return $reference;
        }

        $this->newImports[] = $class;

        return $this->addImport($class);
    }

    private static function getShortName(string $class): string
    {
        return substr($class, (int) strrpos("\\$class", '\\'));
    }

    private function renderNewImports(): string
    {
        if ($this->newImports === []) {
            return '';
        }

        sort($this->newImports);

        return ($this->hasImports ? "\n" : "\n\n")
            . implode("\n", array_map(static fn(string $class): string => "use $class;", $this->newImports));
    }
}
