<?php

declare(strict_types=1);

namespace CraftCms\Cms\MarkdownResponses\Events;

use Illuminate\Http\Request;

/**
 * Dispatched after Craft converts a page's HTML to Markdown, before caching and sending the response. Listeners can
 * modify `$markdown`.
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
