<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Condition\Conditions;
use CraftCms\Cms\Http\Requests\NavCustomizationRequest;
use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Validation\Rules\EnvValueRule;
use CraftCms\Cms\Validation\Rules\HandleRule;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

/**
 * Craft’s notification settings, stored in project config.
 *
 * @since 6.0.0
 */
class Settings extends Component
{
    /**
     * Type settings, indexed by notification type handle.
     *
     * A type without settings is enabled and uses its default channels and recipients. Settings for
     * types that are no longer registered are kept as they are.
     *
     * - `enabled` may reference an environment variable, such as `$SEND_MENTIONS`.
     * - `channels` lists channel handles, such as `cp` and `email`.
     * - `recipientCondition` is a user condition config, for site-wide types only. The type goes to the active users
     *   who match it, or to its default recipients when it has no rules.
     *
     * @var array<string, array{enabled?: bool|string|null, channels?: list<string>|null, recipientCondition?: array<string, mixed>|null}>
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
            'types.*.recipientCondition' => NavCustomizationRequest::userConditionRules(),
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
                && self::conditionConfig($type['recipientCondition'] ?? null) !== null
                && ! is_subclass_of($class, SiteWideNotificationTypeInterface::class)
            ) {
                $this->errors()->add("types.{$handle}.recipientCondition", "The [{$handle}] notification type chooses its own recipients.");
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
     * Returns the config of the user condition that chooses a site-wide type’s recipients, or `null` if it has none,
     * so the type goes to its default recipients.
     *
     * @param  class-string<SiteWideNotificationTypeInterface>  $type
     * @return array<string, mixed>|null
     */
    public function recipientCondition(string $type): ?array
    {
        return self::conditionConfig($this->types[$type::handle()]['recipientCondition'] ?? null);
    }

    /**
     * Returns the settings for storage in project config.
     *
     * @return array{types: array<string, array{enabled: bool|string, channels: list<string>|null, recipientCondition: array<string, mixed>|null}>, channels: array<string, array{name: string, type: string, settings: array<string, mixed>}>}
     */
    public function toConfig(): array
    {
        return [
            'types' => array_map(static fn (array $type): array => [
                'enabled' => self::normalizeEnabled($type['enabled'] ?? true),
                'channels' => isset($type['channels']) ? array_values($type['channels']) : null,
                'recipientCondition' => self::conditionConfig($type['recipientCondition'] ?? null),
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

    /**
     * Returns a user condition config as it’s saved, or `null` if it has no rules. One that can’t be loaded is kept as
     * it is.
     *
     * @param  array<string, mixed>|null  $config
     * @return array<string, mixed>|null
     */
    private static function conditionConfig(?array $config): ?array
    {
        if ($config === null || ! isset($config['class'])) {
            return null;
        }

        try {
            $condition = app(Conditions::class)->createCondition($config);
        } catch (InvalidArgumentException) {
            return $config;
        }

        return $condition->getConditionRules()->getRules() === [] ? null : $condition->getConfig();
    }

    private static function normalizeEnabled(bool|string|null $value): bool|string
    {
        if (is_string($value) && str_starts_with($value, '$')) {
            return $value;
        }

        return Env::normalizeBooleanValue($value) ?? true;
    }
}
