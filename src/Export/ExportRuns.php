<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Enums\ExportRunStatus;
use CraftCms\Cms\Export\Enums\ExportRunTrigger;
use CraftCms\Cms\Export\Formats\ExportFormats;
use CraftCms\Cms\Export\Jobs\FinishExport;
use CraftCms\Cms\Export\Models\ExportRun;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Translation\Locale;
use CraftCms\Cms\User\Contracts\CraftUser;
use DateTimeInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

use function CraftCms\Cms\t;

/**
 * Keeps the record of export runs: how far each has got, and the file it wrote.
 *
 * @since 6.0.0
 */
#[Singleton]
class ExportRuns
{
    /**
     * How many runs are kept for each export plan.
     */
    public const int MAX_RUNS_PER_PLAN = 25;

    /**
     * How many days a run's file is kept before garbage collection deletes it.
     */
    public const int FILE_LIFETIME_DAYS = 7;

    /**
     * Records a new pending run of a plan, and lets go of the plan's oldest runs past the limit.
     *
     * @param  string|null  $filename  The run file's name, without its extension, or null for the plan's handle and
     *                                 today's date, such as `news-export-2026-03-04`, or else the plan source's name.
     */
    public function start(ExportPlan $plan, string $runId, ?int $userId, ?ExportRunTrigger $trigger, ?string $filename = null): ExportRun
    {
        $formatClass = app(ExportFormats::class)->get($plan->format);

        $run = ExportRun::create([
            'uid' => $runId,
            'planUid' => $plan->uid,
            'planHandle' => $plan->handle,
            'name' => (string) $plan->name,
            'status' => ExportRunStatus::Pending,
            'progress' => 0,
            'exported' => 0,
            'userId' => $userId,
            'trigger' => $trigger,
            'format' => $plan->format,
            'sensitive' => (bool) $plan->step?->exportsUnmaskedSensitiveData(),
            'filename' => ($filename ?? ($plan->handle !== null ? $plan->handle.'-export-'.now()->format('Y-m-d') : null) ?? $plan->step?->source->filename() ?? 'export').'.'.($formatClass !== null ? $formatClass::extension() : $plan->format),
        ]);

        if ($plan->handle !== null) {
            $this->prune($plan);
        }

        return $run;
    }

    public function find(string $runId): ?ExportRun
    {
        return ExportRun::query()->where('uid', $runId)->first();
    }

    /**
     * Forgets a run that never got going, such as one a listener canceled.
     */
    public function discard(string $runId): void
    {
        ExportRun::query()->where('uid', $runId)->delete();
    }

    /**
     * Records that a run has started, and how many items it exports.
     */
    public function started(string $runId, int $total): void
    {
        $this->find($runId)?->fill([
            'status' => ExportRunStatus::Running,
            'total' => $total,
            'exported' => 0,
            'progress' => 0,
            'dateStarted' => Date::now(),
        ])->save();
    }

    /**
     * Adds to how many of a run's items have been exported.
     */
    public function exported(string $runId, int $count): void
    {
        $run = $this->find($runId);

        if ($run === null) {
            return;
        }

        $run->exported += $count;
        $run->progress = $run->total ? (int) floor(min(1, $run->exported / $run->total) * 99) : 0;
        $run->save();
    }

    /**
     * Adds warnings to a run, each once.
     *
     * @param  list<string>  $warnings
     */
    public function warn(string $runId, array $warnings): void
    {
        $run = $warnings !== [] ? $this->find($runId) : null;

        if ($run === null) {
            return;
        }

        $run->warnings = array_values(array_unique([...$run->warnings ?? [], ...$warnings]));
        $run->save();
    }

    /**
     * Records that a run wrote its file.
     */
    public function succeeded(string $runId, string $path, int $size): ?ExportRun
    {
        $run = $this->find($runId);
        $run?->fill([
            'status' => ExportRunStatus::Successful,
            'progress' => 100,
            'path' => $path,
            'size' => $size,
            'dateFinished' => Date::now(),
        ])->save();

        return $run;
    }

    /**
     * Records that a run failed, unless it already finished.
     */
    public function failed(string $runId, string $error): ?ExportRun
    {
        $run = $this->find($runId);

        if ($run === null || $run->status->isFinished()) {
            return null;
        }

        $run->fill([
            'status' => ExportRunStatus::Failed,
            'error' => $error,
            'dateFinished' => Date::now(),
        ])->save();

        return $run;
    }

