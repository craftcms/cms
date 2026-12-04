<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\LaravelMigrations;
use Illuminate\Http\Request;

/**
 * Creates the `sessions` table before the session starts on a site that isn’t installed yet,
 * so the web installer works with the `database` session driver.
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
