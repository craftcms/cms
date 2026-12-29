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
use CraftCms\Cms\Ui\UiContext;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\t;

/**
 * FieldGroup groups the elements that follow it in a field layout, up to the next field group, heading, line break,
 * or horizontal rule.
 *
 * @since 6.0.0
 */
class FieldGroup extends BaseUiElement
{
    public const string STYLE_PLAIN = 'plain';

    public const string STYLE_BOX = 'box';

    public const string STYLE_PANE = 'pane';

    public const string STYLE_COLLAPSIBLE = 'collapsible';

    /**
     * @var string The group’s label, if it has one
     */
    public string $label = '';

    /**
     * @var self::STYLE_* How the group is set apart from the rest of the form
     */
    public string $style = self::STYLE_PLAIN;

    public static function make(string $label = ''): static
    {
        return app(static::class)->label($label);
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** @param self::STYLE_* $style */
    public function style(string $style): static
    {
        $this->style = $style;

        return $this;
    }

    #[Override]
    public function hasCustomWidth(): bool
    {
        return true;
    }

    protected function selectorLabel(): string
    {
        return $this->displayLabel() ?: t('Field Group');
    }

    protected function selectorIcon(): ?string
    {
        return 'object-group';
    }

    #[Override]
    protected function selectorIndicatorHtml(): string
    {
        if ($this->style !== self::STYLE_COLLAPSIBLE) {
            return parent::selectorIndicatorHtml();
        }

        $label = t('Collapsible, starts closed');

        return Html::tag('div', Icons::svg('chevron-right'), [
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
            Field::make(t('Label'), Text::make('label')->value($this->label)),
            Field::make(t('Style'), Choice::make('style')
                ->options([
                    ['label' => t('Plain'), 'value' => self::STYLE_PLAIN],
                    ['label' => t('Box'), 'value' => self::STYLE_BOX],
                    ['label' => t('Pane'), 'value' => self::STYLE_PANE],
                    ['label' => t('Collapsible'), 'value' => self::STYLE_COLLAPSIBLE],
                ])
                ->value($this->style))
                ->instructions(t('How to show everything up to the next field group, heading, line break, or horizontal rule. Full-width plain groups get a line between them. Collapsible groups start closed.')),
        ];
    }

    #[Override]
    public function uiNode(FieldLayoutElementContext $context): ?Node
    {
        if (! $this->uid) {
            throw new InvalidArgumentException('Persisted Field Group FieldLayout elements require stable UIDs.');
        }

        // FieldLayoutCompiler adds what follows to it.
        $group = Group::make($this->uid)
            ->label($this->displayLabel(site: true) ?: null)
            ->width($this->width);

        return $this->style === self::STYLE_COLLAPSIBLE
            ? $group->collapsible()->variant(Group::VARIANT_PLAIN)
            : $group->variant($this->style);
    }

    /** A collapsible group needs something to click. */
    private function displayLabel(bool $site = false): string
    {
        if ($this->label !== '') {
            return $site ? t($this->label, category: 'site') : $this->label;
        }

        return $this->style === self::STYLE_COLLAPSIBLE ? t('Advanced') : '';
    }
}
