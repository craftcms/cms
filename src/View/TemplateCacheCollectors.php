<?php

declare(strict_types=1);

namespace CraftCms\Cms\View;

use CraftCms\Cms\Component\TypeRegistry;
use CraftCms\Cms\PageMeta\PageMetaCacheCollector;
use CraftCms\Cms\View\CacheCollectors\ResourceCollector;
use CraftCms\Cms\View\Contracts\CacheCollectorInterface;
use Illuminate\Container\Attributes\Singleton;

/**
 * Registers collectors that replay rendering side effects, such as scripts, on template cache hits.
 *
 * ```php
 * public function boot(TemplateCacheCollectors $collectors): void
 * {
 *     $collectors->register(MyCacheCollector::class);
 * }
 * ```
 *
 * @extends TypeRegistry<CacheCollectorInterface>
 *
 * @since 6.0.0
 */
#[Singleton]
class TemplateCacheCollectors extends TypeRegistry
{
    protected const string CONTRACT = CacheCollectorInterface::class;

    protected const array DEFAULT_TYPES = [
        ResourceCollector::class,
        PageMetaCacheCollector::class,
    ];

    protected const array PROTECTED_TYPES = self::DEFAULT_TYPES;

    #[\Override]
    protected function reservedIdentities(): array
    {
        return ['dependencies'];
    }

    /** @param class-string<CacheCollectorInterface> $type */
    #[\Override]
    protected function identity(string $type): string
    {
        return $type::key();
    }
}
