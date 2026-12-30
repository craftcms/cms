<?php

declare(strict_types=1);

namespace CraftCms\Cms\Image\Events;

use CraftCms\Cms\Asset\Elements\Asset;

/**
 * Dispatched after Craft attempts to clean up its generated transforms for an asset.
 *
 * @since 6.0.0
 *
 * @internal
 */
class AssetTransformsInvalidated
{
    public function __construct(
        public Asset $asset,
    ) {}
}
