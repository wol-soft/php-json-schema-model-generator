<?php

declare(strict_types=1);

namespace PHPModelGenerator\Model\Validator;

use PHPMicroTemplate\Exception\PHPMicroTemplateException;
use PHPMicroTemplate\Render;
use PHPModelGenerator\Exception\RenderException;
use PHPModelGenerator\Model\Property\PropertyInterface;
use PHPModelGenerator\Model\Schema;
use PHPModelGenerator\Utils\RenderFactory;
use PHPModelGenerator\Utils\RenderHelper;

class PropertyTemplateValidator extends AbstractPropertyValidator
{
    /** @var Schema|null */
    protected $scope;

    private bool $executed = true;

    public function __construct(
        PropertyInterface $property,
        protected string $template,
        protected array $templateValues,
        string $exceptionClass,
        array $exceptionParams = [],
    ) {
        parent::__construct($property, $exceptionClass, $exceptionParams);
    }

    /**
     * Returns a copy which keeps describing the validation but is not rendered into the validation code.
     *
     * Used for a property which receives its value from the branch of a composition that validates and converts it
     * (a filtered value, the items of an array, the value of a composition on the property). The property still has
     * to expose the description: the output type of a transforming filter and the serializers of filtered values and
     * items are derived from the validators of a property. Deleting the validator instead would lose them, keeping it
     * executed would validate and convert the value outside of its branch.
     */
    public function withoutExecution(): static
    {
        $clone = clone $this;
        $clone->executed = false;

        return $clone;
    }

    public function isExecuted(): bool
    {
        return $this->executed;
    }

    public function setScope(Schema $schema): void
    {
        $this->scope = $schema;

        if (isset($this->templateValues['schema'])) {
            $this->templateValues['schema'] = $schema;
        }

        // Identity, not equality: only this very instance is a base validator of the schema. A loose comparison
        // would compare whole object graphs and could match an equal validator of a property.
        $this->templateValues['isBaseValidator'] = in_array($this, $schema->getBaseValidators(), true);
    }

    /**
     * Get the source code for the check to perform
     *
     * @throws RenderException
     */
    public function getCheck(): string
    {
        try {
            // trailing whitespace carries no meaning for a PHP expression check, but a template ending on its own
            // line (the common case) would otherwise leave a blank line behind wherever the check gets embedded
            return rtrim($this->getRenderer()->renderTemplate(
                $this->template,
                // make sure the current bound property is available in the template
                $this->templateValues + [
                    'property' => $this->property,
                    'propertyNameLiteral' => RenderHelper::exportScalar($this->property->getName()),
                ],
            ));
        } catch (PHPMicroTemplateException $exception) {
            throw new RenderException("Can't render property validation template {$this->template}", 0, $exception);
        }
    }

    protected function getRenderer(): Render
    {
        return RenderFactory::create(
            join(DIRECTORY_SEPARATOR, [__DIR__, '..', '..', 'Templates']) . DIRECTORY_SEPARATOR,
        );
    }
}
