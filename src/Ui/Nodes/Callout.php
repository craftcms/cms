<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Nodes;

use CraftCms\Cms\Cp\Components\Callout as CalloutComponent;
use CraftCms\Cms\Support\Facades\HtmlSanitizers;
use CraftCms\Cms\Support\Facades\Markdown;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Contracts\FieldGridItem;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiPayload;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Traits\Conditionable;

/**
 * @since 6.0.0
 */
class Callout implements FieldGridItem
{
    use Conditionable;

    private string $variant = 'info';

    private ?string $appearance = null;

    private string|int|null $padding = null;

    private ?string $icon = null;

    private bool $dismissible = false;

    private int $width = 100;

    private bool $allowHtml = false;

    public function __construct(
        private readonly string $uid,
        private readonly string $content,
    ) {}

    public static function renderHtml(NodePayload $node, UiPayload $payload, UiHtmlRenderer $renderer): string
    {
        return CalloutComponent::make()
            ->variant($node->props['variant'])
            ->appearance($node->props['appearance'] ?? null)
            ->icon($node->props['icon'] ?? null)
            ->padding($node->props['padding'] ?? null)
            ->content(new HtmlString($node->props['html']))
            ->attributes([
                'class' => ["width-{$node->props['width']}"],
                'data-ui-node' => $node->uid,
                'data-dismissible' => $node->props['dismissible'],
            ])
            ->toHtml();
    }

    public static function make(string $uid, string $content): self
    {
        return new self($uid, $content);
    }

    public function variant(string $variant): static
    {
        $this->variant = $variant;

        return $this;
    }

    public function appearance(?string $appearance): static
    {
        $this->appearance = $appearance;

        return $this;
    }

    public function padding(string|int|null $padding): static
    {
        $this->padding = $padding;

        return $this;
    }

    public function icon(?string $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function dismissible(bool $dismissible = true): static
    {
        $this->dismissible = $dismissible;

        return $this;
    }

    /**
     * Keeps HTML in the content, sanitized, rather than showing it as text.
     */
    public function allowHtml(bool $allowHtml = true): static
    {
        $this->allowHtml = $allowHtml;

        return $this;
    }

    public function width(int $width): static
    {
        $this->width = $width;

        return $this;
    }

    public function component(): string
    {
        return 'craft:callout';
    }

    public function uid(): ?string
    {
        return $this->uid;
    }

    public function props(): array
    {
        return [
            'html' => $this->allowHtml
                ? HtmlSanitizers::sanitize(Markdown::parse($this->content))
                : Markdown::parse(Html::encode($this->content), 'pre-encoded'),
            'variant' => $this->variant,
            ...array_filter([
                'appearance' => $this->appearance,
                'icon' => $this->icon,
            ], fn (?string $value): bool => $value !== null),
            ...($this->padding !== null ? ['padding' => $this->padding] : []),
            'dismissible' => $this->dismissible,
            'width' => $this->width,
        ];
    }

    public function getControl(): ?Control
    {
        return null;
    }

    public function children(): array
    {
        return [];
    }
}
