<?php

declare(strict_types=1);

namespace CraftCms\Cms\Import;

use CraftCms\Cms\Activity\ActivityEventRecorder;
use CraftCms\Cms\Activity\EventTypes\ImportPlanRan;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Import\ElementImporter;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Import\Data\ImportPlan as ImportPlanData;
use CraftCms\Cms\Import\Data\ItemPreview;
use CraftCms\Cms\Import\Data\SourceColumn;
use CraftCms\Cms\Import\DataTypes\DataTypeInterface;
use CraftCms\Cms\Import\DataTypes\DataTypes;
use CraftCms\Cms\Import\DataTypes\Json;
use CraftCms\Cms\Import\Enums\ImportItemOutcome;
use CraftCms\Cms\Import\Enums\ImportRunTrigger;
use CraftCms\Cms\Import\Enums\ItemPreviewResult;
use CraftCms\Cms\Import\Events\ImportDispatched;
use CraftCms\Cms\Import\Events\ImportDispatching;
use CraftCms\Cms\Import\Events\ItemImported;
use CraftCms\Cms\Import\Events\ItemImporting;
use CraftCms\Cms\Import\FieldHandlers\FieldImportHandlerInterface;
use CraftCms\Cms\Import\FieldHandlers\FieldImportHandlers;
use CraftCms\Cms\Import\Importers\BaseImporter;
use CraftCms\Cms\Import\Jobs\Import as ImportJob;
use CraftCms\Cms\Import\Jobs\ImportPipeline;
use CraftCms\Cms\Import\Transformers\BaseImportTransformer;
use CraftCms\Cms\Support\Facades\Activities;
use CraftCms\Cms\Support\Facades\ImportLog;
use CraftCms\Cms\Support\Query;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Singleton]
class Import
{
    /**
     * The number of seconds after which a running import plan's lock expires, in case its run never finishes.
     */
    private const int RUN_LOCK_TTL = 86400;

    /**
     * The number of bytes from the start of a file that data types check its contents against.
     */
    private const int SAMPLE_SIZE = 4096;

    public function __construct(
        private readonly DataTypes $dataTypes,
        private readonly ImporterTypes $importerTypes,
        private readonly FieldImportHandlers $fieldImportHandlers,
        private readonly ImportRuns $importRuns,
    ) {}

    /**
     * Returns the available data type classes.
     *
     * @return list<class-string<DataTypeInterface>>
     */
    public function getAllDataTypes(): array
    {
        return $this->dataTypes->types()->all();
    }

    /**
     * Returns the file extensions the available data types claim.
     *
     * @return list<string>
     */
    public function getDataTypeExtensions(): array
    {
        return $this->dataTypes->extensions();
    }

    /**
     * Returns the data types that claim a file's extension.
     *
     * @param  string  $filePath  The path or URL of the file.
     * @return list<class-string<DataTypeInterface>>
     */
    public function getDataTypesForExtension(string $filePath): array
    {
        return $this->dataTypes->forExtension(File::extension($filePath));
    }

    /**
     * Returns a local file's data type (its extension), if it's one of the available data types.
     *
     * @param  string  $filePath  The path to the file.
     */
    public function getDataTypeFromExtension(string $filePath): ?string
    {
        $extension = strtolower(File::extension($filePath));

        return $this->dataTypes->forExtension($extension) !== [] ? $extension : null;
    }

    /**
     * Returns the data types a local file could be read as: the only one that claims its extension, or else
     * those that its contents match.
     *
     * @param  string  $filePath  The path to the file.
     * @return list<class-string<DataTypeInterface>>
     */
    public function getDataTypeCandidates(string $filePath): array
    {
        $types = $this->getDataTypesForExtension($filePath);

        // a file is only sampled when its extension doesn't settle its data type
        if (count($types) < 2) {
            return $types;
        }

        return $this->dataTypes->candidates(File::extension($filePath), $this->getSample($filePath));
    }

