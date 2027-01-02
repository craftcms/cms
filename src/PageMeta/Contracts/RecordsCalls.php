<?php

declare(strict_types=1);

namespace CraftCms\Cms\PageMeta\Contracts;

use CraftCms\Cms\PageMeta\CallRecorders;

/**
 * Page state that templates change and `{% cache %}` blocks record. Reading a cached block replays its calls, so the
 * block changes the page the same way every time.
 *
 * Register recorders with {@see CallRecorders}.
 *
 * @since 6.0.0
 */
interface RecordsCalls
{
    /**
     * Returns the key that stores its calls in a template cache.
     */
    public static function key(): string;

    /**
     * Starts recording calls, for a template cache being written. Recordings nest.
     */
    public function startRecording(): void;

    /**
     * Stops the innermost recording, undoes its calls and returns them. The template cache applies them again when it’s
     * written, and each time it’s read.
     *
     * @return list<array{0: string, 1: mixed}>
     */
    public function stopRecording(): array;

    /**
     * Repeats recorded calls, for a template cache being read.
     *
     * @param  list<array{0: string, 1: mixed}>  $calls
     */
    public function replay(array $calls): void;
}
