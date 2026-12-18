<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export;

use Closure;
use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Data\ExportStep;
use CraftCms\Cms\Export\Events\ExportPlanSaved;
use CraftCms\Cms\Export\Events\ExportPlanSaving;
use CraftCms\Cms\Export\Models\ExportPlan as ExportPlanModel;
use CraftCms\Cms\Support\Str;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Manages export plans: editable ones stored in the database, and ones registered in code.
 *
 * Registered plans are factories, which aren't called until the plans are first needed:
 *
 * ```php
 * public function boot(ExportPlans $exportPlans): void
 * {
 *     $exportPlans->register('news', fn () => new ExportPlan()
 *         ->name('News')
 *         ->source(new EntryExportSource(['section' => 'news']))
 *         ->format('csv'));
 * }
 * ```
 *
 * @since 6.0.0
 */
#[Singleton]
class ExportPlans
{
    /** @var array<string, Closure> */
    private array $registered = [];

    /** @var Collection<string, ExportPlan>|null */
    private ?Collection $plans = null;

    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * Registers a factory for an export plan that can't be edited in the control panel. The factory must return an
     * export plan whose handle is unset or matches the registered one.
     */
    public function register(string $handle, Closure $factory): void
    {
        if ($handle === '') {
            throw new InvalidArgumentException('Export plan handles cannot be empty.');
        }

        if (isset($this->registered[$handle])) {
            throw new InvalidArgumentException("Export plan [$handle] is already registered.");
        }

        $this->registered[$handle] = $factory;
        $this->plans = null;
    }

    /**
     * Returns the handles of the registered export plans, without creating them.
     *
     * @return list<string>
     */
    public function registeredHandles(): array
    {
        return array_keys($this->registered);
    }

    /**
     * Removes registered export plans.
     */
    public function remove(string ...$handles): void
    {
        foreach ($handles as $handle) {
            unset($this->registered[$handle]);
        }

        $this->plans = null;
    }

    /**
     * Returns every export plan, keyed by handle: the stored ones by name, then the registered ones in the order
     * they were registered. A registered plan that's invalid is left out and logged.
     *
     * @return Collection<string, ExportPlan>
     */
    public function getAllPlans(): Collection
    {
        if ($this->plans === null) {
            $plans = ExportPlanModel::query()
                ->orderBy('name')
                ->orderBy('handle')
                ->get()
                ->mapWithKeys(fn (ExportPlanModel $model): array => [$model->handle => self::fromModel($model)])
                ->all();

            foreach ($this->registered as $handle => $factory) {
                $plan = $this->resolveRegistered($handle, $factory);

                if ($plan !== null && ! isset($plans[$handle])) {
                    $plans[$handle] = $plan;
                }
            }

            $this->plans = collect($plans);
        }

        return $this->plans;
    }

    /**
     * @return Collection<string, ExportPlan>
     */
    public function getEditablePlans(): Collection
    {
        return $this->getAllPlans()->filter(fn (ExportPlan $plan): bool => $plan->isEditable());
    }

    /**
     * @return Collection<string, ExportPlan>
     */
    public function getRegisteredPlans(): Collection
    {
        return $this->getAllPlans()->reject(fn (ExportPlan $plan): bool => $plan->isEditable());
    }

    public function getPlanByHandle(?string $handle): ?ExportPlan
    {
        return $handle === null ? null : $this->getAllPlans()->get($handle);
    }

    public function getPlanByUid(string $uid, bool $editableOnly = false): ?ExportPlan
    {
        return ($editableOnly ? $this->getEditablePlans() : $this->getAllPlans())->firstWhere('uid', $uid);
    }

    /**
     * Looks up a plan by UID if the value is one, or else by handle.
     */
    public function getPlanByHandleOrUid(string $handleOrUid): ?ExportPlan
    {
        return Str::isUuid($handleOrUid) ? $this->getPlanByUid($handleOrUid) : $this->getPlanByHandle($handleOrUid);
    }

    /**
     * Validates and saves an editable plan, firing `ExportPlanSaving`, which can cancel it, and `ExportPlanSaved`.
     */
    public function savePlan(ExportPlan $plan): bool
    {
        $isNew = $plan->uid === null;

        event($event = new ExportPlanSaving($plan, $isNew));

        if (! $event->isValid || ! $plan->validate()) {
            return false;
        }

        $plan->uid ??= Str::uuid7()->toString();
        $model = ExportPlanModel::query()->where('uid', $plan->uid)->first() ?? new ExportPlanModel;
        $model->uid = $plan->uid;
        $model->name = (string) $plan->name;
        $model->handle = (string) $plan->handle;
        $model->description = $plan->description;
        $model->format = $plan->format;
        $model->formatSettings = $plan->formatSettings;
        $model->steps = $plan->serializeSteps();
        $model->save();

        $plan->editable = true;
        $this->plans = null;

        event(new ExportPlanSaved($plan, $isNew));

        return true;
    }

    /**
     * Saves a copy of an editable plan with a new handle.
     */
    public function duplicatePlan(ExportPlan $plan): bool
    {
        if (! $plan->isEditable()) {
            return false;
        }

        $steps = $plan->serializeSteps();

        foreach ($steps as &$step) {
            $step['uid'] = null;
        }

        return $this->savePlan(new ExportPlan([
            'name' => $plan->name,
            'handle' => $this->uniqueHandle((string) $plan->handle),
            'description' => $plan->description,
            'format' => $plan->format,
            'formatSettings' => $plan->formatSettings,
            'steps' => $steps,
            'editable' => true,
        ]));
    }

    /**
     * Soft-deletes an editable plan and deletes its runs and their files.
     */
    public function deletePlan(ExportPlan $plan): void
    {
        $model = $plan->uid !== null ? ExportPlanModel::query()->where('uid', $plan->uid)->first() : null;

        if ($model === null) {
            return;
        }

        $model->delete();
        app(ExportRuns::class)->deleteForPlan($plan);
        $this->plans = null;
    }

    private static function fromModel(ExportPlanModel $model): ExportPlan
    {
        return new ExportPlan([
            'uid' => $model->uid,
            'name' => $model->name,
            'handle' => $model->handle,
            'description' => $model->description,
            'format' => $model->format,
            'formatSettings' => $model->formatSettings ?? [],
            'steps' => $model->steps,
            'editable' => true,
        ]);
    }

    private function resolveRegistered(string $handle, Closure $factory): ?ExportPlan
    {
        $plan = $this->container->call($factory);

        if (! $plan instanceof ExportPlan) {
            Log::warning("Skipping registered export plan “{$handle}”: its factory must return an export plan.");

            return null;
        }

        $plan->handle ??= $handle;
        $plan->editable = false;

        if ($plan->handle !== $handle) {
            Log::warning("Skipping registered export plan “{$handle}”: its handle doesn’t match the registered one (“{$plan->handle}”).");

            return null;
        }

        // registered handles needn't be unique among stored ones, which take precedence
        if (! $plan->validate(['name', 'format', 'description']) || ! $plan->step instanceof ExportStep) {
            Log::warning("Skipping invalid registered export plan “{$handle}”: ".implode(' ', [...$plan->errors()->all(), ...($plan->step === null ? [(string) $plan->stepError] : [])]));

            return null;
        }

        return $plan;
    }

    private function uniqueHandle(string $handle): string
    {
        [$base, $i] = preg_match('/^(.*?)(\d+)$/', $handle, $match) ? [$match[1], (int) $match[2]] : [$handle, 1];

        do {
            $candidate = $base.++$i;
        } while ($this->getPlanByHandle($candidate) !== null);

        return $candidate;
    }
}