    /**
     * Returns the first few kilobytes of a local file, which data types check its contents against.
     *
     * @param  string  $filePath  The path to the file.
     */
    public function getSample(string $filePath): string
    {
        $handle = @fopen($filePath, 'rb');

        if ($handle === false) {
            return '';
        }

        $sample = fread($handle, self::SAMPLE_SIZE);
        fclose($handle);

        return $sample === false ? '' : $sample;
    }

    /**
     * Returns why a local file can't be read as a single data type, or null if it can.
     *
     * The chosen data type only counts when more than one data type claims the file's extension, and then
     * it must be one the file's contents match.
     *
     * @param  string  $filePath  The path to the file.
     * @param  class-string<DataTypeInterface>|null  $dataType  The data type chosen for the file, if any.
     */
    public function getDataTypeError(string $filePath, ?string $dataType = null): ?string
    {
        return $this->resolveDataType($filePath, $dataType)[1];
    }

    /**
     * Works out which data type to read a local file as, sampling the file at most once.
     * Returns the data type, or an error saying why there isn't a single one.
     *
     * @param  class-string<DataTypeInterface>|null  $dataType  The data type chosen for the file, if any.
     * @return array{0: class-string<DataTypeInterface>|null, 1: string|null}
     */
    private function resolveDataType(string $filePath, ?string $dataType): array
    {
        $types = $this->getDataTypesForExtension($filePath);

        if ($types === []) {
            return [null, t('Unsupported data type: {type}', ['type' => File::extension($filePath)])];
        }

        if (count($types) === 1) {
            return [$types[0], null];
        }

        $candidates = $this->getDataTypeCandidates($filePath);

        if ($dataType !== null && in_array($dataType, $types, true)) {
            return in_array($dataType, $candidates, true)
                ? [$dataType, null]
                : [null, t('The file can’t be read as {dataType}.', ['dataType' => $dataType::displayName()])];
        }

        return match (count($candidates)) {
            0 => [null, t('The file’s contents don’t match any data type for .{extension} files.', [
                'extension' => strtolower(File::extension($filePath)),
            ])],
            1 => [$candidates[0], null],
            default => [null, t('The file could be read as {dataTypes}. Choose which data type to read it as.', [
                'dataTypes' => implode(', ', array_map(fn (string $type) => $type::displayName(), $candidates)),
            ])],
        };
    }

    /**
     * Returns the settings a data type reads a file with for an import step, after checking them against the data
     * type's rules.
     *
     * @param  class-string<DataTypeInterface>  $dataType
     * @return array<string, mixed>
     *
     * @throws Exception if the settings aren't valid for the data type.
     */
    private static function dataTypeSettings(string $dataType, ?BaseImporter $importer): array
    {
        $settings = $importer?->dataTypeSettingsFor($dataType) ?? [];
        $validator = Validator::make($settings, $dataType::getSettingsRules());

        if ($validator->fails()) {
            throw new Exception($validator->errors()->first());
        }

        return $settings;
    }

    /**
     * Returns the data type class to read a local file as.
     *
     * @param  class-string<DataTypeInterface>|null  $dataType  The data type chosen for the file, if any.
     * @return class-string<DataTypeInterface>
     *
     * @throws Exception if the file can't be read as a single data type.
     */
    private function dataTypeClass(string $filePath, ?string $dataType): string
    {
        [$dataTypeClass, $error] = $this->resolveDataType($filePath, $dataType);

        if ($dataTypeClass === null) {
            throw new Exception((string) $error);
        }

        return $dataTypeClass;
    }

    /**
     * Returns the available importer classes.
     *
     * @return list<class-string<BaseImporter>>
     */
    public function getAllImporterTypes(): array
    {
        return $this->importerTypes->types()->all();
    }

    /**
     * Returns the import handler registered for the given field’s class, or for its nearest parent class
     * that has one, or null if there isn’t any.
     *
     * @param  FieldInterface  $field  The field.
     */
    public function getFieldImportHandlerFor(FieldInterface $field): ?FieldImportHandlerInterface
    {
        return $this->fieldImportHandlers->findFor($field);
    }

