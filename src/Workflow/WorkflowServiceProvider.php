<?php

declare(strict_types=1);

namespace CraftCms\Cms\Workflow;

use CraftCms\Cms\Element\Events\ElementLifecycleDeleted;
use CraftCms\Cms\Element\Events\ElementLifecycleDeleting;
use CraftCms\Cms\Element\Events\ElementPersisted;
use CraftCms\Cms\Element\Events\ElementSaving;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * @since 6.0.0
 */
class WorkflowServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(ElementSaving::class, [WorkflowContentChanges::class, 'handleElementSaving']);
        Event::listen(ElementPersisted::class, [WorkflowContentChanges::class, 'handleElementPersisted']);
        Event::listen(ElementLifecycleDeleting::class, [WorkflowContentChanges::class, 'handleElementLifecycleDeleting']);
        Event::listen(ElementLifecycleDeleted::class, [WorkflowContentChanges::class, 'handleElementLifecycleDeleted']);
    }
}
