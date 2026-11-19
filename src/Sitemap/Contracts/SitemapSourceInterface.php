<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Contracts;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Sitemap\Data\SitemapUrl;
use CraftCms\Cms\Sitemap\SitemapSources;
use DateTimeInterface;

/**
 * A source of sitemap URLs, registered in {@see SitemapSources}, such as the entries in one section.
 *
 * Each source has one sitemap per site, which Craft serves in pages at `sitemap-{site}-{handle}-{page}.xml` under the
 * site’s base URL. A host’s sitemap index lists the sitemaps of every source and site on the host, and leaves out
 * sitemaps with no URLs.
 *
 * A source that lists elements returns their type from `elementType()`, and Settings → Sitemaps then shows a
 * condition for that type. The source applies it to its queries with `SitemapSources::condition()`.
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
     * Returns the source’s handle, which names its sitemap files. It may contain letters, numbers, underscores and
     * hyphens, and each part between hyphens must start with a letter. Core’s section sources use `entries-{section}`.
     *
     * The handle should stay the same between requests, because search engines remember sitemap URLs.
     */
    public function handle(): string;

    /**
     * Returns the type of the elements the source lists, or `null` if it doesn’t list elements.
     *
     * @return class-string<ElementInterface>|null
     */
    public function elementType(): ?string;

    /**
     * Returns how many URLs the source’s sitemap has in a site, before `SitemapUrlResolving` listeners drop any. The
     * sitemap index uses it to list the sitemap’s pages.
     */
    public function count(Site $site): int;

    /**
     * Returns when the newest URL in the source’s sitemap for a site changed, or `null` if it has none or doesn’t know.
     */
    public function lastModified(Site $site): ?DateTimeInterface;

    /**
     * Returns a page of the URLs in the source’s sitemap for a site, in a stable order. Craft responds with a 404 when
     * it returns an empty list.
     *
     * @return list<SitemapUrl>
     */
    public function urls(Site $site, int $offset, int $limit): array;
}
