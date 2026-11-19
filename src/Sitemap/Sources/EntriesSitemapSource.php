<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Sources;

use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Sitemap\Contracts\ElementSitemapSourceInterface;
use CraftCms\Cms\Sitemap\SitemapSources;

/**
 * Lists a channel’s or structure’s live entries with URLs, leaving out entries that don’t match the section’s
 * condition on Settings → Sitemaps.
 *
 * @since 6.0.0
 */
class EntriesSitemapSource extends SectionSitemapSource implements ElementSitemapSourceInterface
{
    public function elementType(): string
    {
        return Entry::class;
    }

    protected function modifyQuery(EntryQuery $query): void
    {
        app(SitemapSources::class)->condition($this)?->modifyQuery($query);
    }
}