    /**
     * Resolves each of the import plan's enabled steps into a queued Import job, fires
     * dispatching/dispatched events, and dispatches an ImportPipeline job chain.
     *
     * Returns false without dispatching anything if the import plan is already running.
     *
     * @param  ImportPlanData  $importPlan  The import plan to dispatch.
     * @param  string|null  $connection  The queue connection to run the import on, e.g. `sync` to run it in the current process.
     * @param  ImportRunTrigger|null  $trigger  How the run was started, if it was by a person.
     */
    public function dispatchImport(ImportPlanData $importPlan, ?string $connection = null, ?ImportRunTrigger $trigger = null, int $delay = 0): bool
    {
        $runId = (string) Str::uuid();

        if (! Cache::lock(self::runLockKey($importPlan), self::RUN_LOCK_TTL, $runId)->get()) {
            ImportLog::info("Import plan \"{$importPlan->name}\" wasn’t started because it’s already running.");

            return false;
        }

        // before the run is dispatched, as a synchronous queue runs it all within the dispatch
        $this->importRuns->start($importPlan, $runId, currentUser()?->getAuthIdentifier(), $trigger);

        try {
            // queued jobs carry the context with them, so everything the run records is part of it
            $dispatched = Context::scope(
                fn (): bool => $this->dispatchPipeline($importPlan, $runId, $connection, $delay),
                hidden: [ActivityEventRecorder::ContextOperation => ImportRunOperation::make($importPlan, $runId)],
            );
        } catch (Throwable $e) {
            $this->importRuns->discard($runId);
            self::releaseRunLock($importPlan, $runId);

            throw $e;
        }

        if (! $dispatched) {
            $this->importRuns->discard($runId);
            self::releaseRunLock($importPlan, $runId);
        }

        return $dispatched;
    }

    /**
     * Cancels a run that the queue hasn't picked up yet, returning whether it could.
     */
    public function cancelRun(ImportPlanData $importPlan, string $runId): bool
    {
        if (! $this->importRuns->discardPending($runId)) {
            return false;
        }

        self::releaseRunLock($importPlan, $runId);

        return true;
    }

    /**
     * Returns whether the import plan is currently running.
     *
     * @param  ImportPlanData  $importPlan  The import plan to check.
     */
    public function isRunning(ImportPlanData $importPlan): bool
    {
        $lock = Cache::lock(self::runLockKey($importPlan), self::RUN_LOCK_TTL);

        if (! $lock->get()) {
            return true;
        }

        $lock->release();

        return false;
    }

    /**
     * Releases the lock that marks the import plan as running, whichever run holds it.
     *
     * @param  ImportPlanData  $importPlan  The import plan to unlock.
     */
    public function unlock(ImportPlanData $importPlan): void
    {
        Cache::lock(self::runLockKey($importPlan))->forceRelease();
    }

    /**
     * Returns the import plan's latest run as the control panel shows it, or `null` if it hasn't been run.
     *
     * A run that let go of its lock without finishing was canceled or failed outright, so it's shown as failed.
     *
     * @param  bool  $withFailures  Whether to include each step run's failures.
     * @return array<string, mixed>|null
     */
    public function runState(ImportPlanData $importPlan, bool $withFailures = true): ?array
    {
        $run = $this->importRuns->latest($importPlan);

        if ($run === null) {
            return null;
        }

        return $this->importRuns->toArray($run, ! $run->status->isFinished() && ! $this->isRunning($importPlan), $withFailures);
    }

    /**
     * Each plan with a run going and where it's got, for the control panel to follow from any page.
     *
     * @return list<array{handle: string, name: string, run: array<string, mixed>}>
     */
    public function runningImports(): array
    {
        $importPlans = app(ImportPlans::class);
        $running = [];

        foreach ($this->importRuns->unfinished() as $run) {
            $importPlan = $importPlans->getImportPlanByHandleOrUid($run->planUid ?? $run->planHandle);

            if ($importPlan === null || isset($running[$importPlan->handle])) {
                continue;
            }

            $state = $this->runState($importPlan, withFailures: false);

            // a run whose worker has gone away is reported as failed, and has nothing left to follow
            if ($state === null || ! in_array($state['status'], ['pending', 'running'], true)) {
                continue;
            }

            $running[$importPlan->handle] = [
                'handle' => (string) $importPlan->handle,
                'name' => (string) $importPlan->name,
                'run' => $state,
            ];
        }

        return array_values($running);
    }

