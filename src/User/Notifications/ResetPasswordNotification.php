<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Notifications;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Template;
use CraftCms\Cms\SystemMessage\Mailables\SystemMessageMailable;
use CraftCms\Cms\SystemMessage\SystemMessages;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Enums\VerificationPurpose;
use CraftCms\Cms\User\VerificationCodes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/**
 * @since 6.0.0
 */
class ResetPasswordNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * The password reset URL, built for the request that asked for the reset.
     */
    public string $url;

    /**
     * The password reset code, which the user can type in instead of following the URL. It’s issued when the email is sent, so its lifetime starts then.
     */
    public ?string $code = null;

    /**
     * The ID of the site the message is sent from.
     */
    public int $siteId;

    public function __construct(
        #[SensitiveParameter]
        public string $token,
        CraftUser $user,
    ) {
        $this->queue = Cms::config()->queue->name;

        // The message is sent from a queue worker, which has no request or current site of its own
        $user = $user->asElement();
        $this->url = Users::getPasswordResetUrl($user, $token);
        $this->siteId = $this->mailable($user)->siteId ?? Sites::getCurrentSite()->id;
    }

    /** @return class-string[] */
    public function via(mixed $notifiable): array
    {
        return [MailChannel::class];
    }

    /**
     * Skips the email if its token was revoked while it waited in the queue, such as by a password change, so it
     * doesn’t issue a new code.
     */
    public function shouldSend(CraftUser $user, string $channel): bool
    {
        return Users::isVerificationTokenValid($user->asElement(), VerificationPurpose::SetPassword, $this->token);
    }

    public function toMail(CraftUser $user): SystemMessageMailable
    {
        $this->code ??= app(VerificationCodes::class)->issue($user->asElement(), VerificationPurpose::SetPassword);

        $mailable = $this->mailable($user->asElement());
        $mailable->siteId = $this->siteId;

        return $mailable;
    }

    private function mailable(User $user): SystemMessageMailable
    {
        return app(SystemMessages::class)->mailable(
            key: 'forgot_password',
            user: $user,
            variables: [
                'link' => Template::raw($this->url),
                'code' => $this->code,
            ],
        );
    }
}
