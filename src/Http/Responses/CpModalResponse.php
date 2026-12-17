<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Responses;

use CraftCms\Cms\Support\Facades\DeltaRegistry;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Support\Facades\InputNamespace;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Traits\Conditionable;
use Stringable;

use function CraftCms\Cms\template;

/**
 * @since 6.0.0
 */
class CpModalResponse implements Responsable
{
    use Conditionable;

    /**
     * @var callable|null Callable that will be called before other properties are added to the modal.
     *
     * @see prepareModal()
     */
    public $prepareModal;

    /**
     * @var array<string, mixed> Custom attributes to add to the `<form>` tag.
     *
     * See [[\CraftCms\Cms\Support\Html::renderTagAttributes()]] for supported attribute syntaxes.
     *
     * @see formAttributes()
     */
    public array $formAttributes = [];

    /**
     * @var string|null The form action.
     *
     * @see action()
     */
    public ?string $action = null;

    /**
     * @var string|null The submit button label.
     *
     * @see submitButtonLabel()
     */
    public ?string $submitButtonLabel = null;

    /**
     * @var string|Stringable|callable|null The content HTML.
     *
     * @see contentHtml()
     * @see contentTemplate()
     */
    public $contentHtml;

    public ?Ui $ui = null;

    /** @var array<string, mixed> */
    public array $uiValues = [];

    /**
     * @var string|Stringable|callable|null The errors summary HTML (DEV-212).
     *
     * @see errorSummary()
     * @see errorSummaryTemplate()
     */
    public $errorSummary;

    /**
     * Sets a callable that will be called before other properties are added to the modal.
     */
    public function prepareModal(?callable $value): self
    {
        $this->prepareModal = $value;

        return $this;
    }

    /**
     * Sets custom attributes that should be added to the `<form>` tag.
     *
     * See [[\yii\helpers\BaseHtml::renderTagAttributes()]] for supported attribute syntaxes.
     */
    /** @param array<string, mixed> $value */
    public function formAttributes(array $value): self
    {
        $this->formAttributes = $value;

        return $this;
    }

    /**
     * Sets the form action.
     */
    public function action(?string $value): self
    {
        $this->action = $value;

        return $this;
    }

    /**
     * Sets the submit button label.
     */
    public function submitButtonLabel(?string $value): self
    {
        $this->submitButtonLabel = $value;

        return $this;
    }

    /**
     * Sets the content HTML.
     */
    public function contentHtml(callable|string|Stringable|null $value): self
    {
        $this->contentHtml = $value;

        return $this;
    }

    /**
     * Sets a Ui to render alongside any legacy content HTML.
     *
     * @param  array<string, mixed>  $values
     */
    public function ui(?Ui $ui, array $values = []): self
    {
        $this->ui = $ui;
        $this->uiValues = $values;

        return $this;
    }

    /**
     * Sets a template that should be used to render the content HTML.
     */
    /** @param array<string, mixed> $variables */
    public function contentTemplate(string $template, array $variables = []): self
    {
        return $this->contentHtml(
            fn (): string => template($template, $variables, templateMode: TemplateMode::Cp)
        );
    }

    /**
     * Sets the errors summary HTML.
     */
    public function errorSummary(callable|string|Stringable|null $value): self
    {
        $this->errorSummary = $value;

        return $this;
    }

    /**
     * Sets a template that should be used to render the errors summary HTML.
     */
    /** @param array<string, mixed> $variables */
    public function errorSummaryTemplate(string $template, array $variables = []): self
    {
        return $this->errorSummary(
            fn (): string => template($template, $variables, templateMode: TemplateMode::Cp)
        );
    }

    public function toResponse($request): JsonResponse
    {
        $namespace = Str::random(10, extendedChars: false);

        if ($this->prepareModal) {
            $containerId = $request->header('X-Craft-Container-Id');

            abort_unless((bool) $containerId, 400, 'Request missing the X-Craft-Container-Id header.');

            InputNamespace::with($namespace, fn (): mixed => call_user_func($this->prepareModal, $this, $containerId));
        }

        $content = InputNamespace::namespaceInputs(function (): string {
            $components = [];
            if ($this->contentHtml) {
                $components[] = ! is_string($this->contentHtml) && is_callable($this->contentHtml) ? call_user_func($this->contentHtml) : $this->contentHtml;
            }
            if ($this->ui !== null) {
                $components[] = app(UiHtmlRenderer::class)->render(
                    app(UiResolver::class)->resolve($this->ui, new UiContext(values: $this->uiValues)),
                );
            }
            if ($this->action) {
                $components[] = Html::actionInput($this->action, [
                    'class' => 'action-input',
                ]);
            }

            return implode("\n", $components);
        }, $namespace);

        $errorSummary = $this->errorSummary ? InputNamespace::namespaceInputs($this->errorSummary, $namespace) : null;

        return new JsonResponse([
            'namespace' => $namespace,
            'formAttributes' => $this->formAttributes,
            'action' => $this->action,
            'submitButtonLabel' => $this->submitButtonLabel,
            'content' => $content,
            'errorSummary' => $errorSummary,
            'headHtml' => HtmlStack::headHtml(),
            'bodyHtml' => HtmlStack::bodyHtml(),
            'deltaNames' => DeltaRegistry::getNames(),
            'initialDeltaValues' => DeltaRegistry::getInitialValues(),
        ]);
    }
}
