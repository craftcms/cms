<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\events;

use craft\base\Event;
use CraftCms\Cms\Element\Contracts\ElementInterface;

/**
 * DefineEagerLoadingMapEvent class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.1.0
 * @deprecated 6.0.0 Use {@see \CraftCms\Cms\Element\Events\ElementEagerLoadingMapResolving} instead.
 * @phpstan-import-type EagerLoadingMapItem from ElementInterface
 */
class DefineEagerLoadingMapEvent extends Event
{
    /**
     * @var ElementInterface[] An array of the source elements
     */
    public array $sourceElements;

    /**
     * @var string The property handle used to identify which target elements should be included in the map
     */
    public string $handle;

    /**
     * @var class-string<ElementInterface>|null The element type class to eager-load.
     */
    public ?string $elementType = null;

    /**
     * @var EagerLoadingMapItem[]|null An array of element ID mappings, where each element is a sub-array with `source` and `target` keys.
     */
    public ?array $map = null;

    /**
     * @var array|null Any criteria parameters that should be applied to the element query when fetching the eager-loaded elements.
     */
    public ?array $criteria = null;
}
