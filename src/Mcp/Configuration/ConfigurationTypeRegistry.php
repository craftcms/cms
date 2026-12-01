<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Configuration;

use CraftCms\Cms\Mcp\Enums\ConfigurationType;
use Illuminate\Container\Attributes\Singleton;

/**
 * Registers the configuration types exposed through the `configuration_*` MCP tools, keyed by their handles.
 *
 * Plugins may register types from their service provider:
 *
 * ```php
 * public function boot(ConfigurationTypeRegistry $types): void
 * {
 *     $types->register(...MyConfigurationType::cases());
 * }
 * ```
 *
 * @since 6.0.0
 */
#[Singleton]
class ConfigurationTypeRegistry
{
    /** @var array<string, ConfigurationTypeInterface> */
    private array $types = [];

    public function __construct()
    {
        $this->register(...ConfigurationType::cases());
    }

    /**
     * Registers types, replacing any registered type with the same handle.
     */
    public function register(ConfigurationTypeInterface ...$types): void
    {
        foreach ($types as $type) {
            $this->types[$type->handle()] = $type;
        }
    }

    /** @return list<ConfigurationTypeInterface> */
    public function types(): array
    {
        return array_values($this->types);
    }

    public function find(string $handle): ?ConfigurationTypeInterface
    {
        return $this->types[$handle] ?? null;
    }
}
