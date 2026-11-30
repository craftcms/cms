<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Validation\Rules\EnvValueRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Craft’s notification settings, stored in project config.
 *
 * @since 6.0.0
 */
class Settings extends Component
{
    /** The `recipients` value that stands for every admin, since admins don’t belong to a user group. */
    public const string ADMINS = 'admins';

    /**
     * Type settings, indexed by notification type handle.
     *
     * A type without settings is enabled and uses its default channels and recipients. Settings for
     * types that are no longer registered are kept as they are.
     *
     * - `enabled` may reference an environment variable, such as `$SEND_MENTIONS`.
     * - `channels` lists channel handles, such as `cp` and `email`.
     * - `recipients` lists user group UIDs and {@see ADMINS}, for site-wide types only. `null` or an empty list
     *   means the type’s default recipients.
     *
     * @var array<string, array{enabled?: bool|string|null, channels?: list<string>|null, recipients?: list<string>|null}>
     */
    public array $types = [];

    /** @return array<string, mixed> */
    public function getRules(): array
    {
        return [
            'types' => ['array'],
            'types.*' => ['array'],
            'types.*.enabled' => new EnvValueRule(['nullable', 'boolean']),
            'types.*.channels' => ['nullable', 'array'],
            'types.*.channels.*' => ['string', Rule::in(array_column(RecipientChannel::cases(), 'value'))],
            'types.*.recipients' => ['nullable', 'array'],
            'types.*.recipients.*' => ['string', 'max:255'],
        ];
    }

    public function afterValidate(?Validator $validator = null): void
    {
        foreach ($this->types as $handle => $type) {
            $class = app(NotificationTypes::class)->getTypeByHandle($handle);

            if (
                $class !== null
                && ($type['recipients'] ?? []) !== []
                && ! is_subclass_of($class, SiteWideNotificationTypeInterface::class)
            ) {
                $this->errors()->add("types.{$handle}.recipients", "The [{$handle}] notification type chooses its own recipients.");
            }
        }
    }

    /** @param class-string<NotificationTypeInterface> $type */
    public function isEnabled(string $type): bool
    {
        return Env::parseBoolean($this->types[$type::handle()]['enabled'] ?? true) !== false;
    }

    /**
     * Returns the channels a type goes to, ignoring any that no longer exist.
     *
     * @param  class-string<NotificationTypeInterface>  $type
     * @return list<RecipientChannel>
     */
    public function channels(string $type): array
    {
        $handles = $this->types[$type::handle()]['channels'] ?? null;

        if ($handles === null) {
            return $type::defaultChannels();
        }

        return array_values(array_filter(array_map(
            RecipientChannel::tryFrom(...),
            $handles,
        )));
    }

    /**
     * Returns the user group UIDs and {@see ADMINS} a site-wide type goes to, or `null` for its default recipients.
     *
     * @param  class-string<SiteWideNotificationTypeInterface>  $type
     * @return list<string>|null
     */
    public function recipients(string $type): ?array
    {
        $recipients = $this->types[$type::handle()]['recipients'] ?? null;

        return $recipients === null || $recipients === [] ? null : array_values($recipients);
    }

    /**
     * Returns the settings for storage in project config.
     *
     * @return array{types: array<string, array{enabled: bool|string, channels: list<string>|null, recipients: list<string>|null}>}
     */
    public function toConfig(): array
    {
        return [
            'types' => array_map(static fn (array $type): array => [
                'enabled' => self::normalizeEnabled($type['enabled'] ?? true),
                'channels' => isset($type['channels']) ? array_values($type['channels']) : null,
                'recipients' => isset($type['recipients']) && $type['recipients'] !== [] ? array_values($type['recipients']) : null,
            ], $this->types),
        ];
    }

    private static function normalizeEnabled(bool|string|null $value): bool|string
    {
        if (is_string($value) && str_starts_with($value, '$')) {
            return $value;
        }

        return Env::normalizeBooleanValue($value) ?? true;
    }
}
