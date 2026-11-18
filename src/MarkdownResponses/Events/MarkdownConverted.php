<?php

declare(strict_types=1);

namespace CraftCms\Cms\MarkdownResponses\Events;

use Illuminate\Http\Request;

/**
 * Craft dispatches this after converting a page's HTML to Markdown, before caching and sending it. Listeners can
 * change `$markdown`.
 *
 * @since 6.0.0
 */
class MarkdownConverted
{
    public function __construct(
        public Request $request,
        public string $markdown,
    ) {}
}
