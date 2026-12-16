<?php

declare(strict_types=1);

namespace CraftCms\Cms\Workflow\UserReview;

use function CraftCms\Cms\t;

/**
 * The notification type of the {@see UserReviewNotification} sent when someone comments on a draft’s review.
 *
 * @since 6.0.0
 */
class ReviewCommentedNotificationType extends UserReviewNotificationType
{
    public static function handle(): string
    {
        return 'craft:workflowReviewCommented';
    }

    public static function label(): string
    {
        return t('Workflow review comment');
    }

    public static function description(): ?string
    {
        return t('Sent when someone comments on a draft’s review.');
    }

    public static function recipientsLabel(): string
    {
        return t('The person who submitted the draft, or the reviewers when that person comments');
    }

    public static function systemMessage(): string
    {
        return 'workflow_review_commented';
    }
}
