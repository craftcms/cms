<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health\Contracts;

use CraftCms\Cms\Health\Data\HealthCheckResult;
use CraftCms\Cms\Health\HealthCheck;
use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use DateInterval;
use Illuminate\Console\Scheduling\CallbackEvent;

/**
 * Checks for a problem with the site that someone should fix, such as a critical update.
 *
 * Extend {@see HealthCheck} rather than implementing this directly.
 *
 * @since 6.0.0
 */
interface HealthCheckInterface
{
    /**
     * Returns the check’s globally unique handle, such as `craft:criticalUpdates`.
     *
     * Prefix it with your plugin handle.
     */
    public static function handle(): string;

    /**
     * Returns the check’s label, shown in the Health utility.
     */
    public static function label(): string;

    /**
     * Returns a description of what the check looks for, shown in the Health utility.
     */
    public static function description(): ?string;

    /**
     * Returns the notification type sent when the check fails, or `null` to not send one.
     *
     * Its type is registered with the notification types automatically.
     *
     * @return class-string<SiteWideNotificationTypeInterface>|null
     */
    public static function notificationType(): ?string;

    /**
     * Returns how long a check keeps failing before its notification is sent again, such as
     * `CarbonInterval::days(7)`, or `null` to only send it again once the check’s message changes, or it fails again
     * after passing.
     */
    public static function remindAfter(): ?DateInterval;

    /**
     * Sets how often Laravel’s scheduler runs the check, such as `$event->hourly()`.
     *
     * Checks that call an API should run no more than daily.
     */
    public static function schedule(CallbackEvent $event): CallbackEvent;

    /**
     * Runs the check.
     *
     * Throw an exception when the check cannot determine the status, such as when a required API cannot be reached, so
     * a failing check is not reported as fixed.
     */
    public function run(): HealthCheckResult;
}
