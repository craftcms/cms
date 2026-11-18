<?php

declare(strict_types=1);

namespace CraftCms\Cms\MarkdownResponses\Events;

use CraftCms\Cms\Shared\Concerns\ValidatableEvent;
use Illuminate\Http\Request;

/**
 * Craft dispatches this before converting a page's HTML to Markdown. Listeners can change `$html`, set `$cache` to
 * `false` for pages that differ per visitor, or set `$isValid` to `false` to send the HTML page instead.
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
