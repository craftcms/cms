<?php

declare(strict_types=1);

namespace CraftCms\Cms\View\Events;

use CraftCms\Cms\Twig\Events\PageEnded;
use CraftCms\Cms\View\HtmlStack;
use CraftCms\Cms\View\PageLifecycle;

/**
 * The event that is triggered when a page’s registered assets are about to replace its placeholders.
 *
 * Listeners can populate the nullable HTML properties to override the default output from {@see HtmlStack}. They
 * start with whatever {@see PageEnded} listeners set. When a property is left `null`, the page lifecycle falls back to
 * `HtmlStack::headHtml()`, `bodyBeginHtml()`, or `bodyEndHtml()` respectively. The yii2-adapter sets all three from
 * `View::placeholderHtml()`.
 *
 * @see PageLifecycle::wrap()
 * @since 6.0.0
 */
class PagePlaceholdersReplacing
{
    public function __construct(
        /** Override for `<head>` assets. `null` falls back to HtmlStack. */
        public ?string $headHtml = null,
        /** Override for assets at the start of `<body>`. `null` falls back to HtmlStack. */
        public ?string $bodyBeginHtml = null,
        /** Override for assets at the end of `<body>`. `null` falls back to HtmlStack. */
        public ?string $bodyEndHtml = null,
    ) {}
}
