<?php

declare(strict_types=1);

namespace Workbench\App\Notifications;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;

/**
 * A Laravel notification channel that posts a notification’s `toWebhook()` payload as JSON, standing in for a
 * channel package such as `laravel-notification-channels/telegram`.
 *
 * The workbench registers it as the “Webhook” channel type with `ChannelTypes::extend()`.
 */
class WebhookChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        $url = $notifiable->routeNotificationFor(self::class, $notification);

        if (! is_string($url) || $url === '') {
            return;
        }

        Http::asJson()->post($url, $notification->toWebhook($notifiable))->throw();
    }
}
