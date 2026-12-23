<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Jobs;

use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Events\ExportStarted;
use CraftCms\Cms\Export\ExportRuns;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Json;
use Illuminate\Support\Facades\Bus;
use Override;
use Throwable;

/**
 * Starts an export run: reads the IDs of the items to export and stores them on the export disk in chunks, then
 * queues a job for each chunk and `FinishExport`. Later chunks export that fixed set of items, so content edited
 * while the run goes isn't skipped or exported twice.
 *
 * A source whose items have no IDs is exported in this job, as one chunk.
 *
 * @since 6.0.0
 */
class StartExport extends Job
{
    /**
     * Exporting doesn't change anything, so a job that fails can run again.
     */
    public int $tries = 3;

    public function __construct(
        public ExportPlan $exportPlan,
        public string $runId,
    ) {
        parent::__construct();
    }

    public function handle(ExportRuns $exportRuns): void
    {
        if ($exportRuns->find($this->runId) === null) {
            return;
        }

        $step = $this->exportPlan->step;
        $ids = $step->source->ids();
        $disk = ExportRuns::disk();
        $disk->deleteDirectory(FinishExport::runPath($this->runId));

        if ($ids === null) {
            $exportRuns->started($this->runId, (int) $step->source->count());
            event(new ExportStarted($this->exportPlan, $this->runId, (int) $step->source->count()));
            $count = ExportChunk::writePart($this->exportPlan, $this->runId, 0, 0, $step->source->items(ExportChunk::with($this->exportPlan)));
            $exportRuns->exported($this->runId, $count);
            $this->queueNext([new FinishExport($this->exportPlan, $this->runId)]);

            return;
        }

        $chunks = array_chunk($ids, $step->batchSize());

        if ($step->source instanceof ElementExportSource) {
            $step->source->forgetQuery();
        }

        foreach ($chunks as $n => $chunk) {
            $disk->put(ExportChunk::idsPath($this->runId, $n), Json::encode($chunk));
        }

        $exportRuns->started($this->runId, count($ids));
        event(new ExportStarted($this->exportPlan, $this->runId, count($ids)));

        $this->queueNext([
            ...array_map(fn (int $n): ExportChunk => new ExportChunk($this->exportPlan, $this->runId, $n), array_keys($chunks)),
            new FinishExport($this->exportPlan, $this->runId),
        ]);
    }

    /**
     * Queues the jobs that follow this one on its connection and queue.
     *
     * @param  list<Job>  $jobs
     */
    private function queueNext(array $jobs): void
    {
        $chain = Bus::chain($jobs)->onQueue($this->queue);

        if ($this->connection !== null) {
            $chain->onConnection($this->connection);
        }

        $chain->dispatch();
    }

    public function failed(Throwable $e): void
    {
        FinishExport::markFailed($this->exportPlan, $this->runId, $e);
    }

    #[Override]
    protected function defaultDescription(): string
    {
        return I18N::prep('Exporting “{name}”', ['name' => $this->exportPlan->name]);
    }
}
