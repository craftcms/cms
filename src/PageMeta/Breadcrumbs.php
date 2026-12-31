<?php

declare(strict_types=1);

namespace CraftCms\Cms\PageMeta;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\PageMeta\Events\BreadcrumbsResolving;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Url;

/**
 * Builds the breadcrumb trail for a page about an element. The JSON-LD graph describes it, and templates can print it.
 *
 * The trail starts with the site’s homepage, followed by the element’s ancestors in its structure. When the element
 * has no ancestors, the trail uses the elements whose URIs its URI starts with, such as a `blog` single for
 * `blog/my-post`. The element itself comes last.
 *
 * The trail only lists live or enabled elements with URLs, and is empty when it has fewer than two items.
 * `BreadcrumbsResolving` listeners can change it.
 *
 * @since 6.0.0
 */
readonly class Breadcrumbs
{
    /**
     * @return list<array{name: string, url: string}>
     */
    public function forElement(Site $site, ?ElementInterface $element): array
    {
        $crumbs = $element !== null && $element->getUrl() !== null
            ? self::dedupe([self::home($site), ...self::parents($element), self::crumb($element)])
            : [];

        $event = new BreadcrumbsResolving($crumbs, $site, $element);
        event($event);

        return count($event->breadcrumbs) > 1 ? $event->breadcrumbs : [];
    }

    /**
     * @return array{name: string, url: string}
     */
    private static function home(Site $site): array
    {
        $home = Elements::getElementByUri(Element::HOMEPAGE_URI, $site->id, true);

        return $home !== null && self::isListed($home)
            ? self::crumb($home)
            : ['name' => $site->getName(), 'url' => Url::siteUrl(siteId: $site->id)];
    }

    /**
     * @return list<array{name: string, url: string}>
     */
    private static function parents(ElementInterface $element): array
    {
        if ($element->structureId && $element->level) {
            // Ancestors can be eager-loaded without the default status filter, so they need the same check
            $ancestors = array_filter($element->getAncestors()->all(), self::isListed(...));

            if ($ancestors !== []) {
                return array_values(array_map(self::crumb(...), $ancestors));
            }
        }

        $crumbs = [];
        $segments = explode('/', (string) $element->uri);
        array_pop($segments);

        for ($i = 1; $i <= count($segments); $i++) {
            $parent = Elements::getElementByUri(implode('/', array_slice($segments, 0, $i)), $element->siteId, true);

            if ($parent !== null && self::isListed($parent)) {
                $crumbs[] = self::crumb($parent);
            }
        }

        return $crumbs;
    }

    /**
     * Returns whether an element can be in a trail, meaning it’s live or enabled, has a URL, and GraphQL’s schema can
     * query it when GraphQL builds the trail. The URI lookup can find pending or expired entries, so they need this
     * check.
     */
    private static function isListed(ElementInterface $element): bool
    {
        return in_array($element->getStatus(), [Entry::STATUS_LIVE, Element::STATUS_ENABLED], true)
            && $element->getUrl() !== null
            && app(PageMetaAccess::class)->allowsElement($element);
    }

    /**
     * @return array{name: string, url: string}
     */
    private static function crumb(ElementInterface $element): array
    {
        return ['name' => (string) $element, 'url' => (string) $element->getUrl()];
    }

    /**
     * Removes items whose URL an earlier item already has, such as an ancestor that’s also the homepage.
     *
     * @param  list<array{name: string, url: string}>  $crumbs
     * @return list<array{name: string, url: string}>
     */
    private static function dedupe(array $crumbs): array
    {
        $seen = [];

        return array_values(array_filter($crumbs, function (array $crumb) use (&$seen): bool {
            $url = rtrim($crumb['url'], '/');

            if (isset($seen[$url])) {
                return false;
            }

            return $seen[$url] = true;
        }));
    }
}
