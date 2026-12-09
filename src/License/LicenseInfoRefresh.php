<?php

declare(strict_types=1);

namespace CraftCms\Cms\License;

use CraftCms\Cms\Cms;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Update\Updates;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Refreshes the license info from the Craft API after Craft’s version or its installed plugins change.
 *
 * Changes mark a refresh as pending with [[queue()]], and the app sends one refresh when the request ends,
 * after the response on web requests. Steps that refresh the license info visibly call [[refresh()]], which clears it.
 *
 * @internal
 *
 * @since 6.0.0
 */
#[Scoped]
class LicenseInfoRefresh
{
    private const string LOCK_NAME = 'license-info-refresh';

    private bool $pending = false;

    /**
     * Marks a refresh as pending, to be sent when the request ends.
     */
    public function queue(): void
    {
        $this->pending = true;
    }

    /**
     * Clears a pending refresh, when a later request will refresh the license info visibly.
     */
    public function cancel(): void
    {
        $this->pending = false;
    }

    public function isPending(): bool
    {
        return $this->pending;
    }

    /**
     * Sends the pending refresh, if there is one.
     *
     * Requests that notice the same change at once, such as the first few after a deploy, send one refresh between them.
     */
    public function refreshIfPending(): void
    {
        if (! $this->pending) {
            return;
        }

        $this->pending = false;

        try {
            Cache::lock(self::LOCK_NAME, 30)->get($this->refresh(...));

            // The request already saved its project config changes, so save the ones the refresh made, such as plugin license keys
            if (Cms::isInstalled()) {
                app(ProjectConfig::class)->flushChanges();
            }
        } catch (Throwable $e) {
            Log::warning("Couldn’t refresh the license info: {$e->getMessage()}", [__METHOD__]);
        }
    }

    /**
     * Refreshes the license info now, and clears any pending refresh. A failure is logged as a warning.
     */
    public function refresh(): void
    {
        $this->pending = false;

        try {
            app(Updates::class)->getUpdates(refresh: true);
        } catch (Throwable $e) {
            Log::warning("Couldn’t refresh the license info: {$e->getMessage()}", [__METHOD__]);
        }
    }
}
