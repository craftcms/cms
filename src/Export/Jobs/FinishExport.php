<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Jobs;

use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Events\ExportFinished;
use CraftCms\Cms\Export\ExportRuns;
use CraftCms\Cms\Export\Models\ExportRun;
use CraftCms\Cms\Export\Notifications\ExportFinishedNotification;
use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\Support\Facades\Export;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\User\Elements\User;
use Generator;
use Override;
use Throwable;

/**
 * Finishes an export run: streams the rows its chunks wrote, in order, through the plan's format into the file people
 * download, marks the run finished, and tells whoever started it that the file is ready.
 *
 * @since 6.0.0
 */
class FinishExport extends Job
{
    /**
     * The directory on the export disk that runs store their files in.
     */
    public const string SPOOL_ROOT = 'exports';

    /**
     * Writing the file doesn't change anything else, so a job that fails can run again.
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
        $run = $exportRuns->find($this->runId);

        if ($run === null) {
            return;
        }

        $disk = ExportRuns::disk();
        $step = $this->exportPlan->step;
        $transformer = $step->transformerInstance();
        $rows = $this->rows();
        $headers = Export::headers(
            $step->source->columns($step->columnKeys()),
            $step->labels(),
            // a transformer decides the rows' keys, so the headers follow its first row
            $transformer !== null ? $rows->current() : null,
            $step->resolvedMasks(),
        );
        $formatClass = Export::format($this->exportPlan->format);
        $stream = fopen('php://temp', 'w+b');
        $formatClass::write($rows, $headers, $stream, Export::formatSettings(
            $step->source,
            $this->exportPlan->format,
            $step->source->columns($step->columnKeys()),
            $this->exportPlan->formatSettings,
        ));
        $size = ftell($stream);
        rewind($stream);
        $path = self::runPath($this->runId).'/'.$run->filename;
        $disk->writeStream($path, $stream);
        fclose($stream);

        $disk->deleteDirectory(self::runPath($this->runId).'/ids');
        $disk->deleteDirectory(self::runPath($this->runId).'/rows');

        $run = $exportRuns->succeeded($this->runId, $path, (int) $size);

        if ($run !== null) {
            self::finished($this->exportPlan, $run);
        }
    }

    /**
     * Records that a run failed, tells whoever started it, and fires `ExportFinished`.
     */
    public static function markFailed(ExportPlan $exportPlan, string $runId, Throwable $e): void
    {
        $run = app(ExportRuns::class)->failed($runId, $e->getMessage());

        if ($run === null) {
            return;
        }

        ExportRuns::disk()->deleteDirectory(self::runPath($runId));
        self::finished($exportPlan, $run);
    }

    /**
     * Returns the directory on the export disk that a run stores its files in.
     */
    public static function runPath(string $runId): string
    {
        return self::SPOOL_ROOT."/{$runId}";
    }

    private static function finished(ExportPlan $exportPlan, ExportRun $run): void
    {
        $user = $run->userId !== null ? User::find()->id($run->userId)->status(null)->one() : null;

        try {
            $user?->notify(new ExportFinishedNotification($run));
        } catch (Throwable $e) {
            report($e);
        }

        event(new ExportFinished($exportPlan, $run->uid, $run));
    }

    /**
     * Reads the rows the chunks wrote, in order.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function rows(): Generator
    {
        $disk = ExportRuns::disk();
        $parts = $disk->files(self::runPath($this->runId).'/rows');
        sort($parts, SORT_STRING);

        foreach ($parts as $part) {
            $stream = $disk->readStream($part);

            try {
                while (($line = fgets($stream)) !== false) {
                    if (trim($line) !== '') {
                        yield Json::decode($line);
                    }
                }
            } finally {
                fclose($stream);
            }
        }
    }

    public function failed(Throwable $e): void
    {
        self::markFailed($this->exportPlan, $this->runId, $e);
    }

    #[Override]
    protected function defaultDescription(): string
    {
        return I18N::prep('Finishing “{name}” export', ['name' => $this->exportPlan->name]);
    }
}