    /**
     * Releases the lock that marks the import plan as running, if the given run holds it.
     *
     * @param  ImportPlanData  $importPlan  The import plan that was run.
     * @param  string  $runId  The unique ID of the import run that took the lock.
     */
    public static function releaseRunLock(ImportPlanData $importPlan, string $runId): void
    {
        Cache::restoreLock(self::runLockKey($importPlan), $runId)->release();
    }

    /**
     * Returns the cache key of the lock that marks an import plan as running.
     */
    private static function runLockKey(ImportPlanData $importPlan): string
    {
        return 'import-plan:'.($importPlan->uid ?? $importPlan->handle).':running';
    }

    /**
     * Fires the dispatching event and dispatches the ImportPipeline job for the import plan's enabled steps.
     */
    private function dispatchPipeline(ImportPlanData $importPlan, string $runId, ?string $connection, int $delay = 0): bool
    {
        $steps = [];

        // for each enabled step in the $importPlan
        foreach ($importPlan->enabledSteps() as $key => $step) {
            // name for this batch of jobs
            $steps[$key]['name'] = self::stepLabel($importPlan, $step);
            $steps[$key]['uid'] = $step->uid;
            $steps[$key]['job'] = new ImportJob($importPlan, $step->uid, $runId, 0);
        }

        event($event = new ImportDispatching($steps, $importPlan));

        if (! $event->isValid) {
            return false;
        }

        Activities::record(new ImportPlanRan($event->importPlan));

        // whoever started the run, the changes it makes are the import's
        Context::addHidden(ActivityEventRecorder::ContextOrigin, 'Import');

        // batch pruning should be done by scheduling the queue:prune-batches command
        // see https://laravel.com/framework/docs/12.x/queues#pruning-batches

        // we need to go through a single job because we want to name our chain
        $pipeline = new ImportPipeline($event->steps, $event->importPlan, $runId);

        if ($connection !== null) {
            $pipeline->onConnection($connection);
        }

        if ($delay > 0) {
            $pipeline->delay($delay);
        }

        dispatch($pipeline);

        event(new ImportDispatched($event->steps, $event->importPlan));

        return true;
    }

    /**
     * Returns a human-readable label for one of an import plan's steps.
     *
     * @param  ImportPlanData  $importPlan  The import plan the step belongs to.
     * @param  BaseImporter  $step  The step to label.
     */
    public static function stepLabel(ImportPlanData $importPlan, BaseImporter $step): string
    {
        return sprintf('%s: %s', $importPlan->name, $step::displayName());
    }

    /**
     * Fires the importing event, applies map remapping, resolves/applies match criteria and clearable items,
     * then hands the item to the importer and fires the imported event. Returns what happened to the item.
     *
     * @param  BaseImporter  $importer  The importer config to import into.
     * @param  array<string, mixed>  $data  The raw item data being imported.
     * @param  array<string, mixed>  $matchCriteria  any criteria that should be used to match incoming data against existing elements
     * @param  string|null  $runId  The unique ID of the import run this item belongs to, if any.
     */
    public function importItem(BaseImporter $importer, array $data, array $matchCriteria = [], ?string $runId = null): ImportItemOutcome
    {
        $data = $this->prepareItem($importer, $data, $matchCriteria, $runId);

        if ($data === null) {
            return ImportItemOutcome::Skipped;
        }

        try {
            $importedItem = $importer->importItem($data);
        } catch (Throwable $e) {
            $importer->discardAfterItemImportedCallbacks();

            throw $e;
        }

        // an element importer whose match mode leaves the item out imports nothing, like a canceled item
        if ($importedItem === null && $importer instanceof ElementImporter) {
            $importer->discardAfterItemImportedCallbacks();

            return ImportItemOutcome::Skipped;
        }

        $importer->runAfterItemImportedCallbacks($importedItem);

        event(new ItemImported($importer, $data, $runId, $importedItem));

        return self::itemOutcome($importer, $importedItem);
    }

