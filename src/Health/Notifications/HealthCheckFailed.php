<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health\Notifications;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Cp\Data\NotificationButtonData;
use CraftCms\Cms\Health\Contracts\HealthCheckInterface;
use CraftCms\Cms\Health\Data\HealthCheckResult;
use CraftCms\Cms\Notification\CraftNotification;
use InvalidArgumentException;

/**
 * Tells people a health check failed, through the notification type the check names, with the result’s link actions
 * as its buttons.
 *
 * @since 6.0.0
 */
class HealthCheckFailed extends CraftNotification
{
    /** @param class-string<HealthCheckInterface> $check */
    public function __construct(string $check, HealthCheckResult $result)
    {
        $type = $check::notificationType() ?? throw new InvalidArgumentException(sprintf('%s doesn’t send notifications.', $check));

        parent::__construct((string) $result->message);

        // Link actions work anywhere a notification is shown; HTTP actions only work in the Health utility
        $buttons = array_values(array_map(
            static fn (ActionItem $action): NotificationButtonData => new NotificationButtonData($action->label ?? '', (string) $action->href),
            array_filter($result->actions, static fn (ActionItem $action): bool => $action->href !== null),
        ));

        $this
            ->notificationType($type)
            ->kind('health-check')
            ->title($type::label())
            ->icon('triangle-exclamation')
            ->url($buttons[0]->url ?? null)
            ->buttons($buttons);
    }
}
