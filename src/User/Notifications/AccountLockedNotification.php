<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Notifications;

use Carbon\CarbonInterval;
use CraftCms\Cms\Support\Template;
use CraftCms\Cms\SystemMessage\Mailables\SystemMessageMailable;
use CraftCms\Cms\SystemMessage\SystemMessages;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Notification;

/**
 * Lets a user know their account was locked after too many failed login attempts.
 *
 * It’s sent during the request that locked the account rather than queued, so the queue doesn’t reveal which accounts
 * exist. Login failure responses are padded to hide the time it takes.
 *
 * @since 6.0.0
 */
class AccountLockedNotification extends Notification
{
    /**
     * @param  string|null  $setPasswordUrl  The URL of a page where the user can request a password reset
     * @param  int  $siteId  The ID of the site the message is sent from
     */
    public function __construct(
        public ?string $setPasswordUrl,
        public int $siteId,
    ) {}

    /** @return class-string[] */
    public function via(mixed $notifiable): array
    {
        return [MailChannel::class];
    }

    public function toMail(CraftUser $user): SystemMessageMailable
    {
        $user = $user->asElement();
        $remainingCooldownTime = $user->getRemainingCooldownTime();

        $mailable = app(SystemMessages::class)->mailable(
            key: 'account_locked',
            user: $user,
            variables: [
                'setPasswordUrl' => $this->setPasswordUrl !== null ? Template::raw($this->setPasswordUrl) : null,
                // Formatted by the template, in the recipient’s language. The Twig sandbox doesn't allow
                // CarbonInterval’s __toString(), which filters call on their input.
                'remainingCooldownTime' => $remainingCooldownTime instanceof CarbonInterval
                    ? $remainingCooldownTime->toDateInterval()
                    : $remainingCooldownTime,
            ],
        );
        $mailable->siteId = $this->siteId;

        return $mailable;
    }
}
