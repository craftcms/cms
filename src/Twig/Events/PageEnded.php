<?php

declare(strict_types=1);

namespace CraftCms\Cms\Twig\Events;

use CraftCms\Cms\View\Events\PagePlaceholdersReplacing;
use CraftCms\Cms\View\HtmlStack;
use CraftCms\Cms\View\TemplateMode;

/**
 * The event that is triggered when page rendering ends, before the page’s output is collected.
 *
 * Listeners can still register assets for the page. {@see PagePlaceholdersReplacing} fires next.
 *
 * Listeners can populate the nullable HTML properties to override the default output from {@see HtmlStack}. The
 * values they set become the starting values of {@see PagePlaceholdersReplacing}, whose listeners can replace them.
 * When a property is left `null`, the page lifecycle falls back to `HtmlStack::headHtml()`, `bodyBeginHtml()`, or
 * `bodyEndHtml()` respectively.
 *
 * HTML rendered from the stack at this point misses anything registered later, such as core’s JSON-LD script.
 * Listeners that render the stack should use {@see PagePlaceholdersReplacing} instead.
 *
 * @since 6.0.0
 */
class PageEnded
{
    public function __construct(
        /** Override for `<head>` assets. `null` = fall back to HtmlStack. */
        public ?string $headHtml = null,
        /** Override for assets at the start of `<body>`. `null` = fall back to HtmlStack. */
        public ?string $bodyBeginHtml = null,
        /** Override for assets at the end of `<body>`. `null` = fall back to HtmlStack. */
        public ?string $bodyEndHtml = null,
        /** The template mode the page rendered in, or `null` when it isn’t known. */
        public readonly ?TemplateMode $templateMode = null,
    ) {}
}
