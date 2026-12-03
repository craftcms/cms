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
 * Plain text, shown as written, line breaks included.
 *
 * @since 6.0.0
 */
class TextContent implements Node
{
    use Conditionable;

    private bool $monospace = false;

    private function __construct(
        private readonly string $uid,
        private readonly string $text,
    ) {}

    public static function make(string $uid, string $text): self
    {
        return new self($uid, $text);
    }

    /**
     * Sets the text in a small monospace font, as for source such as a template.
     */
    public function monospace(bool $monospace = true): static
    {
        $this->monospace = $monospace;

        return $this;
    }

    public function component(): string
    {
        return 'craft:text-content';
    }

    public function uid(): string
    {
        return $this->uid;
    }

    public function props(): array
    {
        return [
            'text' => $this->text,
            'monospace' => $this->monospace,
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
        return Html::tag('div', Html::encode($node->props['text']), [
            'class' => array_filter([
                'whitespace-pre-wrap',
                'wrap-anywhere',
                $node->props['monospace'] ? 'font-mono text-xs' : null,
            ]),
            'data-ui-node' => $node->uid,
        ]);
    }
}
