<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Database\Backups;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\License\LicenseInfoRefresh;
use CraftCms\Cms\ProjectConfig\Exceptions\BusyResourceException;
use CraftCms\Cms\ProjectConfig\Exceptions\StaleResourceException;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Update\Maintenance;
use CraftCms\Cms\Update\Updates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * @since 6.0.0
 */
class MigrateController
{
    /**
     * Creates a DB backup (if configured to do so), runs any pending Craft,
     * plugin, & content migrations, and syncs `project.yaml` changes in one go.
     *
     * This action can be used as a post-deploy webhook with site deployment
     * services (like [DeployBot](https://deploybot.com/) or [DeployPlace](https://deployplace.com/)) to minimize site
     * downtime after a deployment.
     */
    public function __invoke(Request $request, GeneralConfig $generalConfig, Updates $updates, ProjectConfig $projectConfig, Maintenance $maintenance, Backups $backups, Migrator $migrator): Response
    {
        $handles = $updates->pendingMigrationHandles(true);
        $runMigrations = ! empty($handles);

        if ($applyProjectConfigChanges = $request->boolean('applyProjectConfigChanges')) {
            $applyProjectConfigChanges = $projectConfig->areChangesPending(force: true);
        }

        if (! $runMigrations && ! $applyProjectConfigChanges) {
            // That was easy
            return response()->noContent();
        }

        // Bail if Craft is already in maintenance mode
        if (app()->isDownForMaintenance()) {
            throw new ServiceUnavailableHttpException('Craft is already being updated.');
        }

        $maintenance->startUpdate();

        // Backup the DB?
        if ($generalConfig->backups->shouldBackUpOnUpdate()) {
            try {
                $backupPath = $backups->backup();
            } catch (Throwable $e) {
                $maintenance->finishUpdate();
                throw new HttpException(500, 'Error backing up the database.', $e);
            }
        }

        DB::beginTransaction();

        try {
            // Run the migrations?
            if ($runMigrations) {
                $updates->runMigrations($handles);
            }

            // Sync project.yaml?
            if ($applyProjectConfigChanges) {
                try {
                    $projectConfig->applyExternalChanges();
                } catch (BusyResourceException|StaleResourceException $e) {
                    report($e);
                    Log::warning("Couldn’t apply project config YAML changes: {$e->getMessage()}", [__METHOD__]);
                }
            }

            DB::commitSchemaChanges();
        } catch (Throwable $e) {
            DB::rollBack();

            // MySQL may have implicitly committed the transaction
            $restored = DB::isPgsql();

            // Do we have a backup?
            if (! $restored && ! empty($backupPath)) {
                // Attempt a restore
                try {
                    $backups->restore($backupPath);
                    $restored = true;
                } catch (Throwable $restoreException) {
                    // Just log it
                    report($restoreException);
                }
            }

            $error = 'An error occurred running new migrations.';
            $error .= match (true) {
                $restored => ' The database has been restored to its previous state.',
                isset($restoreException) => ' The database could not be restored due to a separate error: '.$restoreException->getMessage(),
                default => ' The database has not been restored.',
            };

            $maintenance->finishUpdate();

            throw new HttpException(500, $error, $e);
        }

        $maintenance->finishUpdate();

        // Report the changes to the Craft API after the response is sent
        app(LicenseInfoRefresh::class)->queue();

        return response()->noContent();
    }
}
