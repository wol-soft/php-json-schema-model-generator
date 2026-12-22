<?php

declare(strict_types=1);

namespace PHPModelGenerator\Utils;

use PHPModelGenerator\Attributes\JsonPointer;
use PHPModelGenerator\Attributes\JsonSchema as JsonSchemaAttribute;
use PHPModelGenerator\Model\Attributes\PhpAttribute;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\Validator\AbstractComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\ConditionalPropertyValidator;
use PHPModelGenerator\Model\Validator\Factory\Composition\AllOfValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\AnyOfValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\IfValidatorFactory;
use PHPModelGenerator\Model\Validator\Factory\Composition\OneOfValidatorFactory;
use PHPModelGenerator\Model\Property\CompositionPropertyDecorator;
use PHPModelGenerator\Model\Property\PropertyInterface;

class PropertyAttributeSynthesizer
{
    private const array COMPOSITION_KEYWORDS = [
        AllOfValidatorFactory::class => 'allOf',
        AnyOfValidatorFactory::class => 'anyOf',
        OneOfValidatorFactory::class => 'oneOf',
        IfValidatorFactory::class    => 'if',
    ];

    public function __construct(private GeneratorConfiguration $generatorConfiguration)
    {}

    /**
     * Synthesise correct #[JsonPointer] and #[JsonSchema] attributes for each property that
     * was transferred from composition branches onto the outer schema.
     *
     * Called once per validator after all its branches have been resolved.
     *
     * @param string[] $branchPropertyNames
     */
    public function synthesiseForValidator(
        AbstractComposedPropertyValidator $validator,
        Schema $schema,
        array $branchPropertyNames,
    ): void {
        $compositionProcessor = $validator->getCompositionProcessor();
        $keyword = self::COMPOSITION_KEYWORDS[$compositionProcessor];

        $isConditional = $validator instanceof ConditionalPropertyValidator;

        // For pointer synthesis: include all branches (if, then, else) so each property gets a
        // pointer to wherever it is defined, regardless of which branch type defines it.
        // For JSON schema synthesis: use condition branches (then/else) since those define the
        // data-shape constraints, plus the if-branch schema is added separately under 'if'.
        $branchesForPointers = $validator->getComposedProperties();
        $branchesForSchemas  = $isConditional
            ? $validator->getConditionBranches()
            : $validator->getComposedProperties();

        $ifBranch = $isConditional ? $validator->getIfBranch() : null;
        $thenBranch = $isConditional ? $validator->getThenBranch() : null;
        $elseBranch = $isConditional ? $validator->getElseBranch() : null;

        foreach ($branchPropertyNames as $propertyName) {
            $outerProperty = $schema->getProperty($propertyName);

            if ($outerProperty === null) {
                continue;
            }

            $branchPointers = [];
            $branchSchemas  = [];

            foreach ($branchesForPointers as $branch) {
                if ($branch->getNestedSchema() === null) {
                    continue;
                }

                foreach ($branch->getNestedSchema()->getProperties() as $branchProperty) {
                    if ($branchProperty->getName() === $propertyName) {
                        array_push($branchPointers, ...$this->getBranchPointers($branch, $branchProperty));
                        break;
                    }
                }
            }

            foreach ($branchesForSchemas as $branch) {
                if ($branch->getNestedSchema() === null) {
                    continue;
                }

                foreach ($branch->getNestedSchema()->getProperties() as $branchProperty) {
                    if ($branchProperty->getName() === $propertyName) {
                        $branchSchemas[] = $branchProperty->getJsonSchema()->getJson();
                        break;
                    }
                }
            }

            $ifBranchJson = $ifBranch !== null
                ? $this->findPropertyJsonInBranch($ifBranch, $propertyName)
                : null;
            $thenBranchJson = $thenBranch !== null
                ? $this->findPropertyJsonInBranch($thenBranch, $propertyName)
                : null;
            $elseBranchJson = $elseBranch !== null
                ? $this->findPropertyJsonInBranch($elseBranch, $propertyName)
                : null;

            $rootLevelJson = $schema->isRootRegistered($propertyName)
                ? $outerProperty->getJsonSchema()->getJson()
                : null;

            $this->synthesiseJsonPointerAttributes($outerProperty, $branchPointers);

            $this->synthesiseJsonSchemaAttribute(
                $outerProperty,
                $keyword,
                $branchSchemas,
                $ifBranchJson,
                $thenBranchJson,
                $elseBranchJson,
                $rootLevelJson,
            );
        }
    }

