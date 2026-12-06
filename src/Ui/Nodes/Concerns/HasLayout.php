<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Nodes\Concerns;

use CraftCms\Cms\Ui\Enums\Alignment;
use CraftCms\Cms\Ui\Enums\Direction;
use CraftCms\Cms\Ui\Enums\Spacing;

/**
 * Lays a node’s children out in a column or a row, with the space between them set by the node.
 *
 * Unset, a node’s layout is vertical, with the gap between fields (`lg`). In a row, a child’s width is its share of the row.
 *
 * @phpstan-type Layout array{direction: string, gap?: string, align?: string, wrap?: true}
 */
trait HasLayout
{
    private ?Direction $direction = null;

    private ?Spacing $gap = null;

    private ?Alignment $align = null;

    private bool $wrap = false;

    public function direction(?Direction $direction): static
    {
        $this->direction = $direction;

        return $this;
    }

    /**
     * Sets the space between the children. Defaults to the space between fields, `lg`.
     */
    public function gap(?Spacing $gap): static
    {
        $this->gap = $gap;

        return $this;
    }

    /**
     * Aligns the children across the layout: along a row’s height, or a column’s width.
     */
    public function align(?Alignment $align): static
    {
        $this->align = $align;

        return $this;
    }

    /**
     * Lets a row’s children wrap onto more rows when they don’t fit.
     */
    public function wrap(bool $wrap = true): static
    {
        $this->wrap = $wrap;

        return $this;
    }

    /** @return array{layout?: Layout} */
    protected function layoutProps(): array
    {
        if ($this->direction === null && $this->gap === null && $this->align === null && ! $this->wrap) {
            return [];
        }

        return ['layout' => array_filter([
            'direction' => ($this->direction ?? Direction::Vertical)->value,
            'gap' => $this->gap?->value,
            'align' => $this->align?->value,
            'wrap' => $this->wrap ?: null,
        ])];
    }

    /**
     * The attributes of the element a layout’s children are rendered in, for server-rendered HTML.
     *
     * @param  Layout  $layout
     * @return array{class: list<string>, style: string|null}
     */
    protected static function layoutAttributes(array $layout): array
    {
        $gap = $layout['gap'] ?? null;

        return [
            'class' => array_values(array_filter([
                'ui-layout',
                $layout['direction'] === Direction::Horizontal->value ? 'ui-layout--horizontal' : null,
                ($layout['wrap'] ?? false) ? 'ui-layout--wrap' : null,
                isset($layout['align']) ? "ui-layout--align-{$layout['align']}" : null,
            ])),
            'style' => $gap !== null ? sprintf('--ui-layout-gap: %s', $gap === Spacing::None->value ? '0' : "var(--c-spacing-$gap)") : null,
        ];
    }
}
