<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use Closure;
use CraftCms\Cms\Notification\ChannelTypes\EmailAddressesChannelType;
use CraftCms\Cms\Notification\Contracts\ChannelTypeInterface;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use Illuminate\Container\Attributes\Singleton;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Registers channel types, keyed by their handles.
 *
 * Plugins register classes:
 *
 * ```php
 * public function boot(ChannelTypes $channelTypes): void
 * {
 *     $channelTypes->register(TelegramChannelType::class);
 * }
 * ```
 *
 * Projects can define a type without a class, for any Laravel notification channel package:
 *
 * ```php
 * app(ChannelTypes::class)->extend(
 *     handle: 'telegram',
 *     label: 'Telegram',
 *     channel: TelegramChannel::class,
 *     settings: ['chatId' => 'Chat ID'],
 *     message: fn (NotificationMessage $message) => TelegramMessage::create("*{$message->title}*\n{$message->message}"),
 *     icon: 'telegram',
 * );
 * ```
 *
 * @since 6.0.0
 */
#[Singleton]
class ChannelTypes
{
    /** @var array<string, Closure(array<string, mixed>): ChannelTypeInterface> */
    private array $factories = [];

    public function __construct()
    {
        $this->register(EmailAddressesChannelType::class);
    }

    /**
     * @param  class-string<ChannelType>  ...$types
     */
    public function register(string ...$types): void
    {
        foreach ($types as $type) {
            if (! is_subclass_of($type, ChannelType::class)) {
                throw new InvalidArgumentException(sprintf('Channel type [%s] must extend [%s].', $type, ChannelType::class));
            }

            $this->add(new $type()->handle(), static function (array $settings) use ($type): ChannelType {
                $instance = new $type;

                return new $type(array_intersect_key($settings, $instance->getSettings()));
            });
        }
    }

    /**
     * Registers a channel type for a Laravel notification channel, without a class.
     *
     * @param  string  $channel  The Laravel notification channel’s class or driver name
     * @param  array<string, string>  $settings  Labels of the channel’s settings, indexed by name. Administrators fill them in as required text fields, which may reference environment variables.
     * @param  Closure(NotificationMessage, array<string, string|null>): mixed  $message  Builds the Laravel channel’s message, from the notification and the parsed settings
     * @param  (Closure(array<string, string|null>): mixed)|null  $route  Returns where to send, from the parsed settings. Defaults to the first setting’s value.
     * @param  string  $icon  A Craft icon name, such as `telegram`
     * @param  list<string>|null  $sensitive  The settings that hold credentials, which MCP clients get redacted. Defaults to all of them.
     */
    public function extend(
        string $handle,
        string $label,
        string $channel,
        array $settings,
        Closure $message,
        ?Closure $route = null,
        string $icon = 'paper-plane',
        ?array $sensitive = null,
    ): void {
        $this->add($handle, static fn (array $values): ClosureChannelType => new ClosureChannelType(
            typeHandle: $handle,
            typeLabel: $label,
            typeChannel: $channel,
            fields: $settings,
            messageCallback: $message,
            routeCallback: $route,
            typeIcon: $icon,
            sensitiveFields: $sensitive,
            settings: $values,
        ));
    }

    /**
     * Returns a channel type configured with a channel’s settings, or `null` when no type has the handle.
     *
     * @param  array<string, mixed>  $settings
     */
    public function make(string $handle, array $settings = []): ?ChannelTypeInterface
    {
        $factory = $this->factories[$handle] ?? null;

        return $factory !== null ? $factory($settings) : null;
    }

    /**
     * Masks the channel settings that hold credentials, or every setting when no type has the handle.
     *
     * @param  array<string, mixed>  $settings
     * @param  (Closure(string): string)|null  $mask  Returns the mask for a value. Defaults to one bullet per character.
     * @return array<string, mixed>
     */
    public function redactSettings(string $handle, #[SensitiveParameter] array $settings, ?Closure $mask = null): array
    {
        foreach ($this->make($handle, $settings)?->sensitiveSettings() ?? array_keys($settings) as $name) {
            if (is_string($settings[$name] ?? null)) {
                $settings[$name] = $mask !== null ? $mask($settings[$name]) : str_repeat('•', mb_strlen($settings[$name]));
            }
        }

        return $settings;
    }

    /**
     * Returns an unconfigured instance of each registered type, indexed by handle.
     *
     * @return array<string, ChannelTypeInterface>
     */
    public function all(): array
    {
        return array_map(static fn (Closure $factory): ChannelTypeInterface => $factory([]), $this->factories);
    }

    /** @param Closure(array<string, mixed>): ChannelTypeInterface $factory */
    private function add(string $handle, Closure $factory): void
    {
        if (! preg_match('/^[a-zA-Z][a-zA-Z0-9_\-:]*$/', $handle)) {
            throw new InvalidArgumentException("The channel type handle [{$handle}] may only contain letters, numbers, underscores, hyphens, and colons, and must start with a letter.");
        }

        if (isset($this->factories[$handle])) {
            throw new InvalidArgumentException("A channel type with the handle [{$handle}] is already registered.");
        }

        $this->factories[$handle] = $factory;
    }
}
