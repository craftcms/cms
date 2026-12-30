<?php

declare(strict_types=1);

namespace CraftCms\Cms\FieldLayout\LayoutElements;

use CraftCms\Cms\Cp\Cp;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\Checkbox;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Nodes\Action;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\UiContext;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\t;

/**
 * LayoutGroupMarker starts a layout group, which holds the elements after it in a field layout, up to the next layout group,
 * heading, or horizontal rule.
 *
 * @since 6.0.0
 */
class LayoutGroupMarker extends BaseUiElement
{
    public const string STYLE_PLAIN = 'plain';

    public const string STYLE_BOX = 'box';

    public const string STYLE_PANE = 'pane';

    public const string COLLAPSIBLE_OPEN = 'open';

    public const string COLLAPSIBLE_CLOSED = 'closed';

    /**
     * @var string The group’s label
     */
    public string $label = '';

    /**
     * @var bool Whether the label should only be shown in the field layout designer and announced by assistive
     *           technology. Collapsible groups always show theirs.
     */
    public bool $hideLabel = false;

    /**
     * @var self::STYLE_* How the group is set apart from the rest of the form
     */
    public string $style = self::STYLE_PLAIN;

    /**
     * @var self::COLLAPSIBLE_*|null How the group starts out, if it can be collapsed
     */
    public ?string $collapsible = null;

    public static function make(string $label = ''): static
    {
        return app(static::class)->label($label);
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function hideLabel(bool $hideLabel = true): static
    {
        $this->hideLabel = $hideLabel;

        return $this;
    }

    /** @param self::STYLE_* $style */
    public function style(string $style): static
    {
        $this->style = $style;

        return $this;
    }

    /**
     * Makes the group collapsible.
     *
     * @param  self::COLLAPSIBLE_*|null  $collapsible  How the group starts out, or `null` to always show it
     */
    public function collapsible(?string $collapsible = self::COLLAPSIBLE_CLOSED): static
    {
        $this->collapsible = $collapsible;

        return $this;
    }

    #[Override]
    public function hasCustomWidth(): bool
    {
        return true;
    }

    protected function selectorLabel(): string
    {
        return $this->displayLabel() ?: t('Layout Group Marker');
    }

    protected function selectorIcon(): ?string
    {
        return 'object-group';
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

    #[Override]
    public function hasSettings(): bool
    {
        return true;
    }

    #[Override]
    protected function settingsNodes(UiContext $context): array
    {
        return [
            Field::make(t('Label'), Text::make('label')->value($this->label))
                ->actions(Action::make(
                    Checkbox::make('hideLabel')->label(t('Hide'))->value($this->hideLabel),
                )),
            Field::make(t('View Mode'), Choice::make('style')
                ->presentation(ChoicePresentation::Radios)
                ->options(array_map(fn (array $mode): array => [
                    'label' => $mode['label'],
                    'value' => $mode['value'],
                    'thumbnail' => Cp::illustration("images/content-block/{$mode['image']}.svg"),
                ], [
                    // The same as Content Block fields’
                    ['label' => t('Grouped'), 'value' => self::STYLE_BOX, 'image' => 'grouped'],
                    ['label' => t('In a pane'), 'value' => self::STYLE_PANE, 'image' => 'pane'],
                    ['label' => t('Inline'), 'value' => self::STYLE_PLAIN, 'image' => 'inline'],
                ]))
                ->value($this->style))
                ->instructions(t('How to show everything up to the next layout group, heading, or horizontal rule. Full-width inline groups get a line between them.')),
            Field::make(t('Collapsible'), Choice::make('collapsible')
                ->options([
                    ['label' => t('No, always open'), 'value' => ''],
                    ['label' => t('Yes, starts open'), 'value' => self::COLLAPSIBLE_OPEN],
                    ['label' => t('Yes, starts closed'), 'value' => self::COLLAPSIBLE_CLOSED],
                ])
                ->value($this->collapsible ?? ''))
                ->instructions(t('Whether authors can collapse the group. Its label always shows then, and is “Advanced” if left blank.')),
        ];
    }

    #[Override]
    public function uiNode(FieldLayoutElementContext $context): ?Node
    {
        if (! $this->uid) {
            throw new InvalidArgumentException('Persisted Layout Group Marker FieldLayout elements require stable UIDs.');
        }

        // FieldLayoutCompiler adds what follows to it.
        $group = Group::make($this->uid)
            ->label($this->displayLabel(site: true) ?: null)
            ->labelHidden($this->hideLabel && $this->collapsible === null)
            ->variant($this->style)
            ->width($this->width);

        return $this->collapsible === null
            ? $group
            : $group->collapsible()->expanded($this->collapsible === self::COLLAPSIBLE_OPEN);
    }

    /** A collapsible group needs something to click. */
    private function displayLabel(bool $site = false): string
    {
        if ($this->label !== '') {
            return $site ? t($this->label, category: 'site') : $this->label;
        }

        return $this->collapsible === null ? '' : t('Advanced');
    }
}
