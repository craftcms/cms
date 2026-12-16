<?php

declare(strict_types=1);

namespace CraftCms\Cms\Workflow\UserReview;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Notification\CraftNotification;
use CraftCms\Cms\Support\Template;
use CraftCms\Cms\SystemMessage\Mailables\SystemMessageMailable;
use CraftCms\Cms\SystemMessage\SystemMessages;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

/**
 * @since 6.0.0
 */
class UserReviewNotification extends CraftNotification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  class-string<UserReviewNotificationType>  $type  The type of the workflow event, whose system message is
     *                                                          the email sent for it
     */
    public function __construct(
        public readonly string $type,
        string $title,
        string $message,
        public readonly string $workflowName,
        public readonly string $entryTitle,
        public readonly string $entryUrl,
        public readonly ?string $stageName = null,
        public readonly ?string $note = null,
        public readonly ?string $userName = null,
    ) {
        parent::__construct($message);

        $this->queue = Cms::config()->queue->name;
        $this
            ->notificationType($type)
            ->title($title)
            ->icon('clipboard-list-check')
            ->url($entryUrl);
    }

    public function toMail(CraftUser $notifiable): SystemMessageMailable
    {
        return app(SystemMessages::class)->mailable(
            key: $this->type::systemMessage(),
            user: $notifiable->asElement(),
            variables: [
                'workflow' => $this->workflowName,
                'entry' => $this->entryTitle,
                'stage' => $this->stageName,
                'note' => $this->note,
                'user' => $this->userName,
                'link' => Template::raw($this->entryUrl),
            ],
        );
    }
}
