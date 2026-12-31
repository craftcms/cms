<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Data;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use DateTimeInterface;

/**
 * One URL in a sitemap.
 *
 * @since 6.0.0
 */
readonly class SitemapUrl
{
    public function __construct(
        /** The page’s absolute URL. */
        public string $loc,
        /** When the page last changed. */
        public ?DateTimeInterface $lastmod = null,
        /** The element the URL belongs to, if any. */
        public ?ElementInterface $element = null,
    ) {}
}
