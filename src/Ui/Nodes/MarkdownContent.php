<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Nodes;

use CraftCms\Cms\Cp\Components\Pane;
use CraftCms\Cms\Cp\Enums\PaneAppearance;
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
class MarkdownContent implements FieldGridItem
{
    use Conditionable;

    private bool $displayInPane = true;

    private int $width = 100;

    private function __construct(
        private readonly string $uid,
        private readonly string $html,
    ) {}

    public static function renderHtml(NodePayload $node, UiPayload $payload, UiHtmlRenderer $renderer): string
    {
        $attributes = [
            'class' => ['markdown', 'prose', "width-{$node->props['width']}"],
            'data-ui-node' => $node->uid,
        ];

        if ($node->props['displayInPane']) {
            return Pane::make()
                ->appearance(PaneAppearance::OutlineFill)
                ->content(new HtmlString($node->props['html']))
                ->attributes($attributes)
                ->toHtml();
        }

        return Html::tag('div', $node->props['html'], $attributes);
    }

    public static function make(string $uid, string $content): self
    {
        return new self(
            $uid,
            HtmlSanitizers::sanitize(Markdown::parse($content)),
        );
    }

    public function displayInPane(bool $displayInPane = true): static
    {
        $this->displayInPane = $displayInPane;

        return $this;
    }

    public function width(int $width): static
    {
        $this->width = $width;

        return $this;
    }

    public function component(): string
    {
        return 'craft:markdown-content';
    }

    public function uid(): ?string
    {
        return $this->uid;
    }

    public function props(): array
    {
        return [
            'html' => $this->html,
            'displayInPane' => $this->displayInPane,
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
