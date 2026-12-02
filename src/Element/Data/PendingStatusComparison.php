<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Data;

use CraftCms\Cms\Element\Contracts\SchedulableElementInterface;

/**
 * An element’s statuses before a save, waiting for the save’s transaction to commit so they can be compared with the
 * statuses after it.
 *
 * It holds the element’s type and ID rather than the saved element, whose values can come from a later save that
 * rolled back.
 *
 * @internal
 *
 * @since 6.0.0
 */
readonly class PendingStatusComparison
{
    /**
     * @param  class-string<SchedulableElementInterface>  $elementType
     * @param  array<int, string>  $before  The element’s statuses by site ID, before the first save
     * @param  list<int>|null  $siteIds  The sites to compare, or `null` for every site
     * @param  array{replaced: string|null, written: string}|null  $write  The stored status the latest save replaced and wrote
     * @param  int  $joins  How many saves joined the comparison after the first
     */
    public function __construct(
        public string $elementType,
        public int $elementId,
        public array $before,
        public ?array $siteIds,
        public ?array $write,
        public int $joins = 0,
    ) {}

    /**
     * Returns the comparison with another save of the element in the same transaction added to it.
     *
     * @param  list<int>|null  $siteIds
     * @param  array{replaced: string|null, written: string}|null  $write
     */
    public function join(?array $siteIds, ?array $write): self
    {
        return new self(
            $this->elementType,
            $this->elementId,
            // The first save read every site, so a site it didn’t have is new to the element
            $this->before,
            $this->siteIds !== null && $siteIds !== null
                ? array_values(array_unique([...$this->siteIds, ...$siteIds]))
                : null,
            $write ?? $this->write,
            $this->joins + 1,
        );
    }
}
