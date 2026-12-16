<?php

declare(strict_types=1);

namespace CraftCms\Cms\Workflow\UserReview;

use function CraftCms\Cms\t;

/**
 * The notification type of the {@see UserReviewNotification} sent when a reviewer requests changes to a draft.
 *
 * @since 6.0.0
 */
class ChangesRequestedNotificationType extends UserReviewNotificationType
{
    public static function handle(): string
    {
        return 'craft:workflowChangesRequested';
    }

    public static function label(): string
    {
        return t('Workflow changes requested');
    }

    public static function description(): ?string
    {
        return t('Sent when a reviewer requests changes to a draft.');
    }

    public static function recipientsLabel(): string
    {
        return t('The person who submitted the draft');
    }

    public static function systemMessage(): string
    {
        return 'workflow_changes_requested';
    }
}
