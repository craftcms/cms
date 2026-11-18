<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Contracts;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Sitemap\Data\SitemapUrl;
use CraftCms\Cms\Sitemap\SitemapSources;
use DateTimeInterface;

/**
 * A source of sitemap URLs, registered in {@see SitemapSources}.
 *
 * A source has one or more sitemaps, each with a key, such as a section’s handle. Craft serves each sitemap in pages
 * at `sitemap-{handle}-{key}-{page}.xml`. A host’s sitemap index lists the sitemaps that have URLs in the host’s sites.
 *
 * A source that lists elements returns their type from `elementType()`, and Settings → Sitemaps then shows a
 * condition for it. The source applies that condition to its queries with `SitemapSources::condition()`.
 *
 * Craft caches each sitemap until something invalidates the element caches its queries depend on. Element queries
 * record their own dependencies. A source that reads anything else should call `ElementCaches::collectCacheTags()` or
 * `ElementCaches::setCacheExpiryDate()`.
 *
 * @since 6.0.0
 */
interface SitemapSourceInterface
{
    /**
     * Returns the source’s handle, which starts its sitemaps’ file names. It may only contain letters, numbers and
     * underscores.
     */
    public static function handle(): string;

    /**
     * Returns the type of the elements the source lists, or `null` if it doesn’t list elements.
     *
     * @return class-string<ElementInterface>|null
     */
    public static function elementType(): ?string;

    /**
     * Returns the keys of the source’s sitemaps that may have URLs in the given sites.
     *
     * A key splits the source’s URLs into separate sitemaps, such as one per section or product type. Craft lists each
     * key’s sitemap in the index at `sitemap-{handle}-{key}-{page}.xml`, and passes the key back to `count()`,
     * `lastModified()` and `urls()` to fill it. A source that doesn’t need separate sitemaps can return one key, such
     * as `['all']`.
     *
     * Keys may only contain letters, numbers, underscores and hyphens, and should stay the same between requests,
     * because search engines remember the sitemap URLs. Craft leaves out sitemaps whose `count()` is 0, so a key can be
     * returned even when its sitemap may be empty. Requests can name any key in the URL, so `urls()` must return an
     * empty list for a key the source doesn’t know, and Craft responds with a 404.
     *
     * @param  list<Site>  $sites
     * @return list<string>
     */
    public function keys(array $sites): array;

    /**
     * Returns how many URLs a sitemap has in the given sites, before `SitemapUrlResolving` listeners drop any. The
     * sitemap index uses it to list the sitemap’s pages, and leaves out sitemaps with no URLs.
     *
     * @param  list<Site>  $sites
     */
    public function count(string $key, array $sites): int;

    /**
     * Returns when a sitemap’s newest URL changed, or `null` if it has none or doesn’t know.
     *
     * @param  list<Site>  $sites
     */
    public function lastModified(string $key, array $sites): ?DateTimeInterface;

    /**
     * Returns a page of a sitemap’s URLs, in a stable order.
     *
     * @param  list<Site>  $sites
     * @return list<SitemapUrl>
     */
    public function urls(string $key, array $sites, int $offset, int $limit): array;
}
