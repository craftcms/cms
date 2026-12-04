<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\LaravelMigrations;
use Illuminate\Http\Request;

/**
 * Creates the `sessions` table for the web installer, before the session starts, so the
 * installer works with the `database` session driver. `Install` creates the rest of
 * Laravel's tables.
 *
 * @since 6.0.0
 */
readonly class EnsureSessionsTable
{
    public function __construct(
        private LaravelMigrations $migrations,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if (config('session.driver') === 'database' && ! Cms::isInstalled()) {
            $this->migrations->ensureSessionsTable();
        }

        return $next($request);
    }
}
