<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Sanitize;

use CraftCms\Cms\Component\TypeRegistry;
use CraftCms\Cms\Database\Sanitize\Contracts\SanitizerInterface;
use Illuminate\Container\Attributes\Singleton;

/**
 * Registers the sanitizers `craft:db:sanitize` runs.
 *
 * ```php
 * public function boot(Sanitizers $sanitizers): void
 * {
 *     $sanitizers->register(MySanitizer::class);
 * }
 * ```
 *
 * @extends TypeRegistry<SanitizerInterface>
 *
 * @since 6.0.0
 */
#[Singleton]
class Sanitizers extends TypeRegistry
{
    protected const string CONTRACT = SanitizerInterface::class;

    protected const array DEFAULT_TYPES = [
        AuthDataSanitizer::class,
        TransientDataSanitizer::class,
        UsersSanitizer::class,
        AddressesSanitizer::class,
        AgentConversationsSanitizer::class,
        FieldContentSanitizer::class,
        SearchIndexSanitizer::class,
    ];
}
