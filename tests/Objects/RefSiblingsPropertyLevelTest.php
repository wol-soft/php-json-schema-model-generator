<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Attributes\JsonPointer;
use PHPModelGenerator\Exception\Arrays\MaxItemsException;
use PHPModelGenerator\Exception\Arrays\MinItemsException;
use PHPModelGenerator\Exception\Arrays\UnevaluatedItemsException;
use PHPModelGenerator\Exception\ComposedValue\AllOfException;
use PHPModelGenerator\Exception\ComposedValue\AnyOfException;
use PHPModelGenerator\Exception\ComposedValue\NotException;
use PHPModelGenerator\Exception\ErrorRegistryException;
use PHPModelGenerator\Exception\Generic\EnumException;
use PHPModelGenerator\Exception\Generic\InvalidTypeException;
use PHPModelGenerator\Exception\Object\InvalidAdditionalPropertiesException;
use PHPModelGenerator\Exception\Object\InvalidPatternPropertiesException;
use PHPModelGenerator\Exception\Object\InvalidPropertyNamesException;
use PHPModelGenerator\Exception\Object\MinPropertiesException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Exception\String\ContentException;
use PHPModelGenerator\Exception\String\MaxLengthException;
use PHPModelGenerator\Exception\String\MinLengthException;
use PHPModelGenerator\Exception\SchemaException;
use PHPModelGenerator\Exception\ValidationException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Fixtures\AlwaysInvalidContentValidator;
use PHPModelGenerator\Tests\Fixtures\RecordingLogger;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;
use PHPModelGenerator\ValueObject\ImmutableMediaString;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionAttribute;
use ReflectionClass;

/**
 * Tests for property-level $ref + sibling merge behavior.
 *
 * For Draft 2019-09+, structural sibling keywords alongside $ref produce a merged nested
 * class that combines the referenced schema's properties with the sibling's properties.
 * For Draft 07, siblings are silently ignored (ExclusiveProducer).
 */
class RefSiblingsPropertyLevelTest extends AbstractPHPModelGeneratorTestCase
{
    // -------------------------------------------------------------------------
    // Type inherited by a composition branch which is a $ref (Draft 2019-09+)
    // -------------------------------------------------------------------------

