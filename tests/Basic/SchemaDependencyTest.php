<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Basic;

use PHPModelGenerator\Exception\Dependency\InvalidSchemaDependencyException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Exception\String\MinLengthException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\ModelGenerator;
use PHPModelGenerator\SchemaProcessor\PostProcessor\PopulatePostProcessor;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

#[ApplicableDrafts]
class SchemaDependencyTest extends AbstractPHPModelGeneratorTestCase
{
    /**
     * The schema dependency counterpart of PropertyDependencyTest::
     * testPropertyDependencyOfAnUndeclaredPropertyIsEnforced(): the dependency of a property which
     * is neither declared nor required is dropped silently, so the object is accepted although the
     * dependency requires `billing_address`.
     *
     * The test turns green by itself as soon as the dependency is enforced; the assertion of the
     * complete exception message belongs here then.
     */
    public function testSchemaDependencyOfAnUndeclaredPropertyIsEnforced(): void
    {
        $className = $this->generateClassFromFile('SchemaDependencyOnUndeclaredProperty.json');

        try {
            new $className(['credit_card' => 12345]);
        } catch (InvalidSchemaDependencyException) {
            return;
        }

        $this->markTestIncomplete(
            'Known gap: a dependency of a property which is neither declared nor required is dropped silently.',
        );
    }

    #[DataProvider('validSchemaDependencyDataProvider')]
    public function testValidSchemaDependency(array $propertyValue): void
    {
        $className = $this->generateClassFromFile('SchemaDependency.json');

        $object = new $className($propertyValue);
        $this->assertSame($propertyValue['credit_card'] ?? null, $object->getCreditCard());
        $this->assertSame($propertyValue['billing_address'] ?? null, $object->getBillingAddress());
        $this->assertSame($propertyValue['date_of_birth'] ?? null, $object->getDateOfBirth());
    }

    public static function validSchemaDependencyDataProvider(): array
    {
        return [
            'No properties provided' => [[]],
            'Only dependant property provided with different type' => [['billing_address' => true]],
            'Only dependant property provided 1' => [['billing_address' => '555 Debitors Lane']],
            'Only dependant property provided 2' => [['date_of_birth' => '01-01-1990']],
            'Only dependant property provided 3' => [
                ['billing_address' => '555 Debitors Lane', 'date_of_birth' => '01-01-1990'],
            ],
            'Dependant property nulled 1' => [['billing_address' => null]],
            'Dependant property nulled 2' => [['date_of_birth' => null]],
            'All properties provided' => [
                ['credit_card' => 12345, 'billing_address' => '555 Debitors Lane', 'date_of_birth' => '01-01-1990'],
            ],
            'Only required properties provided' => [['credit_card' => 12345, 'date_of_birth' => '01-01-1990']],
        ];
    }

    /**
     * Collecting the errors continues after a missing required value and reports its type as well.
     */
    #[DataProvider('invalidSchemaDependencyDataProvider')]
    public function testInvalidSchemaDependency(
        GeneratorConfiguration $configuration,
        array $propertyValue,
        string $directMessage,
        string $collectedMessage,
    ): void {
        $className = $this->generateClassFromFile('SchemaDependency.json', $configuration);

        $exception = $this->catchException(static fn() => new $className($propertyValue));

        // collectErrors(true) wraps the dependency exception in an ErrorRegistryException.
        $innerException = $exception instanceof ErrorRegistryException ? $exception->getErrors()[0] : $exception;

        $this->assertInstanceOf(InvalidSchemaDependencyException::class, $innerException);
        $this->assertSame('/dependencies/credit_card', $innerException->getJsonPointer()->pointer);
        $this->assertSame(
            $configuration->collectErrors() ? $collectedMessage : $directMessage,
            $exception->getMessage(),
        );
    }

