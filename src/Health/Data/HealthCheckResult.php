<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health\Data;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Health\Enums\HealthCheckStatus;

/**
 * Result returned by a health check.
 *
 * ```php
 * return HealthCheckResult::passed();
 * return HealthCheckResult::failed(t('Debug mode is on.'), [
 *     new ActionItem()->label(t('Read the docs'))->href('https://craftcms.com/docs/...'),
 * ]);
 * return HealthCheckResult::failed(t('The database hasn’t been backed up for a week.'), [
 *     new ActionItem()->label(t('Back up now'))->action(['type' => 'http', 'method' => 'POST', 'url' => route('my-plugin.backup', absolute: false)]),
 * ]);
 * ```
 *
 * @since 6.0.0
 */
readonly class HealthCheckResult
{
    /**
     * @param  list<ActionItem>  $actions  Buttons shown with the result in the Health utility. Link actions are also the
     *                                     failure notification’s buttons.
     */
    public function __construct(
        public HealthCheckStatus $status,
        public ?string $message = null,
        public array $actions = [],
    ) {}

    public static function passed(?string $message = null): self
    {
        return new self(HealthCheckStatus::Passed, $message);
    }

    /**
     * @param  string  $message  What’s wrong and how to fix it. It’s sent again when it changes.
     * @param  list<ActionItem>  $actions  Buttons that fix it or say more, such as a link or an HTTP action. The first link
     *                                     action is also where the failure notification links to. Checks usually
     *                                     run from the scheduler, where URLs built from the request’s host point elsewhere, so give HTTP actions relative URLs,
     *                                     such as `action(MyController::class, absolute: false)`.
     */
    public static function failed(string $message, array $actions = []): self
    {
        return new self(HealthCheckStatus::Failed, $message, $actions);
    }
}
