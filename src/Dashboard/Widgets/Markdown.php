<?php

declare(strict_types=1);

namespace CraftCms\Cms\Dashboard\Widgets;

use CraftCms\Cms\Component\Contracts\ProjectConfigCompatible;
use CraftCms\Cms\Field\Markdown as MarkdownField;
use CraftCms\Cms\Support\Facades\HtmlSanitizers;
use CraftCms\Cms\Support\Facades\Markdown as MarkdownParser;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Controls\IconPicker;
use CraftCms\Cms\Ui\Controls\Markdown as MarkdownControl;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Override;

use function CraftCms\Cms\t;

/**
 * A custom widget that shows Markdown content, which admins create in
 * Settings → Dashboard. Its content and text are translated in the `site`
 * category, and its HTML is sanitized, as the Markdown field layout
 * element's is.
 *
 * @since 6.0.0
 */
class Markdown extends Widget implements ProjectConfigCompatible
{
    /** The widget's name in New widget menus. */
    public string $label = '';

    public ?string $icon = null;

    /** The most columns the widget can span, or `null` for no limit. */
    public ?int $maxColspan = null {
        set(int|string|null $value) {
            $this->maxColspan = $value === null || $value === '' ? null : (int) $value;
        }
    }

    /** The widget's heading. Blank for none. */
    public string $title = '';

    public string $subtitle = '';

    public string $content = '';

    /**
     * The widget's key on the dashboard that admins added it to, such as
     * `w-7f3a2c`, which makes each Markdown widget a type of its own. Not a
     * setting.
     */
    public ?string $key = null;

    #[Override]
    public function settingsAttributes(): array
    {
        return array_values(array_diff(parent::settingsAttributes(), ['key']));
    }

    #[Override]
    public function getType(): string
    {
        return $this->key === null ? static::class : static::class.':'.$this->key;
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Markdown');
    }

    #[Override]
    public static function icon(): ?string
    {
        return 'markdown';
    }

    /**
     * Admins add Markdown widgets in Settings → Dashboard; users only get
     * the ones made there.
     */
    #[Override]
    public static function isSelectable(): bool
    {
        return false;
    }

    #[Override]
    public static function isProjectConfigOnly(): bool
    {
        return true;
    }

    #[Override]
    public function component(): ?string
    {
        return 'craft:html-widget';
    }

    #[Override]
    public function getDisplayName(): string
    {
        return $this->translate($this->label) ?? static::displayName();
    }

    #[Override]
    public function getIcon(): ?string
    {
        return $this->icon ?: static::icon();
    }

    #[Override]
    public function getMaxColspan(): ?int
    {
        return $this->maxColspan;
    }

    #[Override]
    public function getTitle(): ?string
    {
        return $this->translate($this->title);
    }

    #[Override]
    public function getSubtitle(): ?string
    {
        return $this->translate($this->subtitle);
    }

    #[Override]
    public function props(): array
    {
        // Styled like the Markdown field layout element's content.
        return ['html' => Html::tag('div', HtmlSanitizers::sanitize(MarkdownParser::parse(t($this->content, category: 'site'))), [
            'class' => ['markdown', 'prose'],
        ])];
    }

    #[Override]
    public function getRules(): array
    {
        return [
            'label' => ['required', 'string', 'max:255'],
            'maxColspan' => ['nullable', 'integer', 'between:1,4'],
        ];
    }

    /**
     * Only admins change a Markdown widget's settings, in Settings → Dashboard.
     */
    #[Override]
    public function settingsUi(UiContext $context = new UiContext): ?Ui
    {
        if (! $this->forProjectConfig) {
            return null;
        }

        return Ui::make([
            Field::make(t('Label'))
                ->required()
                ->instructions(t('The widget’s name in the New widget menu.'))
                ->control(Text::make('label')->value($this->label)),
            Field::make(t('Icon'))
                ->control(IconPicker::make('icon')->value($this->icon)),
            Field::make(t('Max Columns'))
                ->instructions(t('The most columns the widget can span.'))
                ->control(Number::make('maxColspan')->value($this->maxColspan)->min(1)->max(4)),
            Field::make(t('Title'))
                ->control(Text::make('title')->value($this->title)),
            Field::make(t('Subtitle'))
                ->control(Text::make('subtitle')->value($this->subtitle)),
            Field::make(t('Content'))
                ->control(MarkdownControl::make('content')
                    ->toolbarButtons(MarkdownField::DEFAULT_TOOLBAR_BUTTONS)
                    ->value($this->content)),
        ]);
    }

    private function translate(string $text): ?string
    {
        $text = trim($text);

        return $text === '' ? null : t($text, category: 'site');
    }
}