    /**
     * A composition branch inherits the type of its property, which makes the type a sibling of the $ref of the
     * branch. The keywords of the referenced definition are validated nevertheless: the contains of the definition
     * was dropped, a value without a string was accepted by the first branch.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testContainsOfAReferencedDefinitionIsValidatedInACompositionBranchOfATypedProperty(): void
    {
        $className = $this->generateClassFromFile(
            'RefBranchWithContains.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        // valid by the contains of the definition, and valid by the maxItems of the second branch
        $this->assertSame(['a', 1, 2], (new $className(['tags' => ['a', 1, 2]]))->getTags());
        $this->assertSame([1], (new $className(['tags' => [1]]))->getTags());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => [1, 2]],
            AnyOfException::class,
            <<<'MSG'
            Invalid value for 'tags' declined by composition constraint
              Requires to match at least one composition element
              - Composition element #1: Failed
                * No item in array 'tags' matches the 'contains' constraint
              - Composition element #2: Failed
                * Array 'tags' must not contain more than 1 items
            MSG,
        );
    }

    /**
     * A definition without a type has no type to intersect with the keywords next to the reference: they apply like
     * the keywords of a property without the reference (typed by their own type, a type list like a multi type
     * property, self-gating per type without a type), the keywords of the definition apply alongside. Dropping the
     * siblings was rejected: `{"type": "array", "$ref": <untyped>, "maxItems": 2}` accepted every value.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testSiblingsOfAReferenceToADefinitionWithoutTypeAreApplied(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('SiblingsOfAReferenceToAnUntypedDefinition.json', $configuration);

        $object = new $className([
            'siblingWithoutType' => ['a'],
            'siblingWithType' => ['a', 'b'],
            'siblingWithTypeList' => 'ab',
            'siblingEnum' => 'ab',
        ]);
        $this->assertSame(['a'], $object->getSiblingWithoutType());
        $this->assertSame(['a', 'b'], $object->getSiblingWithType());
        $this->assertSame('ab', $object->getSiblingWithTypeList());
        $this->assertSame('ab', $object->getSiblingEnum());

        // without a type the array keywords don't apply to a string
        $this->assertSame('x', (new $className(['siblingWithoutType' => 'x']))->getSiblingWithoutType());
        $this->assertSame(['a'], (new $className(['siblingWithTypeList' => ['a']]))->getSiblingWithTypeList());

        // the object type next to the reference holds the model of a nested class, also as a variant of a type list
        $this->assertSame(
            ['a' => 1],
            (new $className(['siblingWithObjectType' => ['a' => 1]]))->getSiblingWithObjectType()->meta()->rawInput(),
        );
        $this->assertSame(
            ['a' => 1],
            (new $className(['siblingWithObjectTypeList' => ['a' => 1]]))
                ->getSiblingWithObjectTypeList()
                ->meta()
                ->rawInput(),
        );
        $this->assertNull((new $className(['siblingWithObjectTypeList' => null]))->getSiblingWithObjectTypeList());

        $rejections = [
            // the keyword of the definition
            [
                ['siblingWithoutType' => []],
                MinItemsException::class,
                "Array 'siblingWithoutType' must not contain less than 1 items",
            ],
            // the keyword next to the reference
            [
                ['siblingWithoutType' => ['a', 'b', 'c']],
                MaxItemsException::class,
                "Array 'siblingWithoutType' must not contain more than 2 items",
            ],
            [
                ['siblingWithType' => 'x'],
                InvalidTypeException::class,
                "Invalid type for 'siblingWithType': requires 'array', got 'string'",
            ],
            [
                ['siblingWithType' => ['a', 'b', 'c']],
                MaxItemsException::class,
                "Array 'siblingWithType' must not contain more than 2 items",
            ],
            [
                ['siblingWithTypeList' => 5],
                InvalidTypeException::class,
                "Invalid type for 'siblingWithTypeList': requires ['array', 'string'], got 'integer'",
            ],
            [
                ['siblingWithTypeList' => 'abcd'],
                MaxLengthException::class,
                "Value for 'siblingWithTypeList' must not be longer than 3",
            ],
            [
                ['siblingWithTypeList' => ['a', 'b', 'c']],
                MaxItemsException::class,
                "Array 'siblingWithTypeList' must not contain more than 2 items",
            ],
            [
                ['siblingWithTypeList' => []],
                MinItemsException::class,
                "Array 'siblingWithTypeList' must not contain less than 1 items",
            ],
            [
                ['siblingWithObjectType' => 'x'],
                InvalidTypeException::class,
                "Invalid type for 'siblingWithObjectType': requires 'object', got 'string'",
            ],
            [
                ['siblingWithObjectTypeList' => 'x'],
                InvalidTypeException::class,
                "Invalid type for 'siblingWithObjectTypeList': requires ['object', 'null'], got 'string'",
            ],
            [
                ['siblingEnum' => 'a'],
                MinLengthException::class,
                "Value for 'siblingEnum' must not be shorter than 2",
            ],
            [
                ['siblingEnum' => 'xyz'],
                EnumException::class,
                'Value for \'siblingEnum\' must be one of ["a","ab","abc",null], got "xyz"',
            ],
        ];

        foreach ($rejections as [$input, $exceptionClass, $message]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                $input,
                $this->getExpectedExceptionClass($configuration, $exceptionClass),
                $message,
            );
        }
    }

    /**
     * Object keywords (`properties`, `required`) next to a reference to a definition without a type (an empty
     * definition, `true`, a definition with keywords of other types) describe the object values of the property: the
     * class of the property holds them, the keywords of the definition apply alongside. With the object type next to
     * the reference the property holds the model; without a type it validates the object values by the class and
     * passes every other value, like a property which declares the object keywords without the reference. Rejecting
     * the schema was rejected: a definition without a type doesn't exclude objects, the schema is valid.
     *
     * Object keywords without a type let every value which isn't an object pass, as without the reference: the same
     * warning is logged. The object type next to the reference asserts the object, nothing is logged for it.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testObjectKeywordsNextToAReferenceToADefinitionWithoutTypeDescribeTheObjectValues(
        GeneratorConfiguration $configuration,
    ): void {
        $logger = new RecordingLogger();

        $className = $this->generateClassFromFile(
            'StructuralSiblingsOfAReferenceToAnUntypedDefinition.json',
            $configuration->setLogger($logger),
        );

        $warning = "Property '{property}' at '{pointer}' in file {file} carries object-constraining keywords"
            . " (eg. 'properties', 'required') without a 'type' declaration and does not constrain non-object values";

        foreach (['withoutType', 'booleanDefinition', 'definitionWithKeywords'] as $propertyName) {
            $this->assertTrue(
                $this->hasLogEntry(
                    $logger->getEntries(),
                    'warning',
                    $warning,
                    ['property' => $propertyName, 'pointer' => "/properties/$propertyName"],
                ),
                "Expected the warning for '$propertyName'",
            );
        }

        $this->assertFalse(
            $this->hasLogEntry($logger->getEntries(), 'warning', $warning, ['property' => 'objectType']),
            "The object type next to the reference asserts the object, no warning expected for 'objectType'",
        );

        $object = new $className([
            'objectType' => ['name' => 'a'],
            'withoutType' => ['name' => 'b'],
            'booleanDefinition' => ['name' => 'c'],
            'definitionWithKeywords' => ['name' => 'd'],
        ]);
        $this->assertSame('a', $object->getObjectType()->getName());
        $this->assertSame('b', $object->getWithoutType()->getName());
        $this->assertSame('c', $object->getBooleanDefinition()->getName());
        $this->assertSame('d', $object->getDefinitionWithKeywords()->getName());

        // without a type next to the reference a value which isn't an object passes
        $object = new $className(['withoutType' => 5, 'booleanDefinition' => 'x', 'definitionWithKeywords' => 'abc']);
        $this->assertSame(5, $object->getWithoutType());
        $this->assertSame('x', $object->getBooleanDefinition());
        $this->assertSame('abc', $object->getDefinitionWithKeywords());

        // another type next to the reference: a type list applies the object keywords to its object variant, a type
        // which excludes objects never meets them
        $object = new $className(['typeList' => ['name' => 'e'], 'stringType' => 'f']);
        $this->assertSame('e', $object->getTypeList()->getName());
        $this->assertSame('f', $object->getStringType());
        $this->assertNull((new $className(['typeList' => null]))->getTypeList());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['typeList' => 'x'],
            $this->getExpectedExceptionClass($configuration, InvalidTypeException::class),
            "Invalid type for 'typeList': requires ['object', 'null'], got 'string'",
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['stringType' => ['name' => 'f']],
            $this->getExpectedExceptionClass($configuration, InvalidTypeException::class),
            "Invalid type for 'stringType': requires 'string', got 'object'",
        );

        $rejections = [
            [
                ['objectType' => 'x'],
                InvalidTypeException::class,
                "Invalid type for 'objectType': requires 'object', got 'string'",
            ],
            // the keyword of the definition
            [
                ['definitionWithKeywords' => 'ab'],
                MinLengthException::class,
                "Value for 'definitionWithKeywords' must not be shorter than 3",
            ],
        ];

        foreach ($rejections as [$input, $exceptionClass, $message]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                $input,
                $this->getExpectedExceptionClass($configuration, $exceptionClass),
                $message,
            );
        }

        // the class validates an object value
        foreach (['objectType', 'withoutType', 'typeList'] as $propertyName) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => []],
                $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
                $configuration->collectErrors()
                    ? <<<MSG
                    Invalid nested object for property '$propertyName':
                      - Missing required value for 'name'
                      - Invalid type for 'name': requires 'string', got 'NULL'
                    MSG
                    : <<<MSG
                    Invalid nested object for property '$propertyName':
                      - Missing required value for 'name'
                    MSG,
            );
        }
    }

    /**
     * A definition without a type whose object keywords describe its object values (`{"properties": {...}}`) keeps
     * every other value with keywords next to the reference as well, like the same keywords without the reference.
     * A keyword next to the reference (a `description` was enough) asserted the object: every value which isn't an
     * object was rejected with a type error. Without an object type next to the reference the class validates the
     * object values, the keywords of other types and the compositions apply to the other values.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testKeywordsNextToAReferenceToAnObjectDescribingDefinitionKeepTheValuesWhichAreNoObjects(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'SiblingsOfAReferenceToAnObjectDescribingDefinition.json',
            $configuration,
        );

        $propertyNames = [
            'plain',
            'described',
            'withProperties',
            'withRequired',
            'withMinLength',
            'keywordsOfTheDefinition',
        ];

        // a value which is no object passes, the keywords of other types allow it
        foreach ($propertyNames as $propertyName) {
            foreach ([5, 'abcd', true] as $value) {
                $this->assertSame(
                    $value,
                    (new $className([$propertyName => $value]))->{'get' . ucfirst($propertyName)}(),
                );
            }
        }

        // the composition of the definition validates a value which is no object as well
        $this->assertSame(5, (new $className(['compositionOfTheDefinition' => 5]))->getCompositionOfTheDefinition());

        // an object value is the model of a class
        foreach ([...$propertyNames, 'withComposition', 'compositionOfTheDefinition', 'objectType'] as $propertyName) {
            $input = ['name' => 'n'] + ($propertyName === 'withRequired' ? ['id' => 1] : []);

            $this->assertSame(
                'n',
                (new $className([$propertyName => $input]))->{'get' . ucfirst($propertyName)}()->getName(),
            );
        }

        $rejections = [
            // the class validates the properties of the definition and the ones next to the reference
            [
                ['described' => ['name' => 1]],
                NestedObjectException::class,
                <<<'MSG'
                Invalid nested object for property 'described':
                  - Invalid type for 'name': requires 'string', got 'integer'
                MSG,
            ],
            [
                ['withProperties' => ['id' => 'x']],
                NestedObjectException::class,
                <<<'MSG'
                Invalid nested object for property 'withProperties':
                  - Invalid type for 'id': requires 'int', got 'string'
                MSG,
            ],
            [
                ['withRequired' => ['name' => 'n']],
                NestedObjectException::class,
                <<<'MSG'
                Invalid nested object for property 'withRequired':
                  - Missing required value for 'id'
                MSG,
            ],
            // the keyword of another type next to the reference, and the one of the definition
            [
                ['withMinLength' => 'a'],
                MinLengthException::class,
                "Value for 'withMinLength' must not be shorter than 2",
            ],
            [
                ['keywordsOfTheDefinition' => 'ab'],
                MinLengthException::class,
                "Value for 'keywordsOfTheDefinition' must not be shorter than 3",
            ],
            // the composition next to the reference validates a value which is no object: the required is satisfied
            [
                ['withComposition' => 5],
                NotException::class,
                <<<'MSG'
                Invalid value for 'withComposition' declined by composition constraint
                  Requires to match none composition element but matched 1 element
                  - Composition element #1: Valid
                MSG,
            ],
            [
                ['compositionOfTheDefinition' => 'abcd'],
                NotException::class,
                <<<'MSG'
                Invalid value for 'compositionOfTheDefinition' declined by composition constraint
                  Requires to match none composition element but matched 1 element
                  - Composition element #1: Valid
                MSG,
            ],
            // the object type next to the reference asserts the object
            [
                ['objectType' => 5],
                InvalidTypeException::class,
                "Invalid type for 'objectType': requires 'object', got 'integer'",
            ],
        ];

        foreach ($rejections as [$input, $exceptionClass, $message]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                $input,
                $this->getExpectedExceptionClass($configuration, $exceptionClass),
                $message,
            );
        }
    }

    /**
     * The type next to a reference to a definition without a type which describes its object values is checked, like
     * the type of a property without the reference: the type was dropped, every value passed. A type without object
     * excludes the object values the definition describes, an object fails the type check like any other value of
     * another type. A type list with object keeps the class of the definition for the object values.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testTypeNextToAReferenceToAnObjectDescribingDefinitionIsChecked(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'TypeNextToAReferenceToAnObjectDescribingDefinition.json',
            $configuration,
        );

        $object = new $className([
            'string' => 'ab',
            'nullableString' => null,
            'objectOrString' => ['name' => 'n'],
            'arrayOrObject' => [1],
        ]);
        $this->assertSame('ab', $object->getString());
        $this->assertNull($object->getNullableString());
        $this->assertSame('n', $object->getObjectOrString()->getName());
        $this->assertSame([1], $object->getArrayOrObject());

        $object = new $className([
            'nullableString' => 'cd',
            'objectOrString' => 'ef',
            'arrayOrObject' => ['a' => 1, 'b' => 2],
        ]);
        $this->assertSame('cd', $object->getNullableString());
        $this->assertSame('ef', $object->getObjectOrString());
        $this->assertIsObject($object->getArrayOrObject());

        // the implicit null of an optional property passes the type check, see the test without implicit null
        $object = new $className(['string' => null, 'objectOrString' => null]);
        $this->assertNull($object->getString());
        $this->assertNull($object->getObjectOrString());

        $rejections = [
            [
                ['string' => 5],
                InvalidTypeException::class,
                "Invalid type for 'string': requires 'string', got 'integer'",
            ],
            [
                ['string' => ['name' => 'n']],
                InvalidTypeException::class,
                "Invalid type for 'string': requires 'string', got 'object'",
            ],
            [['string' => 'a'], MinLengthException::class, "Value for 'string' must not be shorter than 2"],
            [
                ['nullableString' => 5],
                InvalidTypeException::class,
                "Invalid type for 'nullableString': requires ['string', 'null'], got 'integer'",
            ],
            [
                ['nullableString' => ['name' => 'n']],
                InvalidTypeException::class,
                "Invalid type for 'nullableString': requires ['string', 'null'], got 'object'",
            ],
            [
                ['objectOrString' => 5],
                InvalidTypeException::class,
                "Invalid type for 'objectOrString': requires ['object', 'string'], got 'integer'",
            ],
            [
                ['objectOrString' => ['name' => 1]],
                NestedObjectException::class,
                <<<'MSG'
                Invalid nested object for property 'objectOrString':
                  - Invalid type for 'name': requires 'string', got 'integer'
                MSG,
            ],
            [
                ['arrayOrObject' => 'ab'],
                InvalidTypeException::class,
                "Invalid type for 'arrayOrObject': requires ['array', 'object'], got 'string'",
            ],
            [
                ['arrayOrObject' => ['a' => 1]],
                NestedObjectException::class,
                <<<'MSG'
                Invalid nested object for property 'arrayOrObject':
                  - Provided object for '%class%' must not contain less than 2 properties
                MSG,
            ],
        ];

        foreach ($rejections as [$input, $exceptionClass, $message]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                $input,
                $this->getExpectedExceptionClass($configuration, $exceptionClass),
                $message,
            );
        }
    }

    /**
     * A type list with object next to a reference to a definition without a type which consists of a composition: the
     * class of the object variant validates the composition on the data of an object, the composition of the property
     * validates the other values. Passing the model of the object variant to the composition of the property ended
     * every object value in a TypeError.
     *
     * The class name inside the messages carries a run-specific suffix.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testTypeListNextToAReferenceToACompositionDefinitionValidatesTheObjects(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'TypeListNextToAReferenceToACompositionDefinition.json',
            $configuration,
        );

        $object = new $className([
            'objectOrInteger' => ['a' => 1],
            'nullableObject' => ['b' => 2],
            'conditionalObject' => ['a' => 1, 'b' => 2],
            'withProperties' => ['a' => 'x'],
        ]);
        $this->assertIsObject($object->getObjectOrInteger());
        $this->assertIsObject($object->getNullableObject());
        $this->assertIsObject($object->getConditionalObject());
        $this->assertSame('x', $object->getWithProperties()->getA());

        $object = new $className([
            'objectOrInteger' => 3,
            'nullableObject' => null,
            'conditionalObject' => ['c' => 1],
            'withProperties' => null,
        ]);
        $this->assertSame(3, $object->getObjectOrInteger());
        $this->assertNull($object->getNullableObject());
        $this->assertIsObject($object->getConditionalObject());
        $this->assertNull($object->getWithProperties());

        $rejections = [
            [
                ['objectOrInteger' => ['c' => 1]],
                NestedObjectException::class,
                <<<'MSG'
                Invalid nested object for property 'objectOrInteger':
                  - Invalid value for '%class%' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Missing required value for 'a'
                      - Composition element #2: Failed
                        * Missing required value for 'b'
                MSG,
            ],
            [
                ['objectOrInteger' => 'x'],
                InvalidTypeException::class,
                "Invalid type for 'objectOrInteger': requires ['object', 'int'], got 'string'",
            ],
            [
                ['nullableObject' => ['c' => 1]],
                NestedObjectException::class,
                <<<'MSG'
                Invalid nested object for property 'nullableObject':
                  - Invalid value for '%class%' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Missing required value for 'a'
                      - Composition element #2: Failed
                        * Missing required value for 'b'
                MSG,
            ],
            [
                ['conditionalObject' => ['a' => 1]],
                NestedObjectException::class,
                <<<'MSG'
                Invalid nested object for property 'conditionalObject':
                  - Invalid value for '%class%' declined by conditional composition constraint
                      - Condition: Valid
                      - Conditional branch failed:
                        * Missing required value for 'b'
                MSG,
            ],
            [
                ['withProperties' => ['c' => 1]],
                NestedObjectException::class,
                <<<'MSG'
                Invalid nested object for property 'withProperties':
                  - Invalid value for '%class%' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Missing required value for 'a'
                      - Composition element #2: Failed
                        * Missing required value for 'b'
                MSG,
            ],
            [
                ['withProperties' => ['a' => 1]],
                NestedObjectException::class,
                <<<'MSG'
                Invalid nested object for property 'withProperties':
                  - Invalid type for 'a': requires 'string', got 'integer'
                MSG,
            ],
        ];

        foreach ($rejections as [$input, $exceptionClass, $message]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                $input,
                $this->getExpectedExceptionClass($configuration, $exceptionClass),
                $message,
            );
        }
    }

    /**
     * Without implicit null an optional property rejects a null its type next to the reference doesn't declare.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testTypeNextToAReferenceToAnObjectDescribingDefinitionRejectsNullWithoutImplicitNull(): void
    {
        $className = $this->generateClassFromFile(
            'TypeNextToAReferenceToAnObjectDescribingDefinition.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
            implicitNull: false,
        );

        $this->assertNull((new $className(['nullableString' => null]))->getNullableString());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['string' => null],
            InvalidTypeException::class,
            "Invalid type for 'string': requires 'string', got 'NULL'",
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['objectOrString' => null],
            InvalidTypeException::class,
            "Invalid type for 'objectOrString': requires ['object', 'string'], got 'NULL'",
        );
    }

    /**
     * The items a referenced definition evaluates count for an unevaluatedItems next to the reference, per schema
     * object: the tuple of the definition, its additionalItems and `items: true` (no validator, read from the JSON of
     * the definition). Reading the schema next to the reference only was rejected: it rejected every item of the
     * tuple of the definition. Tuples need the tuple form of `items` (up to Draft 2019-09).
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09, until: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsNextToAReferenceSeesTheItemsOfTheReferencedTuple(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('SiblingUnevaluatedItemsOfAReferencedTuple.json', $configuration);

        $object = new $className([
            'typedReference' => ['a', 'b'],
            'untypedReferenceWithSiblingTuple' => ['a', 'b'],
            'referencedAdditionalItems' => ['a', 1, true],
            'referencedItemsTrue' => [1, 'a'],
        ]);
        $this->assertSame(['a', 'b'], $object->getTypedReference());
        $this->assertSame(['a', 'b'], $object->getUntypedReferenceWithSiblingTuple());
        $this->assertSame(['a', 1, true], $object->getReferencedAdditionalItems());
        $this->assertSame([1, 'a'], $object->getReferencedItemsTrue());

        foreach (['typedReference', 'untypedReferenceWithSiblingTuple'] as $property) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => ['a', 'b', 'c']],
                $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
                "Provided JSON for '$property' contains not allowed unevaluated items [#2]",
            );
        }
    }

    /**
     * The items matched by the contains of a referenced definition count for an unevaluatedItems next to the
     * reference (Draft 2020-12 on, Draft 2019-09 gives contains no annotation).
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    #[DataProvider('validationMethodDataProvider')]
    public function testUnevaluatedItemsNextToAReferenceSeesTheItemsMatchedByTheReferencedContains(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('SiblingUnevaluatedItemsOfAReferencedContains.json', $configuration);

        $this->assertSame(['a', 'b'], (new $className(['tags' => ['a', 'b']]))->getTags());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['tags' => ['a', 1]],
            $this->getExpectedExceptionClass($configuration, UnevaluatedItemsException::class),
            "Provided JSON for 'tags' contains not allowed unevaluated items [#1]",
        );
    }

    // -------------------------------------------------------------------------
    // Property-level object×object merge (Draft 2019-09+)
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: a property-level {$ref→object, properties: {city}} merges into a single
     * nested class containing all properties from the ref (street, zip) and the sibling (city).
     * Both 'street' (from ref) and 'city' (from sibling required) must be present, the validation
     * of both sides is enforced in the merged class.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testPropertyLevelObjectRefAndSiblingPropertiesMerged(): void
    {
        $className = $this->generateClassFromFile(
            'PropertyLevelObjectMerge.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        // supplying zip fills that property from the ref side of the merged class
        $address = (new $className(['address' => ['street' => 'Oak Ave', 'zip' => 10115, 'city' => 'Berlin']]))
            ->getAddress();
        $this->assertSame('Oak Ave', $address->getStreet());
        $this->assertSame(10115, $address->getZip());
        $this->assertSame('Berlin', $address->getCity());

        // The collected errors of a missing required property include the type check of the missing value
        $rejections = [
            'missing required street from ref' => [
                ['city' => 'Berlin'],
                <<<'MSG'
                Invalid nested object for property 'address':
                  - Missing required value for 'street'
                  - Invalid type for 'street': requires 'string', got 'NULL'
                MSG,
            ],
            'missing required city from sibling' => [
                ['street' => 'Main St'],
                <<<'MSG'
                Invalid nested object for property 'address':
                  - Missing required value for 'city'
                  - Invalid type for 'city': requires 'string', got 'NULL'
                MSG,
            ],
            'missing both required properties' => [
                [],
                <<<'MSG'
                Invalid nested object for property 'address':
                  - Missing required value for 'city'
                  - Invalid type for 'city': requires 'string', got 'NULL'
                  - Missing required value for 'street'
                  - Invalid type for 'street': requires 'string', got 'NULL'
                MSG,
            ],
            'invalid zip type from ref' => [
                ['street' => 'Main St', 'city' => 'Berlin', 'zip' => 'ABC'],
                <<<'MSG'
                Invalid nested object for property 'address':
                  - Invalid type for 'zip': requires 'int', got 'string'
                MSG,
            ],
        ];

        foreach ($rejections as [$addressData, $message]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['address' => $addressData],
                ErrorRegistryException::class,
                $message,
            );
        }

        $object = new $className(['address' => ['street' => 'Main St', 'city' => 'Berlin']]);

        $address = $object->getAddress();
        $this->assertSame('Main St', $address->getStreet());
        $this->assertNull($address->getZip());
        $this->assertSame('Berlin', $address->getCity());

        // Properties from the ref keep their definition pointers; properties from the sibling
        // keep the authored property-path pointer. None should contain /allOf/N.
        $this->assertPropertyHasJsonPointer(
            $address,
            'street',
            '/definitions/location/properties/street',
        );
        $this->assertPropertyHasJsonPointer(
            $address,
            'zip',
            '/definitions/location/properties/zip',
        );
        $this->assertPropertyHasJsonPointer(
            $address,
            'city',
            '/properties/address/properties/city',
        );
    }

    // -------------------------------------------------------------------------
    // Property-level object×object merge with colliding property name (Draft 2019-09+)
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: when a property-level $ref→object and sibling 'properties' both declare
     * a property with the same name ('street'), they are merged with allOf semantics. The
     * result is a class that enforces both the ref's type constraint (string) and the sibling's
     * additional constraints (minLength: 3).
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testPropertyLevelObjectMergeWithCollidingPropertyName(): void
    {
        $className = $this->generateClassFromFile(
            'PropertyLevelObjectCollision.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        $object = new $className(['address' => ['street' => 'Oak', 'city' => 'Berlin']]);

        $address = $object->getAddress();
        $this->assertSame('Oak', $address->getStreet());
        $this->assertNull($address->getZip());
        $this->assertSame('Berlin', $address->getCity());

        // 'AB' is 2 chars — violates sibling minLength: 3
        $this->expectException(ErrorRegistryException::class);
        $this->expectExceptionMessage(
            <<<'MSG'
            Invalid nested object for property 'address':
              - Value for 'street' must not be shorter than 3
            MSG,
        );

        new $className(['address' => ['street' => 'AB', 'city' => 'Berlin']]);
    }

    /**
     * Draft 2019-09+: when the colliding property's type narrows (ref: number, sibling:
     * integer), both the narrowed type itself and the ref's own range constraint (minimum: 0)
     * must still be enforced — narrowing must not silently drop constraints the ref side
     * declared. The narrowed type must also be reflected in the generated getter's type hint.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testPropertyLevelObjectCollisionTypeNarrowingPreservesRefConstraints(): void
    {
        $className = $this->generateClassFromFile('PropertyLevelObjectCollisionTypeNarrowing.json');

        $object = new $className(['address' => ['zip' => 5]]);
        $address = $object->getAddress();
        $this->assertSame(5, $address->getZip());

        // the merged getter is typed as the narrowed integer, not the ref's original number
        $this->assertSame(['int', 'null'], $this->getReturnTypeNames($address, 'getZip'));

        // float not accepted after narrowing to integer — checked here (not test-ending) so the
        // ref's minimum constraint can still be asserted below on the same generated class
        try {
            new $className(['address' => ['zip' => 1.5]]);
            $this->fail('Expected a ValidationException for a float value after integer narrowing');
        } catch (ValidationException $exception) {
            $this->assertSame(
                <<<'MESSAGE'
                Invalid nested object for property 'address':
                  - Invalid type for 'zip': requires 'int', got 'double'
                MESSAGE,
                $exception->getMessage(),
            );
        }

        // the ref's minimum: 0 constraint is preserved after the integer narrowing above
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(
            <<<'MESSAGE'
            Invalid nested object for property 'address':
              - Value for 'zip' must not be smaller than 0
            MESSAGE,
        );

        new $className(['address' => ['zip' => -1]]);
    }

    // -------------------------------------------------------------------------
    // Structural siblings require $ref to resolve to object — SchemaException
    // -------------------------------------------------------------------------

    /**
     * Draft 2019-09+: when a property-level schema has structural sibling keywords
     * ('properties') alongside a $ref that resolves to a non-object type (string),
     * schema generation must fail with a SchemaException: these are contradictory constraints.
     * A reference to a definition without a type is no contradiction, see
     * testObjectKeywordsNextToAReferenceToADefinitionWithoutTypeDescribeTheObjectValues().
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testPropertyLevelStructuralSiblingWithNonObjectRefThrowsSchemaException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            '/^' . preg_quote("Property 'person' in file ", '/') . '.+\.json'
                . preg_quote(
                    ": sibling structural object keywords ('properties', 'required', …) require the \$ref to resolve to"
                        . ' an object, but it resolved to a non-object type',
                    '/',
                )
                . '$/',
        );

        $this->generateClassFromFile('PropertyLevelStructuralSiblingNonObjectRef.json');
    }

    // -------------------------------------------------------------------------
    // Property-level object ref with structural siblings — Draft 07 ignores siblings
    // -------------------------------------------------------------------------

    /**
     * Draft 07: sibling 'properties' and 'required' are silently ignored. The generated property
     * uses only the $ref's schema — so 'city' does not exist on the address object, and only
     * 'street' (from the ref) is required.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    public function testPropertyLevelObjectDraft07SiblingPropertiesIgnored(): void
    {
        $className = $this->generateClassFromFile('PropertyLevelObjectMerge.json');

        // Only the ref's properties exist: street (required), zip (optional). No city.
        $object = new $className(['address' => ['street' => 'Main St']]);

        $address = $object->getAddress();
        $this->assertSame('Main St', $address->getStreet());
        $this->assertNull($address->getZip());
        $this->assertFalse(method_exists($address, 'getCity'));

        // 'street' is still required (from the ref) even when siblings are ignored.
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['address' => ['city' => 'Berlin']],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'address':
              - Missing required value for 'street'
            MSG,
        );
    }

    /**
     * Draft 07 ignores every keyword next to a reference, also next to a reference to a definition without a type:
     * the property is the definition alone. Draft 2019-09 applies them, see
     * testSiblingsOfAReferenceToADefinitionWithoutTypeAreApplied which runs the same schema.
     */
    #[ApplicableDrafts(until: JsonSchemaDraft::DRAFT_07)]
    #[DataProvider('validationMethodDataProvider')]
    public function testSiblingsOfAReferenceToADefinitionWithoutTypeAreIgnoredInDraft07(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('SiblingsOfAReferenceToAnUntypedDefinition.json', $configuration);

        // The type, maxItems, maxLength and enum next to the references don't apply
        $object = new $className([
            'siblingWithoutType' => ['a', 'b', 'c'],
            'siblingWithType' => 'x',
            'siblingWithTypeList' => 5,
            'siblingWithObjectType' => 'x',
            'siblingWithObjectTypeList' => ['a', 'b', 'c'],
            'siblingEnum' => 'xyz',
        ]);
        $this->assertSame(['a', 'b', 'c'], $object->getSiblingWithoutType());
        $this->assertSame('x', $object->getSiblingWithType());
        $this->assertSame(5, $object->getSiblingWithTypeList());
        $this->assertSame('x', $object->getSiblingWithObjectType());
        $this->assertSame(['a', 'b', 'c'], $object->getSiblingWithObjectTypeList());
        $this->assertSame('xyz', $object->getSiblingEnum());

        // The keywords of the definitions apply
        $rejections = [
            [
                ['siblingWithoutType' => []],
                MinItemsException::class,
                "Array 'siblingWithoutType' must not contain less than 1 items",
            ],
            [
                ['siblingWithType' => []],
                MinItemsException::class,
                "Array 'siblingWithType' must not contain less than 1 items",
            ],
            [
                ['siblingWithObjectType' => []],
                MinItemsException::class,
                "Array 'siblingWithObjectType' must not contain less than 1 items",
            ],
            [
                ['siblingEnum' => 'a'],
                MinLengthException::class,
                "Value for 'siblingEnum' must not be shorter than 2",
            ],
        ];

        foreach ($rejections as [$input, $exceptionClass, $message]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                $input,
                $this->getExpectedExceptionClass($configuration, $exceptionClass),
                $message,
            );
        }
    }

    // -------------------------------------------------------------------------
    // The referenced schema's object-level validators survive the merge (Draft 2019-09+)
    // -------------------------------------------------------------------------

    /**
     * A chain of references in which the middle link adds siblings of its own: the root references `middle`, which
     * references `inner`. `middle` is built through the sibling merge, and the root's base-level reference only passes
     * on what `middle` carries. Every object-level constraint of `inner` (here its `patternProperties` and its
     * `minProperties`) has to survive that, as it does for a single-hop reference; both were silently dropped, so an
     * instance violating them was accepted.
     *
     * The class name inside the messages carries a run-specific suffix.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testChainedRefRetainsTheObjectConstraintsOfTheInnerSchema(): void
    {
        $className = $this->generateClassFromFile(
            'ChainedRefObjectConstraints.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $accepted = ['p_1' => 'ok', 'a' => 'x'];
        $this->assertSame($accepted, (new $className($accepted))->meta()->rawInput());

        try {
            new $className(['p_1' => 123, 'a' => 'x']);
            $this->fail('A value violating the pattern of the inner schema must be rejected');
        } catch (InvalidPatternPropertiesException $exception) {
            $this->assertMatchesRegularExpression(
                <<<'MSG'
                /^Provided JSON for '\S+' contains invalid pattern properties
                  - invalid property 'p_1' matching pattern '\^p_'
                    \* Invalid type for 'pattern property': requires 'string', got 'integer'$/
                MSG,
                $exception->getMessage(),
            );
        }

        $this->expectException(MinPropertiesException::class);
        $this->expectExceptionMessageMatches(
            "/^Provided object for '\S+' must not contain less than 2 properties$/",
        );

        new $className(['a' => 'x']);
    }

    /**
     * The composition of the referenced schema is one of its base validators too. Reached through a property-level
     * reference with a sibling `properties`, the merged class lost it: without the `allOf` branch requiring `x` an
     * object lacking `x` was accepted.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testPropertyLevelRefToCompositionRetainsTheCompositionAfterTheMerge(): void
    {
        $className = $this->generateClassFromFile(
            'RefToCompositionWithSiblings.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $accepted = ['nested' => ['x' => 'a', 'y' => 's']];
        $this->assertSame($accepted, (new $className($accepted))->meta()->rawInput());

        $this->expectException(NestedObjectException::class);
        $this->expectExceptionMessageMatches(<<<'MSG'
        /^Invalid nested object for property 'nested':
          - Invalid value for '\S+' declined by composition constraint
              Requires to match all composition elements but matched 0 elements
              - Composition element #1: Failed
                \* Missing required value for 'x'$/
        MSG);

        new $className(['nested' => ['y' => 's']]);
    }

    /**
     * A definition without a type which describes an object keeps its compositions on its property as well, as they
     * may validate a value which isn't an object. The property holds the model of the class of the definition for an
     * object value, the class validates the compositions on the provided data: passing the model to the compositions
     * of the property ended every object value in a TypeError, with and without keywords next to the reference.
     *
     * The class name inside the messages carries a run-specific suffix.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testCompositionsOfAnObjectDefinitionWithoutTypeAreValidatedByTheClassNextToOtherKeywords(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile('RefToCompositionWithoutTypeWithSiblings.json', $configuration);

        $object = new $className([
            'plainReference' => ['a' => 'x'],
            'typedReference' => ['a' => 'y'],
            'referenceNextToObjectKeyword' => ['a' => 'z'],
        ]);
        $this->assertSame('x', $object->getPlainReference()->getA());
        $this->assertSame('y', $object->getTypedReference()->getA());
        $this->assertSame('z', $object->getReferenceNextToObjectKeyword()->getA());

        // A value which isn't an object is validated by the compositions of the property: `required` doesn't apply
        // to it, the `not` rejects it
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['plainReference' => 5],
            $this->getExpectedExceptionClass($configuration, NotException::class),
            <<<'MSG'
            Invalid value for 'plainReference' declined by composition constraint
              Requires to match none composition element but matched 1 element
              - Composition element #1: Valid
            MSG,
        );

        foreach (['plainReference', 'typedReference', 'referenceNextToObjectKeyword'] as $propertyName) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => ['b' => 1]],
                $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
                $configuration->collectErrors()
                    ? <<<MSG
                    Invalid nested object for property '$propertyName':
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match all composition elements but matched 0 elements
                          - Composition element #1: Failed
                            * Missing required value for 'a'
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match none composition element but matched 1 element
                          - Composition element #1: Valid
                    MSG
                    : <<<MSG
                    Invalid nested object for property '$propertyName':
                      - Invalid value for '%class%' declined by composition constraint
                          Requires to match all composition elements but matched 0 elements
                          - Composition element #1: Failed
                            * Missing required value for 'a'
                    MSG,
            );
        }
    }

    /**
     * The compositions of a definition without a type which deny a value (a `not`, a `false` branch, `not: true`)
     * validate the objects of the class of the keywords next to the reference. Whether the value is provided is decided
     * for the property the composition validates in the class: the object itself is always provided. Deciding it for
     * the referencing property when the composition was built was rejected: the class looked up a key named like the
     * property inside the object, took the object for absent and skipped the denial.
     *
     * The class name inside the messages carries a run-specific suffix.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testNegationsOfAnUntypedDefinitionNextToObjectKeywordsValidateTheObject(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'NegationsOfAnUntypedDefinitionNextToObjectKeywords.json',
            $configuration,
        );

        $object = new $className([
            'withoutB' => ['a' => 1, 'c' => 2],
            'falseOrC' => ['a' => 1, 'c' => 2],
            'exactlyFalseOrC' => ['a' => 1, 'c' => 2],
        ]);
        $this->assertIsObject($object->getWithoutB());
        $this->assertIsObject($object->getFalseOrC());
        $this->assertIsObject($object->getExactlyFalseOrC());

        // An absent optional property isn't validated, the denying definitions accept it
        $this->assertNull((new $className([]))->getNothing());

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['withoutB' => ['a' => 1, 'b' => 2]],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'withoutB':
              - Invalid value for '%class%' declined by composition constraint
                  Requires to match none composition element but matched 1 element
                  - Composition element #1: Valid
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['falseOrC' => ['a' => 1, 'b' => 2]],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'falseOrC':
              - Invalid value for '%class%' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Value for '%class%' is not allowed
                  - Composition element #2: Failed
                    * Missing required value for 'c'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['exactlyFalseOrC' => ['a' => 1, 'b' => 2]],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'exactlyFalseOrC':
              - Invalid value for '%class%' declined by composition constraint
                  Requires to match one composition element but matched 0 elements
                  - Composition element #1: Failed
                    * Value for '%class%' is not allowed
                  - Composition element #2: Failed
                    * Missing required value for 'c'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['nothing' => ['a' => 1, 'b' => 2]],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'nothing':
              - Invalid value for '%class%' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Value for '%class%' is not allowed
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['notAnything' => ['a' => 1, 'b' => 2]],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'notAnything':
              - Invalid value for '%class%' declined by composition constraint
                  Requires to match none composition element but matched 1 element
                  - Composition element #1: Valid
            MSG,
        );
    }

    /**
     * The merged class of the object keywords next to a reference is named like the property, the merged class of a
     * definition consisting of a composition like the definition: a property `x` and a definition `x` got the same
     * class name and the generation failed ("already exists"). The class names are kept: the suffix the test case
     * appends to every class name would hide the collision.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testPropertyAndCompositionDefinitionNamedAlikeGetClassesOfTheirOwn(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'PropertyAndCompositionDefinitionNamedAlike.json',
            $configuration,
            originalClassNames: true,
        );

        $object = new $className(['x' => ['a' => 'first', 't' => 'second'], 'other' => ['q' => 'third']]);
        $this->assertSame('first', $object->getX()->getA());
        $this->assertSame('second', $object->getX()->getT());
        $this->assertSame('third', $object->getOther()->getQ());
        $this->assertNotSame(get_class($object->getX()), get_class($object->getOther()));

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['x' => ['a' => 1]],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'x':
              - Invalid type for 'a': requires 'string', got 'integer'
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['other' => ['r' => 1]],
            $this->getExpectedExceptionClass($configuration, AnyOfException::class),
            $configuration->collectErrors()
                ? <<<'MSG'
                Invalid value for 'other' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Missing required value for 'p'
                    * Invalid type for 'p': requires 'string', got 'NULL'
                  - Composition element #2: Failed
                    * Missing required value for 'q'
                    * Invalid type for 'q': requires 'string', got 'NULL'
                MSG
                : <<<'MSG'
                Invalid value for 'other' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Missing required value for 'p'
                  - Composition element #2: Failed
                    * Missing required value for 'q'
                MSG,
        );
    }

    /**
     * A property which is declared identically on the root and in a composition branch: the object keywords or the
     * composition next to the reference were merged into a class for each declaration, both classes got the same name
     * and the generation failed ("already exists"). The declarations share one class, like identical declarations
     * without a reference. The class names are kept: the suffix the test case appends to every class name would hide
     * the collision.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testIdenticalReferenceSiblingsInACompositionBranchShareOneClass(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'IdenticalReferenceSiblingsInACompositionBranch.json',
            $configuration,
            originalClassNames: true,
        );

        $object = new $className([
            'keywords' => ['a' => 'first', 'b' => 1],
            'composition' => ['a' => 'second'],
            'untyped' => ['b' => 2, 'd' => 'third'],
            'untypedObject' => ['b' => 3, 'e' => 'fourth'],
        ]);
        $this->assertSame('first', $object->getKeywords()->getA());
        $this->assertSame(1, $object->getKeywords()->getB());
        $this->assertSame('second', $object->getComposition()->getA());
        $this->assertSame(2, $object->getUntyped()->getB());
        $this->assertSame(3, $object->getUntypedObject()->getB());

        // neither the definition nor the keywords next to the reference apply to a value which is no object
        $this->assertSame(4, (new $className(['untyped' => 4]))->getUntyped());

        // the second branch accepts the object: only the declaration on the root rejects it
        $rejections = [
            // the keywords next to the reference and the ones of the definition
            [['keywords' => ['b' => 'x']], "Invalid type for 'b': requires 'int', got 'string'", 'keywords'],
            [['keywords' => ['a' => 1]], "Invalid type for 'a': requires 'string', got 'integer'", 'keywords'],
            [['composition' => ['a' => 1]], "Invalid type for 'a': requires 'string', got 'integer'", 'composition'],
            [['untyped' => ['b' => 'x', 'd' => 1]], "Invalid type for 'b': requires 'int', got 'string'", 'untyped'],
            [
                ['untypedObject' => ['b' => 'x', 'e' => 1]],
                "Invalid type for 'b': requires 'int', got 'string'",
                'untypedObject',
            ],
        ];

        foreach ($rejections as [$input, $error, $propertyName]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                $input + ['z' => 1],
                $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
                <<<MSG
                Invalid nested object for property '$propertyName':
                  - $error
                MSG,
            );
        }

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['composition' => ['c' => 1], 'z' => 1],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'composition':
              - Invalid value for '%class%' declined by composition constraint
                  Requires to match none composition element but matched 1 element
                  - Composition element #1: Valid
            MSG,
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['untyped' => ['b' => 1], 'z' => 1],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'untyped':
              - Invalid value for '%class%' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Missing required value for 'd'
                  - Composition element #2: Failed
                    * Missing required value for 'e'
            MSG,
        );
    }

    /**
     * The same reference next to the same keywords leads to different definitions in two files. The properties must not
     * share one class (see testIdenticalReferenceSiblingsInACompositionBranchShareOneClass()): the object of one file
     * would be validated against the definition of the other one. Before identical declarations shared a class, the
     * generation failed ("already exists").
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testIdenticalReferenceSiblingsOfDifferentFilesGetClassesOfTheirOwn(): void
    {
        $this->generateDirectory(
            'IdenticalReferenceSiblingsOfDifferentFiles',
            (new GeneratorConfiguration())
                ->setNamespacePrefix('IdenticalReferenceSiblingsOfDifferentFiles')
                ->setCollectErrors(false),
        );

        $className = "\\{$this->lastGeneratedNamespacePrefix}\\Main";

        $object = new $className([
            'setting' => ['b' => 1, 'a' => 1],
            'imported' => ['setting' => ['b' => 2, 'c' => 1]],
        ]);
        $this->assertSame(1, $object->getSetting()->getB());
        $this->assertSame(2, $object->getImported()->getSetting()->getB());
        $this->assertNotSame(get_class($object->getSetting()), get_class($object->getImported()->getSetting()));

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['setting' => ['c' => 1]],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'setting':
              - Invalid value for '%class%' declined by composition constraint
                  Requires to match at least one composition element
                  - Composition element #1: Failed
                    * Missing required value for 'a'
                  - Composition element #2: Failed
                    * Missing required value for 'd'
            MSG,
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['imported' => ['setting' => ['a' => 1]]],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'imported':
              - Invalid nested object for property 'setting':
                  - Invalid value for '%class%' declined by composition constraint
                      Requires to match at least one composition element
                      - Composition element #1: Failed
                        * Missing required value for 'c'
                      - Composition element #2: Failed
                        * Missing required value for 'e'
            MSG,
        );
    }

    /**
     * A composition next to a reference which names a property of the definition again, without its type: the property
     * of the branch was registered in the merged class before the one of the definition, which lost its checks in the
     * merge, so every value was accepted. The checks apply as if the definition was written inline, also if the branch
     * which names the property doesn't match.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testCompositionNextToAReferenceKeepsTheChecksOfAPropertyItNamesAgain(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'CompositionNamingAPropertyOfTheReferenceAgain.json',
            $configuration,
        );

        foreach (['allOf', 'anyOf', 'oneOf', 'conditional', 'withObjectType'] as $propertyName) {
            $getter = 'get' . ucfirst($propertyName);
            $this->assertSame('abc', (new $className([$propertyName => ['name' => 'abc']]))->$getter()->getName());
            $this->assertSame(
                'string',
                $this->getReturnTypeNames((new $className([$propertyName => []]))->$getter(), 'getName')[0],
                $propertyName,
            );

            foreach ($this->getRejectedNames() as [$data, $violation]) {
                $this->assertInstantiationFailsWithMessage(
                    $className,
                    [$propertyName => $data],
                    $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
                    <<<MSG
                    Invalid nested object for property '$propertyName':
                      - $violation
                    MSG,
                );
            }
        }

        // the first branch matches, the one naming the property again doesn't have to
        $this->assertSame(
            'abcd',
            (new $className(['anyOf' => ['nick' => 1, 'name' => 'abcd']]))->getAnyOf()->getName(),
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['anyOf' => ['nick' => 1, 'name' => 'a']],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'anyOf':
              - Value for 'name' must not be shorter than 2
            MSG,
        );

        // a branch which declares the type: the keywords which apply to every type are kept as well, a number is
        // narrowed to the integer of the branch
        $narrowed = (new $className(['narrowed' => ['size' => 'small', 'age' => 2.0]]))->getNarrowed();
        $this->assertSame('small', $narrowed->getSize());
        $this->assertSame(2, $narrowed->getAge());

        foreach (
            [
                [
                    ['size' => 'tiny'],
                    'Value for \'size\' must be one of ["small","large",null], got "tiny"',
                ],
                [['age' => 0], "Value for 'age' must not be smaller than 1"],
            ] as [$data, $violation]
        ) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['narrowed' => $data],
                $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
                <<<MSG
                Invalid nested object for property 'narrowed':
                  - $violation
                MSG,
            );
        }

        // the compositions narrow the properties of their own class, not the ones of the definition
        $named = (new $className(['nameRequired' => ['name' => 'abc']]))->getNameRequired();
        $this->assertSame(['string'], $this->getReturnTypeNames($named, 'getName'));
        $this->assertSame(['int', 'null'], $this->getReturnTypeNames($named, 'getAge'));

        $plain = (new $className(['plain' => ['age' => 2.5]]))->getPlain();
        $this->assertSame(['string', 'null'], $this->getReturnTypeNames($plain, 'getName'));
        $this->assertSame(['float', 'null'], $this->getReturnTypeNames($plain, 'getAge'));
        $this->assertNull($plain->getName());
        $this->assertSame(2.5, $plain->getAge());
        $this->assertSame(
            ['/definitions/person/properties/name'],
            array_map(
                static fn(ReflectionAttribute $attribute): string => $attribute->getArguments()[0],
                (new ReflectionClass($plain))->getProperty('name')->getAttributes(JsonPointer::class),
            ),
        );
    }

    /**
     * The same for a definition which consists of a reference next to other keywords and leads back to itself: its
     * class is requested again while the keywords are processed and must not be completed before them. The class names
     * are kept: the suffix the test case appends to every class name would give each request a class of its own.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testCompositionNextToARecursiveReferenceKeepsTheChecksOfAPropertyItNamesAgain(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'CompositionNamingAPropertyOfTheReferenceAgain.json',
            $configuration,
            originalClassNames: true,
        );

        $node = (new $className(['recursive' => ['name' => 'abc', 'children' => [['name' => 'ab']]]]))->getRecursive();
        $this->assertSame('abc', $node->getName());
        $this->assertSame('ab', $node->getChildren()[0]->getName());

        foreach ($this->getRejectedNames() as [$data, $violation]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                ['recursive' => ['children' => [$data]]],
                $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
                <<<MSG
                Invalid nested object for property 'recursive':
                  - Invalid items in array 'children':
                      - invalid item #0
                        * $violation
                MSG,
            );
        }

        $this->assertSame($node::class, $node->getChildren()[0]::class);
    }

    /**
     * The counterpart for a reference at the root of a schema, whose class takes over the definition itself.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testCompositionNextToARootReferenceKeepsTheChecksOfAPropertyItNamesAgain(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'CompositionNamingAPropertyOfTheRootReferenceAgain.json',
            $configuration,
        );

        $object = new $className(['name' => 'abc', 'size' => 'small', 'age' => 2.0]);
        $this->assertSame('abc', $object->getName());
        $this->assertSame('small', $object->getSize());
        $this->assertSame(2, $object->getAge());

        foreach (
            [
                ...$this->getRejectedNames(),
                [
                    ['size' => 'tiny'],
                    'Value for \'size\' must be one of ["small","large",null], got "tiny"',
                ],
                [['age' => 0], "Value for 'age' must not be smaller than 1"],
            ] as [$data, $message]
        ) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                $data,
                $configuration->collectErrors() ? ErrorRegistryException::class : ValidationException::class,
                $message,
            );
        }
    }

    /**
     * Names the definition of the fixtures excludes (a string with at least two characters), the composition next to
     * the reference only limits their length
     *
     * @return array{array<string, mixed>, string}[]
     */
    private function getRejectedNames(): array
    {
        return [
            [['name' => 'a'], "Value for 'name' must not be shorter than 2"],
            [['name' => 1], "Invalid type for 'name': requires 'string', got 'integer'"],
        ];
    }

    /**
     * A definition which references itself next to another keyword: the merged class of the reference took over the
     * definition while it was still being built. The properties declared after the reference, the property which holds
     * the reference and the object keywords of the definition were missing, so every value was accepted for them.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    #[DataProvider('validationMethodDataProvider')]
    public function testReferenceNextToOtherKeywordsInsideItsDefinitionTakesOverTheWholeDefinition(
        GeneratorConfiguration $configuration,
    ): void {
        $className = $this->generateClassFromFile(
            'ReferenceNextToOtherKeywordsInsideItsDefinition.json',
            $configuration,
            originalClassNames: true,
        );
        $parent = ['parent' => ['name' => 'parent']];

        // `unevaluated` accepts the properties of the definition and the ones next to the reference, `composed` takes
        // over the accessors of the definition, `linked` references itself without other keywords as well, `forest`
        // leads to the recursive definition by another definition
        $children = [['name' => 'first', 'children' => [['name' => 'second']]]];
        $propertyNames = ['tree', 'closed', 'shared', 'chain', 'unevaluated', 'linked', 'forest'];
        foreach ([...$propertyNames, 'composed'] as $propertyName) {
            $child = (new $className([$propertyName => ['children' => $children]] + $parent))
                ->{'get' . ucfirst($propertyName)}()
                ->getChildren()[0];

            $this->assertSame('first', $child->getName(), $propertyName);
            $this->assertSame('second', $child->getChildren()[0]->getName(), $propertyName);
        }

        foreach (['shared', 'chain', 'unevaluated', 'composed'] as $propertyName) {
            $child = (new $className([$propertyName => ['children' => [['size' => 3]]]] + $parent))
                ->{'get' . ucfirst($propertyName)}()
                ->getChildren()[0];

            $this->assertSame(3, $child->getSize(), $propertyName);
        }

        // a property declared after the reference, on the first and on the second level of the recursion
        foreach ($propertyNames as $propertyName) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => ['children' => [['name' => 1]]]] + $parent,
                $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
                <<<MSG
                Invalid nested object for property '$propertyName':
                  - Invalid items in array 'children':
                      - invalid item #0
                        * Invalid type for 'name': requires 'string', got 'integer'
                MSG,
            );
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$propertyName => ['children' => [['children' => [['name' => 1]]]]]] + $parent,
                $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
                <<<MSG
                Invalid nested object for property '$propertyName':
                  - Invalid items in array 'children':
                      - invalid item #0
                        * Invalid items in array 'children':
                          - invalid item #0
                            * Invalid type for 'name': requires 'string', got 'integer'
                MSG,
            );
        }

        // a property of the definition which references the definition without other keywords
        $this->assertSame(
            'next',
            (new $className(['linked' => ['children' => [['next' => ['name' => 'next']]]]] + $parent))
                ->getLinked()
                ->getChildren()[0]
                ->getNext()
                ->getName(),
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['linked' => ['children' => [['next' => ['name' => 1]]]]] + $parent,
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'linked':
              - Invalid items in array 'children':
                  - invalid item #0
                    * Invalid nested object for property 'next':
                      - Invalid type for 'name': requires 'string', got 'integer'
            MSG,
        );

        // an object keyword of the definition
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['closed' => ['children' => [['other' => 1]]]] + $parent,
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'closed':
              - Invalid items in array 'children':
                  - invalid item #0
                    * Provided JSON for '%class%' contains not allowed additional properties ['other']
            MSG,
        );
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['unevaluated' => ['children' => [['other' => 1]]]] + $parent,
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'unevaluated':
              - Invalid items in array 'children':
                  - invalid item #0
                    * Provided JSON for '%class%' contains not allowed unevaluated properties ['other']
            MSG,
        );

        // a required property outside the definition resolves the reference while the definition is being built
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['parent' => ['child' => ['name' => 1]]],
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'parent':
              - Invalid nested object for property 'child':
                  - Invalid type for 'name': requires 'string', got 'integer'
            MSG,
        );

        // the reference in the `not` matches a valid object only
        $this->assertInstanceOf($className, new $className(['negated' => ['child' => ['name' => 1]]] + $parent));
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['negated' => ['child' => ['name' => 'child']]] + $parent,
            $this->getExpectedExceptionClass($configuration, NotException::class),
            <<<'MSG'
            Invalid value for '%class%' declined by composition constraint
              Requires to match none composition element but matched 1 element
              - Composition element #1: Valid
            MSG,
        );

        // Two definitions which only reference each other never lead to an object definition the class could wait for.
        // The result of such a schema is undefined by the specification: only the own keywords of the definition are
        // asserted.
        $this->assertNotNull((new $className(['cycle' => ['a' => 1]] + $parent))->getCycle());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['cycle' => []] + $parent,
            $this->getExpectedExceptionClass($configuration, NestedObjectException::class),
            <<<'MSG'
            Invalid nested object for property 'cycle':
              - Provided object for '%class%' must not contain less than 1 properties
            MSG,
        );
    }

    /**
     * One definition used as a class of its own (`plain`) and, next to that, merged with sibling properties
     * (`nested`). The merge transfers the composition validator of the definition onto the merged class, so one
     * validator instance is rendered into two classes. The helper method it needs was registered on whichever class
     * was post-processed last, and the class of the plain usage called a method it did not define: its first valid
     * value ended in an Error.
     *
     * The class name inside the messages carries a run-specific suffix.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testReferencedCompositionStaysUsableAsAClassWhenItIsAlsoMergedWithSiblings(): void
    {
        $className = $this->generateClassFromFile(
            'RefToCompositionPlainAndMerged.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $plain = ['plain' => ['x' => 'a']];
        $this->assertSame($plain, (new $className($plain))->meta()->rawInput());

        $merged = ['nested' => ['x' => 'a', 'y' => 'b']];
        $this->assertSame($merged, (new $className($merged))->meta()->rawInput());

        try {
            new $className(['nested' => ['y' => 'b']]);
            $this->fail('The merged class has to enforce the composition of the referenced schema');
        } catch (NestedObjectException $exception) {
            $this->assertMatchesRegularExpression(
                <<<'MSG'
                /^Invalid nested object for property 'nested':
                  - Invalid value for '\S+' declined by composition constraint
                      Requires to match all composition elements but matched 0 elements
                      - Composition element #1: Failed
                        \* Missing required value for 'x'$/
                MSG,
                $exception->getMessage(),
            );
        }

        $this->expectException(NestedObjectException::class);
        $this->expectExceptionMessageMatches(<<<'MSG'
        /^Invalid nested object for property 'plain':
          - Invalid value for '\S+' declined by composition constraint
              Requires to match all composition elements but matched 0 elements
              - Composition element #1: Failed
                \* Missing required value for 'x'$/
        MSG);

        new $className(['plain' => ['y' => 'b']]);
    }

    /**
     * The base-level reference transfers the composition validator onto the referencing class in the same way, so
     * the same definition used as a class of its own next to it hit the same missing helper method.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testReferencedCompositionStaysUsableAsAClassWhenTheRootReferencesItToo(): void
    {
        $className = $this->generateClassFromFile(
            'RefToCompositionPlainAndBaseLevel.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $accepted = ['x' => 'a', 'plain' => ['x' => 'b']];
        $this->assertSame($accepted, (new $className($accepted))->meta()->rawInput());

        $this->expectException(NestedObjectException::class);
        $this->expectExceptionMessageMatches(<<<'MSG'
        /^Invalid nested object for property 'plain':
          - Invalid value for '\S+' declined by composition constraint
              Requires to match all composition elements but matched 0 elements
              - Composition element #1: Failed
                \* Missing required value for 'x'$/
        MSG);

        new $className(['x' => 'a', 'plain' => ['y' => 'b']]);
    }

    /**
     * Inputs for the two reference paths, with the exception each must raise (null: accepted). The referenced schema
     * constrains its `patternProperties`, `additionalProperties`, `minProperties` and `propertyNames`.
     *
     * @return array<string, array{array<string, mixed>, class-string<ValidationException>|null}>
     */
    public static function objectConstraintInputProvider(): array
    {
        return [
            // satisfies every constraint of the referenced schema
            'valid declared property and pattern match' => [['a' => 'x', 'p_1' => 'ok'], null],
            // the referenced schema requires two properties
            'too few properties' => [['a' => 'x'], MinPropertiesException::class],
            // `p_1` matches `^p_`, whose schema requires a string
            'pattern value violates its schema' => [
                ['a' => 'x', 'p_1' => 123],
                InvalidPatternPropertiesException::class,
            ],
            // an additional property has to be an integer
            'additional property violates its schema' => [
                ['a' => 'x', 'zz' => 'notint'],
                InvalidAdditionalPropertiesException::class,
            ],
            'additional property satisfies its schema' => [['a' => 'x', 'zz' => 5], null],
            // property names have to match `^[a-z_0-9]+$`
            'property name violates the pattern' => [
                ['a' => 'x', 'BAD-NAME' => 5],
                InvalidPropertyNamesException::class,
            ],
            // `c` is declared by the referencing schema only. The `additionalProperties` of the referenced schema
            // does not know it, so by the spec it is an additional property there and has to be an integer.
            'property declared by the sibling is additional for the referenced schema' => [
                ['c' => 'y', 'a' => 'x'],
                InvalidAdditionalPropertiesException::class,
            ],
        ];
    }

    /**
     * A base-level `$ref` with a sibling `properties` and the same combination on a property are two assembly paths
     * for the same keyword combination, so they must produce identical outcomes for the same instance. The property
     * level path transferred only the properties of the referenced schema and accepted every input below, whichever
     * constraint it violated.
     *
     * Each validator transferred from the referenced schema renders once into the merged class.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testBaseLevelAndPropertyLevelRefWithSiblingsApplyTheSameObjectConstraints(): void
    {
        $configuration = (new GeneratorConfiguration())->setCollectErrors(false);

        $baseLevelClass = $this->generateClassFromFile('RefObjectConstraintsBaseLevel.json', $configuration);
        $propertyLevelClass = $this->generateClassFromFile('RefObjectConstraintsPropertyLevel.json', $configuration);

        foreach (self::objectConstraintInputProvider() as $label => [$input, $expectedException]) {
            $baseLevelException = $this->catchException(static fn(): object => new $baseLevelClass($input));
            $propertyLevelException = $this->catchException(
                static fn(): object => new $propertyLevelClass(['nested' => $input]),
            );

            if ($expectedException === null) {
                $this->assertNull($baseLevelException, "Base level path must accept: $label");
                $this->assertNull($propertyLevelException, "Property level path must accept: $label");

                continue;
            }

            $this->assertInstanceOf($expectedException, $baseLevelException, "Base level path: $label");
            $this->assertInstanceOf(NestedObjectException::class, $propertyLevelException, "Property level: $label");
            $this->assertInstanceOf(
                $expectedException,
                $propertyLevelException->getNestedException(),
                "Property level path: $label",
            );
        }

        $mergedClass = (new $propertyLevelClass(['nested' => ['a' => 'x', 'p_1' => 'ok']]))->getNested()::class;
        $mergedSource = file_get_contents((new ReflectionClass($mergedClass))->getFileName());

        $this->assertSame(1, substr_count($mergedSource, '\'/$defs/inner/patternProperties/^p_/type\''));
        $this->assertSame(1, substr_count($mergedSource, '\'/$defs/inner/additionalProperties/type\''));
    }

    // -------------------------------------------------------------------------
    // The default of a referenced object definition (Draft 2019-09+)
    // -------------------------------------------------------------------------

    /**
     * Known gap: the property of a `$ref` to an object definition next to other keywords (a `type`, an object keyword)
     * takes over the class of the definition but not its default, so a property which is not provided stays null. A
     * `$ref` without other keywords gets the default. The test turns green by itself once the merge takes over the
     * default of the definition.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testDefaultOfAReferencedObjectDefinitionIsAppliedNextToOtherKeywords(): void
    {
        $className = $this->generateClassFromFile('ObjectDefinitionWithDefaultNextToOtherKeywords.json');

        $object = new $className([]);
        $this->assertSame('d', $object->getPlainReference()->getA());

        // Only the known failure ends the test incomplete; a default applied to one of the two properties only is a
        // new state the assertions below report.
        if ($object->getTypedReference() === null && $object->getReferenceNextToObjectKeyword() === null) {
            $this->markTestIncomplete(
                'Known gap: a reference to an object definition next to other keywords drops the default of the '
                    . 'definition.',
            );
        }

        $this->assertSame('d', $object->getTypedReference()?->getA());
        $this->assertSame('d', $object->getReferenceNextToObjectKeyword()?->getA());
    }

    // -------------------------------------------------------------------------
    // A referenced definition with a type list (Draft 2019-09+)
    // -------------------------------------------------------------------------

    /**
     * A reference to a definition with a type list next to other keywords is a property with a type list: the types
     * are checked, the keywords of the definition and the ones next to the reference are applied, each of them once. A
     * type next to the reference leaves the types both sides allow.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testReferenceToADefinitionWithATypeListIsValidatedNextToOtherKeywords(): void
    {
        $className = $this->generateClassFromFile(
            'ReferenceToATypeListNextToOtherKeywords.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
            implicitNull: false,
        );

        $validValues = [
            'annotated' => ['ab', 1],
            'constrained' => ['ab', 'abcd', 3],
            'nullable' => ['ab', null],
            'nullOnly' => [null],
            'integerOrNull' => [1, null],
            'integerOnly' => [3],
            'array' => ['ab', [1], []],
            'chained' => ['abcde', 3],
            'composed' => ['ab', 1],
            'composedNumber' => [3],
            'elements' => [['ab', 1], []],
        ];

        foreach ($validValues as $property => $values) {
            foreach ($values as $value) {
                $this->assertSame(
                    $value,
                    (new $className([$property => $value]))->{'get' . ucfirst($property)}(),
                    $property,
                );
            }
        }

        $rejections = [
            [['annotated' => 2.5], "Invalid type for 'annotated': requires ['string', 'int'], got 'double'"],
            [['annotated' => [1]], "Invalid type for 'annotated': requires ['string', 'int'], got 'array'"],
            [['annotated' => null], "Invalid type for 'annotated': requires ['string', 'int'], got 'NULL'"],
            // the keyword of the definition
            [['annotated' => 'a'], "Value for 'annotated' must not be shorter than 2"],
            // the keywords next to the reference
            [['constrained' => 'abcde'], "Value for 'constrained' must not be longer than 4"],
            [['constrained' => 2], "Value for 'constrained' must not be smaller than 3"],
            [['nullable' => 'abcde'], "Value for 'nullable' must not be longer than 4"],
            [['nullable' => 1], "Invalid type for 'nullable': requires ['string', 'null'], got 'integer'"],
            [['nullOnly' => 'ab'], "Invalid type for 'nullOnly': requires 'null', got 'string'"],
            [['integerOrNull' => 2.5], "Invalid type for 'integerOrNull': requires ['null', 'int'], got 'double'"],
            [['integerOnly' => 2], "Value for 'integerOnly' must not be smaller than 3"],
            [['integerOnly' => 'ab'], "Invalid type for 'integerOnly': requires 'int', got 'string'"],
            [['integerOnly' => true], "Invalid type for 'integerOnly': requires 'int', got 'boolean'"],
            [['array' => [1, 2]], "Array 'array' must not contain more than 1 items"],
            [['chained' => 'abcdef'], "Value for 'chained' must not be longer than 5"],
            [['chained' => 'a'], "Value for 'chained' must not be shorter than 2"],
            [['chained' => 2], "Value for 'chained' must not be smaller than 3"],
            [['chained' => true], "Invalid type for 'chained': requires ['string', 'int'], got 'boolean'"],
            // a composition next to the reference neither widens nor drops the types
            [['composed' => true], "Invalid type for 'composed': requires ['string', 'int'], got 'boolean'"],
            [['composedNumber' => 3.5], "Invalid type for 'composedNumber': requires ['null', 'int'], got 'double'"],
            [
                ['array' => ['a']],
                <<<'MSG'
                Invalid items in array 'array':
                  - invalid item #0
                    * Invalid type for 'array': requires 'int', got 'string'
                MSG,
            ],
            [
                ['elements' => ['ab', 'a', true, 'abcde']],
                <<<'MSG'
                Invalid items in array 'elements':
                  - invalid item #1
                    * Value for 'elements' must not be shorter than 2
                  - invalid item #2
                    * Invalid type for 'elements': requires ['string', 'int'], got 'boolean'
                  - invalid item #3
                    * Value for 'elements' must not be longer than 4
                MSG,
            ],
        ];

        foreach ($rejections as [$input, $message]) {
            $this->assertInstantiationFailsWithMessage($className, $input, ErrorRegistryException::class, $message);
        }

        // the default of the definition
        $this->assertNull((new $className([]))->getIntegerOrNull());
        $this->assertSame(5, (new $className([]))->getComposedNumber());

        $this->assertSame(
            ['string', 'int', 'null'],
            $this->getReturnTypeNames($className, 'getAnnotated'),
        );
        $this->assertSame(['int', 'null'], $this->getReturnTypeNames($className, 'getIntegerOrNull'));
        $this->assertSame(['int', 'null'], $this->getReturnTypeNames($className, 'getComposedNumber'));
    }

    /**
     * No value satisfies a type next to a reference to an object definition which excludes objects, like a type next
     * to a reference to a definition of another scalar type. The type next to the reference was replaced by the object
     * type of the definition: every object passed.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testTypeNextToAReferenceToAnObjectDefinitionExcludingObjectsThrowsAnException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'value' in file \\S+: \\\$ref resolves to type 'object' but sibling 'type' declares 'string'; "
                . "the types are incompatible$/",
        );

        $this->generateClassFromFile('StringNextToAReferenceToAnObjectDefinition.json');
    }

    /**
     * A branch of an anyOf which no value satisfies is rejected like the property: the same holds for a type next to a
     * reference to a definition of another scalar type inside a branch.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testTypeNextToAReferenceToAnObjectDefinitionExcludingObjectsInABranchThrowsAnException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'value' in file \\S+: \\\$ref resolves to type 'object' but sibling 'type' declares 'string'; "
                . "the types are incompatible$/",
        );

        $this->generateClassFromFile('StringNextToAReferenceToAnObjectDefinitionInAnyOfBranch.json');
    }

    /**
     * No value satisfies a type list next to a reference and the type list of the definition if they share no type.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testContradictingTypeListNextToAReferenceToATypeListThrowsAnException(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessageMatches(
            "/^Property 'value' in file \\S+: \\\$ref resolves to type \\['string', 'integer'\\] but sibling 'type' "
                . "declares \\['boolean', 'null'\\]; the types are incompatible/",
        );

        $this->generateClassFromFile('ReferenceToATypeListNextToAContradictingTypeList.json');
    }

    /**
     * The transforming filter and the media type of a definition with a type list convert the value next to other
     * keywords like behind a plain reference, and the content validator of the media type is applied.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testFilterOfADefinitionWithATypeListIsAppliedNextToOtherKeywords(): void
    {
        $className = $this->generateClassFromFile(
            'ReferenceToATypeListWithAFilterNextToOtherKeywords.json',
            (new GeneratorConfiguration())
                ->setCollectErrors(false)
                ->addContentValidator('text/plain', null, new AlwaysInvalidContentValidator()),
        );

        $object = new $className(['date' => '2020-12-10', 'json' => '{}', 'text' => null]);
        $this->assertSame('2020-12-10', $object->getDate()->format('Y-m-d'));
        $this->assertInstanceOf(ImmutableMediaString::class, $object->getJson());
        $this->assertSame('{}', $object->getJson()->getValue());
        $this->assertNull($object->getText());
        $this->assertNull((new $className(['date' => null]))->getDate());

        // The annotations of the getters name the types the filter and the media type produce
        $this->assertSame('DateTime|null', $this->getReturnTypeAnnotation($className, 'getDate'));
        $this->assertSame('ImmutableMediaString|null', $this->getReturnTypeAnnotation($className, 'getJson'));
        $this->assertSame('ImmutableMediaString|null', $this->getReturnTypeAnnotation($className, 'getText'));

        $rejections = [
            [
                ['date' => 1],
                InvalidTypeException::class,
                "Invalid type for 'date': requires ['DateTime', 'string | null'], got 'integer'",
            ],
            [['json' => '[1, 2]'], MaxLengthException::class, "Value for 'json' must not be longer than 5"],
            [
                ['text' => 'abc'],
                ContentException::class,
                "Value for 'text' does not match the expected content (mediaType 'text/plain')",
            ],
        ];

        foreach ($rejections as [$input, $exceptionClass, $message]) {
            $this->assertInstantiationFailsWithMessage($className, $input, $exceptionClass, $message);
        }
    }

    // -------------------------------------------------------------------------
    // A referenced definition with a type list containing object (Draft 2019-09+)
    // -------------------------------------------------------------------------

    /**
     * A reference to a definition with a type list containing object is validated next to other keywords like without
     * them: an object value is validated and instantiated by the class of the definition, the keywords next to the
     * reference apply to the other types. A type next to the reference which leaves only the object type makes the
     * property an object property.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testReferenceToADefinitionWithATypeListContainingObjectIsValidatedNextToOtherKeywords(): void
    {
        $className = $this->generateClassFromFile(
            'ReferenceToATypeListWithObjectNextToOtherKeywords.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
            implicitNull: false,
        );

        // The properties which accept a string as well
        foreach (['plain', 'withSibling', 'chained'] as $property) {
            $getter = 'get' . ucfirst($property);

            $this->assertSame('abc', (new $className([$property => 'abc']))->$getter(), $property);
            $this->assertSame('x', (new $className([$property => ['a' => 'x']]))->$getter()->getA(), $property);
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => 'a'],
                MinLengthException::class,
                "Value for '$property' must not be shorter than 2",
            );
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => 5],
                InvalidTypeException::class,
                "Invalid type for '$property': requires ['object', 'string'], got 'integer'",
            );
            $this->assertSame(
                $this->getReturnTypeAnnotation($className, 'getPlain'),
                $this->getReturnTypeAnnotation($className, $getter),
                $property,
            );
        }

        foreach (['withSibling', 'chained'] as $property) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => 'abcdef'],
                MaxLengthException::class,
                "Value for '$property' must not be longer than 4",
            );
        }

        // The properties which accept an object only
        foreach (['objectOnly', 'objectOfTypeLists', 'extended'] as $property) {
            $getter = 'get' . ucfirst($property);

            $this->assertSame('x', (new $className([$property => ['a' => 'x']]))->$getter()->getA(), $property);
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => 'abc'],
                InvalidTypeException::class,
                "Invalid type for '$property': requires 'object', got 'string'",
            );
        }

        foreach (['plain', 'withSibling', 'chained', 'objectOnly', 'objectOfTypeLists', 'extended'] as $property) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => ['a' => 1]],
                NestedObjectException::class,
                <<<MSG
                Invalid nested object for property '$property':
                  - Invalid type for 'a': requires 'string', got 'integer'
                MSG,
            );
        }

        // The object keywords next to the reference extend the class of the definition
        $extended = (new $className(['extended' => ['a' => 'x', 'b' => 1]]))->getExtended();
        $this->assertSame(1, $extended->getB());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['extended' => ['b' => 'x']],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'extended':
              - Invalid type for 'b': requires 'int', got 'string'
            MSG,
        );
    }

    /**
     * See testReferenceToADefinitionWithATypeListContainingObjectIsValidatedNextToOtherKeywords(): the composition of
     * the definition validates and instantiates an object value.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testReferenceToADefinitionWithATypeListAndACompositionIsValidatedNextToOtherKeywords(): void
    {
        $className = $this->generateClassFromFile(
            'ReferenceToATypeListWithACompositionNextToOtherKeywords.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
            implicitNull: false,
        );

        foreach (['plain', 'withSibling', 'chained'] as $property) {
            $getter = 'get' . ucfirst($property);

            $this->assertSame('abc', (new $className([$property => 'abc']))->$getter(), $property);
            $this->assertSame('x', (new $className([$property => ['a' => 'x']]))->$getter()->getA(), $property);
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => 5],
                InvalidTypeException::class,
                "Invalid type for '$property': requires ['object', 'string'], got 'integer'",
            );
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => ['a' => 1]],
                AllOfException::class,
                <<<MSG
                Invalid value for '$property' declined by composition constraint
                  Requires to match all composition elements but matched 0 elements
                  - Composition element #1: Failed
                    * Invalid type for 'a': requires 'string', got 'integer'
                MSG,
            );
        }

        foreach (['withSibling', 'chained'] as $property) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => 'abcdef'],
                MaxLengthException::class,
                "Value for '$property' must not be longer than 4",
            );
        }

        $this->assertSame('x', (new $className(['objectOnly' => ['a' => 'x']]))->getObjectOnly()->getA());
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['objectOnly' => 'abc'],
            InvalidTypeException::class,
            "Invalid type for 'objectOnly': requires 'object', got 'string'",
        );
    }

    /**
     * The keywords of a referenced array definition are applied once if the reference is next to another keyword, also
     * if the definition is a reference next to another keyword itself: an invalid value is reported once per keyword.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2020_12)]
    public function testViolationOfAReferencedArrayDefinitionNextToAnotherKeywordIsReportedOnce(): void
    {
        $className = $this->generateClassFromFile(
            'ArrayDefinitionsNextToAnotherKeyword.json',
            (new GeneratorConfiguration())->setCollectErrors(true),
        );

        $validData = ['items' => ['a'], 'tuple' => ['a', 1], 'contains' => [1, 'a'], 'chain' => ['a']];
        $object = new $className($validData);
        $this->assertSame($validData['items'], $object->getItems());
        $this->assertSame($validData['tuple'], $object->getTuple());
        $this->assertSame($validData['contains'], $object->getContains());
        $this->assertSame($validData['chain'], $object->getChain());

        $rejections = [
            [
                ['items' => ['a', 1]],
                <<<'MSG'
                Invalid items in array 'items':
                  - invalid item #1
                    * Invalid type for 'items': requires 'string', got 'integer'
                MSG,
            ],
            // Both keywords of the tuple are violated, each of them is reported once
            [
                ['tuple' => [1, 'a']],
                <<<'MSG'
                Tuple array 'tuple' contains invalid additional items
                  - invalid additional item '1'
                    * Invalid type for 'additional item': requires 'int', got 'string'
                Invalid tuple item in array 'tuple':
                  - invalid tuple #0
                    * Invalid type for 'tuple item #0 of array tuple': requires 'string', got 'integer'
                MSG,
            ],
            [
                ['contains' => [1]],
                "No item in array 'contains' matches the 'contains' constraint",
            ],
            // The keywords of every definition of the chain and the one next to the reference are applied
            [
                ['chain' => [1, 'a', 'a', 'a', 'a', 'a']],
                <<<'MSG'
                Invalid items in array 'chain':
                  - invalid item #0
                    * Invalid type for 'chain': requires 'string', got 'integer'
                Array 'chain' must not contain more than 5 items
                MSG,
            ],
            [
                ['chain' => []],
                "Array 'chain' must not contain less than 1 items",
            ],
        ];

        foreach ($rejections as [$data, $message]) {
            $this->assertInstantiationFailsWithMessage($className, $data, ErrorRegistryException::class, $message);
        }
    }
}
