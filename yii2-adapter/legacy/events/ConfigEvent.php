<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\events;

use craft\base\Event;

/**
 * Config event class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.1.0
 * @deprecated 6.0.0 use {@see \CraftCms\Cms\ProjectConfig\Events\ConfigEvent}
 */
class ConfigEvent extends Event
{
    /**
     * @var string The config path being processed
     */
    public string $path;

    /**
     * @var mixed The old config item value
     */
    public mixed $oldValue = null;

    /**
     * @var mixed The new config item value
     */
    public mixed $newValue = null;

    /**
     * @var string[]|null Any parts of the path that were matched by `{uid}` tokens.
     * This wil be populated if the handler was registered using [[\craft\services\ProjectConfig::registerChangeEventHandler()]],
     * or one of its shortcut methods.
     */
    public ?array $tokenMatches = null;
}
