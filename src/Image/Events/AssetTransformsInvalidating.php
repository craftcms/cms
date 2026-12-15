<?php

declare(strict_types=1);

namespace CraftCms\Cms\Image\Events;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Shared\Concerns\ValidatableEvent;

/**
 * Set `$isValid` to `false` to keep the asset's generated transforms and index entries.
 *
 * @since 6.0.0
 */
class AssetTransformsInvalidating
{
    use ValidatableEvent;

    public function __construct(
        public Asset $asset,
    ) {}
}
