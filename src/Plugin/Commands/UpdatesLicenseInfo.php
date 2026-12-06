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
     * Reports the installed plugins to the Craft API, if the command changed any. A failed request is logged, and
     * doesn't fail the command.
     */
    private function updateLicenseInfo(): void
    {
        $licenseInfoRefresh = app(LicenseInfoRefresh::class);

        if ($licenseInfoRefresh->isPending()) {
            $this->components->task('Updating license info', $licenseInfoRefresh->refresh(...));
        }
    }
}
