<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Validation\Rules\EnvValueRule;
use CraftCms\Cms\Validation\Rules\HandleRule;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Craft’s notification settings, stored in project config.
 *
 * @since 6.0.0
 */
class Settings extends Component
{
    /** The `recipients` value that stands for every administrator, since administrators don’t belong to a user group. */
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

    /**
     * Destination channels, indexed by channel handle.
     *
     * - `name` is shown to administrators.
     * - `type` is a channel type handle from {@see ChannelTypes}.
     * - `settings` are the channel type’s settings, which may reference environment variables.
     *
     * @var array<string, array{name?: string, type?: string, settings?: array<string, mixed>}>
     */
    public array $channels = [];

    /**
     * The handles of channels {@see setChannel()} saved. Only their settings are validated, since a channel’s
     * settings can reference environment variables that aren’t set in every environment.
     *
     * @var list<string>
     */
    private array $changedChannels = [];

    /** @return array<string, mixed> */
    public function getRules(): array
    {
        return [
            'types' => ['array'],
            'types.*' => ['array'],
            'types.*.enabled' => new EnvValueRule(['nullable', 'boolean']),
            'types.*.channels' => ['nullable', 'array'],
            'types.*.channels.*' => ['string', Rule::in([
                ...array_column(RecipientChannel::cases(), 'value'),
                ...array_map(strval(...), array_keys($this->channels)),
            ])],
            'types.*.recipients' => ['nullable', 'array'],
            'types.*.recipients.*' => ['string', 'max:255'],
            'channels' => ['array'],
            'channels.*' => ['array'],
            'channels.*.name' => ['required', 'string', 'max:255'],
            'channels.*.type' => ['required', 'string'],
            'channels.*.settings' => ['nullable', 'array'],
        ];
    }

    /**
     * The rule channel handles follow. `cp` and `email` name the recipient channels, and `new` is the URL of the
     * New Channel screen.
     */
    public static function channelHandleRule(): HandleRule
    {
        return new HandleRule([...array_column(RecipientChannel::cases(), 'value'), 'new']);
    }

    public function afterValidate(?Validator $validator = null): void
    {
        foreach ($this->channels as $handle => $channel) {
            $handle = (string) $handle;

            if (ValidatorFacade::make(['handle' => $handle], ['handle' => [self::channelHandleRule()]])->fails()) {
                $this->errors()->add("channels.{$handle}", "[{$handle}] isn’t a valid channel handle.");

                continue;
            }

            $channelType = app(ChannelTypes::class)->make((string) ($channel['type'] ?? ''), $channel['settings'] ?? []);

            // A channel whose type isn’t registered, such as after its plugin was uninstalled, is skipped when
            // sending. It shouldn’t keep other settings from being saved.
            if ($channelType !== null && in_array($handle, $this->changedChannels, true) && ! $channelType->validate()) {
                foreach ($channelType->errors()->toArray() as $attribute => $messages) {
                    foreach ($messages as $message) {
                        $this->errors()->add("channels.{$handle}.settings.{$attribute}", $message);
                    }
                }
            }
        }

        foreach ($this->types as $handle => $type) {
            $class = app(NotificationTypes::class)->getTypeByHandle($handle);
            $isSiteWide = $class !== null && is_subclass_of($class, SiteWideNotificationTypeInterface::class);

            if ($class !== null && ! $isSiteWide && array_diff($type['channels'] ?? [], array_column(RecipientChannel::cases(), 'value')) !== []) {
                $this->errors()->add("types.{$handle}.channels", "The [{$handle}] notification type is personal, so it can only go to the control panel and email.");
            }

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
     * Returns the recipient channels a type goes to, ignoring any that no longer exist.
     *
     * Only a type with no settings uses its default channels. Project config drops empty arrays, so a saved type
     * without `channels` goes to none.
     *
     * @param  class-string<NotificationTypeInterface>  $type
     * @return list<RecipientChannel>
     */
    public function channels(string $type): array
    {
        if (! isset($this->types[$type::handle()])) {
            return $type::defaultChannels();
        }

        return array_values(array_filter(array_map(
            RecipientChannel::tryFrom(...),
            $this->types[$type::handle()]['channels'] ?? [],
        )));
    }

    /**
     * Returns the handles of the destination channels a site-wide type goes to, ignoring any that no longer exist.
     *
     * Personal types never go to destination channels.
     *
     * @param  class-string<NotificationTypeInterface>  $type
     * @return list<string>
     */
    public function destinations(string $type): array
    {
        if (! is_subclass_of($type, SiteWideNotificationTypeInterface::class)) {
            return [];
        }

        return array_values(array_filter(
            $this->types[$type::handle()]['channels'] ?? [],
            fn (string $handle): bool => RecipientChannel::tryFrom($handle) === null && isset($this->channels[$handle]),
        ));
    }

    /**
     * Saves a destination channel, renaming it from `$originalHandle` and keeping the types that went to it.
     *
     * @param  array{name: string, type: string, settings: array<string, mixed>}  $channel
     */
    public function setChannel(string $handle, array $channel, ?string $originalHandle = null): void
    {
        if ($originalHandle !== null && $originalHandle !== $handle) {
            unset($this->channels[$originalHandle]);
            $this->replaceChannelInTypes($originalHandle, $handle);
        }

        $this->channels[$handle] = $channel;
        $this->changedChannels[] = $handle;
    }

    /**
     * Removes a destination channel, and stops routing types to it.
     */
    public function removeChannel(string $handle): void
    {
        unset($this->channels[$handle]);
        $this->replaceChannelInTypes($handle, null);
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
     * @return array{types: array<string, array{enabled: bool|string, channels: list<string>|null, recipients: list<string>|null}>, channels: array<string, array{name: string, type: string, settings: array<string, mixed>}>}
     */
    public function toConfig(): array
    {
        return [
            'types' => array_map(static fn (array $type): array => [
                'enabled' => self::normalizeEnabled($type['enabled'] ?? true),
                'channels' => isset($type['channels']) ? array_values($type['channels']) : null,
                'recipients' => isset($type['recipients']) && $type['recipients'] !== [] ? array_values($type['recipients']) : null,
            ], $this->types),
            'channels' => array_map(static fn (array $channel): array => [
                'name' => (string) ($channel['name'] ?? ''),
                'type' => (string) ($channel['type'] ?? ''),
                'settings' => app(ChannelTypes::class)->make((string) ($channel['type'] ?? ''), $channel['settings'] ?? [])?->getSettings()
                    ?? $channel['settings'] ?? [],
            ], $this->channels),
        ];
    }

    private function replaceChannelInTypes(string $handle, ?string $replacement): void
    {
        foreach ($this->types as $typeHandle => $type) {
            if (isset($type['channels'])) {
                $this->types[$typeHandle]['channels'] = array_values(array_filter(array_map(
                    static fn (string $channel): ?string => $channel === $handle ? $replacement : $channel,
                    $type['channels'],
                )));
            }
        }
    }

    private static function normalizeEnabled(bool|string|null $value): bool|string
    {
        if (is_string($value) && str_starts_with($value, '$')) {
            return $value;
        }

        return Env::normalizeBooleanValue($value) ?? true;
    }
}
