<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Support;

use Closure;
use PHPModelGenerator\Exception\Arrays\InvalidItemException;
use PHPModelGenerator\Exception\Arrays\InvalidTupleException;
use PHPModelGenerator\Exception\ComposedValue\ConditionalException;
use PHPModelGenerator\Exception\ComposedValue\InvalidComposedValueException;
use PHPModelGenerator\Exception\Dependency\InvalidSchemaDependencyException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Exception\ValidationException;
use Throwable;

/**
 * The complete tree of the exceptions of a failed validation: an exception and the exceptions it holds (the errors of
 * the branches of a composition, of the items of an array, of a nested object, ...). The error registry of the
 * collected errors is transparent.
 */
trait ExceptionTree
{
    /**
     * One line per exception: the short class name of the exception and the location $locate gives it in brackets
     * (`-` for an exception which is no validation exception), the nested exceptions indented below their exception.
     *
     * @param Closure(ValidationException): string $locate
     *
     * @return string[]
     */
    private function renderExceptionTree(Throwable $exception, Closure $locate, int $depth = 0): array
    {
        if ($exception instanceof ErrorRegistryException) {
            return $this->renderExceptionTrees($exception->getErrors(), $locate, $depth);
        }

        $lines = [
            str_repeat('  ', $depth)
                . substr(strrchr($exception::class, '\\'), 1)
                . ' [' . ($exception instanceof ValidationException ? $locate($exception) : '-') . ']',
        ];

        return array_merge(
            $lines,
            $this->renderExceptionTrees($this->getNestedExceptions($exception), $locate, $depth + 1),
        );
    }

    /**
     * Every exception of the tree of $exception, $exception included, the error registries left out
     *
     * @return Throwable[]
     */
    private function getExceptionsOfTheTree(Throwable $exception): array
    {
        if ($exception instanceof ErrorRegistryException) {
            return array_merge(...array_map($this->getExceptionsOfTheTree(...), $exception->getErrors()));
        }

        return array_merge(
            [$exception],
            ...array_map($this->getExceptionsOfTheTree(...), $this->getNestedExceptions($exception)),
        );
    }

    /**
     * @param Throwable[] $exceptions
     * @param Closure(ValidationException): string $locate
     *
     * @return string[]
     */
    private function renderExceptionTrees(array $exceptions, Closure $locate, int $depth): array
    {
        return array_merge(...array_map(
            fn(Throwable $exception): array => $this->renderExceptionTree($exception, $locate, $depth),
            $exceptions,
        ));
    }

    /**
     * @return Throwable[]
     */
    private function getNestedExceptions(Throwable $exception): array
    {
        return match (true) {
            $exception instanceof InvalidTupleException => array_merge(...array_values($exception->getInvalidTuples())),
            $exception instanceof InvalidItemException => array_merge(...array_values($exception->getInvalidItems())),
            // the exceptions of additional, pattern and unevaluated properties and of the property names
            method_exists($exception, 'getNestedExceptions')
                => array_merge(...array_values($exception->getNestedExceptions())),
            $exception instanceof NestedObjectException => [$exception->getNestedException()],
            $exception instanceof InvalidSchemaDependencyException => [$exception->getDependencyException()],
            $exception instanceof InvalidComposedValueException => array_merge(...array_map(
                static fn(ErrorRegistryException $registry): array => $registry->getErrors(),
                $exception->getCompositionErrorCollection(),
            )),
            $exception instanceof ConditionalException => array_values(array_filter([
                $exception->getIfException(),
                $exception->getThenException(),
                $exception->getElseException(),
            ])),
            default => [],
        };
    }
}
