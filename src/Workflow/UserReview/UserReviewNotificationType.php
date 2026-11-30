<?php

declare(strict_types=1);

namespace CraftCms\Cms\Workflow\UserReview;

use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Notification\NotificationType;

use function CraftCms\Cms\t;

/**
 * The notification type of {@see UserReviewNotification}.
 *
 * @since 6.0.0
 */
class UserReviewNotificationType extends NotificationType
{
    public static function handle(): string
    {
        return 'craft:userReview';
    }

    public static function label(): string
    {
        return t('Workflow reviews');
    }

    public static function description(): ?string
    {
        return t('Sent when a draft needs review, gets a review comment, is approved, has changes requested, or has its approval reset.');
    }

    public static function recipientsLabel(): string
    {
        return t('The reviewers and the person who submitted the draft');
    }

    #[\Override]
    public static function defaultChannels(): array
    {
        return [RecipientChannel::ControlPanel, RecipientChannel::Email];
    }

    #[\Override]
    public static function systemMessages(): array
    {
        return [
            'workflow_review_requested',
            'workflow_review_commented',
            'workflow_changes_requested',
            'workflow_approved',
            'workflow_invalidated',
        ];
    }
}
