<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export;

use Illuminate\Container\Attributes\Scoped;

/**
 * Collects warnings about what an export couldn't write as asked, such as files without public URLs. A queued run
 * keeps them on the run, and the `craft:export:*` commands print them.
 *
 * @since 6.0.0
 */
#[Scoped]
class ExportWarnings
{
    /**
     * @var array<string, true>
     */
    private array $warnings = [];

    /**
     * Adds a warning, once however often it's added.
     */
    public function add(string $message): void
    {
        $this->warnings[$message] = true;
    }

    /**
     * Returns the warnings added since the last call, and forgets them.
     *
     * @return list<string>
     */
    public function pull(): array
    {
        $warnings = array_map(strval(...), array_keys($this->warnings));
        $this->warnings = [];

        return $warnings;
    }
}