    /**
     * Works out what importing an item did, for importers that don't say.
     */
    private static function itemOutcome(BaseImporter $importer, ElementInterface|Model|null $importedItem): ImportItemOutcome
    {
        if ($importer instanceof ElementImporter && ($outcome = $importer->lastItemOutcome()) !== null) {
            return $outcome;
        }

        return match (true) {
            $importedItem instanceof Model => match (true) {
                $importedItem->wasRecentlyCreated => ImportItemOutcome::Created,
                $importedItem->wasChanged() => ImportItemOutcome::Updated,
                default => ImportItemOutcome::Unchanged,
            },
            $importedItem instanceof Element => $importedItem->firstSave ? ImportItemOutcome::Created : ImportItemOutcome::Updated,
            $importedItem instanceof ElementInterface => ImportItemOutcome::Updated,
            default => ImportItemOutcome::Skipped,
        };
    }

    /**
     * Returns what importing an item into an element would do, without saving anything. The item goes through
     * everything `importItem()` puts it through, apart from the save, so the `ItemImporting` event still fires; the
     * importer's `previewing` property tells listeners, transformers and field import handlers not to save anything
     * themselves.
     *
     * @param  array<string, mixed>  $data  The raw item data.
     * @param  array<string, mixed>  $matchCriteria  As for `importItem()`.
     */
    public function previewItem(ElementImporter $importer, array $data, array $matchCriteria = []): ItemPreview
    {
        return $importer->preview(function () use ($importer, $data, $matchCriteria): ItemPreview {
            $data = $this->prepareItem($importer, $data, $matchCriteria, null);

            if ($data === null) {
                return new ItemPreview(ItemPreviewResult::Skip, null);
            }

            try {
                return $importer->previewItem($data);
            } finally {
                // they'd save what goes with the element, such as a user's addresses
                $importer->discardAfterItemImportedCallbacks();
            }
        });
    }

    /**
     * Readies an item for the importer: fires the importing event, applies the map, and resolves the match criteria,
     * defaults, and clearable items. Returns `null` when the importer's row filter or an event listener skips the item.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $matchCriteria
     * @return array<string, mixed>|null
     */
    private function prepareItem(BaseImporter $importer, array $data, array $matchCriteria, ?string $runId): ?array
    {
        if (! $importer->matchesRowFilter($data)) {
            return null;
        }

        event($event = new ItemImporting($importer, $data, $runId));

        if (! $event->isValid) {
            return null;
        }

        $data = $event->data;
        // if we have a map here, hook it up; if we have both the map and the transformer,
        // then the map is used first and then transformer can do further manipulation;
        // if there's no map, the transformer acts as one on its own;
        if ($importer->map) {
            $data = ImportHelper::remapData($importer->map, $data, $importer->templates ?? []);

            // the map passes through incoming keys it doesn't mention, but a container the map leaves unmapped
            // would still be imported from them, and saves the element whenever it has data
            foreach (ImportHelper::getImportableContainerProperties($importer) as $prop) {
                if (! self::mapsAnything($importer->map[$prop['name']] ?? null)) {
                    unset($data[$prop['name']]);
                }
            }
        }

        // match criteria come from three places, applied in this order, so for the same key
        // a later one overrides an earlier one (in-data < importer config < transformer):
        // 1. matchCriteria coming from the data
        //      those values can differ from data item to data item, and they're a "simple" array of key => value pairs where
        //      the key is the property, field handle or column name in the system
        //      a string value is replaced by the item's own value for that key (from the item or its `fields`), if it has one;
        //      otherwise (or if it isn't a string) the value is used to match on as it is
        // 2. matchCriteria coming from the importer config (either from the UI or a registered import plan);
        //      those values are the same for all the items in the import (it doesn't change for the entire import step),
        //      which is why we grab it once, in the Import job
        // 3. matchCriteria coming from the BaseImportTransformer::additionalMatchCriteria() method - if the import uses a transformer that has it
        //      those values can be computed dynamically based on the incoming data and can impact the array returned by that method;
        //      the array should be an array of key-value pairs where
        //      the key is the property, field handle or column name in the system
        //      the value is the actual value to match on (not the handle)

        // additional match criteria
        $additionalMatchCriteria = $importer->transformer instanceof BaseImportTransformer ?
            $importer->transformer->additionalMatchCriteria($importer, $data) : [];
        $this->resolveMatchCriteria($data, $matchCriteria, $additionalMatchCriteria);

        // a default stands in for an empty value, so it's applied before empty values are cleared or dropped
        $this->applyDefaultValues($data, $importer->defaultValues ?? []);
        $this->applyClearableItems($data, $importer->clearableItems ?? []);

        return $data;
    }

