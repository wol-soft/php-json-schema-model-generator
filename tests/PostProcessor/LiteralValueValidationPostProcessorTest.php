<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\PostProcessor;

use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Property\DefaultValue;
use PHPModelGenerator\Model\Property\Property;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\SchemaDefinition\JsonSchema;
use PHPModelGenerator\SchemaProcessor\PostProcessor\Internal\LiteralValueValidationPostProcessor;
use PHPModelGenerator\Tests\Fixtures\RecordingLogger;
use PHPUnit\Framework\TestCase;

class LiteralValueValidationPostProcessorTest extends TestCase
{
    /**
     * A default rendered as code which can't be executed at generation time (a post processor may render a default
     * referencing a class it generates, like the case of a generated enum) is left unchecked instead of failing the
     * generation.
     */
    public function testDefaultReferencingAClassGeneratedLaterIsNotValidated(): void
    {
        $recordingLogger = new RecordingLogger();
        $schema = new Schema('', '', 'Test', new JsonSchema('test.json', []));
        $property = new Property(
            'property',
            null,
            new JsonSchema('test.json', ['default' => 'a'], '/properties/property'),
        );
        $property->setDefaultValue(DefaultValue::fromCode('NotYetGeneratedEnum::A'));
        $schema->addProperty($property);

        (new LiteralValueValidationPostProcessor())->process(
            $schema,
            (new GeneratorConfiguration())->setLogger($recordingLogger),
        );

        $this->assertSame([], $recordingLogger->getEntries());
    }
}
