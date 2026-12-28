<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Queue\Listeners\InjectQueueRunner;
use CraftCms\Cms\Support\Facades\Deprecator;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @since 6.0.0
 * @deprecated in 6.0.0. Set the `craft.runQueue` route metadata to `true` instead.
 */
readonly class RunQueue
{
    public function __construct(
        private Queue $queue,
        private JobProgress $progressService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        Deprecator::log(self::class, 'The `RunQueue` middleware is deprecated. Set the `craft.runQueue` route metadata to `true` instead.');

        $request->attributes->set(InjectQueueRunner::RUN_QUEUE, true);
        $response = $next($request);

        // Standalone middleware pipelines don't dispatch RequestHandled.
        if ($request->route() === null) {
            new InjectQueueRunner($this->queue, $this->progressService)->inject($request, $response);
        }

        return $response;
    }
}
