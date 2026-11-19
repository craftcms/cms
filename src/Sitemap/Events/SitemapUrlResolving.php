<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Events;

use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Sitemap\Data\SitemapUrl;

/**
 * Craft dispatches this event for each URL before it lists the URL in a sitemap.
 *
 * Listeners can replace `$url`, or set `$include` to `false` to leave it out, such as for pages a membership plugin
 * restricts. Craft caches sitemaps. If a listener’s decision can change when no element is saved, the listener should
 * invalidate the element caches.
 *
 * @since 6.0.0
 */
class SitemapUrlResolving
{
    /** Whether to list the URL. */
    public bool $include = true;

    public function __construct(
        public SitemapUrl $url,
        /** The handle of the URL’s source. */
        public readonly string $source,
        /** The key of the source’s sitemap, such as a section handle. */
        public readonly string $key,
        /** The site whose sitemap lists the URL. */
        public readonly Site $site,
    ) {}
}
