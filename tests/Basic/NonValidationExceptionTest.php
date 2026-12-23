<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\Hook\ConstructorBeforeValidationHookInterface;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PopulatePostProcessor;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\AlwaysInvalidContentValidator;
use PHPModelGenerator\Tests\Fixtures\ThrowingFormatValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Throwable;

/**
 * Only a validation result (the error registry with error collection, a ValidationException otherwise) is evaluated by
 * a generated model. With error collection also a single ValidationException thrown by a schema hook of a nested object
 * is evaluated. Any other exception raised while a value is validated - by a format validator breaking its contract to
 * return a bool or by a schema hook - leaves the model as the original exception, wherever the value is nested and in
 * both error modes. Converting such an exception into a validation error was rejected: inside a not, an if condition, a
 * contains or an anyOf/oneOf a crashing validator would turn into a validation verdict (a not would even accept the
 * value).
 *
 * Filters and content validators are the exception to the rule: their contract makes a throw mean "invalid", so they
 * convert the exception into a validation error where they are called.
 */
class NonValidationExceptionTest extends AbstractPHPModelGeneratorTestCase
{
    #[DataProvider('validationMethodDataProvider')]
    public function testExceptionsWhichAreNoValidationResultLeaveTheModelUnchanged(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'Positions.json',
            $configuration
                ->addFormat('throwing', new ThrowingFormatValidator())
                ->addContentValidator('application/json', null, new AlwaysInvalidContentValidator()),
        );

        $object = ['value' => 'a'];
        $inputs = [
            'property' => ['value' => 'a'],
            'array item' => ['arrayItem' => ['a']],
            'tuple item' => ['tupleItem' => ['a']],
            'additional tuple item' => ['additionalTupleItem' => [1, 'a']],
            'unevaluated item' => ['unevaluatedItem' => [1, 'a']],
            'contains' => ['containsItem' => ['a']],
            'oneOf branch' => ['oneOfBranch' => 'a'],
            'anyOf branch' => ['anyOfBranch' => 'a'],
            'allOf branch' => ['allOfBranch' => 'a'],
            'not branch' => ['notBranch' => 'a'],
            'if condition' => ['ifCondition' => 'a'],
            'then branch' => ['thenBranch' => 'a'],
            'else branch' => ['elseBranch' => 'a'],
            'additional property' => ['additionalProperty' => ['key' => 'a']],
            'pattern property' => ['patternProperty' => ['key' => 'a']],
            'unevaluated property' => ['unevaluatedProperty' => ['key' => 'a']],
            'schema dependency' => ['dependency' => ['trigger' => 'x', 'value' => 'a']],
            'object-level allOf' => ['objectLevelAllOf' => ['value' => 'a']],
            'object-level oneOf' => ['objectLevelOneOf' => ['value' => 'a']],
            'object property' => ['object' => $object],
            'object array item' => ['objectArrayItem' => [$object]],
            'object tuple item' => ['objectTupleItem' => [$object]],
            'object additional tuple item' => ['objectAdditionalTupleItem' => [1, $object]],
            'object unevaluated item' => ['objectUnevaluatedItem' => [1, $object]],
            'object contains' => ['objectContainsItem' => [$object]],
            'object oneOf branch' => ['objectOneOfBranch' => $object],
            'object anyOf branch' => ['objectAnyOfBranch' => $object],
            'object allOf branch' => ['objectAllOfBranch' => $object],
            'object not branch' => ['objectNotBranch' => $object],
            'object if condition' => ['objectIfCondition' => $object],
            'object then branch' => ['objectThenBranch' => $object],
            'object else branch' => ['objectElseBranch' => $object],
            'object additional property' => ['objectAdditionalProperty' => ['key' => $object]],
            'object pattern property' => ['objectPatternProperty' => ['key' => $object]],
            'object unevaluated property' => ['objectUnevaluatedProperty' => ['key' => $object]],
            'object schema dependency' => ['objectDependency' => ['trigger' => 'x', 'value' => $object]],
        ];

