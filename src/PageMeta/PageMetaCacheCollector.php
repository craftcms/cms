<?php

declare(strict_types=1);

namespace CraftCms\Cms\PageMeta;

use CraftCms\Cms\PageMeta\Contracts\RecordsCalls;
use CraftCms\Cms\View\Contracts\CacheCollectorInterface;
use CraftCms\Cms\View\Data\TemplateCacheContext;
use Illuminate\Contracts\Container\Container;

/**
 * Stores the calls each registered {@see RecordsCalls} recorder sees inside a template cache, and replays them when
 * the cache is read. A cached block then changes the page’s metadata the same way every time.
 *
 * @since 6.0.0
 */
readonly class PageMetaCacheCollector implements CacheCollectorInterface
{
    public function __construct(
        private CallRecorders $recorders,
        private Container $container,
    ) {}

    public static function key(): string
    {
        return 'pageMeta';
    }

    public function begin(TemplateCacheContext $context): void
    {
        foreach ($this->recorders() as $recorder) {
            $recorder->startRecording();
        }
    }

    /**
     * @return array<string, list<array{0: string, 1: mixed}>>
     */
    public function end(TemplateCacheContext $context): array
    {
        $calls = [];

        foreach ($this->recorders() as $key => $recorder) {
            if (($recorded = $recorder->stopRecording()) !== []) {
                $calls[$key] = $recorded;
            }
        }

        return $calls;
    }

    public function apply(mixed $payload, TemplateCacheContext $context): void
    {
        if (! is_array($payload)) {
            return;
        }

        // The page context goes first, so other recorders’ calls describe the element it chose
        foreach ($this->recorders() as $key => $recorder) {
            if (is_array($payload[$key] ?? null)) {
                $recorder->replay($payload[$key]);
            }
        }
    }

    /**
     * @return array<string, RecordsCalls>
     */
    private function recorders(): array
    {
        return $this->recorders->recordersByKey()
            ->map(fn (string $class) => $this->container->make($class))
            ->all();
    }
}
