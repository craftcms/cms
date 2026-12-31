<?php

declare(strict_types=1);

namespace CraftCms\Cms\JsonLd\Rendering;

use CraftCms\Cms\JsonLd\JsonLd;
use CraftCms\Cms\PageMeta\PageContext;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Twig\Events\PageEnded;
use CraftCms\Cms\View\Enums\Position;
use CraftCms\Cms\View\HtmlStack;
use Illuminate\Foundation\Vite;

/**
 * Adds the page’s JSON-LD script to its `<head>` once the page has rendered. The script gets the request’s Vite CSP
 * nonce when the site uses one.
 *
 * @since 6.0.0
 */
readonly class JsonLdScript
{
    public function __construct(
        private JsonLd $jsonLd,
        private PageContext $page,
        private HtmlStack $htmlStack,
    ) {}

    public function handle(PageEnded $event): void
    {
        if (! $this->page->hasPageMeta($event->templateMode)) {
            return;
        }

        $graph = $this->jsonLd->graph();

        if ($graph->isEmpty()) {
            return;
        }

        // The JSON escapes `<` and `>`, so it can’t end the script early
        $this->htmlStack->html(
            Html::tag('script', $graph->toJson(), ['type' => 'application/ld+json', 'nonce' => app(Vite::class)->cspNonce()]),
            Position::Head,
            JsonLd::key(),
        );
    }
}