        $expected = array_fill_keys(
            array_keys($inputs),
            'RuntimeException thrown in ThrowingFormatValidator.php: Format validator failed for: a',
        );
        $expected['property name'] = 'RuntimeException thrown in ThrowingFormatValidator.php: '
            . 'Format validator failed for: key';
        $inputs['property name'] = ['propertyName' => ['key' => 1]];

        // An error collected before doesn't replace the exception. Without error collection the first error ends the
        // validation before the throwing format validator is called.
        $inputs['after a validation error'] = ['count' => 'x', 'arrayItem' => ['a']];
        $expected['after a validation error'] = $configuration->collectErrors()
            ? 'RuntimeException thrown in ThrowingFormatValidator.php: Format validator failed for: a'
            : "InvalidTypeException: Invalid type for 'count': requires 'int', got 'string'";

        $this->assertSame($expected, $this->describeExceptions($className, $inputs));

        // Filters and content validators convert the exception into a validation error, also inside a collection
        // or a composition
        $this->assertSame(
            [
                'filter in an array item' => <<<'MSG'
                    InvalidItemException: Invalid items in array 'filteredArrayItem':
                      - invalid item #0
                        * Invalid value for property 'filteredArrayItem' denied by filter 'dateTime': Invalid Date Time value "no date"
                    MSG,
                'filter in a oneOf branch' => <<<'MSG'
                    OneOfException: Invalid value for 'filteredOneOfBranch' declined by composition constraint
                      Requires to match one composition element but matched 0 elements
                      - Composition element #1: Failed
                        * Invalid value for property 'date' denied by filter 'dateTime': Invalid Date Time value "no date"
                      - Composition element #2: Failed
                        * Invalid type for 'filteredOneOfBranch': requires 'int', got 'object'
                    MSG,
                'content validator in an array item' => <<<'MSG'
                    InvalidItemException: Invalid items in array 'contentArrayItem':
                      - invalid item #0
                        * Value for 'contentArrayItem' does not match the expected content (mediaType 'application/json')
                    MSG,
            ],
            $this->describeExceptions(
                $className,
                [
                    'filter in an array item' => ['filteredArrayItem' => ['no date']],
                    'filter in a oneOf branch' => ['filteredOneOfBranch' => ['date' => 'no date']],
                    'content validator in an array item' => ['contentArrayItem' => ['{}']],
                ],
            ),
        );
    }

    /**
     * A setter or populate() which is aborted by such an exception keeps the state of the model, and the validation
     * state of the object-level composition isn't affected: the following updates answer its first branch from the
     * stored state.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testExceptionsWhichAreNoValidationResultLeaveAnUpdatedModelUnchanged(
        GeneratorConfiguration $configuration,
    ): void {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile(
            'MutableModel.json',
            $configuration->setImmutable(false)->addFormat('throwing', new ThrowingFormatValidator()),
        );

        $object = new $className(['count' => 1, 'arrayItem' => [], 'oneOfBranch' => 1, 'objectArrayItem' => []]);

        $updates = [
            'setter of an array item' => static fn() => $object->setArrayItem(['a']),
            'setter of a oneOf branch' => static fn() => $object->setOneOfBranch('a'),
            'setter of an object array item' => static fn() => $object->setObjectArrayItem([['value' => 'a']]),
            'setter of a property of an object-level anyOf' => static fn() => $object->setValue('a'),
            'populate an array item' => static fn() => $object->populate(['arrayItem' => ['a']]),
            'populate a property of an object-level anyOf' => static fn() => $object->populate(['value' => 'a']),
        ];

        $this->assertSame(
            array_fill_keys(
                array_keys($updates),
                'RuntimeException thrown in ThrowingFormatValidator.php: Format validator failed for: a',
            ),
            array_map(
                fn(callable $update): string => $this->describeException($this->catchException($update)),
                $updates,
            ),
        );

        $this->assertSame(
            [1, [], 1, [], null],
            [
                $object->getCount(),
                $object->getArrayItem(),
                $object->getOneOfBranch(),
                $object->getObjectArrayItem(),
                $object->getValue(),
            ],
        );

        $object->setCount(2);
        $object->setOneOfBranch(3);
        $object->populate(['count' => 4, 'arrayItem' => []]);

        $this->assertSame([4, 3], [$object->getCount(), $object->getOneOfBranch()]);
    }

    #[DataProvider('validationMethodDataProvider')]
    public function testExceptionsOfSchemaHooksInsideNestedObjectsAreOnlyEvaluatedIfTheyAreValidationErrors(
        GeneratorConfiguration $configuration,
    ): void {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new class () extends PostProcessor {
                public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
                {
                    $schema->addSchemaHook(new class () implements ConstructorBeforeValidationHookInterface {
                        public function getCode(): string
                        {
                            return <<<'CODE'
                                if (($rawModelDataInput['name'] ?? null) === 'rejected') {
                                    throw new \DomainException('Rejected by the hook');
                                }

                                if (($rawModelDataInput['name'] ?? null) === 'invalid') {
                                    throw new \PHPModelGenerator\Exception\Object\RequiredValueException(
                                        null,
                                        'nickname',
                                        '#/properties/nickname',
                                    );
                                }

                                if (($rawModelDataInput['name'] ?? null) === 'registry') {
                                    throw (new \PHPModelGenerator\Exception\ErrorRegistryException())->addError(
                                        new \PHPModelGenerator\Exception\Object\RequiredValueException(
                                            null,
                                            'nickname',
                                            '#/properties/nickname',
                                        ),
                                    );
                                }
                                CODE;
                        }
                    });
                }
            });
        };

        $className = $this->generateClassFromFile('SchemaHook.json', $configuration);

        $rejected = ['name' => 'rejected'];

        $this->assertSame(
            [
                'object property' => 'DomainException thrown in a generated model: Rejected by the hook',
                'array item' => 'DomainException thrown in a generated model: Rejected by the hook',
                'oneOf branch' => 'DomainException thrown in a generated model: Rejected by the hook',
            ],
            $this->describeExceptions(
                $className,
                [
                    'object property' => ['person' => $rejected],
                    'array item' => ['people' => [$rejected]],
                    'oneOf branch' => ['choice' => $rejected],
                ],
            ),
        );

        // A validation error thrown by the hook is a validation result: it is evaluated like the errors of the nested
        // object, also if the nested object collects its errors into a registry
        $invalid = ['name' => 'invalid'];
        $evaluatedErrors = [
            'object property' => <<<'MSG'
                NestedObjectException: Invalid nested object for property 'person':
                  - Missing required value for 'nickname'
                MSG,
            'array item' => <<<'MSG'
                InvalidItemException: Invalid items in array 'people':
                  - invalid item #0
                    * Missing required value for 'nickname'
                MSG,
            'oneOf branch' => <<<'MSG'
                OneOfException: Invalid value for 'choice' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Missing required value for 'nickname'
                  - Composition element #2: Failed
                    * Invalid type for 'choice': requires 'int', got 'object'
                MSG,
        ];

        $this->assertSame(
            $evaluatedErrors,
            $this->describeExceptions(
                $className,
                [
                    'object property' => ['person' => $invalid],
                    'array item' => ['people' => [$invalid]],
                    'oneOf branch' => ['choice' => $invalid],
                ],
            ),
        );

        // An error registry is only a validation result with error collection. In direct mode no validation produces
        // one: it leaves the model like any other exception (describeException() shows the error it contains).
        $registry = ['name' => 'registry'];

        $this->assertSame(
            $configuration->collectErrors()
                ? $evaluatedErrors
                : array_fill_keys(
                    array_keys($evaluatedErrors),
                    "RequiredValueException: Missing required value for 'nickname'",
                ),
            $this->describeExceptions(
                $className,
                [
                    'object property' => ['person' => $registry],
                    'array item' => ['people' => [$registry]],
                    'oneOf branch' => ['choice' => $registry],
                ],
            ),
        );
    }

    /**
     * An object which matches several branches of an anyOf is held by a class which merges the branches. It is
     * instantiated after the branches were evaluated: a validation error raised by its hook must not end up in the
     * error registry of the last branch, which nobody reads any longer. The value would be accepted and the getter
     * would return the exception.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testValidationErrorOfASchemaHookOfAMergedCompositionClassIsReported(
        GeneratorConfiguration $configuration,
    ): void {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new class () extends PostProcessor {
                public function process(Schema $schema, GeneratorConfiguration $generatorConfiguration): void
                {
                    $propertyNames = array_map(
                        static fn(PropertyInterface $property): string => $property->getName(),
                        $schema->getProperties(),
                    );

                    // Only the merged class holds the properties of both branches: the branches themselves succeed
                    if (array_diff(['left', 'right'], $propertyNames) !== []) {
                        return;
                    }

                    $schema->addSchemaHook(new class () implements ConstructorBeforeValidationHookInterface {
                        public function getCode(): string
                        {
                            return <<<'CODE'
                                if (($rawModelDataInput['left'] ?? null) === 'invalid') {
                                    throw new \PHPModelGenerator\Exception\Object\RequiredValueException(
                                        null,
                                        'nickname',
                                        '#/properties/nickname',
                                    );
                                }
                                CODE;
                        }
                    });
                }
            });
        };

        $className = $this->generateClassFromFile('MergedComposition.json', $configuration);

        $valid = ['left' => 'a', 'right' => 'b'];
        $object = new $className(['choice' => $valid, 'choices' => [$valid], 'nestedChoice' => $valid]);

        $this->assertSame('a', $object->getChoice()->getLeft());
        $this->assertSame('b', $object->getChoice()->getRight());

        $invalid = ['left' => 'invalid', 'right' => 'b'];

        $this->assertSame(
            [
                'property' => "RequiredValueException: Missing required value for 'nickname'",
                'array item' => <<<'MSG'
                    InvalidItemException: Invalid items in array 'choices':
                      - invalid item #0
                        * Missing required value for 'nickname'
                    MSG,
                'oneOf branch' => <<<'MSG'
                    OneOfException: Invalid value for 'nestedChoice' declined by composition constraint
                      Requires to match one composition element but matched 0 elements
                      - Composition element #1: Failed
                        * Missing required value for 'nickname'
                      - Composition element #2: Failed
                        * Invalid type for 'nestedChoice': requires 'int', got 'object'
                    MSG,
                // The next composition validates the provided value, not the exception of the merged class
                'next to a oneOf' => "RequiredValueException: Missing required value for 'nickname'",
                'next to a not' => "RequiredValueException: Missing required value for 'nickname'",
            ],
            $this->describeExceptions(
                $className,
                [
                    'property' => ['choice' => $invalid],
                    'array item' => ['choices' => [$invalid]],
                    'oneOf branch' => ['nestedChoice' => $invalid],
                    'next to a oneOf' => ['choiceWithOneOf' => $invalid],
                    'next to a not' => ['choiceWithNot' => $invalid],
                ],
            ),
        );
    }

    /**
     * Collect the outcome of all inputs at once, so a failure shows every deviating case.
     *
     * @param array<string, array<string, mixed>> $inputs
     *
     * @return array<string, string>
     */
    private function describeExceptions(string $className, array $inputs): array
    {
        return array_map(
            fn(array $input): string => $this->describeException(
                $this->catchException(static fn() => new $className($input)),
            ),
            $inputs,
        );
    }

    /**
     * For an exception which is no validation result the file it was created in tells the original exception apart
     * from one which wraps it or repeats its message (a generated model has a unique file name, which is irrelevant
     * here). A validation error is created in the generated model, so its class and message describe it. A single
     * collected error is described by the error itself. The short class name suffices, the classes of the library
     * have distinct names.
     */
    private function describeException(?Throwable $exception): string
    {
        if ($exception === null) {
            return 'valid';
        }

        if ($exception instanceof ErrorRegistryException && count($exception->getErrors()) === 1) {
            $exception = $exception->getErrors()[0];
        }

        $origin = match (true) {
            $exception instanceof ValidationException => '',
            str_starts_with($exception->getFile(), MODEL_TEMP_PATH) => ' thrown in a generated model',
            default => ' thrown in ' . basename($exception->getFile()),
        };

        return (new ReflectionClass($exception))->getShortName() . $origin . ': ' . $exception->getMessage();
    }
}
