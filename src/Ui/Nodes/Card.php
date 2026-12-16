<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Nodes;

use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\Nodes\Concerns\HasLayout;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiPayload;

/**
 * A `<craft-card>`, with a label and actions across its top and the rest of its children as its body,
 * which can be given a layout.
 *
 *     Card::make('activation', [MarkdownContent::make('body', $body)->displayInPane(false)])
 *         ->label($subject)
 *         ->actions(Button::make('edit', t('Edit'))->icon('pencil')->url($url)->slideout());
 *
 * @since 6.0.0
 */
class Card extends Container
{
    use HasLayout;

    private ?string $label = null;

    /** @var list<string> */
    private array $actionUids = [];

    /** @param list<Node> $children */
    public static function make(string $uid, array $children = []): self
    {
        return new self($uid, $children);
    }

    public function label(?string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function actions(Node ...$actions): static
    {
        foreach ($actions as $action) {
            $this->actionUids[] = (string) $action->uid();
        }

        return $this->prepend(...$actions);
    }

    public function component(): string
    {
        return 'craft:card';
    }

    public function props(): array
    {
        return [
            'label' => $this->label,
            'actions' => $this->actionUids,
            ...$this->layoutProps(),
        ];
    }

    public static function renderHtml(NodePayload $node, UiPayload $payload, UiHtmlRenderer $renderer): string
    {
        $actionUids = $node->props['actions'] ?? [];
        $children = $node->children ?? [];
        $actions = array_values(array_filter($children, fn (NodePayload $child): bool => in_array($child->uid, $actionUids, true)));
        $body = array_values(array_filter($children, fn (NodePayload $child): bool => ! in_array($child->uid, $actionUids, true)));

        return Html::tag('craft-card',
            ($node->props['label'] !== null ? Html::tag('span', Html::encode($node->props['label']), ['slot' => 'label', 'class' => 'font-medium']) : '').
            ($actions !== [] ? Html::tag('div', $renderer->renderNodes($actions, $payload), ['slot' => 'actions']) : '').
            (isset($node->props['layout'])
                ? Html::tag('div', $renderer->renderNodes($body, $payload), self::layoutAttributes($node->props['layout']))
                : $renderer->renderNodes($body, $payload)),
            ['data-ui-node' => $node->uid],
        );
    }
}
