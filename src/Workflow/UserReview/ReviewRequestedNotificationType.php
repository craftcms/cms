<?php

declare(strict_types=1);

namespace CraftCms\Cms\Workflow\UserReview;

use function CraftCms\Cms\t;

/**
 * The notification type of the {@see UserReviewNotification} sent when a draft needs review.
 *
 * @since 6.0.0
 */
class ReviewRequestedNotificationType extends UserReviewNotificationType
{
    public static function handle(): string
    {
        return 'craft:workflowReviewRequested';
    }

    public static function label(): string
    {
        return t('Workflow review requested');
    }

    public static function description(): ?string
    {
        return t('Sent when a draft needs review.');
    }

    public static function recipientsLabel(): string
    {
        return t('The stage’s reviewers who haven’t reviewed the draft yet');
    }

    public static function systemMessage(): string
    {
        return 'workflow_review_requested';
    }
}