    /**
     * Returns whether a map rule, or any rule nested in it, maps something.
     */
    private static function mapsAnything(mixed $rule): bool
    {
        return is_array($rule) ? array_any($rule, self::mapsAnything(...)) : $rule !== null;
    }

    /**
     * Resolves the match criteria so that the returned array contains keys that represent the fields/attributes/properties to update
     * and values containing the incoming data values (not keys).
     *
     * @param  array<mixed>  $data
     * @param  array<mixed>  $criteria
     * @param  array<mixed>  $additionalMatchCriteria
     */
    private function resolveMatchCriteria(array &$data, array $criteria, array $additionalMatchCriteria): void
    {
        $importerConfigLevelCriteria = [];
        foreach ($criteria as $key => $value) {
            // an empty value would add no condition and match any element, so it's left out like a missing one
            if ($value !== null && ! is_array($value) && isset($data[$key]) && filled($data[$key])) {
                $importerConfigLevelCriteria[$key] = $data[$key];
            }
        }

        $dataSourcedMatchCriteria = $data['matchCriteria'] ?? [];

        if (! empty($dataSourcedMatchCriteria)) {
            $fields = is_array($data['fields'] ?? null) ? $data['fields'] : [];
            array_walk(
                $dataSourcedMatchCriteria,
                function (&$value, $key) use ($data, $fields): void {
                    if (is_string($value)) {
                        $value = $data[$key] ?? $fields[$key] ?? $value;
                    }
                }
            );
            $dataSourcedMatchCriteria = array_filter($dataSourcedMatchCriteria, filled(...));
        }

        if (! empty($importerConfigLevelCriteria) || ! empty($dataSourcedMatchCriteria)) {
            // values from the incoming data are matched on literally, not as query param syntax (e.g. `*`, `not 5`)
            $matchCriteria = array_map(
                fn ($value) => is_string($value) ? Query::escapeParam($value) : $value,
                array_merge($dataSourcedMatchCriteria, $importerConfigLevelCriteria),
            );
            $data = ['matchCriteria' => $matchCriteria] + $data;
        }

        // criteria for a container's nested rows are passed down to them below, rather than matched on at this level
        $levelAdditionalMatchCriteria = array_filter(
            $additionalMatchCriteria,
            fn ($value, $key): bool => ! is_array($value) || ! self::isContainerData($data[$key] ?? null),
            ARRAY_FILTER_USE_BOTH,
        );

        // if this level has any additional match criteria, use it
        if (! empty($levelAdditionalMatchCriteria)) {
            $matchCriteria = array_replace($data['matchCriteria'] ?? [], $levelAdditionalMatchCriteria);
            $data = ['matchCriteria' => $matchCriteria] + $data;
        }

        // walk every array-valued key present in either the data or the configured criteria, not
        // just ones the importer's own criteria config happens to mention, so that inline
        // matchCriteria on blocks the config doesn't cover (e.g. a container field the importer
        // never configured matching for) still gets resolved.
        $keys = array_unique(array_merge(array_keys($criteria), array_keys($data)));

        foreach ($keys as $key) {
            if ($key === 'matchCriteria' || ! isset($data[$key]) || ! is_array($data[$key])) {
                continue;
            }

            $value = $criteria[$key] ?? [];
            $nestedAdditionalMatchCriteria = is_array($additionalMatchCriteria[$key] ?? null) ? $additionalMatchCriteria[$key] : [];

            if (! is_array($value)) {
                continue;
            }

            if (array_is_list($data[$key])) {
                foreach ($data[$key] as &$item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    // typed rows (matrix blocks) carry their criteria under their own block type;
                    // rows without a type (addresses) use the container's criteria directly
                    $type = is_string($item['type'] ?? null) ? $item['type'] : null;

                    $this->resolveMatchCriteria(
                        $item,
                        $type !== null ? ($value[$type] ?? []) : $value,
                        $type !== null ? ($nestedAdditionalMatchCriteria[$type] ?? []) : $nestedAdditionalMatchCriteria,
                    );
                }
                unset($item);
            } else {
                $this->resolveMatchCriteria($data[$key], $value, $nestedAdditionalMatchCriteria);
            }
        }
    }