    /**
     * The pointers the property holds already lead to the schema declaring the property itself and to the
     * compositions synthesised before, they are kept ahead of the pointers of the branches of this composition. The
     * property may hold the pointer of one of the branches already: it was transferred from that branch.
     *
     * Building the pointers from the declaration of the schema and the branches of this composition alone was
     * rejected: a property declared by two compositions lost the pointers of the composition synthesised first.
     *
     * @param string[] $branchPointers
     */
    private function synthesiseJsonPointerAttributes(PropertyInterface $property, array $branchPointers): void
    {
        if (($this->generatorConfiguration->getEnabledAttributes() & PhpAttribute::JSON_POINTER) === 0) {
            return;
        }

        $pointers = array_unique([
            ...array_diff($this->getDeclaringPointers($property), $branchPointers),
            ...$branchPointers,
        ]);

        $property->filterAttributes(
            static fn(PhpAttribute $attribute): bool => $attribute->getFqcn() !== JsonPointer::class,
        );

        foreach ($pointers as $pointer) {
            $property->addAttribute(new PhpAttribute(JsonPointer::class, [$pointer]));
        }
    }

    /**
     * The pointers of the locations declaring the property, as its JsonPointer attributes hold them. The pointer of
     * the JSON schema of the property was rejected: the JSON schema of a property referencing a definition is the one
     * of the definition, while the property is declared where the reference is (RefResolver points the JsonPointer
     * attribute of the property to the reference).
     *
     * @return string[]
     */
    private function getDeclaringPointers(PropertyInterface $property): array
    {
        $pointers = [];

        foreach ($property->getAttributes() as $attribute) {
            if ($attribute->getFqcn() === JsonPointer::class) {
                $pointers[] = $attribute->getArguments()[0];
            }
        }

        return $pointers;
    }

    /**
     * The pointers of a property declared by a branch, located in the branch. Identical schemas share one class
     * (SchemaProcessor redirects a schema to the class of an identical one), so the nested schema of a branch may be
     * the one built for an identical schema elsewhere (another branch, a definition), and the pointers its properties
     * hold lead there. A pointer into that schema is moved to the branch, keeping its path inside the schema. Taking
     * the pointers as the properties hold them was rejected: the second of two identical branches got the pointers of
     * the first one, which collapsed into one. A branch which references a definition declares its properties in the
     * definition, its pointers stay.
     *
     * @return string[]
     */
    private function getBranchPointers(CompositionPropertyDecorator $branch, PropertyInterface $branchProperty): array
    {
        $pointers = $this->getDeclaringPointers($branchProperty);
        $branchSchema = $branch->getBranchSchema();
        $branchPointer = $branchSchema->getPointer();
        $sharedSchemaPointer = $branch->getNestedSchema()->getJsonSchema()->getPointer();

        if (isset($branchSchema->getJson()['$ref']) || $sharedSchemaPointer === $branchPointer) {
            return $pointers;
        }

        return array_map(
            static fn(string $pointer): string => str_starts_with("$pointer/", "$sharedSchemaPointer/")
                ? $branchPointer . substr($pointer, strlen($sharedSchemaPointer))
                : $pointer,
            $pointers,
        );
    }

    private function findPropertyJsonInBranch(
        CompositionPropertyDecorator $branch,
        string $propertyName,
    ): ?array {
        $nestedSchema = $branch->getNestedSchema();

        if ($nestedSchema === null) {
            return null;
        }

        foreach ($nestedSchema->getProperties() as $branchProperty) {
            if ($branchProperty->getName() === $propertyName) {
                return $branchProperty->getJsonSchema()->getJson();
            }
        }

        return null;
    }

    private function synthesiseJsonSchemaAttribute(
        PropertyInterface $property,
        string $keyword,
        array $branchSchemas,
        ?array $ifBranchJson,
        ?array $thenBranchJson,
        ?array $elseBranchJson,
        ?array $rootLevelJson,
    ): void {
        if (($this->generatorConfiguration->getEnabledAttributes() & PhpAttribute::JSON_SCHEMA) === 0) {
            return;
        }

        $baseJson = $rootLevelJson ?? [];

        if ($keyword === 'if') {
            $conditionalParts = array_filter([
                'if'   => $ifBranchJson,
                'then' => $thenBranchJson,
                'else' => $elseBranchJson,
            ]);
            $synthesised = array_merge($baseJson, $conditionalParts);
        } else {
            $uniqueBranchSchemas = array_values(array_unique(
                array_map(static fn(array $schema): string => json_encode($schema), $branchSchemas),
            ));
            $deduplicatedBranchSchemas = array_map(
                static fn(string $encoded): array => json_decode($encoded, true),
                $uniqueBranchSchemas,
            );
            $synthesised = array_merge($baseJson, [$keyword => $deduplicatedBranchSchemas]);
        }

        $property->filterAttributes(
            static fn(PhpAttribute $attribute): bool => $attribute->getFqcn() !== JsonSchemaAttribute::class,
        );

        $property->addAttribute(
            new PhpAttribute(
                JsonSchemaAttribute::class,
                [empty($synthesised) ? '{}' : json_encode($synthesised)],
            ),
        );
    }
}
