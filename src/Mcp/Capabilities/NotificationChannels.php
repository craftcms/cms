<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Capabilities;

use CraftCms\Cms\Mcp\Attributes\RequiresAdmin;
use CraftCms\Cms\Mcp\Attributes\RequiresAdminChanges;
use CraftCms\Cms\Mcp\SensitiveValues;
use CraftCms\Cms\Notification\ChannelTypes;
use CraftCms\Cms\Notification\Settings;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use SensitiveParameter;

/**
 * The destination channels that notifications can go to, such as an email address list or a Slack channel.
 *
 * @since 6.0.0
 */
readonly class NotificationChannels
{
    public function __construct(
        private Settings $settings,
        private ChannelTypes $channelTypes,
        private ProjectConfig $projectConfig,
        private SensitiveValues $sensitiveValues,
    ) {}

    /** @return array{count: int, channels: list<array<string, mixed>>} */
    #[RequiresAdmin]
    public function list(): array
    {
        $channels = array_map($this->serialize(...), array_map(strval(...), array_keys($this->settings->channels)));

        return ['count' => count($channels), 'channels' => $channels];
    }

    /** @return array{channel: array<string, mixed>} */
    #[RequiresAdmin]
    public function get(string $handle): array
    {
        return ['channel' => $this->serialize($this->find($handle))];
    }

    /**
     * @param  string  $type  A channel type from component_types_list with kind: notification-channel.
     * @param  array<string, mixed>  $settings  The channel type’s settings, described by component_types_get.
     * @return array{channel: array<string, mixed>}
     */
    #[RequiresAdminChanges]
    public function create(
        string $name,
        string $handle,
        string $type,
        #[Schema(type: 'object', additionalProperties: true)]
        array $settings = [],
    ): array {
        if (isset($this->settings->channels[$handle])) {
            throw new ToolCallException("A channel with the handle [$handle] already exists.");
        }

        $this->save($handle, $name, $type, $this->sensitiveValues->restore($settings, []));

        return ['channel' => $this->serialize($handle)];
    }

    /**
     * @param  string|null  $handle  A new handle. Notifications that go to the channel keep going to it.
     * @param  string|null  $type  A channel type from component_types_list with kind: notification-channel.
     * @param  array<string, mixed>|null  $settings  Replaces the channel’s settings. Redacted values keep their saved values.
     * @return array{channel: array<string, mixed>}
     */
    #[RequiresAdminChanges]
    public function update(
        string $currentHandle,
        ?string $name = null,
        ?string $handle = null,
        ?string $type = null,
        #[Schema(type: 'object', additionalProperties: true)]
        ?array $settings = null,
    ): array {
        $channel = $this->settings->channels[$this->find($currentHandle)];
        $handle ??= $currentHandle;

        if ($handle !== $currentHandle && isset($this->settings->channels[$handle])) {
            throw new ToolCallException("A channel with the handle [$handle] already exists.");
        }

        $this->save(
            $handle,
            $name ?? (string) ($channel['name'] ?? ''),
            $type ?? (string) ($channel['type'] ?? ''),
            $settings !== null ? $this->sensitiveValues->restore($settings, $channel['settings'] ?? []) : ($channel['settings'] ?? []),
            $currentHandle,
        );

        return ['channel' => $this->serialize($handle)];
    }

    /** @return array{deleted: true} */
    #[RequiresAdminChanges]
    public function delete(string $handle): array
    {
        $this->settings->removeChannel($this->find($handle));
        $this->write();

        return ['deleted' => true];
    }

    private function find(string $handle): string
    {
        if (! isset($this->settings->channels[$handle])) {
            throw new ToolCallException('Notification channel not found.');
        }

        return $handle;
    }

    /** @param array<string, mixed> $settings */
    private function save(string $handle, string $name, string $type, array $settings, ?string $originalHandle = null): void
    {
        if ($this->channelTypes->make($type) === null) {
            throw new ToolCallException(sprintf('Unknown channel type [%s]. List them with component_types_list and kind: notification-channel.', $type));
        }

        $this->settings->setChannel($handle, ['name' => $name, 'type' => $type, 'settings' => $settings], $originalHandle);
        $this->write();
    }

    private function write(): void
    {
        if (! $this->settings->validate()) {
            throw new ToolCallException(implode("\n", $this->settings->errors()->all()));
        }

        $this->projectConfig->set(ProjectConfig::PATH_NOTIFICATIONS, $this->settings->toConfig(), 'Update notification channels.');
    }

    /**
     * Redacts the settings the channel type says hold credentials, or every setting when its type isn’t registered,
     * along with any that look sensitive by name.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function redactSettings(string $type, #[SensitiveParameter] array $settings, string $handle): array
    {
        $sensitive = $this->channelTypes->make($type, $settings)?->sensitiveSettings() ?? array_keys($settings);

        foreach ($sensitive as $name) {
            if (is_string($settings[$name] ?? null)) {
                $settings[$name] = str_repeat('•', mb_strlen($settings[$name]));
            }
        }

        return $this->sensitiveValues->redact($settings, ProjectConfig::PATH_NOTIFICATIONS.".channels.$handle.settings");
    }

    /** @return array<string, mixed> */
    private function serialize(string $handle): array
    {
        $channel = $this->settings->channels[$handle];
        $type = (string) ($channel['type'] ?? '');

        return [
            'handle' => $handle,
            'name' => (string) ($channel['name'] ?? ''),
            'type' => $type,
            'typeLabel' => $this->channelTypes->make($type)?->label(),
            'settings' => $this->redactSettings($type, $channel['settings'] ?? [], $handle),
            'usedBy' => array_keys(array_filter(
                $this->settings->types,
                static fn (array $settings): bool => in_array($handle, $settings['channels'] ?? [], true),
            )),
        ];
    }
}
