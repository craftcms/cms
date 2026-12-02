<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Capabilities;

use CraftCms\Cms\Mcp\Attributes\RequiresAdmin;
use CraftCms\Cms\Mcp\Attributes\RequiresAdminChanges;
use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Notification\NotificationTypes;
use CraftCms\Cms\Notification\Settings;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\User\UserGroups;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;

/**
 * The notifications Craft and plugins send, and who gets each one and where.
 *
 * Notifications are registered in code, so they can be listed and updated but not created or deleted.
 *
 * @since 6.0.0
 */
readonly class Notifications
{
    public function __construct(
        private Settings $settings,
        private NotificationTypes $types,
        private UserGroups $userGroups,
        private Plugins $plugins,
        private ProjectConfig $projectConfig,
    ) {}

    /** @return array{count: int, notifications: list<array<string, mixed>>} */
    #[RequiresAdmin]
    public function list(): array
    {
        $notifications = $this->types->typesByHandle()->values()->map($this->serialize(...))->all();

        return ['count' => count($notifications), 'notifications' => $notifications];
    }

    /** @return array{notification: array<string, mixed>} */
    #[RequiresAdmin]
    public function get(string $handle): array
    {
        return ['notification' => $this->serialize($this->find($handle))];
    }

    /**
     * @param  list<string>|null  $channels  Replaces the channels it goes to: `cp`, `email`, and, for site-wide notifications, notification channel handles. An empty list stops it going anywhere.
     * @param  list<string>|null  $recipients  Replaces who a site-wide notification goes to: user group handles or UIDs, and `admins` for every admin user, who don’t belong to a group. An empty list restores its default recipients.
     * @return array{notification: array<string, mixed>}
     */
    #[RequiresAdminChanges]
    public function update(
        string $currentHandle,
        #[Schema(definition: [
            'type' => ['boolean', 'string', 'null'],
            'description' => 'Whether it’s sent: true, false, or an environment variable reference such as $SEND_REVIEWS, so it can differ per environment. It’s sent while the variable is unset, and stops when the variable is false.',
        ])]
        bool|string|null $enabled = null,
        #[Schema(items: ['type' => 'string'])]
        ?array $channels = null,
        #[Schema(items: ['type' => 'string'])]
        ?array $recipients = null,
    ): array {
        $type = $this->find($currentHandle);
        $isSiteWide = is_subclass_of($type, SiteWideNotificationTypeInterface::class);
        $current = $this->settings->types[$currentHandle] ?? null;

        if ($recipients !== null && ! $isSiteWide) {
            throw new ToolCallException("The [$currentHandle] notification chooses its own recipients.");
        }

        $this->settings->types[$currentHandle] = [
            'enabled' => $enabled ?? $current['enabled'] ?? true,
            'channels' => $channels !== null ? array_values($channels) : $this->channels($type),
            'recipients' => $isSiteWide
                ? ($recipients !== null ? array_map($this->recipient(...), array_values($recipients)) : $current['recipients'] ?? null)
                : null,
        ];

        if (! $this->settings->validate()) {
            throw new ToolCallException(implode("\n", $this->settings->errors()->all()));
        }

        $this->projectConfig->set(ProjectConfig::PATH_NOTIFICATIONS, $this->settings->toConfig(), 'Update notification settings.');

        return ['notification' => $this->serialize($type)];
    }

    /** @return class-string<NotificationTypeInterface> */
    private function find(string $handle): string
    {
        return $this->types->getTypeByHandle($handle) ?? throw new ToolCallException('Notification not found.');
    }

    /**
     * Returns the handles of the channels a type goes to, including its default channels when it has no settings.
     *
     * @param  class-string<NotificationTypeInterface>  $type
     * @return list<string>
     */
    private function channels(string $type): array
    {
        if (! isset($this->settings->types[$type::handle()])) {
            return array_map(static fn (RecipientChannel $channel): string => $channel->value, $type::defaultChannels());
        }

        return array_values($this->settings->types[$type::handle()]['channels'] ?? []);
    }

    private function recipient(string $value): string
    {
        if ($value === Settings::ADMINS) {
            return $value;
        }

        $group = $this->userGroups->getGroupByHandle($value) ?? $this->userGroups->getGroupByUid($value);

        return $group->uid ?? throw new ToolCallException("Unknown user group [$value].");
    }

    /**
     * @param  class-string<NotificationTypeInterface>  $type
     * @return array<string, mixed>
     */
    private function serialize(string $type): array
    {
        $isSiteWide = is_subclass_of($type, SiteWideNotificationTypeInterface::class);

        return [
            'handle' => $type::handle(),
            'label' => $type::label(),
            'description' => $type::description(),
            'plugin' => $this->plugins->getPluginHandleByClass($type),
            'siteWide' => $isSiteWide,
            'enabled' => $this->settings->types[$type::handle()]['enabled'] ?? true,
            'channels' => $this->channels($type),
            // Handles read more easily than UIDs, and update accepts both
            'recipients' => $isSiteWide ? array_map(
                fn (string $uid): string => $uid === Settings::ADMINS ? $uid : ($this->userGroups->getGroupByUid($uid)->handle ?? $uid),
                $this->settings->recipients($type) ?? [],
            ) ?: null : null,
            'defaultRecipients' => $type::recipientsLabel(),
        ];
    }
}
