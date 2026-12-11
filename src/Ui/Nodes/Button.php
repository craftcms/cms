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

    private bool $submit = false;

    private ?string $variant = null;

    private bool $download = false;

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

    /**
     * The `craft-button` variant, such as `primary`, or a color like `accent`.
     */
    public function variant(?string $variant): static
    {
        $this->variant = $variant;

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

    /**
     * Downloads the URL’s file, rather than going to it.
     */
    public function download(bool $download = true): static
    {
        $this->download = $download;

        return $this;
    }

    /**
     * Submits the {@see Form} the button is in, or the screen’s own form outside one.
     */
    public function submit(bool $submit = true): static
    {
        $this->submit = $submit;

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
            ...($this->submit ? ['submit' => true] : []),
            ...($this->variant !== null ? ['variant' => $this->variant] : []),
            ...($this->download ? ['download' => true] : []),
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

        // Without JavaScript a craft-button is only text, so a form gets a native button to submit it.
        if (($props['submit'] ?? false) && $props['url'] === null) {
            return Html::tag('button', Html::encode($props['label']), [
                'type' => 'submit',
                'class' => ($props['variant'] ?? null) === 'primary' ? ['btn', 'submit'] : ['btn'],
                'data-ui-node' => $node->uid,
            ]);
        }

        $icon = $props['icon'] !== null
            ? Html::tag('craft-icon', '', array_filter([
                'name' => $props['icon'],
                'label' => $props['iconOnly'] ? $props['label'] : null,
                'slot' => $props['iconOnly'] ? null : 'prefix',
            ]))
            : '';

        $id = $props['iconOnly'] ? Html::id() : null;

        // An icon-only button's visible label. Its icon's label still names a link, whose anchor the tooltip can't reach.
        $tooltip = $id !== null
            ? Html::tag('craft-tooltip', Html::encode($props['label']), ['for' => $id, 'invoker-relation' => 'label'])
            : '';

        // Without JavaScript a craft-button with a URL is only text, so a URL gets a native link.
        if ($props['url'] !== null) {
            $label = $props['iconOnly']
                ? Html::tag('span', Html::encode($props['label']), ['class' => 'visually-hidden'])
                : Html::encode($props['label']);

            // The link's text names it, so its icon is decorative.
            $linkIcon = $props['icon'] !== null ? Html::tag('craft-icon', '', ['name' => $props['icon']]) : '';

            return Html::a($linkIcon.$label, $props['url'], array_filter([
                'id' => $id,
                'class' => 'btn',
                'download' => $props['download'] ?? null,
                'data-slideout' => $props['slideout'] ?: null,
                'data-ui-node' => $node->uid,
            ])).$tooltip;
        }

        return Html::tag('craft-button', $icon.($props['iconOnly'] ? '' : Html::encode($props['label'])), array_filter([
            'id' => $id,
            'type' => ($props['submit'] ?? false) ? 'submit' : null,
            'href' => $props['url'],
            'variant' => $props['iconOnly'] ? 'plain' : ($props['variant'] ?? null),
            'download' => $props['download'] ?? null,
            'size' => $props['iconOnly'] ? 'small' : null,
            'icon' => $props['iconOnly'] ?: null,
            'data-slideout' => $props['slideout'] ?: null,
            'data-ui-node' => $node->uid,
        ])).$tooltip;
    }
}
