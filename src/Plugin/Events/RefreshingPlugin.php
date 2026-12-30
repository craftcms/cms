<?php

declare(strict_types=1);

namespace CraftCms\Cms\Plugin\Events;

use CraftCms\Cms\Plugin\Contracts\PluginInterface;
use CraftCms\Cms\Plugin\Plugins;

/**
 * @event RefreshingPlugin The event that is triggered before {@see Plugins::refreshPlugins()} gives a loaded plugin its
 * current edition and settings. Listeners can change the config, as they could change the config the plugin was created
 * with.
 *
 * @internal
 *
 * @since 6.0.0
 */
class RefreshingPlugin extends PluginEvent
{
    /**
     * @param  array<string, mixed>  $config  The plugin’s config, with its `edition` and any `settings`
     */
    public function __construct(
        PluginInterface $plugin,
        public array $config,
    ) {
        parent::__construct($plugin);
    }
}
