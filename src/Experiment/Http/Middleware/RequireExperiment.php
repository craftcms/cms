<?php

declare(strict_types=1);

namespace CraftCms\Cms\Experiment\Http\Middleware;

use Closure;
use CraftCms\Cms\Experiment\Experiments;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Responds with a 404 unless an experiment is installed, as admins pass every permission check.
 *
 * ```php
 * Route::middleware(RequireExperiment::class.':myFeature')->group(...);
 * ```
 *
 * @internal
 *
 * @since 6.0.0
 */
readonly class RequireExperiment
{
    public function __construct(
        private Experiments $experiments,
    ) {}

    public function handle(Request $request, Closure $next, string $handle): Response
    {
        abort_unless($this->experiments->isInstalled($handle), 404);

        return $next($request);
    }
}
