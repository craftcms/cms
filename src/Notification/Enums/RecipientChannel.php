<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification\Enums;

use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Channels\MailChannel;

use function CraftCms\Cms\t;

/**
 * The channels that send a notification to each of its recipients.
 *
 * @since 6.0.0
 */
enum RecipientChannel: string
{
    /** The control panel’s notification center */
    case ControlPanel = 'cp';

    /** An email to the recipient’s address */
    case Email = 'email';

    public function label(): string
    {
        return match ($this) {
            self::ControlPanel => t('Control panel'),
            self::Email => t('Email'),
        };
    }

    /** @return class-string The Laravel notification channel that sends through this channel */
    public function laravelChannel(): string
    {
        return match ($this) {
            self::ControlPanel => DatabaseChannel::class,
            self::Email => MailChannel::class,
        };
    }
}
