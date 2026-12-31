<?php

declare(strict_types=1);

namespace CraftCms\Cms\OpenGraph;

use CraftCms\Cms\OpenGraph\Rendering\OpenGraphTags;
use CraftCms\Cms\PageMeta\CallRecorders;
use CraftCms\Cms\Twig\Events\PageEnded;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the Open Graph template cache recorder, and adds the tags to pages once they’ve rendered.
 *
 * @since 6.0.0
 */
class OpenGraphServiceProvider extends ServiceProvider
{
    public function boot(CallRecorders $recorders): void
    {
        $recorders->register(OpenGraph::class);
        Event::listen(PageEnded::class, [OpenGraphTags::class, 'handle']);
    }
}
