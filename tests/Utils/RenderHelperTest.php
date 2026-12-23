<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Utils;

use Exception;
use PHPModelGenerator\Exception\Object\MinPropertiesException;
use PHPModelGenerator\Format\FormatValidatorFromRegEx;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\BaseProperty;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Property\PropertyType;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\Model\Validator\FormatValidator;
use PHPModelGenerator\Model\Validator\PropertyTemplateValidator;
use PHPModelGenerator\Model\Validator\PropertyValidator;
use PHPModelGenerator\Model\Validator\UniqueItemsValidator;
use PHPModelGenerator\PropertyProcessor\Decorator\Property\DefaultArrayToEmptyArrayDecorator;
use PHPModelGenerator\Utils\RenderHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RenderHelperTest extends TestCase
{
    public function testUcfirst(): void
    {
        $renderHelper = new RenderHelper(new GeneratorConfiguration());

        $this->assertSame('Hallo', $renderHelper->ucfirst('Hallo'));
        $this->assertSame('Hallo', $renderHelper->ucfirst('hallo'));
    }

    public function testGetSimpleClassName(): void
    {
        $renderHelper = new RenderHelper(new GeneratorConfiguration());

        $this->assertSame('RenderHelper', $renderHelper->getSimpleClassName(RenderHelper::class));
        $this->assertSame('Exception', $renderHelper->getSimpleClassName(Exception::class));
    }

    /**
     * Arrays whose items are only read must not pay for a copy. A validator which isn't known to only read the value
     * (e.g. of a custom post processor) counts as modifying.
     */
    public function testOnlyItemsWithReadingValidatorsAreNotModified(): void
    {
        $renderHelper = new RenderHelper(new GeneratorConfiguration());
        $createProperty = static fn(): Property => new Property('item', null, new JsonSchema('', []));

        $plain = $createProperty();
        $read = $createProperty();
        $read->addValidator(new PropertyValidator($read, '$value === 1', MinPropertiesException::class));
        $read->addValidator(new FormatValidator($read, new FormatValidatorFromRegEx('/a/')));
        $read->addValidator(new UniqueItemsValidator($read));

        $this->assertFalse($renderHelper->mayModifyItems($plain));
        $this->assertFalse($renderHelper->mayModifyItems($read));
        $this->assertFalse($renderHelper->mayModifyItems([]));
        $this->assertFalse($renderHelper->mayModifyItems([$plain, $read]));

        $unknown = $createProperty();
        $unknown->addValidator(new PropertyTemplateValidator($unknown, '', [], MinPropertiesException::class));
        $this->assertTrue($renderHelper->mayModifyItems($unknown));
        $this->assertTrue($renderHelper->mayModifyItems([$read, $unknown]));

        $decorated = $createProperty()->addDecorator(new DefaultArrayToEmptyArrayDecorator());
        $this->assertTrue($renderHelper->mayModifyItems($decorated));
    }

    /**
     * The literals evaluate to the value and never span multiple lines (the indentation of the generated code would
     * become part of a value which contains a line break). The bell and the backspace pin the explicit escape
     * sequences: addcslashes() would write them as `\a` and `\b`, which PHP keeps as a backslash and a letter.
     */
    #[DataProvider('stringWithControlCharactersDataProvider')]
    public function testLiteralsOfStringsWithControlCharactersEvaluateToTheString(string $value): void
    {
        $exportedValue = RenderHelper::varExportArray($value);
        $exportedKeyedValue = RenderHelper::varExportArray([$value => $value]);
        $exportedScalar = RenderHelper::exportScalar($value);

        foreach ([$exportedValue, $exportedKeyedValue, $exportedScalar] as $literal) {
            $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $literal);
        }

        $this->assertSame($value, eval("return $exportedValue;"));
        $this->assertSame([$value => $value], eval("return $exportedKeyedValue;"));
        $this->assertSame($value, eval("return $exportedScalar;"));
    }

    public static function stringWithControlCharactersDataProvider(): array
    {
        return [
            'line feed' => ["a\nb"],
            'carriage return and line feed' => ["a\r\nb"],
            'tab, vertical tab and form feed' => ["a\t\v\fb"],
            'bell and backspace' => ["a\x07\x08b"],
            'escape' => ["\e[0m"],
            'null byte' => ["a\0b"],
            'delete' => ["a\x7Fb"],
            'quotes, backslash and dollar next to a line break' => ["'\"\\\$x\n{\$y}"],
            'control characters at the start and the end' => ["\nab\n"],
        ];
    }

    /**
     * PHP rejects "?null" as a type declaration: the null type already contains null, so a property
     * which only accepts null never renders the nullable shorthand (whatever makes the property
     * nullable), while the shorthand is still rendered for every other single type.
     */
    #[DataProvider('nullablePropertyDataProvider')]
    public function testGetTypeRendersNullOnlyTypeWithoutNullableShorthand(
        bool $implicitNull,
        bool $required,
        bool $outputType,
        bool $forceNullable,
        ?bool $explicitNullable,
    ): void {
        $renderHelper = new RenderHelper((new GeneratorConfiguration())->setImplicitNull($implicitNull));

        $nullProperty = (new Property('nullOnly', new PropertyType('null', $explicitNullable), new JsonSchema('', [])))
            ->setRequired($required);
        $this->assertSame('null', $renderHelper->getType($nullProperty, $outputType, $forceNullable));

        // The shorthand of any other single type depends on the nullability of the property
        $stringProperty = (
            new Property('string', new PropertyType('string', $explicitNullable), new JsonSchema('', []))
        )->setRequired($required);
        $nullable = $explicitNullable ?? (!$required && ($implicitNull || $outputType));

        $this->assertSame(
            ($nullable || $forceNullable ? '?' : '') . 'string',
            $renderHelper->getType($stringProperty, $outputType, $forceNullable),
        );
    }

    public static function nullablePropertyDataProvider(): array
    {
        $cases = [];

        foreach ([true, false] as $implicitNull) {
            foreach ([true, false] as $required) {
                foreach ([true, false] as $outputType) {
                    foreach ([true, false] as $forceNullable) {
                        foreach ([null, true, false] as $explicitNullable) {
                            $cases[sprintf(
                                'implicit null %s, %s, %s type, %s, explicit nullability %s',
                                $implicitNull ? 'on' : 'off',
                                $required ? 'required' : 'optional',
                                $outputType ? 'output' : 'input',
                                $forceNullable ? 'forced nullable' : 'not forced',
                                var_export($explicitNullable, true),
                            )] = [$implicitNull, $required, $outputType, $forceNullable, $explicitNullable];
                        }
                    }
                }
            }
        }

        return $cases;
    }

    public function testGetTypeHintAnnotationOfNullOnlyTypeContainsNullOnce(): void
    {
        $renderHelper = new RenderHelper(new GeneratorConfiguration());

        $nullProperty = new Property('nullOnly', new PropertyType('null'), new JsonSchema('', []));
        $nullProperty->setRequired(false);

        $this->assertSame('null', $renderHelper->getTypeHintAnnotation($nullProperty));
        $this->assertSame('null', $renderHelper->getTypeHintAnnotation($nullProperty, true, true));
    }

    /**
     * The validators of the base property validate the generated class itself, the name of the property which their
     * exceptions receive is the name of the class (a label for the message text, no location inside of the data). The
     * exception is marked so the name doesn't become a segment of the instance pointer. The validators of any other
     * property validate a value of the data under the real name of the property.
     */
    #[DataProvider('collectErrorsDataProvider')]
    public function testValidationErrorMarksTheExceptionOfAValidatorOfTheGeneratedClass(bool $collectErrors): void
    {
        $renderHelper = new RenderHelper((new GeneratorConfiguration())->setCollectErrors($collectErrors));

        $baseValidator = new PropertyValidator(
            new BaseProperty('Person', new PropertyType('object'), new JsonSchema('', [])),
            '$amount < 2',
            MinPropertiesException::class,
            [2],
        );
        $constructor = '(new \\PHPModelGenerator\\Exception\\Object\\MinPropertiesException'
            . "(\$value ?? null, ...['Person', '', 2]))->withPlaceholderPropertyName()";

        $this->assertSame(
            $collectErrors
                ? "(\$this->_errorRegistry ??= new ErrorRegistryException())->addError($constructor);"
                : "throw $constructor;",
            $renderHelper->validationError($baseValidator),
        );

        $propertyValidator = new PropertyValidator(
            new Property('name', new PropertyType('string'), new JsonSchema('', [])),
            '$amount < 2',
            MinPropertiesException::class,
            [2],
        );
        $constructor = "new \\PHPModelGenerator\\Exception\\Object\\MinPropertiesException"
            . "(\$value ?? null, ...['name', '', 2])";

        $this->assertSame(
            $collectErrors
                ? "(\$this->_errorRegistry ??= new ErrorRegistryException())->addError($constructor);"
                : "throw $constructor;",
            $renderHelper->validationError($propertyValidator),
        );
    }

    /**
     * An exception class of a custom validator which doesn't extend the ValidationException of the library has no
     * instance pointer and doesn't provide the method of the marker.
     */
    public function testValidationErrorDoesNotMarkAnExceptionWhichIsNoValidationException(): void
    {
        $renderHelper = new RenderHelper((new GeneratorConfiguration())->setCollectErrors(false));

        $validator = new PropertyValidator(
            new BaseProperty('Person', new PropertyType('object'), new JsonSchema('', [])),
            'true',
            Exception::class,
            [],
        );

        $this->assertSame(
            "throw new \\Exception(\$value ?? null, ...['Person', '']);",
            $renderHelper->validationError($validator),
        );
    }

    /**
     * A validator which provides a value of more than one line (the data of a model) is rendered with the arguments
     * on lines of their own, also if the exception is marked.
     */
    public function testValidationErrorMarksTheExceptionIfTheProvidedValueSpansMultipleLines(): void
    {
        $renderHelper = new RenderHelper((new GeneratorConfiguration())->setCollectErrors(false));

        $validator = new PropertyValidator(
            new BaseProperty('Person', new PropertyType('object'), new JsonSchema('', [])),
            'true',
            MinPropertiesException::class,
            [2],
            "array_values(\n    \$value\n)",
        );

        $this->assertSame(
            <<<'CODE'
            throw (new \PHPModelGenerator\Exception\Object\MinPropertiesException(
                array_values(
                    $value
                ),
                ...['Person', '', 2]
            ))->withPlaceholderPropertyName();
            CODE,
            $renderHelper->validationError($validator),
        );
    }

    public static function collectErrorsDataProvider(): array
    {
        return [
            'direct exception' => [false],
            'collect errors' => [true],
        ];
    }

    /**
     * The decorators of a property are nested into each other. The expression of a decorator has to stay valid inside
     * of a ternary, and evaluates its input once (an input which instantiates an object must not create two of them).
     */
    public function testApplyToValue(): void
    {
        $increment = '$value > 1 ? $value + 1 : $value';

        $plain = RenderHelper::applyToValue($increment, '$value');
        $this->assertSame('($value > 1 ? $value + 1 : $value)', $plain);

        $nested = RenderHelper::applyToValue($increment, $plain);
        $this->assertSame(
            '(static fn(mixed $value): mixed => $value > 1 ? $value + 1 : $value)(($value > 1 ? $value + 1 : $value))',
            $nested,
        );

        $evaluate = static fn(string $code, int $value): mixed => eval("return $code;");
        $this->assertSame(3, $evaluate($plain, 2));
        $this->assertSame(4, $evaluate($nested, 2));
        $this->assertSame(1, $evaluate($nested, 1));
        $this->assertSame(4, $evaluate("is_null($nested) ? 0 : $nested", 2));
    }
}
