<?php

declare(strict_types=1);

namespace CraftCms\Cms\Workflow\UserReview;

use function CraftCms\Cms\t;

/**
 * The notification type of the {@see UserReviewNotification} sent when a draft completes its approval workflow.
 *
 * @since 6.0.0
 */
class ApprovedNotificationType extends UserReviewNotificationType
{
    public static function handle(): string
    {
        return 'craft:workflowApproved';
    }

    public static function label(): string
    {
        return t('Workflow approved');
    }

    public static function description(): ?string
    {
        return t('Sent when a draft completes its approval workflow.');
    }

    public static function recipientsLabel(): string
    {
        return t('The person who submitted the draft and the users who can apply it');
    }

    public static function systemMessage(): string
    {
        return 'workflow_approved';
    }
}
