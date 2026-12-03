<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Nodes;

use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiPayload;
use Illuminate\Support\Traits\Conditionable;

/**
 * A button that goes to a URL, or opens it in a slideout.
 *
 * @since 6.0.0
 */
class Button implements Node
{
    use Conditionable;

    private ?string $icon = null;

    private bool $iconOnly = false;

    private ?string $url = null;

    private bool $slideout = false;

    private function __construct(
        private readonly string $uid,
        private readonly string $label,
    ) {}

    public static function make(string $uid, string $label): self
    {
        return new self($uid, $label);
    }

    public function icon(?string $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    /**
     * Shows only the icon, with the label for assistive technology.
     */
    public function iconOnly(bool $iconOnly = true): static
    {
        $this->iconOnly = $iconOnly;

        return $this;
    }

    public function url(?string $url): static
    {
        $this->url = $url;

        return $this;
    }

    /**
     * Opens the URL’s screen in a slideout, rather than going to it.
     */
    public function slideout(bool $slideout = true): static
    {
        $this->slideout = $slideout;

        return $this;
    }

    public function component(): string
    {
        return 'craft:button';
    }

    public function uid(): string
    {
        return $this->uid;
    }

    public function props(): array
    {
        return [
            'label' => $this->label,
            'icon' => $this->icon,
            'iconOnly' => $this->iconOnly,
            'url' => $this->url,
            'slideout' => $this->slideout,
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

    public static function renderHtml(NodePayload $node, UiPayload $payload, UiHtmlRenderer $renderer): string
    {
        $props = $node->props;
        $icon = $props['icon'] !== null
            ? Html::tag('craft-icon', '', array_filter([
                'name' => $props['icon'],
                'label' => $props['iconOnly'] ? $props['label'] : null,
            ]))
            : '';

        return Html::tag('craft-button', $icon.($props['iconOnly'] ? '' : Html::encode($props['label'])), array_filter([
            'href' => $props['url'],
            'variant' => $props['iconOnly'] ? 'plain' : null,
            'size' => $props['iconOnly'] ? 'small' : null,
            'icon' => $props['iconOnly'] ?: null,
            'data-slideout' => $props['slideout'] ?: null,
            'data-ui-node' => $node->uid,
        ]));
    }
}
