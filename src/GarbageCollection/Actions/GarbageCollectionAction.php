<?php

declare(strict_types=1);

namespace CraftCms\Cms\GarbageCollection\Actions;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\GarbageCollection\GarbageCollection;
use CraftCms\Cms\Support\Query;
use Illuminate\Console\Concerns\InteractsWithIO;
use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Database\Query\Builder;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * @since 6.0.0
 */
abstract class GarbageCollectionAction
{
    use InteractsWithIO;

    /**
     * The cutoff for hard-deleting soft-deleted rows, calculated once so every query in a run agrees on which rows
     * are due.
     */
    private ?string $hardDeleteCutoff = null;

    public function __construct(
        protected readonly GarbageCollection $garbageCollection,
        protected readonly GeneralConfig $generalConfig,
    ) {
        $this->input = new ArrayInput([]);
        $output = $this->garbageCollection->output;

        if ($this->garbageCollection->silent) {
            $output = new NullOutput;
        }

        $this->output = new OutputStyle(
            $this->input,
            $output ?? new NullOutput,
        );

        $this->components = new Factory($this->output);
    }

    abstract public function __invoke(): void;

    protected function shouldHardDelete(): bool
    {
        return $this->generalConfig->garbageCollection->softDeleteDuration || $this->garbageCollection->deleteAllTrashed;
    }

    protected function hardDeleteQuery(Builder $query, ?string $tableAlias = null): Builder
    {
        $tableAlias = $tableAlias ? "$tableAlias." : '';

        return $query
            ->whereNotNull("{$tableAlias}dateDeleted")
            ->unless(
                $this->garbageCollection->deleteAllTrashed,
                fn (Builder $query) => $query->where(
                    "{$tableAlias}dateDeleted",
                    '<',
                    $this->hardDeleteCutoff ??= Query::prepareDateForDb(now()->subSeconds($this->generalConfig->garbageCollection->softDeleteDuration)),
                ),
            );
    }
}
