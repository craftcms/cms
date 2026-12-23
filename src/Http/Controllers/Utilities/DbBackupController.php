<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Utilities;

use CraftCms\Cms\Database\Backups;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Utility\Utilities\DbBackup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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

    private const string DOWNLOAD_CACHE_KEY = 'craft.dbBackup.download.';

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
        $zipPath = File::zip($backupPath, $backups->zipPath($backupPath));

        File::delete($backupPath);

        if (! $request->boolean('downloadBackup')) {
            return $this->asSuccess(t('Backup created.'));
        }

        if (! $request->inertia() && ! $request->expectsJson()) {
            return ResponseHeaders::preventCaching(response()->download($zipPath));
        }

        // An Inertia visit or JSON request can't receive a file, so the browser
        // is sent to fetch it, staying on the page as the download starts. Each
        // backup gets its own token, so overlapping backups don't swap files.
        $token = Str::random(40);
        Cache::put(self::DOWNLOAD_CACHE_KEY.$token, [
            'path' => $zipPath,
            'userId' => $request->user()?->getAuthIdentifier(),
        ], now()->addHour());
        // Not `token`, which Craft reads as a token request's.
        $downloadUrl = action([self::class, 'download'], ['key' => $token]);

        if ($request->inertia()) {
            return Inertia::location($downloadUrl);
        }

        return $this->asJsonSuccess(t('Backup created.'), ['downloadUrl' => $downloadUrl]);
    }

    /**
     * Downloads a backup a request created, once, for the user who created it.
     *
     * The token is only used up once its owner downloads the file, so another
     * user following the URL can't cancel the owner's download.
     */
    public function download(Request $request): BinaryFileResponse
    {
        $key = self::DOWNLOAD_CACHE_KEY.$request->string('key');

        $path = Cache::lock("$key.lock", 10)->block(5, function () use ($key, $request): ?string {
            $backup = Cache::get($key);

            if (
                ! is_array($backup)
                || $backup['userId'] !== $request->user()?->getAuthIdentifier()
                || ! is_file($backup['path'])
            ) {
                return null;
            }

            Cache::forget($key);

            return $backup['path'];
        });

        abort_if($path === null, 404);

        // Only its owner may download a backup, once.
        return ResponseHeaders::preventCaching(response()->download($path));
    }
}