    /**
     * Determines whether a data value holds nested rows (e.g. matrix blocks or addresses),
     * rather than a plain value such as a list of related element IDs.
     */
    private static function isContainerData(mixed $value): bool
    {
        if (! is_array($value) || $value === []) {
            return false;
        }

        if (! array_is_list($value)) {
            return true;
        }

        return array_any($value, fn ($item): bool => is_array($item));
    }

    /**
     * Fills in each handle in $defaultValues whose incoming value is missing or empty, walking into container
     * fields the way applyClearableItems() does. An empty default leaves the value as it came.
     *
     * @param  array<mixed>  $data
     * @param  array<mixed>  $defaultValues
     */
    private function applyDefaultValues(array &$data, array $defaultValues): void
    {
        foreach ($defaultValues as $key => $default) {
            if (is_array($default) && ! array_is_list($default)) {
                if (! isset($data[$key]) || ! is_array($data[$key])) {
                    continue;
                }

                if (! empty($data[$key]) && array_is_list($data[$key])) {
                    foreach ($data[$key] as &$item) {
                        if (! is_array($item)) {
                            continue;
                        }

                        if (isset($item['type'])) {
                            if (is_array($default[$item['type']] ?? null)) {
                                $this->applyDefaultValues($item, $default[$item['type']]);
                            }

                            continue;
                        }

                        $this->applyDefaultValues($item, $default);
                    }
                    unset($item);
                } else {
                    $this->applyDefaultValues($data[$key], $default);
                }

                continue;
            }

            if (blank($default)) {
                continue;
            }

            if (! array_key_exists($key, $data) || blank($data[$key])) {
                $data[$key] = $default;
            }
        }
    }

    /**
     * Clears out any handles marked as clearable in $clearableItems whose incoming value is missing or empty,
     * forcing them to null so they're explicitly applied (rather than silently left untouched) further downstream.
     *
     * @param  array<mixed>  $data
     * @param  array<mixed>  $clearableItems
     */
    private function applyClearableItems(array &$data, array $clearableItems): void
    {
        foreach ($clearableItems as $key => $value) {
            if (! is_array($value)) {
                if ($value && (! array_key_exists($key, $data) || blank($data[$key]))) {
                    $data[$key] = null;
                }

                continue;
            }
            if (! isset($data[$key])) {
                continue;
            }
            if (! is_array($data[$key])) {
                continue;
            }

            if (! empty($data[$key]) && array_is_list($data[$key]) && ! array_is_list($value)) {
                foreach ($data[$key] as &$item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    // as in resolveMatchCriteria(): typed rows look their map up by block type,
                    // rows without a type (addresses) use the container's own map
                    if (isset($item['type'])) {
                        if (isset($value[$item['type']])) {
                            $this->applyClearableItems($item, $value[$item['type']]);
                        }

                        continue;
                    }

                    $this->applyClearableItems($item, $value);
                }
                unset($item);
            } else {
                $this->applyClearableItems($data[$key], $value);
            }
        }

        // anything left over that's empty/null and isn't explicitly marked clearable should never
        // reach the importer at all, so the existing value it maps to is left completely untouched
        foreach ($data as $key => $value) {
            if (array_key_exists($key, $clearableItems) && $clearableItems[$key] !== null) {
                continue;
            }

            if (blank($value)) {
                unset($data[$key]);
            }
        }
    }

