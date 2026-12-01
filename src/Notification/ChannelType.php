<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Notification\Contracts\ChannelTypeInterface;
use ReflectionClass;
use ReflectionProperty;

/**
 * Base class for channel types. The channel’s settings are the subclass’s public properties.
 *
 * ```php
 * class TelegramChannelType extends ChannelType
 * {
 *     public ?string $chatId = null;
 *
 *     public function handle(): string
 *     {
 *         return 'telegram';
 *     }
 *
 *     public function label(): string
 *     {
 *         return 'Telegram';
 *     }
 *
 *     public function icon(): string
 *     {
 *         return 'telegram';
 *     }
 *
 *     public function laravelChannel(): string
 *     {
 *         return TelegramChannel::class;
 *     }
 *
 *     public function getRules(): array
 *     {
 *         return ['chatId' => new EnvValueRule(['required'])];
 *     }
 *
 *     public function settingsUi(UiContext $context = new UiContext): Ui
 *     {
 *         return Ui::make([
 *             Field::make(t('Chat ID'), Text::make('chatId')->value($this->chatId))->required(),
 *         ]);
 *     }
 *
 *     public function route(): mixed
 *     {
 *         return Env::parse($this->chatId);
 *     }
 *
 *     public function message(NotificationMessage $message): mixed
 *     {
 *         return TelegramMessage::create("*{$message->title}*\n{$message->message}");
 *     }
 * }
 * ```
 *
 * Register it with {@see ChannelTypes::register()}.
 *
 * @since 6.0.0
 */
abstract class ChannelType extends Component implements ChannelTypeInterface
{
    public function icon(): string
    {
        return 'paper-plane';
    }

    public function getSettings(): array
    {
        $settings = [];

        foreach (new ReflectionClass($this)->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (! $property->isStatic() && is_subclass_of($property->getDeclaringClass()->getName(), self::class)) {
                $settings[$property->getName()] = $property->getValue($this);
            }
        }

        return $settings;
    }

    /**
     * Treats every setting as a credential, since a destination, such as a webhook URL, is often enough to send to
     * it. Override this to list only the settings that are.
     *
     * @return list<string>
     */
    public function sensitiveSettings(): array
    {
        return array_keys($this->getSettings());
    }
}
