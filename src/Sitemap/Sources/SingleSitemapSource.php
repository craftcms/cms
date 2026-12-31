<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Sources;

/**
 * Lists a single’s entry, and any nested entries in it with URLs. It has no condition, so Settings → Sitemaps can only
 * switch it on or off. Turning the entry off for a site drops it from that site’s sitemap.
 *
 * @since 6.0.0
 */
class SingleSitemapSource extends SectionSitemapSource {}
