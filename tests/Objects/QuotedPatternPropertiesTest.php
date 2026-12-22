<?php

declare(strict_types=1);

namespace PHPModelGenerator\Tests\Objects;

use PHPModelGenerator\Exception\Object\AdditionalPropertiesException;
use PHPModelGenerator\Exception\Object\NestedObjectException;
use PHPModelGenerator\Exception\String\PatternException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Tests\AbstractPHPModelGeneratorTestCase;
use PHPModelGenerator\Tests\Support\ApplicableDrafts;
use PHPModelGenerator\Tests\Support\JsonSchemaDraft;

/**
 * A pattern of patternProperties is part of the generated code: it is embedded in a string literal. A pattern which
 * contains a quote or a backslash must neither break the generated code nor change the regular expression which is
 * evaluated.
 */
class QuotedPatternPropertiesTest extends AbstractPHPModelGeneratorTestCase
{
    public function testPatternsWithQuotesAndBackslashesAreEvaluatedAsWritten(): void
    {
        $className = $this->generateClassFromFile(
            'QuotedPatternProperties.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $object = new $className([
            'denied' => ['yes' => 1],
            // the pattern ^a\\b$ matches the key a\b only: the keys a and ab are no match
            'deniedBackslash' => ['a' => 1, 'ab' => 2],
            // the keys matching a pattern aren't additional properties
            'closed' => ['known' => 'k', "it's" => 'i', 'b\\x' => 3],
        ]);
        $this->assertSame(['yes' => 1], $object->getDenied()->meta()->rawInput());
        $this->assertSame(['a' => 1, 'ab' => 2], $object->getDeniedBackslash()->meta()->rawInput());
        $this->assertSame(
            ['known' => 'k', "it's" => 'i', 'b\\x' => 3],
            $object->getClosed()->meta()->rawInput(),
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['denied' => ["no's" => 1]],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'denied':
              - Provided JSON for '%class%' contains invalid pattern properties
                  - invalid property 'no's' matching pattern '^no's'
                    * Value for 'no's' is not allowed
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['deniedBackslash' => ['a\\b' => 1]],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'deniedBackslash':
              - Provided JSON for '%class%' contains invalid pattern properties
                  - invalid property 'a\b' matching pattern '^a\\b$'
                    * Value for 'a\b' is not allowed
            MSG,
        );

        $this->assertInstantiationFailsWithMessage(
            $className,
            ['closed' => ['known' => 'k', "it's" => 'i', 'other' => 1]],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'closed':
              - Provided JSON for '%class%' contains not allowed additional properties ['other']
            MSG,
        );
    }

    /**
     * The slash needs no escaping in a JSON Schema pattern, but escaping it is valid (`\/` is common in patterns taken
     * from JavaScript). The slash is the delimiter of the generated regular expression: a slash the author escaped
     * already must not be escaped again, the backslash would be a literal one and the slash end the expression.
     */
    #[ApplicableDrafts(from: JsonSchemaDraft::DRAFT_2019_09)]
    public function testPatternsWithEscapedSlashesAreEvaluatedAsWritten(): void
    {
        $className = $this->generateClassFromFile(
            'PatternsWithEscapedSlashes.json',
            (new GeneratorConfiguration())->setCollectErrors(false),
        );

        $validValues = [
            'escaped' => 'https://example.com',
            'escapedAndPlain' => 'a/b/c',
            // the pattern escapes the backslash, not the slash behind it
            'escapedBackslash' => '\\/',
            'patterns' => ['/i' => 1, 'i' => 'no match'],
            'denied' => ['i' => 1, '\\/i' => 1],
            'closed' => ['/i' => 1],
            'strings' => ['/i' => 1, 'i' => 'a'],
            'unevaluated' => ['/i' => 1],
            'branch' => ['/i' => 1],
            'declared' => ['/id' => 2],
        ];
        $this->assertSame($validValues, (new $className($validValues))->meta()->rawInput());

        // The default of the pattern is applied to the declared property the pattern matches
        $this->assertSame(5, (new $className(['declared' => []]))->getDeclared()->getId());

        foreach (
            [
                'escaped' => ['https:\\/\\/example.com', '^https?:\/\/'],
                'escapedAndPlain' => ['a\\/b/c', '^a\/b/c$'],
                'escapedBackslash' => ['/', '^\\\\/$'],
            ] as $property => [$value, $pattern]
        ) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => $value],
                PatternException::class,
                "Value for '$property' does not match pattern '$pattern'",
            );
        }

        $nestedRejections = [
            'patterns' => [
                ['/i' => 'a'],
                <<<'MSG'
                Provided JSON for '%class%' contains invalid pattern properties
                      - invalid property '/i' matching pattern '^\/i'
                        * Invalid type for 'pattern property': requires 'int', got 'string'
                MSG,
            ],
            'denied' => [
                ['/i' => 1],
                <<<'MSG'
                Provided JSON for '%class%' contains invalid pattern properties
                      - invalid property '/i' matching pattern '^\/i'
                        * Value for '/i' is not allowed
                MSG,
            ],
            'closed' => [
                ['i' => 1],
                "Provided JSON for '%class%' contains not allowed additional properties ['i']",
            ],
            'strings' => [
                ['i' => 1],
                <<<'MSG'
                Provided JSON for '%class%' contains invalid additional properties
                      - invalid additional property 'i'
                        * Invalid type for 'additional property': requires 'string', got 'integer'
                MSG,
            ],
            'unevaluated' => [
                ['i' => 1],
                "Provided JSON for '%class%' contains not allowed unevaluated properties ['i']",
            ],
            'branch' => [
                ['i' => 1],
                "Provided JSON for '%class%' contains not allowed unevaluated properties ['i']",
            ],
        ];

        foreach ($nestedRejections as $property => [$value, $message]) {
            $this->assertInstantiationFailsWithMessage(
                $className,
                [$property => $value],
                NestedObjectException::class,
                "Invalid nested object for property '$property':\n  - $message",
            );
        }

        // The keywords of the pattern are applied to the declared property the pattern matches
        $this->assertInstantiationFailsWithMessage(
            $className,
            ['declared' => ['/id' => 1]],
            NestedObjectException::class,
            <<<'MSG'
            Invalid nested object for property 'declared':
              - Provided JSON for '%class%' contains invalid pattern properties
                  - invalid property '/id' matching pattern '^\/i'
                    * Value for 'pattern property' must not be smaller than 2
            MSG,
        );
    }
}
