<?php

declare(strict_types=1);

namespace CraftCms\Cms\PageMeta;

use CraftCms\Cms\Component\TypeRegistry;
use CraftCms\Cms\PageMeta\Contracts\RecordsCalls;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;

/**
 * Registers the page state that `{% cache %}` blocks record and replay calls for.
 *
 * @extends TypeRegistry<RecordsCalls>
 *
 * @since 6.0.0
 */
#[Singleton]
class CallRecorders extends TypeRegistry
{
    protected const string CONTRACT = RecordsCalls::class;

    protected const array DEFAULT_TYPES = [
        PageContext::class,
    ];

    /**
     * @return Collection<string, class-string<RecordsCalls>>
     */
    public function recordersByKey(): Collection
    {
        return $this->typesByIdentity();
    }

    /** @param class-string<RecordsCalls> $type */
    #[\Override]
    protected function identity(string $type): string
    {
        return $type::key();
    }
}