    public static function invalidSchemaDependencyDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'required attribute not provided 1' => [
                    ['credit_card' => 12345],
                    <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Missing required value for 'date_of_birth'
                    ERROR,
                    <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Missing required value for 'date_of_birth'
                      - Invalid type for 'date_of_birth': requires 'string', got 'NULL'
                    ERROR,
                ],
                'required attribute not provided 2' => [
                    ['credit_card' => 12345, 'billing_address' => '555 Debitors Lane'],
                    <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Missing required value for 'date_of_birth'
                    ERROR,
                    <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Missing required value for 'date_of_birth'
                      - Invalid type for 'date_of_birth': requires 'string', got 'NULL'
                    ERROR,
                ],
                'invalid data type' => [
                    ['credit_card' => 12345, 'date_of_birth' => false],
                    <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Invalid type for 'date_of_birth': requires 'string', got 'boolean'
                    ERROR,
                    <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Invalid type for 'date_of_birth': requires 'string', got 'boolean'
                    ERROR,
                ],
            ],
        );
    }

    #[DataProvider('validSchemaDependencyReferenceDataProvider')]
    public function testSchemaDependencyReference(array $propertyValue): void
    {
        $className = $this->generateClassFromFile('ReferenceSchemaDependency.json');

        $object = new $className($propertyValue);
        $this->assertSame($propertyValue['credit_card'] ?? null, $object->getCreditCard());
        $this->assertSame($propertyValue['name'] ?? null, $object->getName());
        $this->assertSame($propertyValue['age'] ?? null, $object->getAge());
    }

    public static function validSchemaDependencyReferenceDataProvider(): array
    {
        return [
            'No properties provided' => [[]],
            'Only dependant property provided with different type' => [['name' => true]],
            'Only dependant property provided 1' => [['name' => 'Hannes']],
            'Only dependant property provided 2' => [['age' => 42]],
            'Only dependant property provided 3' => [['name' => 'Hannes', 'age' => 42]],
            'Dependant property nulled 1' => [['name' => null]],
            'Dependant property nulled 2' => [['age' => null]],
            'All properties provided' => [['credit_card' => 12345, 'name' => 'Hannes', 'age' => 42]],
            'Only required properties provided' => [['credit_card' => 12345, 'name' => 'Hannes']],
        ];
    }

    #[DataProvider('invalidSchemaDependencyReferenceDataProvider')]
    public function testInvalidSchemaDependencyReference(
        GeneratorConfiguration $configuration,
        array $propertyValue,
        string $directMessage,
        string $collectedMessage,
    ): void {
        $className = $this->generateClassFromFile('ReferenceSchemaDependency.json', $configuration);

        $exception = $this->catchException(static fn() => new $className($propertyValue));

        $this->assertInstanceOf(
            $configuration->collectErrors() ? ErrorRegistryException::class : InvalidSchemaDependencyException::class,
            $exception,
        );
        $this->assertSame(
            $configuration->collectErrors() ? $collectedMessage : $directMessage,
            $exception->getMessage(),
        );
    }

    public static function invalidSchemaDependencyReferenceDataProvider(): array
    {
        return self::combineDataProvider(
            self::validationMethodDataProvider(),
            [
                'required attribute not provided 1' => [
                    ['credit_card' => 12345],
                    <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Missing required value for 'name'
                    ERROR,
                    <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Missing required value for 'name'
                      - Invalid type for 'name': requires 'string', got 'NULL'
                    ERROR,
                ],
                'required attribute not provided 2' => [
                    ['credit_card' => 12345, 'age' => 42],
                    <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Missing required value for 'name'
                    ERROR,
                    <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Missing required value for 'name'
                      - Invalid type for 'name': requires 'string', got 'NULL'
                    ERROR,
                ],
                'invalid data type' => [
                    ['credit_card' => 12345, 'name' => false],
                    <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Invalid type for 'name': requires 'string', got 'boolean'
                    ERROR,
                    <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Invalid type for 'name': requires 'string', got 'boolean'
                    ERROR,
                ],
            ],
        );
    }

    #[DataProvider('validSchemaDependencyCompositionDataProvider')]
    public function testSchemaDependencyComposition(array $propertyValue): void
    {
        $className = $this->generateClassFromFile('CompositionSchemaDependency.json');

        $object = new $className($propertyValue);
        $this->assertSame($propertyValue['credit_card'] ?? null, $object->getCreditCard());
        $this->assertSame($propertyValue['name'] ?? null, $object->getName());
        $this->assertSame($propertyValue['age'] ?? null, $object->getAge());
    }

    public static function validSchemaDependencyCompositionDataProvider(): array
    {
        return [
            'No properties provided' => [[]],
            'Only dependant property provided with different type' => [['name' => 42]],
            'Only dependant property provided 1' => [['name' => 'Hannes']],
            'Only dependant property provided 2' => [['age' => 42]],
            'Only dependant property provided 3' => [['name' => 'Hannes', 'age' => 42]],
            'Dependant property nulled 1' => [['name' => null]],
            'Dependant property nulled 2' => [['age' => null]],
            'All properties provided' => [['credit_card' => 12345, 'name' => 'Hannes', 'age' => 42]],
        ];
    }

    #[DataProvider('invalidSchemaDependencyCompositionDataProvider')]
    public function testInvalidSchemaDependencyComposition(
        array $propertyValue,
        string $messageTemplate,
    ): void {
        $className = $this->generateClassFromFile(
            'CompositionSchemaDependency.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        // Generation emits four nested classes: the dependency wrapper (named
        // *_credit_card_Dependency), one class per allOf branch and the probe class which converts
        // the properties of the dependency on the base model. Only the wrapper appears in the
        // composition-decline error, so filter for it explicitly.
        $nestedClasses = $this->resolveNestedClassName($className, 4);
        $wrapperMatches = array_values(array_filter(
            $nestedClasses,
            static fn(string $name): bool => str_ends_with($name, '_credit_card_Dependency'),
        ));
        $this->assertCount(1, $wrapperMatches, 'expected exactly one dependency wrapper class');
        $dependencyClass = $wrapperMatches[0];

        $exception = $this->catchException(static fn() => new $className($propertyValue));

        $this->assertInstanceOf(ErrorRegistryException::class, $exception);
        $this->assertSame(
            str_replace('{dependencyClass}', $dependencyClass, $messageTemplate),
            $exception->getMessage(),
        );
    }

    public static function invalidSchemaDependencyCompositionDataProvider(): array
    {
        return [
            'required attribute not provided 1' => [
                ['credit_card' => 12345],
                <<<'ERROR'
                Invalid schema which is dependant on 'credit_card':
                  - Invalid value for '{dependencyClass}' declined by composition constraint
                      Requires to match all composition elements but matched 0 elements
                      - Composition element #1: Failed
                        * Missing required value for 'name'
                        * Invalid type for 'name': requires 'string', got 'NULL'
                      - Composition element #2: Failed
                        * Missing required value for 'age'
                        * Invalid type for 'age': requires 'int', got 'NULL'
                ERROR,
            ],
            'required attribute not provided 2' => [
                ['credit_card' => 12345, 'age' => 42],
                <<<'ERROR'
                Invalid schema which is dependant on 'credit_card':
                  - Invalid value for '{dependencyClass}' declined by composition constraint
                      Requires to match all composition elements but matched 1 element
                      - Composition element #1: Failed
                        * Missing required value for 'name'
                        * Invalid type for 'name': requires 'string', got 'NULL'
                      - Composition element #2: Valid
                ERROR,
            ],
            'invalid data type' => [
                ['credit_card' => 12345, 'name' => false, 'age' => 42],
                <<<'ERROR'
                Invalid schema which is dependant on 'credit_card':
                  - Invalid value for '{dependencyClass}' declined by composition constraint
                      Requires to match all composition elements but matched 1 element
                      - Composition element #1: Failed
                        * Invalid type for 'name': requires 'string', got 'boolean'
                      - Composition element #2: Valid
                ERROR,
            ],
        ];
    }

    #[DataProvider('validSchemaDependencyNestedObjectDataProvider')]
    public function testSchemaDependencyNestedObject(array $propertyValue): void
    {
        $className = $this->generateClassFromFile('NestedObjectSchemaDependency.json');

        $object = new $className($propertyValue);
        $this->assertSame($propertyValue['credit_card'] ?? null, $object->getCreditCard());
        $this->assertSame($propertyValue['billing_address'] ?? null, $object->getBillingAddress());

        if (isset($propertyValue['owner'])) {
            $this->assertSame($propertyValue['owner']['name'] ?? null, $object->getOwner()->getName());
            $this->assertSame($propertyValue['owner']['age'] ?? null, $object->getOwner()->getAge());
        } else {
            $this->assertNull($object->getOwner());
        }
    }

    public static function validSchemaDependencyNestedObjectDataProvider(): array
    {
        return [
            'No properties provided' => [[]],
            'Only dependant properties provided with different type' => [['billing_address' => 42]],
            'Only dependant properties provided 1' => [['billing_address' => '555 Debitors Lane']],
            'Only dependant properties provided 2' => [['owner' => ['name' => 'Hannes', 'age' => 42]]],
            'Only dependant properties provided 3' => [[
                'owner' => ['name' => 'Hannes', 'age' => 42],
                'billing_address' => '555 Debitors Lane',
            ]],
            'Dependant property nulled 1' => [['billing_address' => null]],
            'Dependant property nulled 2' => [['owner' => null]],
            'All properties provided' => [[
                'credit_card' => 12345,
                'owner' => ['name' => 'Hannes', 'age' => 42],
                'billing_address' => '555 Debitors Lane',
            ]],
            'Only required properties provided' => [[
                'credit_card' => 12345,
                'owner' => ['name' => 'Hannes'],
                'billing_address' => '555 Debitors Lane',
            ]],
        ];
    }

    #[DataProvider('invalidSchemaDependencyNestedObjectDataProvider')]
    public function testInvalidSchemaDependencyNestedObject(
        array $propertyValue,
        string $message,
    ): void {
        $className = $this->generateClassFromFile(
            'NestedObjectSchemaDependency.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        $exception = $this->catchException(static fn() => new $className($propertyValue));

        // The invalid owner is reported by the dependency schema only: the base model converts the transferred
        // property without validating it, so the error isn't reported a second time.
        $this->assertInstanceOf(ErrorRegistryException::class, $exception);
        $this->assertSame($message, $exception->getMessage());
    }

    public static function invalidSchemaDependencyNestedObjectDataProvider(): array
    {
        return [
            'required attribute not provided 1' => [
                ['credit_card' => 12345],
                <<<ERROR
                Invalid schema which is dependant on 'credit_card':
                  - Missing required value for 'billing_address'
                  - Invalid type for 'billing_address': requires 'string', got 'NULL'
                  - Missing required value for 'owner'
                  - Invalid type for 'owner': requires 'object', got 'NULL'
                ERROR,
            ],
            'required attribute not provided 2' => [
                ['credit_card' => 12345, 'owner' => ['age' => 42]],
                <<<ERROR
                Invalid schema which is dependant on 'credit_card':
                  - Missing required value for 'billing_address'
                  - Invalid type for 'billing_address': requires 'string', got 'NULL'
                  - Invalid nested object for property 'owner':
                      - Missing required value for 'name'
                      - Invalid type for 'name': requires 'string', got 'NULL'
                ERROR,
            ],
            'invalid data type' => [
                [
                    'credit_card' => 12345,
                    'owner' => [
                        'name' => false,
                        'age' => 42,
                    ],
                    'billing_address' => '555 Debitors Lane',
                ],
                <<<ERROR
                Invalid schema which is dependant on 'credit_card':
                  - Invalid nested object for property 'owner':
                      - Invalid type for 'name': requires 'string', got 'boolean'
                ERROR,
            ],
        ];
    }

    public static function dependencySchemaRedeclaringMainPropertyDataProvider(): array
    {
        return [
            'main property declared after the dependant property' =>
                ['DependencySchemaRedeclaresMainPropertyAfterDependant.json'],
            'main property declared before the dependant property' =>
                ['DependencySchemaRedeclaresMainPropertyBeforeDependant.json'],
        ];
    }

    /**
     * A property which is declared by the main schema and again by a dependency schema keeps the declaration of the
     * main schema (type, validators, filters), independent of the order in which the properties are declared. The
     * dependency schema only validates.
     */
    #[DataProvider('dependencySchemaRedeclaringMainPropertyDataProvider')]
    public function testPropertyOfTheMainSchemaWinsOverTheDeclarationOfADependencySchema(string $schemaFile): void
    {
        $className = $this->generateClassFromFile($schemaFile, (new GeneratorConfiguration())->setCollectErrors(false));

        $object = new $className(['billing_address' => '  555 Debitors Lane  ']);
        $this->assertSame('555 Debitors Lane', $object->getBillingAddress());
        $this->assertSame(
            '?string',
            (string) (new ReflectionMethod($className, 'getBillingAddress'))->getReturnType(),
        );

        try {
            new $className(['billing_address' => '  ab  ']);
            $this->fail('Expected the minLength violation of the main schema');
        } catch (MinLengthException $exception) {
            $this->assertSame("Value for 'billing_address' must not be shorter than 3", $exception->getMessage());
        }

        // The dependency schema is still enforced.
        $exception = $this->catchException(static fn() => new $className(['credit_card' => 12345]));

        $this->assertInstanceOf(InvalidSchemaDependencyException::class, $exception);
        $this->assertSame(
            <<<ERROR
            Invalid schema which is dependant on 'credit_card':
              - Missing required value for 'billing_address'
            ERROR,
            $exception->getMessage(),
        );
    }

    /**
     * The base model gets the properties of the dependency schema without their validators. A property referencing a
     * definition shares the referenced property with every other property referencing the definition, so removing the
     * validators from a plain clone removed them from the main schema's property declared before the dependency, too.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testDefinitionReferencedByADependencySchemaKeepsItsValidatorsForTheMainSchema(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'DependencySchemaSharesDefinitionWithMainProperty.json',
            $configuration,
        );

        $exception = $this->catchException(static fn() => new $className(['name' => 'ab']));
        $this->assertInstanceOf(
            $configuration->collectErrors() ? ErrorRegistryException::class : MinLengthException::class,
            $exception,
        );
        $this->assertSame("Value for 'name' must not be shorter than 3", $exception->getMessage());

        // The dependency schema still validates the property referencing the definition
        $exception = $this->catchException(
            static fn() => new $className(['credit_card' => 12345, 'billing_name' => 'ab']),
        );
        $this->assertInstanceOf(
            $configuration->collectErrors() ? ErrorRegistryException::class : InvalidSchemaDependencyException::class,
            $exception,
        );
        $this->assertSame(
            <<<ERROR
            Invalid schema which is dependant on 'credit_card':
              - Value for 'billing_name' must not be shorter than 3
            ERROR,
            $exception->getMessage(),
        );

        // Without the property the dependency is inactive, the base model doesn't validate the transferred property
        $object = new $className(['name' => 'abc', 'billing_name' => 'ab']);
        $this->assertSame(['abc', 'ab'], [$object->getName(), $object->getBillingName()]);
    }

    /**
     * A filter of a property inside a dependency schema runs inside the dependency schema (the validators of the
     * property see the filtered value). The base model holds the filtered value whenever the declaration of the
     * dependency schema holds, also without the trigger: the value a property of the base model with this declaration
     * would hold. A value which violates the declaration stays as provided if the dependency is inactive.
     */
    public function testFilterInDependencySchemaConvertsTheValueOfTheBaseModelIfTheDeclarationHolds(): void
    {
        $className = $this->generateClassFromFile(
            'DependencySchemaWithFilter.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // The dependency is active, the filtered value satisfies the minLength.
        $object = new $className(['credit_card' => 12345, 'note' => '  ab  ']);
        $this->assertSame('ab', $object->getNote());

        // The dependency is inactive, the declaration holds: the base model holds the filtered value.
        $object = new $className(['note' => '  ab  ']);
        $this->assertSame('ab', $object->getNote());

        // The dependency is inactive, the filtered value ('a') violates the minLength: the value stays as provided.
        $object = new $className(['note' => ' a ']);
        $this->assertSame(' a ', $object->getNote());

        // The dependency is active: the filtered value violates the minLength of the dependency schema.
        try {
            new $className(['credit_card' => 12345, 'note' => ' a ']);
            $this->fail('Expected the minLength violation of the dependency schema');
        } catch (InvalidSchemaDependencyException $exception) {
            $this->assertSame(
                <<<ERROR
                Invalid schema which is dependant on 'credit_card':
                  - Value for 'note' must not be shorter than 2
                ERROR,
                $exception->getMessage(),
            );
        }
    }

    /**
     * The schema which is dependant on a property is validated against the whole model data, not only against the
     * values which are part of the update.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testSetterAndPopulateValidateTheDependencySchemaAgainstTheStoredData(
        GeneratorConfiguration $configuration,
    ): void {
        $this->modifyModelGenerator = static function (ModelGenerator $generator): void {
            $generator->addPostProcessor(new PopulatePostProcessor());
        };

        $className = $this->generateClassFromFile('SchemaDependency.json', $configuration->setImmutable(false));

        $object = new $className(['date_of_birth' => '1990-01-01']);

        $object->setCreditCard(12345);
        $this->assertSame(12345, $object->getCreditCard());

        $object->populate(['credit_card' => 6789]);
        $this->assertSame(6789, $object->getCreditCard());

        // The dependency schema is still enforced if the required value isn't stored.
        $object = new $className([]);

        try {
            $object->setCreditCard(12345);
            $this->fail('Expected exception for the invalid dependency schema');
        } catch (ErrorRegistryException | InvalidSchemaDependencyException $exception) {
            // The direct exception reports the first violation only.
            $this->assertSame(
                $configuration->collectErrors()
                    ? <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Missing required value for 'date_of_birth'
                      - Invalid type for 'date_of_birth': requires 'string', got 'NULL'
                    ERROR
                    : <<<ERROR
                    Invalid schema which is dependant on 'credit_card':
                      - Missing required value for 'date_of_birth'
                    ERROR,
                $exception->getMessage(),
            );
        }

        $this->assertNull($object->getCreditCard());
    }

    public static function schemaDependencyReferencingTheOwningDefinitionProvider(): array
    {
        return [
            'dependency schema with the reference only' => [
                'SchemaDependencyReferencingTheOwningDefinition.json',
            ],
            'dependency schema with a sibling property of the reference' => [
                'SchemaDependencyReferencingTheOwningDefinitionWithSiblingProperty.json',
            ],
        ];
    }

    /**
     * The dependency schema of a definition declares a property which references the definition itself. Each level of
     * the nesting is validated by the dependency schema if the property the dependency is declared for is provided.
     * The reference is found while the definition is still being created, so the property of the dependency schema
     * can't be inspected when the dependency is processed.
     */
    #[DataProvider('schemaDependencyReferencingTheOwningDefinitionProvider')]
    public function testSchemaDependencyReferencingTheOwningDefinitionIsValidatedOnEveryLevel(
        string $schemaFile,
    ): void {
        $className = $this->generateClassFromFile($schemaFile, (new GeneratorConfiguration())->setCollectErrors(false));

        foreach (
            [
                [],
                ['a' => 1],
                ['a' => 1, 'child' => []],
                ['a' => 1, 'child' => ['a' => 2]],
                ['a' => 1, 'child' => ['a' => 2, 'child' => ['a' => 3, 'child' => []]]],
            ] as $tree
        ) {
            $object = new $className(['tree' => $tree]);
            $this->assertSame($tree['a'] ?? null, $object->getTree()->getA());
            $this->assertSame(['tree' => $tree], $object->meta()->rawInput());
        }

        $this->assertNull((new $className([]))->getTree());

        // The property of the dependency schema holds an instance of the definition if its declaration holds, also
        // without the trigger of the dependency; an invalid value without the trigger stays as provided
        $tree = (new $className(['tree' => ['a' => 1, 'child' => ['a' => 2]]]))->getTree();
        $this->assertInstanceOf($tree::class, $tree->getChild());
        $this->assertSame(2, $tree->getChild()->getA());
        $this->assertInstanceOf(
            $tree::class,
            (new $className(['tree' => ['child' => ['a' => 2]]]))->getTree()->getChild(),
        );
        $this->assertSame(['a' => 'x'], (new $className(['tree' => ['child' => ['a' => 'x']]]))->getTree()->getChild());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a' => 1, 'child' => ['a' => 'x']]],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'tree':
              - Invalid schema which is dependant on 'a':
                  - Invalid nested object for property 'child':
                      - Invalid type for 'a': requires 'int', got 'string'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a' => 1, 'child' => ['a' => 2, 'child' => ['a' => 3, 'child' => ['a' => 'x']]]]],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'tree':
              - Invalid schema which is dependant on 'a':
                  - Invalid nested object for property 'child':
                      - Invalid schema which is dependant on 'a':
                          - Invalid nested object for property 'child':
                              - Invalid schema which is dependant on 'a':
                                  - Invalid nested object for property 'child':
                                      - Invalid type for 'a': requires 'int', got 'string'
            MSG,
        );
    }

    /**
     * With error collection the sibling property of the reference is validated by the dependency schema as well, a
     * violation inside the recursion is reported as an error of the model. The transferred property of the dependency
     * schema only converts a valid value (see DependencyPropertyConversionTest), so each violation is reported once.
     */
    public function testSchemaDependencyReferencingTheOwningDefinitionCollectsTheViolations(): void
    {
        $className = $this->generateClassFromFile(
            'SchemaDependencyReferencingTheOwningDefinitionWithSiblingProperty.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a' => 1, 'label' => 5, 'child' => []]],
            ErrorRegistryException::class,
            <<<'MSG'
            Invalid nested object for property 'tree':
              - Invalid schema which is dependant on 'a':
                  - Invalid type for 'label': requires 'string', got 'integer'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tree' => ['a' => 1, 'label' => 'x', 'child' => ['a' => 2, 'label' => 'y', 'child' => ['a' => 'z']]]],
            ErrorRegistryException::class,
            <<<'MSG'
            Invalid nested object for property 'tree':
              - Invalid schema which is dependant on 'a':
                  - Invalid nested object for property 'child':
                      - Invalid schema which is dependant on 'a':
                          - Invalid nested object for property 'child':
                              - Invalid type for 'a': requires 'int', got 'string'
            MSG,
        );
    }

    /**
     * A property of a dependency schema which references a definition another property of the main schema references
     * as well doesn't change the definition: the main property keeps its type and its validation.
     */
    #[DataProvider('validationMethodDataProvider')]
    public function testSchemaDependencyReferencingTheDefinitionOfAnotherPropertyKeepsTheDefinition(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'SchemaDependencyReferencingTheDefinitionOfAnotherProperty.json',
            $configuration,
        );

        $object = new $className(['boss' => ['name' => 'Hannes']]);
        $this->assertSame('Hannes', $object->getBoss()->getName());
        $this->assertNotSame('mixed', (string) (new ReflectionMethod($className, 'getBoss'))->getReturnType());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['boss' => 5],
            $this->getExpectedExceptionClass($configuration, InvalidTypeException::class),
            "Invalid type for 'boss': requires 'object', got 'integer'",
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['boss' => []],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            $configuration->collectErrors()
                ? <<<'MSG'
                Invalid nested object for property 'boss':
                  - Missing required value for 'name'
                  - Invalid type for 'name': requires 'string', got 'NULL'
                MSG
                : <<<'MSG'
                Invalid nested object for property 'boss':
                  - Missing required value for 'name'
                MSG,
        );

        // the dependency schema is enforced
        $dependency = new $className(['credit_card' => 12345, 'owner' => ['name' => 'Hannes'], 'limit' => 5]);
        $this->assertSame(12345, $dependency->getCreditCard());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['credit_card' => 12345, 'limit' => 'x'],
            $this->getExpectedExceptionClass($configuration, InvalidSchemaDependencyException::class),
            <<<'MSG'
            Invalid schema which is dependant on 'credit_card':
              - Invalid type for 'limit': requires 'int', got 'string'
            MSG,
        );
    }

    /**
     * An object property which is declared only inside the schema of a dependency is validated and instantiated only if
     * the dependency applies. For an absent owner the value is accepted as an unconstrained additional value, like the
     * value of a property of any scalar type declared in the dependency schema.
     */
    public function testObjectPropertyOfTheDependencySchemaIsValidatedOnlyIfTheDependencyApplies(): void
    {
        $className = $this->generateClassFromFile('ObjectPropertyDeclaredOnlyInTheDependencySchema.json');

        // the dependency applies
        $object = new $className(['a' => 's', 'b' => ['x' => 's']]);
        $this->assertSame('s', $object->getA());
        $this->assertIsObject($object->getB());
        $this->assertSame('s', $object->getB()->getX());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['a' => 's', 'b' => []],
            InvalidSchemaDependencyException::class,
            <<<'MSG'
            Invalid schema which is dependant on 'a':
              - Invalid nested object for property 'b':
                  - Missing required value for 'x'
            MSG,
        );

        // the owner of the dependency is absent, the dependency doesn't apply
        $this->assertSame([], (new $className(['b' => []]))->getB());
    }

    /**
     * The schema of a schema dependency is validated against the object which holds the property, so of the type list
     * ["object", "null"] only "object" can ever apply: the dependency behaves exactly like one which declares
     * "type": "object" and is generated as such instead of being rejected.
     */
    public function testSchemaDependencyWithATypeListIncludingObjectIsNarrowedToObject(): void
    {
        $className = $this->generateClassFromFile(
            'MultiTypeSchemaDependency.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className([]);
        $this->assertNull($object->getCreditCard());

        $object = new $className(['credit_card' => 12345, 'billing_address' => 'Main Street']);
        $this->assertSame(12345, $object->getCreditCard());

        $exception = $this->catchException(static fn() => new $className(['credit_card' => 12345]));

        $this->assertInstanceOf(InvalidSchemaDependencyException::class, $exception);
        $this->assertSame(
            <<<ERROR
            Invalid schema which is dependant on 'credit_card':
              - Missing required value for 'billing_address'
            ERROR,
            $exception->getMessage(),
        );
    }

    public static function nonObjectSchemaDependencyDataProvider(): array
    {
        return [
            'scalar type' => ['ScalarTypeSchemaDependency.json', "the type 'string'"],
            'type list without object' => ['NonObjectTypeListSchemaDependency.json', "the types 'string', 'null'"],
            'dependency of a required property which isn\'t declared' => [
                'ScalarTypeSchemaDependencyOfRequiredProperty.json',
                "the type 'array'",
            ],
        ];
    }

    /**
     * The schema of a schema dependency is validated against the object which holds the property. A dependency whose
     * declared type excludes "object" is valid JSON Schema which forbids the property, but the generator doesn't
     * support it: it is rejected during the generation (instead of failing with a TypeError) and points at `false` as
     * the supported way to forbid the property.
     */
    #[DataProvider('nonObjectSchemaDependencyDataProvider')]
    public function testSchemaDependencyWithoutAnObjectTypeIsRejected(string $schemaFile, string $declaredType): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . preg_quote("Schema dependency of property 'credit_card' in file ", '/') . ".+\.json"
                . preg_quote(
                    " declares $declaredType, which the object holding the property can never satisfy: a schema"
                        . ' dependency which only forbids the property is not supported, declare the dependency as'
                        . ' false instead',
                    '/',
                )
                . ' at line \d+, column \d+$/',
        );

        $this->generateClassFromFile($schemaFile);
    }
}
