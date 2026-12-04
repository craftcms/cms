<?php

declare(strict_types=1);

namespace CraftCms\Cms\Plugin\Commands;

use CraftCms\Cms\License\LicenseInfoRefresh;

/**
 * @internal
 */
trait UpdatesLicenseInfo
{
    /**
     * Reports the installed plugins to the Craft API. A failed request is logged, and doesn't fail the command.
     */
    private function updateLicenseInfo(): void
    {
        $this->components->task('Updating license info', fn () => app(LicenseInfoRefresh::class)->refresh());
    }
}
