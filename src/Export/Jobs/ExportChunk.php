<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Jobs;

use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Events\ExportChunkFinished;
use CraftCms\Cms\Export\Events\ExportChunkStarted;
use CraftCms\Cms\Export\ExportRuns;
use CraftCms\Cms\Export\ExportWarnings;
use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\Support\Facades\Export;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\PHP;
use Override;
use RuntimeException;
use Throwable;

/**
 * Exports one chunk of a run's items: loads them by the IDs `StartExport` stored, builds and transforms their rows,
 * and writes them to a JSON Lines part file on the export disk.
 *
 * It stops early when the next item could take it past the memory limit or the timeout, and queues a job for the
 * rest of the chunk. A retried job writes its part file again.
 *
 * @since 6.0.0
 */
class ExportChunk extends Job
{
    /**
     * Exporting doesn't change anything, so a job that fails can run again.
     */
    public int $tries = 3;

    /**
     * @param  int  $chunk  The chunk's number, from 0.
     * @param  int  $offset  How many of the chunk's items an earlier job already exported.
     */
    public function __construct(
        public ExportPlan $exportPlan,
        public string $runId,
        public int $chunk,
        public int $offset = 0,
    ) {
        parent::__construct();
    }

    public function handle(ExportRuns $exportRuns): void
    {
        $contents = ExportRuns::disk()->get(self::idsPath($this->runId, $this->chunk));

        if ($contents === null) {
            throw new RuntimeException("Couldn’t find the IDs of chunk {$this->chunk} of export run “{$this->runId}”.");
        }

        $ids = array_slice(Json::decode($contents), $this->offset);

        event(new ExportChunkStarted($this->exportPlan, $this->runId, $this->chunk));

        $source = $this->exportPlan->step->source;
        $startTime = microtime(true);
        $memoryLimit = PHP::sizeToBytes(ini_get('memory_limit'));
        $startMemory = memory_get_usage();
        $done = 0;
        $items = (function () use ($source, $ids, $startTime, $startMemory, $memoryLimit, &$done) {
            foreach ($source->itemsForIds($ids, self::with($this->exportPlan)) as $item) {
                yield $item;
                $done++;

                if ($done < count($ids) && $this->isNearingLimits($done, $startTime, $startMemory, $memoryLimit)) {
                    return;
                }
            }

            $done = count($ids);
        })();

        $count = self::writePart($this->exportPlan, $this->runId, $this->chunk, $this->offset, $items);
        $exportRuns->exported($this->runId, $count);

        event(new ExportChunkFinished($this->exportPlan, $this->runId, $this->chunk, $count));

        if ($done < count($ids)) {
            $this->prependToChain(new self($this->exportPlan, $this->runId, $this->chunk, $this->offset + $done));
        }
    }

    /**
     * Writes the rows of some items to a part file, and returns how many it wrote.
     *
     * @param  iterable<mixed>  $items
     */
    public static function writePart(ExportPlan $exportPlan, string $runId, int $chunk, int $offset, iterable $items): int
    {
        $step = $exportPlan->step;
        $columns = $step->source->columns($step->columnKeys());
        $rows = Export::rows($step->source, $items, $columns, $step->columnSettings(), $step->transformerInstance(), $step->resolvedMasks(), Export::isCraftFormat($exportPlan->format));
        $stream = fopen('php://temp', 'w+b');
        $count = 0;

        foreach ($rows as $row) {
            fwrite($stream, Json::encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
            $count++;
        }

        rewind($stream);
        ExportRuns::disk()->writeStream(FinishExport::runPath($runId).'/rows/'.sprintf('%06d-%09d.jsonl', $chunk, $offset), $stream);
        fclose($stream);
        app(ExportRuns::class)->warn($runId, app(ExportWarnings::class)->pull());

        return $count;
    }

    /**
     * Returns the eager-loading paths a plan's columns and transformer read.
     *
     * @return list<string|array<string, mixed>>
     */
    public static function with(ExportPlan $exportPlan): array
    {
        $step = $exportPlan->step;

        return Export::with($step->source->columns($step->columnKeys()), $step->transformerInstance());
    }

    public static function idsPath(string $runId, int $chunk): string
    {
        return FinishExport::runPath($runId)."/ids/{$chunk}.json";
    }

    /**
     * Returns whether exporting another item could take the job past the memory limit or the timeout.
     */
    private function isNearingLimits(int $done, float $startTime, int $startMemory, int $memoryLimit): bool
    {
        if ($memoryLimit !== -1) {
            $memory = memory_get_usage();

            if ($memory + (($memory - $startMemory) / $done) * 15 > $memoryLimit) {
                return true;
            }
        }

        $runningTime = microtime(true) - $startTime;

        return $runningTime + ($runningTime / $done) * 2 > $this->timeout;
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
