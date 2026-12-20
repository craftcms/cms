<?php

declare(strict_types=1);

namespace CraftCms\Cms\Canary\Http;

use CraftCms\Cms\Canary\AutoUpdater;
use CraftCms\Cms\Support\Composer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Lets an open control panel tab check for and run Craft CMS Canary updates.
 *
 * @internal
 *
 * @since 6.0.0
 */
class AutoUpdateController
{
    public function __construct(
        private readonly AutoUpdater $autoUpdater,
        private readonly Composer $composer,
    ) {}

    /**
     * Finds a newer build, and says when Packagist last answered, whether it didn't answer the last check, and whether
     * a tab may install the build on its own yet. `refresh` asks Packagist again, as when someone checks for updates in
     * About Craft CMS.
     */
    public function check(Request $request): JsonResponse
    {
        return new JsonResponse([
            'version' => $this->autoUpdater->isEnabled() && $this->composer->getIsAvailableForUi()
                ? $this->autoUpdater->availableUpdate($request->boolean('refresh'))
                : null,
            'checkedAt' => $this->autoUpdater->checkedAt(),
            'checkFailed' => $this->autoUpdater->checkFailed(),
            'canAutoUpdate' => $this->autoUpdater->canAutoUpdate(),
        ]);
    }

    /**
     * Lets a tab that saw an update start elsewhere, such as from the scheduler, find out when it finishes.
     */
    public function status(): JsonResponse
    {
        return new JsonResponse($this->autoUpdater->status());
    }

    /**
     * Installs the newest build. `automatic` is set by tabs that update in the background, which wait an hour after
     * the last install started, rather than by someone pressing Update.
     */
    public function update(Request $request): JsonResponse
    {
        abort_unless($this->autoUpdater->isEnabled(), 403, 'Auto-updates are disabled for this install.');

        // Leaving the page mustn't stop Composer halfway through
        ignore_user_abort(true);
        set_time_limit(0);

        try {
            $version = $this->autoUpdater->update(automatic: $request->boolean('automatic'));
        } catch (Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], 500);
        }

        return new JsonResponse(['version' => $version]);
    }
}