    /**
     * Returns a file's raw contents, throwing if the read fails or the file is empty.
     *
     * @param  string  $filePath  The path to the file to read.
     */
    public function getRawData(string $filePath): string
    {
        error_clear_last();
        $rawData = @file_get_contents($filePath);
        $error = error_get_last();
        if ($error) {
            throw new Exception($error['message']);
        }

        if (! $rawData) {
            throw new Exception(t('Unable to parse data.'));
        }

        return $rawData;
    }

    /**
     * Reads raw file data and formats it via the appropriate data type.
     * Return the formatted data, throws on failure.
     *
     * @param  string  $filePath  The path to the file to read and format.
     * @param  BaseImporter|null  $importer  The import step reading the file, whose settings say how to read it.
     * @return array<mixed>
     */
    public function getFormattedData(string $filePath, ?BaseImporter $importer = null): array
    {
        $rawData = $this->getRawData($filePath);

        // process raw data based on the file type it came from
        $dataTypeClass = $this->dataTypeClass($filePath, $importer?->dataType);
        $settings = self::dataTypeSettings($dataTypeClass, $importer);

        try {
            $data = $dataTypeClass::format($rawData, $settings, strtolower(File::extension($filePath)));
        } catch (Throwable $e) {
            throw new Exception($e->getMessage(), previous: $e);
        }

        if ($data['success'] === false) {
            throw new Exception($data['error'] ?? t('Unable to parse data.'));
        }

        return $data['data'];
    }

    /**
     * Reads raw file data and returns the source column headings (prefixed with a "Please select" placeholder and
     * a "Use template" option, and without the reserved keys), logging and returning null on error.
     *
     * @param  string  $filePath  The path to the file to read.
     * @param  BaseImporter|null  $importer  The import step reading the file, whose settings say how to read it.
     * @return list<SourceColumn>|null
     */
    public function getDataHeadings(string $filePath, ?BaseImporter $importer = null): ?array
    {
        $rawData = $this->getRawData($filePath);
        $dataTypeClass = $this->dataTypeClass($filePath, $importer?->dataType);
        $settings = self::dataTypeSettings($dataTypeClass, $importer);

        try {
            $headings = $dataTypeClass::getHeadings($rawData, $settings, strtolower(File::extension($filePath)));
        } catch (Throwable $e) {
            ImportLog::error($e->getMessage());

            return null;
        }

        // data types report data they can't parse as a `success`/`error` pair rather than headings
        if (($headings['success'] ?? null) === false) {
            ImportLog::error($headings['error'] ?? 'Unable to parse data.');

            return null;
        }

        $headings = array_filter($headings, fn (array $heading): bool => ! ImportHelper::isReservedDataPath((string) $heading['value']));

        return [
            new SourceColumn(t('Please select'), ''),
            new SourceColumn(t('Use template'), ImportHelper::TEMPLATE_RULE),
            ...array_map(fn (array $heading): SourceColumn => new SourceColumn(
                (string) $heading['label'],
                (string) $heading['value'],
                $heading['data']['hint'] ?? null,
            ), array_values($headings)),
        ];
    }

    /**
     * Returns the header of a file Export wrote in the Craft format, which suggests how to map and match its items, or
     * null if the file is read as anything else.
     *
     * @param  string  $filePath  The path to the file to read.
     * @param  BaseImporter|null  $importer  The import step reading the file.
     * @return array<string, mixed>|null
     */
    public function getCraftHeader(string $filePath, ?BaseImporter $importer = null): ?array
    {
        if (! is_a($this->dataTypeClass($filePath, $importer?->dataType), Json::class, true)) {
            return null;
        }

        return Json::craftHeader($this->getRawData($filePath));
    }

    /**
     * Runs the importer’s transformer over the raw item data and returns the transformed array.
     *
     * @param  BaseImporter  $importer  The importer config providing the transformer.
     * @param  array<string, mixed>  $data  The raw item data to transform.
     * @param  mixed  $element  The element associated with the item, if any.
     * @return array<string, mixed>
     */
    final public function processData(BaseImporter $importer, array $data, mixed $element): array
    {
        if (! $importer->transformer instanceof BaseImportTransformer) {
            return $data;
        }

        return $importer->transformer->transform($data, $importer, $element);
    }
}
