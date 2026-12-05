<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Utilities;

use CraftCms\Cms\Database\Backups;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Utility\Utilities\DbBackup;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class DbBackupController
{
    use RespondsWithFlash;

    private const string DOWNLOAD_SESSION_KEY = 'craft.dbBackup.download';

    public function __construct(Utilities $utilitiesService)
    {
        if (! $utilitiesService->checkAuthorization(DbBackup::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }
    }

    public function __invoke(Request $request, Backups $backups): Response
    {
        try {
            $backupPath = $backups->backup();
        } catch (Throwable $e) {
            report($e);

            return $this->asFailure(t('Could not create backup: check the logs for details.'));
        }

        if (! is_file($backupPath)) {
            return $this->asFailure(t('Could not create backup: the backup file doesn’t exist.'));
        }

        // Zip it up and delete the SQL file
        $zipPath = File::zip($backupPath);

        File::delete($backupPath);

        if (! $request->boolean('downloadBackup')) {
            return $this->asSuccess(t('Backup created.'));
        }

        // An Inertia visit can't receive a file, so the browser is sent to
        // fetch it, staying on the page as the download starts.
        if ($request->inertia()) {
            $request->session()->put(self::DOWNLOAD_SESSION_KEY, $zipPath);

            return Inertia::location(action([self::class, 'download']));
        }

        return response()->download($zipPath);
    }

    /**
     * Downloads the backup the last request created.
     */
    public function download(Request $request): BinaryFileResponse
    {
        $path = $request->session()->pull(self::DOWNLOAD_SESSION_KEY);

        abort_unless(is_string($path) && is_file($path), 404);

        return response()->download($path);
    }
}
