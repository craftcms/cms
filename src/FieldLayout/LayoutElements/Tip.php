<?php

declare(strict_types=1);

namespace CraftCms\Cms\FieldLayout\LayoutElements;

use CraftCms\Cms\Field\Markdown as MarkdownField;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Markdown as MarkdownControl;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\UiContext;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class Tip extends BaseUiElement
{
    public const string STYLE_TIP = 'tip';

    public const string STYLE_WARNING = 'warning';

    public string $tip = '';

    /**
     * @var bool Whether the tip can be dismissed by user
     */
    public bool $dismissible = false;

    /**
     * @var self::STYLE_TIP|self::STYLE_WARNING The tip style (`tip` or `warning`)
     */
    public string $style = self::STYLE_TIP;

    public static function make(string $tip): static
    {
        return app(static::class)->tip($tip);
    }

    public function tip(string $tip): static
    {
        $this->tip = $tip;

        return $this;
    }

    public function dismissible(bool $dismissible = true): static
    {
        $this->dismissible = $dismissible;

        return $this;
    }

    public function warning(bool $warning = true): static
    {
        $this->style = $warning ? self::STYLE_WARNING : self::STYLE_TIP;

        return $this;
    }

    protected function selectorLabel(): string
    {
        $tip = trim($this->tip);

        if ($tip !== '') {
            return $this->tip;
        }

        return $this->_isTip() ? t('Tip') : t('Warning');
    }

    protected function selectorIcon(): ?string
    {
        return $this->_isTip() ? 'lightbulb' : 'triangle-exclamation';
    }

    #[Override]
    public function hasCustomWidth(): bool
    {
        return true;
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
            Field::make($this->_isTip() ? t('Tip') : t('Warning'), MarkdownControl::make('tip')
                ->toolbarButtons(MarkdownField::DEFAULT_TOOLBAR_BUTTONS)
                ->rows(1)
                ->value($this->tip))
                ->instructions(t('Can contain Markdown formatting.')),
            Field::make(t('Can be dismissed?'), Lightswitch::make('dismissible')
                ->value($this->dismissible))
                ->instructions(t('Whether this can be dismissed by a user and not shown again.')),
        ];
    }

    #[Override]
    public function uiNode(FieldLayoutElementContext $context): ?Node
    {
        if (trim($this->tip) === '') {
            return null;
        }

        if (! $this->uid) {
            throw new InvalidArgumentException('Persisted Tip FieldLayout elements require stable UIDs.');
        }

        return Callout::make($this->uid, t($this->tip, category: 'site'))
            ->variant($this->_isTip() ? 'info' : 'warning')
            ->dismissible($this->dismissible)
            ->width($this->width);
    }

    /**
     * Returns whether this should have a tip style.
     */
    private function _isTip(): bool
    {
        return $this->style !== self::STYLE_WARNING;
    }
}
