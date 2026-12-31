<?php

declare(strict_types=1);

namespace CraftCms\Cms\FieldLayout\LayoutElements;

use CraftCms\Cms\Cp\Cp;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Experiment\Experiments;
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
use WeakMap;

use function CraftCms\Cms\t;

/**
 * LayoutGroup holds the field layout elements between it and its {@see LayoutGroupEnd}, which authors arrange by dragging
 * them into its box in the field layout designer.
 *
 * @since 6.0.0
 */
class LayoutGroup extends BaseUiElement
{
    public const string VIEW_MODE_INLINE = 'inline';

    public const string VIEW_MODE_GROUPED = 'grouped';

    public const string VIEW_MODE_PANE = 'pane';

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
     * @var self::VIEW_MODE_* How the group is set apart from the rest of the form
     */
    public string $viewMode = self::VIEW_MODE_INLINE;

    /**
     * @var self::COLLAPSIBLE_*|null How the group starts out, if it can be collapsed
     */
    public ?string $collapsible = null;

    /** @var WeakMap<UiContext, bool>|null */
    private static ?WeakMap $experimentInstalled = null;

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

    /** @param self::VIEW_MODE_* $viewMode */
    public function viewMode(string $viewMode): static
    {
        $this->viewMode = $viewMode;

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
        return $this->displayLabel() ?: t('Layout Group');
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
            Field::make(t('View Mode'), Choice::make('viewMode')
                ->presentation(ChoicePresentation::Radios)
                ->options(array_map(fn (array $mode): array => [
                    ...$mode,
                    'thumbnail' => Cp::illustration("images/content-block/{$mode['value']}.svg"),
                ], [
                    // The same as Content Block fields’
                    ['label' => t('Grouped'), 'value' => self::VIEW_MODE_GROUPED],
                    ['label' => t('In a pane'), 'value' => self::VIEW_MODE_PANE],
                    ['label' => t('Inline'), 'value' => self::VIEW_MODE_INLINE],
                ]))
                ->value($this->viewMode))
                ->instructions(t('How the fields in the group should be presented.')),
            Field::make(t('Collapsible'), Choice::make('collapsible')
                ->options([
                    ['label' => t('No, always open'), 'value' => ''],
                    ['label' => t('Yes, starts open'), 'value' => self::COLLAPSIBLE_OPEN],
                    ['label' => t('Yes, starts closed'), 'value' => self::COLLAPSIBLE_CLOSED],
                ])
                ->value($this->collapsible ?? ''))
                ->instructions(t('Whether authors should be able to collapse the group. If so, its label will always be shown.')),
        ];
    }

    #[Override]
    public function uiNode(FieldLayoutElementContext $context): ?Node
    {
        if (! $this->uid) {
            throw new InvalidArgumentException('Persisted Layout Group FieldLayout elements require stable UIDs.');
        }

        // Its fields show ungrouped, as they do in Craft CMS
        if (! self::experimentInstalled($context->ui)) {
            return null;
        }

        // FieldLayoutCompiler adds what follows to it.
        $group = Group::make($this->uid)
            ->label($this->displayLabel(site: true) ?: null)
            ->labelHidden($this->hideLabel && $this->collapsible === null)
            ->viewMode($this->viewMode)
            ->width($this->width);

        return $this->collapsible === null
            ? $group
            : $group->collapsible()->expanded($this->collapsible === self::COLLAPSIBLE_OPEN);
    }

    /**
     * Checks the experiment once per field layout compilation, which shares one UI context with all its groups.
     */
    private static function experimentInstalled(UiContext $ui): bool
    {
        // Weak keys, so each answer goes with its compilation
        self::$experimentInstalled ??= new WeakMap;

        return self::$experimentInstalled[$ui] ??= app(Experiments::class)->isInstalled('layoutGroups');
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
