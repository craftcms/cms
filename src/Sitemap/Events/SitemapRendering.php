<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Events;

use CraftCms\Cms\Shared\Concerns\HandleableEvent;
use CraftCms\Cms\Site\Data\Site;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Craft dispatches this event before it serves a sitemap index at `sitemap.xml`, or a page of one source’s sitemap.
 *
 * When a listener sets `$handled` to `true`, Craft serves `$response` instead, or a 404 if it’s `null`. A plugin can
 * use this to serve its own sitemaps at Craft’s URLs without Craft building anything.
 *
 * ```php
 * Event::listen(function (SitemapRendering $event) {
 *     $event->handled = true;
 *     $event->response = response($this->sitemapXml($event), 200, ['Content-Type' => 'application/xml']);
 * });
 * ```
 *
 * @since 6.0.0
 */
class SitemapRendering
{
    use HandleableEvent;

    /** The response to serve when `$handled` is `true`. */
    public ?Response $response = null;

    public function __construct(
        public readonly Request $request,
        /**
         * The sites on the request’s host, which share its sitemaps.
         *
         * @var list<Site>
         */
        public readonly array $sites,
        /** The site whose sitemap page is being served, or `null` for the index. */
        public readonly ?Site $site = null,
        /** The source’s handle, or `null` for the index. */
        public readonly ?string $source = null,
        /** The key of the source’s sitemap, such as a section handle, or `null` for the index. */
        public readonly ?string $key = null,
        /** The page of the source’s sitemap, from 1, or `null` for the index. */
        public readonly ?int $page = null,
    ) {}
}
