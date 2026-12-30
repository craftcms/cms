<?php

declare(strict_types=1);

namespace CraftCms\Cms\Update\Data;

use DateTimeInterface;

/**
 * @internal
 *
 * @since 6.0.0
 */
readonly class Updates
{
    public function __construct(
        public Update $cms = new Update,
        /** @var Update[] */
        public array $plugins = [],
        /**
         * When the updates were fetched, if they were. Read it with `??`: data
         * cached before it existed doesn’t have it.
         */
        public ?DateTimeInterface $dateFetched = null,
    ) {}

    public function getTotal(): int
    {
        return collect([$this->cms])
            ->push(...$this->plugins)
            ->sum(fn (Update $update): int => $update->hasReleases() ? 1 : 0);
    }

    /**
     * Returns whether any of the updates have a critical release available.
     */
    public function hasCritical(): bool
    {
        return collect([$this->cms])
            ->push(...$this->plugins)
            ->contains(fn (Update $update): bool => $update->hasCritical());
    }

    /** @param array{cms?: array<string, mixed>, plugins?: array<array-key, array<string, mixed>>} $data */
    public static function fromArray(array $data, ?DateTimeInterface $dateFetched = null): self
    {
        return new self(
            cms: Update::fromArray($data['cms'] ?? []),
            plugins: array_map(Update::fromArray(...), $data['plugins'] ?? []),
            dateFetched: $dateFetched,
        );
    }
}
