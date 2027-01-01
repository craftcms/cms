<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset\Events;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Image\Data\ImageTransform;

/**
 * @event AssetUrlsBySizeResolving The event that is triggered before an asset’s srcset URLs are generated.
 *
 * Listeners can change `$transform`, the transform the URLs’ sizes are based on.
 *
 * @see Asset::getUrlsBySize()
 * @since 6.0.0
 */
class AssetUrlsBySizeResolving
{
    /** @param ImageTransform|string|array<string, bool|float|int|string|null>|null $transform */
    public function __construct(
        public Asset $asset,
        public ImageTransform|string|array|null $transform,
    ) {}
}
