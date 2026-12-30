<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cp\Events;

use CraftCms\Cms\Cp\Data\NavItem;

/**
 * @event CpNavItemsResolving The event that is triggered when registering control panel nav items.
 *
 * ```php
 * use CraftCms\Cms\Cp\Events\CpNavItemsResolving;
 * use Illuminate\Support\Facades\Event;
 *
 * Event::listen(
 *     function(CpNavItemsResolving $e) {
 *         $e->navItems[] = new NavItem()
 *             ->label('Item Label')
 *             ->url('my-module')
 *             ->icon('/path/to/icon.svg');
 *     }
 * );
 * ```
 *
 * [[CpNavItemsResolving::$navItems]] is an array whose values are sub-arrays that define the nav items. Each sub-array can have the following keys:
 *
 * - `label` – The item’s label.
 * - `url` – The URL or path of the control panel page the item should link to.
 * - `icon` – The path to the SVG icon that should be used for the item.
 * - `badgeCount` _(optional)_ – The badge count number that should be displayed next to the label.
 * - `external` _(optional)_ – Set to `true` if the item links to an external URL.
 * - `id` _(optional)_ – The ID of the `<li>` element. If not specified, it will default to `nav-`.
 * - `subnav` _(optional)_ – A nested array of sub-navigation items that should be displayed if the main item is selected.
 *
 *   The values should be nested arrays with `label` and `url` keys, and optionally `badgeCount`, `external` and `id` keys. The array’s keys
 *   are ignored.
 *
 * The nav selects the subnav item whose URL best matches the current page’s path: the item itself, or a page beneath it. The
 * `selectedSubnavItem` variable doesn’t affect selection.
 *
 * @since 6.0.0
 */
class CpNavItemsResolving
{
    public function __construct(
        /** @var NavItem[] */
        public array $navItems,
    ) {}
}
