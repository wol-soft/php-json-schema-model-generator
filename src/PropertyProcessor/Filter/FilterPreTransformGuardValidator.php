<?php

declare(strict_types=1);

namespace PHPModelGenerator\PropertyProcessor\Filter;

use PHPMicroTemplate\Exception\PHPMicroTemplateException;
use PHPModelGenerator\Exception\RenderException;
use PHPModelGenerator\Model\GeneratorConfiguration;
use PHPModelGenerator\Model\MethodInterface;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Model\Validator\AbstractComposedPropertyValidator;
use PHPModelGenerator\Model\Validator\ExtractedMethodValidator;
use PHPModelGenerator\Utils\RenderHelper;

/**
 * Wraps an input-space composition validator with a skip guard that bypasses the entire
 * composition check when the property value is already in the filter's output type-space.
 * Keeps filter-specific mechanics entirely within the filter package.
 */
final class FilterPreTransformGuardValidator extends ExtractedMethodValidator
{
    public function __construct(
        GeneratorConfiguration $generatorConfiguration,
        PropertyInterface $property,
        private readonly AbstractComposedPropertyValidator $inner,
        private readonly string $skipCheck,
    ) {
        parent::__construct($generatorConfiguration, $property, '', [], '', []);
        $this->isResolved = true;
    }

    /**
     * Sets scope on both this guard and the wrapped inner validator, and registers the
     * inner validator's extracted method in the schema.
     *
     * RenderHelper::renderValidator() processes only validators that are directly in the
     * property's validators list. The inner wrapped validator is not on that list, so
     * RenderHelper never registers its extracted method automatically. The guard method's
     * generated code calls $this->innerMethodName by name, which must exist as a class
     * method. This block registers it manually; the hasMethod check prevents
     * double-registration when setScope() is called more than once on the same guard.
     *
     * $this->inner->setScope($schema) sets the inner validator's $scope field so that
     * its getCheck() can reference $this->scope during template rendering.
     */
    public function setScope(Schema $schema): void
    {
        parent::setScope($schema);
        $this->inner->setScope($schema);

        $innerMethodName = $this->inner->getMethodNameIn($schema);

        if (!$schema->hasMethod($innerMethodName)) {
            $schema->addMethod($innerMethodName, $this->inner->getMethod($schema));
        }
    }

    /**
     * The guard has no name of its own: it is named after the method of the wrapped validator in the class, which is
     * unique in the class (see Schema::claimMethodName()).
     */
    public function getMethodNameIn(Schema $schema): string
    {
        return 'filterPreTransformGuard_' . $this->inner->getMethodNameIn($schema);
    }

    public function getInnerValidator(): AbstractComposedPropertyValidator
    {
        return $this->inner;
    }

    /**
     * Returns a method that short-circuits when the value is already in the filter's
     * output type-space, and otherwise delegates to the wrapped composition validator.
     */
    public function getMethod(Schema $schema): MethodInterface
    {
        return new class (
            $this,
            $this->getMethodNameIn($schema),
            $this->inner->getMethodNameIn($schema),
        ) implements MethodInterface {
            public function __construct(
                private readonly FilterPreTransformGuardValidator $validator,
                private readonly string $guardMethodName,
                private readonly string $innerMethodName,
            ) {}

            public function getCode(): string
            {
                return $this->validator->renderGuardMethod($this->guardMethodName, $this->innerMethodName);
            }
        };
    }

    /**
     * @throws RenderException
     */
    public function renderGuardMethod(string $guardMethodName, string $innerMethodName): string
    {
        try {
            return $this->getRenderer()->renderTemplate(
                DIRECTORY_SEPARATOR . 'Validator' . DIRECTORY_SEPARATOR . 'FilterPreTransformGuard.phptpl',
                [
                    'guardMethodName' => $guardMethodName,
                    'innerMethodName' => $innerMethodName,
                    'skipCheck' => $this->skipCheck,
                    'viewHelper' => new RenderHelper($this->generatorConfiguration),
                ],
            );
        } catch (PHPMicroTemplateException $exception) {
            // @codeCoverageIgnoreStart
            throw new RenderException(
                "Can't render filter pre-transform guard $guardMethodName",
                0,
                $exception,
            );
            // @codeCoverageIgnoreEnd
        }
    }
}
