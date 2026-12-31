<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp;

use CraftCms\Cms\Activity\ActivityEventRecorder;
use CraftCms\Cms\Deprecator\Deprecator;
use CraftCms\Cms\Element\BulkOp\BulkOpDeferrals;
use CraftCms\Cms\Http\Listeners\PrepareCraftForNextOperation;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Facade;
use Mcp\Server\Event\ErrorEvent;
use Mcp\Server\Event\RequestEvent;
use Mcp\Server\Event\ResponseEvent;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Handles each stdio request in a fresh request scope, with Craft's state reset as for an Octane request, and saves
 * project config changes, pending bulk op events and deprecation warnings before each response is sent.
 *
 * Over HTTP, each request gets its own scope, and changes are saved as it ends. The stdio server is one long-running
 * command, so without this, requests would share state, and changes would only be saved when it stops, with nothing
 * else seeing them until then.
 *
 * @since 6.0.0
 */
class StdioEventDispatcher implements EventDispatcherInterface
{
    public function dispatch(object $event): object
    {
        if ($event instanceof RequestEvent) {
            app()->forgetScopedInstances();
            // Facades keep the scoped instances they resolved, such as the Context repository and the Info row it holds.
            Facade::clearResolvedInstances();
            app(PrepareCraftForNextOperation::class)->prepare(app());
            app(PrepareCraftForNextOperation::class)->restoreIniSettings();
            Context::addHidden(ActivityEventRecorder::ContextOrigin, 'MCP');
            Context::addHidden(StdioTransport::ContextStdio, true);
        }

        if ($event instanceof ResponseEvent || $event instanceof ErrorEvent) {
            app(ProjectConfig::class)->flushChanges();
            app(BulkOpDeferrals::class)->persistPending();
            app(Deprecator::class)->storeLogs();
        }

        return $event;
    }
}
