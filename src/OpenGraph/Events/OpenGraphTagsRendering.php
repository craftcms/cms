<?php

declare(strict_types=1);

namespace CraftCms\Cms\OpenGraph\Events;

/**
 * The event that is triggered before a page’s Open Graph and X card tags render. Listeners can change, add or remove
 * tags. An empty list leaves the page without them, for plugins that print their own.
 *
 * @since 6.0.0
 */
class OpenGraphTagsRendering
{
    /**
     * @param  list<array<string, string>>  $tags  The `<meta>` tags’ attributes, such as
     *                                             `['property' => 'og:title', 'content' => 'Hello']`
     */
    public function __construct(
        public array $tags,
    ) {}
}
