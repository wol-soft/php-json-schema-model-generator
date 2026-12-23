<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Schema;

/**
 * The names by which the generated code refers to classes: always the fully qualified name with a leading backslash,
 * which is valid in every file. The Importer imports the classes and shortens the names when a file is written.
 */
final class ClassReference
{
    /**
     * A name without a namespace isn't changed: it may be the name of a built-in type, or a class which a post
     * processor imports with Schema::addUsedClass(). Use '\\' . Name::class for a class without a namespace.
     */
    public static function fromName(string $name): string
    {
        return str_contains($name, '\\') ? '\\' . ltrim($name, '\\') : $name;
    }

    public static function fromSchema(Schema $schema, GeneratorConfiguration $generatorConfiguration): string
    {
        return '\\' . implode('\\', array_filter([
            trim($generatorConfiguration->getNamespacePrefix(), '\\'),
            $schema->getClassPath(),
            $schema->getClassName(),
        ]));
    }

    /**
     * The name of the class for a message
     */
    public static function getShortName(string $class): string
    {
        return substr($class, (int) strrpos("\\$class", '\\'));
    }
}
