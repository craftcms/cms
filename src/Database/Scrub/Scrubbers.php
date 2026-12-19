<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Scrub;

use CraftCms\Cms\Component\TypeRegistry;
use CraftCms\Cms\Database\Scrub\Contracts\ScrubberInterface;
use Illuminate\Container\Attributes\Singleton;

/**
 * Registers the scrubbers `craft:db:scrub` runs.
 *
 * ```php
 * public function boot(Scrubbers $scrubbers): void
 * {
 *     $scrubbers->register(MyScrubber::class);
 * }
 * ```
 *
 * @extends TypeRegistry<ScrubberInterface>
 *
 * @since 6.0.0
 */
#[Singleton]
class Scrubbers extends TypeRegistry
{
    protected const string CONTRACT = ScrubberInterface::class;

    protected const array DEFAULT_TYPES = [
        AuthDataScrubber::class,
        TransientDataScrubber::class,
        ActivityScrubber::class,
        UsersScrubber::class,
        AddressesScrubber::class,
        AgentConversationsScrubber::class,
        FieldContentScrubber::class,
        SearchIndexScrubber::class,
    ];
}
