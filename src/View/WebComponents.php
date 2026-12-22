<?php

declare(strict_types=1);

namespace CraftCms\Cms\View;

use CraftCms\Cms\Cp\Cp;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\View\Enums\Position;
use Illuminate\Container\Attributes\Scoped;

use function CraftCms\Cms\t;

/**
 * Loads Craft’s web components, such as `<craft-button>`, on site pages.
 *
 * Site templates opt in with `{% do registerWebComponents() %}` in Twig or `@craftRegisterWebComponents` in Blade.
 * The tags go out with the page’s `head()`. The control panel loads all of Craft’s web components itself, so this
 * does nothing in control panel templates.
 *
 * Site pages get the components that work without the control panel’s config, and a stylesheet with Craft’s theme
 * under names of its own, so it doesn’t change the site’s own styles. Put `data-theme="dark"` on an element to give
 * the components in it Craft’s dark theme.
 *
 * @since 6.0.0
 */
#[Scoped]
readonly class WebComponents
{
    /**
     * The components’ own strings, which they translate in the browser.
     */
    private const array MESSAGES = [
        'Loading',
        'Opens in a new window',
    ];

    public function __construct(
        private HtmlStack $htmlStack,
    ) {}

    public function register(): void
    {
        if (TemplateMode::is(TemplateMode::Cp)) {
            return;
        }

        $this->htmlStack->script(
            Json::encode(['app' => array_combine(self::MESSAGES, array_map(t(...), self::MESSAGES))], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG),
            Position::Head,
            ['type' => 'application/json', 'id' => 'craft-web-components-translations'],
            self::class.':translations',
        );

        $this->htmlStack->html(
            Cp::viteTags(['resources/css/site.css', 'resources/js/site.ts']),
            Position::Head,
            self::class,
        );
    }
}
