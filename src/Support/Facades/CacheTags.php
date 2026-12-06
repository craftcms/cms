<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static void add(string|list<string> $tags)
 *
 * @see \CraftCms\Cms\Element\CacheTags
 * @since 6.0.0
 */
class CacheTags extends Facade
{
    #[Override]
    protected static function getFacadeAccessor(): string
    {
        return \CraftCms\Cms\Element\CacheTags::class;
    }
}
