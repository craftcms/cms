<?php

declare(strict_types=1);

namespace CraftCms\Cms\MarkdownResponses\Events;

use CraftCms\Cms\Shared\Concerns\ValidatableEvent;
use Illuminate\Http\Request;

/**
 * Dispatched before Craft converts a page's HTML to Markdown. Listeners can modify `$html`, set `$cache` to `false`
 * to skip caching, or set `$isValid` to `false` to cancel conversion. Canceling returns 404 for `.md` URLs and sends
 * the HTML response for `Accept: text/markdown` requests.
 *
 * @since 6.0.0
 */
class MarkdownConverting
{
    use ValidatableEvent;

    public function __construct(
        public Request $request,
        public string $html,
        public bool $cache = true,
    ) {}
}
