<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Nodes;

use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiPayload;

/**
 * Wraps nodes in a plain block, with no space between them, so they read as one unit.
 *
 * @since 6.0.0
 */
class Block extends Container
{
    /** @param list<Node> $children */
    public static function make(string $uid, array $children = []): self
    {
        return new self($uid, $children);
    }

    public function component(): string
    {
        return 'craft:block';
    }

    public function props(): array
    {
        return [];
    }

    public static function renderHtml(NodePayload $node, UiPayload $payload, UiHtmlRenderer $renderer): string
    {
        return Html::tag('div', $renderer->renderNodes($node->children ?? [], $payload), ['data-ui-node' => $node->uid]);
    }
}
