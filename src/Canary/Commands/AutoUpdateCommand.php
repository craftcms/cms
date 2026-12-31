<?php

declare(strict_types=1);

namespace CraftCms\Cms\Canary\Commands;

use CraftCms\Cms\Canary\AutoUpdater;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use Override;
use Throwable;

/**
 * @internal
 *
 * @since 6.0.0
 */
class AutoUpdateCommand extends Command
{
    use CraftCommand;

    #[Override]
    protected $signature = 'craft:canary:auto-update';

    #[Override]
    protected $description = 'Updates Craft CMS Canary to its newest build, if auto-updates are enabled.';

    public function handle(AutoUpdater $autoUpdater): int
    {
        if (! $autoUpdater->isEnabled()) {
            $this->components->info('Auto-updates are disabled for this install.');

            return self::SUCCESS;
        }

        try {
            $version = $autoUpdater->update(automatic: true);
        } catch (Throwable $e) {
            $this->components->error("Couldn’t update Craft CMS Canary: {$e->getMessage()}");

            return self::FAILURE;
        }

        if ($version === null) {
            $this->components->info('Craft CMS Canary '.Cms::CANARY_VERSION.' is up to date, updated within the last hour, or another update is running.');

            return self::SUCCESS;
        }

        $this->components->success("Updated Craft CMS Canary to $version.");

        return self::SUCCESS;
    }
}
