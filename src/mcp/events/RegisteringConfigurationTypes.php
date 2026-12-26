<?php

namespace craft\mcp\events;

use craft\mcp\configuration\ConfigurationTypeInterface;
use yii\base\Event;

/**
 * Lets plugins add configuration types to the `configuration_*` MCP tools.
 *
 * @see \craft\mcp\configuration\ConfigurationTypeRegistry::EVENT_REGISTER_TYPES
 * @since 5.13.0
 */
class RegisteringConfigurationTypes extends Event
{
    /** @var list<ConfigurationTypeInterface> */
    public array $types = [];
}
