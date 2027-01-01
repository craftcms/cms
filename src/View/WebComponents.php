<?php

declare(strict_types=1);

namespace CraftCms\Cms\View;

use CraftCms\Cms\Cp\Cp;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\View\Enums\Position;
use Illuminate\Container\Attributes\Scoped;
use stdClass;

use function CraftCms\Cms\craftAsset;

/**
 * Loads Craft’s web components, such as `<craft-button>`, on site pages.
 *
 * Site templates opt in with `{% do registerWebComponents() %}` in Twig or `@craftRegisterWebComponents` in Blade.
 * The tags go out with the page’s `head()`, or at the end of a site template that has no `<head>`. The control panel loads all of Craft’s web components itself, so this
 * does nothing in control panel templates.
 *
 * Site pages also get a stylesheet with Craft’s theme under names of its own, so it doesn’t change the site’s own
 * styles. Sites theme the components with its `--c-*` custom properties, starting with `--c-brand`.
 *
 * @since 6.0.0
 */
#[Scoped]
class WebComponents
{
    private const string CONFIG_ID = 'craft-web-components';

    /**
     * The components’ own strings, which they translate in the browser.
     *
     * @var list<string>
     */
    public const array MESSAGES = [
        'Actions',
        'Add item',
        'Added {name}',
        'Amber',
        'Black',
        'Blue',
        'Breadcrumbs',
        'Cancel',
        'Characters left: {chars, number}',
        'Check for {onLabel}.',
        'Clear',
        'Clear search',
        'Close',
        'Color picker',
        'Confirm action',
        'Continue',
        'Copied',
        'Copy',
        'Copy failed',
        'Copy to clipboard',
        'Custom…',
        'Cyan',
        'Date',
        'Deleted:',
        'Email',
        'Emerald',
        'Field actions',
        'Fuchsia',
        'Gray',
        'Green',
        'Has Notifications',
        'Hide',
        'Indent',
        'Indigo',
        'Inserted:',
        'Lime',
        'Link',
        'Link details',
        'Loading',
        'More Info',
        'More items',
        'More tabs',
        'Move backward',
        'Move down',
        'Move forward',
        'Move up',
        'Moved {name} to position {position}',
        'No results',
        'No suggestions',
        'Open in a new tab',
        'Opens in a new window',
        'Orange',
        'Outdent',
        'Phone',
        'Pink',
        'Purple',
        'Read Only',
        'Red',
        'Remove',
        'Remove {name}',
        'Removed {name}',
        'Reorder',
        'Required',
        'Resize',
        'Rose',
        'Rotate',
        'Scrollable region',
        'Search',
        'Select',
        'Show',
        'Show changes only',
        'Show full text',
        'Show submenu for “{item}”',
        'Showing {shown} of {total} — keep typing to narrow results.',
        'Sky',
        'Slate',
        'Status: {status}',
        'Suggestions',
        'Suggestions collapsed',
        'Teal',
        'This field is required.',
        'This field is translatable.',
        'Time',
        'Time Zone',
        'Tip:',
        'Toggle subnavigation',
        'Transparent',
        'Unchanged text',
        'Uncheck for {offLabel}.',
        'Violet',
        'Warning:',
        'White',
        'Yellow',
        '{attribute} cannot be blank.',
        '{name} suggestions collapsed',
        '{num, number} {num, plural, =1{degree} other{degrees}}',
        '{num, number} {num, plural, =1{result} other{results}}',
    ];

    /** @var list<string>|null The components to load, or null to load each one the page uses */
    private ?array $components = [];

    public function __construct(
        private readonly HtmlStack $htmlStack,
    ) {}

    /**
     * Loads the given components, or with none given, each one as the page uses it.
     *
     * Components from every call on the page are loaded. A call without any wins over calls that list some.
     *
     * @param  list<string>|string|null  $components  Tag names, such as `craft-button`
     */
    public function register(array|string|null $components = null): void
    {
        if (TemplateMode::is(TemplateMode::Cp)) {
            return;
        }

        $this->components = $components === null || $this->components === null
            ? null
            : array_values(array_unique([...$this->components, ...(array) $components]));

        $this->htmlStack->html($this->tags(), Position::Head, self::class);
    }

    /**
     * Adds the registered components to the end of a page that has no `<head>` for them to go out with.
     */
    public function ensureLoaded(string $page): string
    {
        if (
            $this->components === [] ||
            str_contains($page, 'id="'.self::CONFIG_ID.'"') ||
            // Leave JSON, XML and plain text alone
            preg_match('/^\s*<(?!\?xml)/i', $page) !== 1
        ) {
            return $page;
        }

        return $page.$this->tags();
    }

    private function tags(): string
    {
        $config = Json::encode([
            'components' => $this->components,
            'iconBaseUrl' => craftAsset('icons'),
            'translations' => ['app' => $this->translations() ?: new stdClass],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);

        return Html::tag('script', $config, ['type' => 'application/json', 'id' => self::CONFIG_ID]).
            Cp::viteTags(['resources/css/site.css', 'resources/js/site.ts']);
    }

    /** @return array<string, string> */
    private function translations(): array
    {
        return array_intersect_key(
            I18N::getAllTranslationsForLocale(app()->getLocale())['app'] ?? [],
            array_flip(self::MESSAGES),
        );
    }
}
