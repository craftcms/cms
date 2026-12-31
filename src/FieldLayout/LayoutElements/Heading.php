<?php

declare(strict_types=1);

namespace CraftCms\Cms\FieldLayout\LayoutElements;

use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\Heading as HeadingNode;
use CraftCms\Cms\Ui\UiContext;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\t;

/**
 * Heading represents an `<h2>` UI element that can be included in field layouts.
 *
 * @since 6.0.0
 */
class Heading extends BaseUiElement
{
    public const string COLLAPSIBLE_OPEN = 'open';

    public const string COLLAPSIBLE_CLOSED = 'closed';

    /**
     * @var string The heading text
     */
    public string $heading = '';

    /**
     * @var self::COLLAPSIBLE_*|null How the section under the heading starts out, if it can be collapsed. It holds
     *                               everything up to the next heading or horizontal rule.
     */
    public ?string $collapsible = null;

    public static function make(string $heading): static
    {
        return app(static::class)->heading($heading);
    }

    public function heading(string $heading): static
    {
        $this->heading = $heading;

        return $this;
    }

    /**
     * Makes the section under the heading collapsible.
     *
     * @param  self::COLLAPSIBLE_*|null  $collapsible  How the section starts out, or `null` to always show it
     */
    public function collapsible(?string $collapsible = self::COLLAPSIBLE_CLOSED): static
    {
        $this->collapsible = $collapsible;

        return $this;
    }

    protected function selectorLabel(): string
    {
        return $this->heading ?: t('Heading');
    }

    #[Override]
    protected function selectorIndicatorHtml(): string
    {
        if ($this->collapsible === null) {
            return parent::selectorIndicatorHtml();
        }

        $open = $this->collapsible === self::COLLAPSIBLE_OPEN;
        $label = $open ? t('Collapsible, starts open') : t('Collapsible, starts closed');

        return Html::tag('div', Icons::svg($open ? 'chevron-down' : 'chevron-right'), [
            'class' => ['cp-icon', 'fld-collapsible-indicator'],
            'title' => $label,
            'role' => 'img',
            'aria' => ['label' => $label],
        ]).parent::selectorIndicatorHtml();
    }

    protected function selectorIcon(): ?string
    {
        return 'hashtag';
    }

    #[Override]
    public function hasSettings(): bool
    {
        return true;
    }

    #[Override]
    protected function settingsNodes(UiContext $context): array
    {
        return [
            Field::make(t('Heading'), Text::make('heading')->value($this->heading)),
            Field::make(t('Collapsible'), Choice::make('collapsible')
                ->options([
                    ['label' => t('No, always open'), 'value' => ''],
                    ['label' => t('Yes, starts open'), 'value' => self::COLLAPSIBLE_OPEN],
                    ['label' => t('Yes, starts closed'), 'value' => self::COLLAPSIBLE_CLOSED],
                ])
                ->value($this->collapsible ?? ''))
                ->instructions(t('Whether authors can collapse everything up to the next heading or horizontal rule.')),
        ];
    }

    #[Override]
    public function uiNode(FieldLayoutElementContext $context): ?Node
    {
        if (! $this->uid) {
            throw new InvalidArgumentException('Persisted Heading FieldLayout elements require stable UIDs.');
        }

        $heading = t($this->heading, category: 'site');

        if ($this->collapsible === null || $heading === '') {
            return HeadingNode::make($this->uid, $heading);
        }

        // FieldLayoutCompiler adds the section's nodes to it.
        return Group::make($this->uid)
            ->label($heading)
            ->collapsible()
            ->expanded($this->collapsible === self::COLLAPSIBLE_OPEN)
            ->heading()
            ->width(100);
    }
}
