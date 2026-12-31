<?php

declare(strict_types=1);

namespace CraftCms\Cms\PageMeta\Events;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Site\Data\Site;

/**
 * The event that is triggered after core builds a page’s breadcrumb trail, so listeners can change it. Craft drops a
 * trail with fewer than two items.
 *
 * ```php
 * Event::listen(function (BreadcrumbsResolving $event) {
 *     $category = $event->element?->category->one();
 *
 *     if ($category !== null) {
 *         array_splice($event->breadcrumbs, -1, 0, [['name' => $category->title, 'url' => $category->getUrl()]]);
 *     }
 * });
 * ```
 *
 * @since 6.0.0
 */
class BreadcrumbsResolving
{
    /**
     * @param  list<array{name: string, url: string}>  $breadcrumbs  The trail, from the homepage to the page
     * @param  ElementInterface|null  $element  The page’s element
     */
    public function __construct(
        public array $breadcrumbs,
        public readonly Site $site,
        public readonly ?ElementInterface $element,
    ) {}
}
