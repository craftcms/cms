<?php

declare(strict_types=1);

namespace CraftCms\Cms\Release\Notifications;

use CraftCms\Cms\Notification\CraftNotification;
use CraftCms\Cms\Release\Models\Release;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class ReleaseFailed extends CraftNotification
{
    public function __construct(Release $release, string $error)
    {
        parent::__construct(t('The release “{name}” could not be published. {error}', [
            'name' => $release->name,
            'error' => $error,
        ]));

        $this
            ->notificationType(ReleaseFailedNotificationType::class)
            ->kind('release-failed')
            ->title(t('Release publication failed'))
            ->url(route('craft.cp.releases.show', $release));
    }
}
