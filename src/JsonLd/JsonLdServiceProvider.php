<?php

declare(strict_types=1);

namespace CraftCms\Cms\JsonLd;

use CraftCms\Cms\JsonLd\Rendering\JsonLdScript;
use CraftCms\Cms\PageMeta\CallRecorders;
use CraftCms\Cms\Twig\Events\PageEnded;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Registers JSON-LD’s template cache recorder, and adds the script to pages once they’ve rendered.
 *
 * @since 6.0.0
 */
class JsonLdServiceProvider extends ServiceProvider
{
    public function boot(CallRecorders $recorders): void
    {
        $recorders->register(JsonLd::class);
        Event::listen(PageEnded::class, [JsonLdScript::class, 'handle']);
    }
}
