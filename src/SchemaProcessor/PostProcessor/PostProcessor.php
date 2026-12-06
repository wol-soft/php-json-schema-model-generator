<?php

declare(strict_types=1);

namespace PHPModelGenerator\SchemaProcessor\PostProcessor;

use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Schema;

abstract class PostProcessor
{
    /**
     * Called for every generated class after all schemas were processed and before the first class is rendered.
     * The given schema (or, via its properties, any other schema) may be modified.
     */
    abstract public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void;

    /**
     * Overwrite this function to execute code once per generation run, before any schema is processed by the post
     * processor
     */
    public function preProcess(): void
    {
    }

    /**
     * Overwrite this function to execute code once per generation run, after all classes were rendered
     */
    public function postProcess(): void
    {
    }
}
