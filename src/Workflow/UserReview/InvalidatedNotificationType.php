<?php

declare(strict_types=1);

namespace CraftCms\Cms\Workflow\UserReview;

use function CraftCms\Cms\t;

/**
 * The notification type of the {@see UserReviewNotification} sent when a draft’s review is reset because its workflow
 * changed.
 *
 * @since 6.0.0
 */
class InvalidatedNotificationType extends UserReviewNotificationType
{
    public static function handle(): string
    {
        return 'craft:workflowInvalidated';
    }

    public static function label(): string
    {
        return t('Workflow approval reset');
    }

    public static function description(): ?string
    {
        return t('Sent when a draft’s review is reset because its workflow changed.');
    }

    public static function recipientsLabel(): string
    {
        return t('The person who submitted the draft');
    }

    public static function systemMessage(): string
    {
        return 'workflow_invalidated';
    }
}
