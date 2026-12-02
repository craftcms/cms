<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cp\Notifications;

use Closure;
use CraftCms\Cms\Notification\CraftNotification;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\User\Contracts\CraftUser;

/**
 * @since 6.0.0
 * @deprecated in 6.0.0. {@see CraftNotification} should be used instead.
 */
class CpNotification extends CraftNotification
{
    /** @param string|Closure(CraftUser): string $message */
    public function __construct(string|Closure $message)
    {
        Deprecator::log(self::class, sprintf('`%s` is deprecated. Use `%s` instead.', self::class, CraftNotification::class));

        parent::__construct($message);
    }
}
