<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Contracts;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Sitemap\SitemapSources;

/**
 * A sitemap source that lists elements of one type.
 *
 * Settings → Sitemaps shows a condition for the source, built for its element type. The source applies it to its
 * queries with `SitemapSources::condition()`.
 *
 * @see SitemapSources
 * @since 6.0.0
 */
interface ElementSitemapSourceInterface extends SitemapSourceInterface
{
    /**
     * Returns the type of the elements the source lists.
     *
     * @return class-string<ElementInterface>
     */
    public function elementType(): string;
}
