<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Http\ResponseCacheInfo;
use Illuminate\Container\Attributes\Singleton;

/**
 * Tags whatever Craft is caching with custom tags, such as `nav`, through the `CacheTags` facade, which is also a
 * Twig global:
 *
 * ```twig
 * {% do CacheTags.add(['nav']) %}
 * ```
 *
 * The tags go to every cache that's collecting, like the element tags Craft collects: an open `{% cache %}` block,
 * which stores them and adds them again on a cache hit, a GraphQL result, and the response's
 * {@see ResponseCacheInfo}. {@see ElementCaches::invalidateTags()} clears the caches tagged with them, and fires an
 * event that cache integrations purge on. Outside any collection, the tags go nowhere.
 *
 * @since 6.0.0
 */
#[Singleton]
readonly class CacheTags
{
    public function __construct(
        private ElementCaches $elementCaches,
    ) {}

    /**
     * @param  string|list<string>  $tags
     */
    public function add(string|array $tags): void
    {
        $this->elementCaches->collectCacheTags((array) $tags);
    }
}