    /**
     * Returns a query for a plan's runs.
     *
     * @return Builder<ExportRun>
     */
    public function forPlan(ExportPlan $plan): Builder
    {
        // plans registered in code have no UID, so they're known by their handle
        return $plan->uid !== null
            ? ExportRun::query()->where('planUid', $plan->uid)
            : ExportRun::query()->whereNull('planUid')->where('planHandle', $plan->handle);
    }

    /**
     * Returns a plan's latest runs, newest first, as `toArray()` gives them to `$viewer`.
     *
     * @return list<array<string, mixed>>
     */
    public function latest(ExportPlan $plan, int $limit, ?CraftUser $viewer = null): array
    {
        return $this->forPlan($plan)
            ->with('user')
            ->latest('dateCreated')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (ExportRun $run): array => $this->toArray($run, $viewer))
            ->all();
    }

    /**
     * Deletes a plan's runs and their files.
     */
    public function deleteForPlan(ExportPlan $plan): void
    {
        $this->forPlan($plan)->get()->each($this->delete(...));
    }

    /**
     * Deletes a run and its files.
     */
    public function delete(ExportRun $run): void
    {
        self::disk()->deleteDirectory(FinishExport::runPath($run->uid));
        $run->delete();
    }

    /**
     * Returns whether a user can download a run's file: the user who started it can, and so can anyone who can run
     * export plans, for a plan's run. A file with sensitive data unmasked also needs the `exportSensitiveData`
     * permission.
     */
    public function canDownload(ExportRun $run, ?CraftUser $user): bool
    {
        if ($user === null) {
            return false;
        }

        // whoever downloads a file with sensitive data unmasked needs to be able to export it now, even its own user
        if ($run->sensitive && ! Gate::forUser($user)->allows('exportSensitiveData')) {
            return false;
        }

        if ($run->userId !== null && $run->userId === $user->getCraftUserId()) {
            return true;
        }

        return $run->planHandle !== null && Gate::forUser($user)->allows('triggerExportPlans');
    }

    /**
     * Returns a run as the control panel shows it.
     *
     * @return array<string, mixed>
     */
    public function toArray(ExportRun $run, ?CraftUser $viewer = null): array
    {
        $downloadable = $run->status === ExportRunStatus::Successful && $run->path !== null;

        return [
            'id' => $run->uid,
            'name' => $run->name,
            'status' => $run->status->value,
            'progress' => $run->progress,
            'total' => $run->total,
            'exported' => $run->exported,
            'format' => strtoupper($run->format),
            'filename' => $run->filename,
            'size' => $run->size,
            'sizeLabel' => $run->size !== null ? I18N::getFormatter()->asShortSize($run->size) : null,
            'error' => $run->error,
            'warnings' => $run->warnings ?? [],
            'user' => $run->user?->username,
            'dateCreated' => $run->dateCreated->toIso8601String(),
            'started' => self::dateLabel($run->dateCreated),
            'expires' => $downloadable && $run->dateFinished !== null
                ? self::dateLabel($run->dateFinished->copy()->addDays(self::FILE_LIFETIME_DAYS))
                : null,
            'downloadUrl' => $downloadable && $this->canDownload($run, $viewer) ? self::downloadUrl($run) : null,
            'downloadNote' => $downloadable && $run->sensitive && ! $this->canDownload($run, $viewer)
                ? t('Contains sensitive data, which only people who can export sensitive data can download.')
                : null,
        ];
    }

    public static function downloadUrl(ExportRun $run): string
    {
        return route('craft.cp.export.runs.download', ['runId' => $run->uid]);
    }

    /**
     * Returns the disk that runs store their files on.
     */
    public static function disk(): Filesystem
    {
        return Storage::disk(Cms::config()->getExportDisk());
    }

    private function prune(ExportPlan $plan): void
    {
        $keep = $this->forPlan($plan)
            ->latest('dateCreated')
            ->latest('id')
            ->limit(self::MAX_RUNS_PER_PLAN)
            ->pluck('id');

        $this->forPlan($plan)->whereNotIn('id', $keep)->get()->each($this->delete(...));
    }

    /**
     * Returns a date as a short label, such as “Today at 9:41 AM”, with the full date and time as its title.
     *
     * @return array{label: string, title: string}
     */
    private static function dateLabel(DateTimeInterface $date): array
    {
        $formatter = I18N::getFormatter();
        $date = Date::instance($date)->setTimezone($formatter->timeZone);
        $time = $formatter->asTime($date, Locale::LENGTH_SHORT);
        $day = $date->isToday() ? t('Today') : $formatter->asTimestamp($date, Locale::LENGTH_SHORT);

        return [
            'label' => $day.' '.t('at {time}', ['time' => $time]),
            'title' => $formatter->asDatetime($date, Locale::LENGTH_SHORT, true),
        ];
    }
}
