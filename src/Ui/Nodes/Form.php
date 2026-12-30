<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Nodes;

use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\Nodes\Concerns\HasLayout;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiPayload;
use InvalidArgumentException;

/**
 * Sends a request when a {@see Button::submit()} button inside it is pressed,
 * apart from the screen’s own form, with the values of the controls inside it.
 *
 *     Form::make('rebuild', [
 *         Button::make('rebuild-submit', t('Rebuild'))->submit(),
 *     ])->action(action([ProjectConfigController::class, 'rebuild']));
 *
 * @since 6.0.0
 */
class Form extends Container
{
    use HasLayout;

    private const array METHODS = ['get', 'post', 'put', 'patch', 'delete'];

    private ?string $action = null;

    private string $method = 'post';

    /** @var array<string, mixed> */
    private array $params = [];

    private ?string $confirm = null;

    private bool $navigates = false;

    /** @param list<Node> $children */
    public static function make(string $uid, array $children = []): self
    {
        return new self($uid, $children);
    }

    /**
     * The URL the request goes to.
     */
    public function action(string $url): static
    {
        $this->action = $url;

        return $this;
    }

    public function method(string $method): static
    {
        $method = strtolower($method);

        if (! in_array($method, self::METHODS, true)) {
            throw new InvalidArgumentException("Unsupported form method [$method].");
        }

        $this->method = $method;

        return $this;
    }

    /**
     * Data sent with the request.
     *
     * @param  array<string, mixed>  $params
     */
    public function params(array $params): static
    {
        $this->params = $params;

        return $this;
    }

    /**
     * Asks the user to confirm before the request is sent.
     */
    public function confirm(?string $message): static
    {
        $this->confirm = $message;

        return $this;
    }

    /**
     * Sends the request as a page visit, even from a slideout, for a form whose
     * response is another screen, such as the project config updater.
     */
    public function navigates(bool $navigates = true): static
    {
        $this->navigates = $navigates;

        return $this;
    }

    public function component(): string
    {
        return 'craft:form';
    }

    public function props(): array
    {
        if ($this->action === null) {
            throw new InvalidArgumentException("Form [{$this->uid()}] needs an action.");
        }

        return [
            'action' => $this->action,
            'method' => $this->method,
            ...($this->params !== [] ? ['params' => $this->params] : []),
            ...($this->confirm !== null ? ['confirm' => $this->confirm] : []),
            ...($this->navigates ? ['navigates' => true] : []),
            ...$this->layoutProps(),
        ];
    }

    public static function renderHtml(NodePayload $node, UiPayload $payload, UiHtmlRenderer $renderer): string
    {
        $props = $node->props;
        $method = $props['method'];
        $children = $renderer->renderNodes($node->children ?? [], $payload);

        if (isset($props['layout'])) {
            $children = Html::tag('div', $children, self::layoutAttributes($props['layout']));
        }

        $inputs = '';

        if ($method !== 'get') {
            $inputs .= Html::csrfInput();

            if ($method !== 'post') {
                $inputs .= Html::hiddenInput('_method', strtoupper($method));
            }
        }

        foreach (self::flatten($props['params'] ?? []) as $name => $value) {
            $inputs .= Html::hiddenInput($name, $value);
        }

        return Html::tag('form', $inputs.$children, array_filter([
            'method' => $method === 'get' ? 'get' : 'post',
            'action' => $props['action'],
            'data-confirm' => $props['confirm'] ?? null,
            'data-ui-node' => $node->uid,
        ]));
    }

    /**
     * Flattens params into input names and values, as a form posts them.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $params
     * @return array<string, string>
     */
    public static function flatten(array $params, ?string $prefix = null): array
    {
        $inputs = [];

        foreach ($params as $key => $value) {
            $name = $prefix === null ? (string) $key : "{$prefix}[$key]";

            if (is_array($value)) {
                $inputs += self::flatten($value, $name);
            } elseif ($value !== null) {
                $inputs[$name] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        }

        return $inputs;
    }
}
