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
use Illuminate\Support\Facades\Password;
use SensitiveParameter;

/**
 * @since 6.0.0
 */
class ActivationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * The activation URL, built for the request that sent the notification.
     */
    public string $url;

    /**
     * The activation code, which the user can type in instead of following the URL. It’s issued when the email is sent, so its lifetime starts then.
     */
    public ?string $code = null;

    /**
     * Whether the user activates by setting a password or by verifying their email, which decides where the
     * token and code are stored.
     */
    public ?VerificationPurpose $purpose = null;

    /**
     * The ID of the site the message is sent from.
     */
    public int $siteId;

    public function __construct(
        #[SensitiveParameter]
        public string $token,
        CraftUser $user,
        public ?string $recipient = null,
    ) {
        $this->queue = Cms::config()->queue->name;

        // The message is sent from a queue worker, which has no request or current site of its own
        $user = $user->asElement();
        $this->purpose = Users::activationPurpose($user);
        $this->url = Users::getActivationUrl($user, $token);
        $this->siteId = $this->mailable($user)->siteId ?? Sites::getCurrentSite()->id;
    }

    /** @return class-string[] */
    public function via(mixed $notifiable): array
    {
        return [MailChannel::class];
    }

    public function shouldSend(CraftUser $user, string $channel): bool
    {
        return (($this->recipient ?? null) === null || $this->recipient === $user->getEmailForVerification())
            && Users::isVerificationTokenValid($user->asElement(), $this->purpose($user), $this->token);
    }

    /**
     * Notifications queued before `$purpose` existed don’t have one, so it’s worked out again for them.
     */
    private function purpose(CraftUser $user): VerificationPurpose
    {
        return $this->purpose ?? Users::activationPurpose($user->asElement());
    }

    public function toMail(CraftUser $user): SystemMessageMailable
    {
        $this->code ??= app(VerificationCodes::class)->issue($user->asElement(), $this->purpose($user), $this->recipient);

        $user = $user->asElement();

        $mailable = $this->mailable($user);
        $mailable->siteId = $this->siteId;
        $mailable->to = [];

        return $mailable->to($this->recipient ?? $user->email, $user->fullName);
    }

    private function mailable(User $user): SystemMessageMailable
    {
        return app(SystemMessages::class)->mailable(
            key: 'account_activation',
            user: $user,
            variables: [
                'link' => Template::raw($this->url),
                'code' => $this->code,
            ],
        );
    }
}
