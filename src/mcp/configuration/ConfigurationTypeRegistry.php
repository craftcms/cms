<?php

declare(strict_types=1);

namespace craft\mcp\configuration;

use craft\mcp\enums\ConfigurationType;
use craft\mcp\events\RegisteringConfigurationTypes;
use yii\base\Component;

/**
 * Registers the configuration types exposed through the `configuration_*` tools.
 *
 * @since 5.13.0
 */
class ConfigurationTypeRegistry extends Component
{
    /**
     * @event RegisteringConfigurationTypes The event that is triggered when collecting configuration types.
     */
    public const EVENT_REGISTER_TYPES = 'registerTypes';

    /** @var array<string, ConfigurationTypeInterface>|null */
    private ?array $_types = null;

    /** @return list<ConfigurationTypeInterface> */
    public function types(): array
    {
        if ($this->_types === null) {
            $event = new RegisteringConfigurationTypes([
                'types' => ConfigurationType::cases(),
            ]);
            $this->trigger(self::EVENT_REGISTER_TYPES, $event);
            $this->_types = [];

            foreach ($event->types as $type) {
                $this->register($type);
            }
        }

        return array_values($this->_types);
    }

    /**
     * Registers a type, replacing any registered type with the same handle.
     */
    public function register(ConfigurationTypeInterface $type): void
    {
        if ($this->_types === null) {
            $this->types();
        }

        $this->_types[$type->handle()] = $type;
    }

    public function find(string $handle): ?ConfigurationTypeInterface
    {
        $this->types();

        return $this->_types[$handle] ?? null;
    }
}
