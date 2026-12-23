<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Export;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementIndexes;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Element\Validation\Rules\ElementTypeRule;
use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Data\ExportStep;
use CraftCms\Cms\Export\Enums\ExportColumnMode;
use CraftCms\Cms\Export\Enums\ExportMask;
use CraftCms\Cms\Export\Enums\ExportRunTrigger;
use CraftCms\Cms\Export\Export;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\ExportPlans;
use CraftCms\Cms\Export\ExportRuns;
use CraftCms\Cms\Export\ExportSourceTypes;
use CraftCms\Cms\Export\Formats\ExportFormats;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Http\ViewModels\ExportPlanEditViewModel;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\UiResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\t;

/**
 * The Export area of the control panel: export plans, their runs, and run downloads.
 *
 * @since 6.0.0
 */
class ExportPlansController
{
    use RespondsWithFlash;

    /**
     * The session key holding the plan an element index's “Save as export plan” prefills the new plan's form with.
     */
    private const string INDEX_PLAN_SESSION_KEY = 'exportPlanFromIndex';

    public function __construct(
        private readonly Request $request,
        private readonly ExportPlans $exportPlans,
        private readonly ExportRuns $exportRuns,
        private readonly Export $export,
        private readonly UiResolver $uiResolver,
    ) {}

    public function index(): InertiaResponse
    {
        $user = $this->request->craftUser();

        return Inertia::render('export/Index', [
            'title' => t('Export Plans'),
            'crumbs' => [['label' => t('Export')]],
            'canSave' => (bool) $user?->can('saveExportPlans'),
            'canDelete' => (bool) $user?->can('deleteExportPlans'),
            'canTrigger' => (bool) $user?->can('triggerExportPlans'),
            'activityUrl' => route('craft.cp.export.activity'),
            'plans' => $this->exportPlans->getAllPlans()
                ->map(fn (ExportPlan $plan): array => [
                    'uid' => $plan->uid,
                    'name' => (string) $plan->name,
                    'handle' => (string) $plan->handle,
                    'description' => $plan->description,
                    'editable' => $plan->isEditable(),
                    'source' => $plan->step?->source::displayName(),
                    'format' => strtoupper($plan->format),
                    'url' => route('craft.cp.export.edit', ['handle' => $plan->handle]),
                    'latestRun' => $this->exportRuns->latest($plan, 1, $user)[0] ?? null,
                    'activityUrl' => route('craft.cp.export.activity', ['plan' => $plan->handle]),
                ])
                ->values()
                ->all(),
        ]);
    }

    public function create(): CpScreenResponse
    {
        // an element index's “Save as export plan” prefills the new plan
        $prefill = $this->request->session()->get(self::INDEX_PLAN_SESSION_KEY);

        return $this->editScreen(new ExportPlan([...(is_array($prefill) ? $prefill : []), 'editable' => true]));
    }

    public function edit(string $handle): CpScreenResponse
    {
        $plan = $this->exportPlans->getPlanByHandle($handle);
        abort_if($plan === null, 404, 'Export plan not found');

        return $this->editScreen($plan);
    }

    public function store(): Response
    {
        $uid = $this->request->input('uid');
        $existing = $uid ? $this->exportPlans->getPlanByUid((string) $uid, editableOnly: true) : null;
        abort_if($uid && $existing === null, 400, "Invalid export plan UID: $uid");

        $plan = $this->planFromValues($this->request->all(), $existing);
        $run = $this->request->boolean('run');
        abort_if($run && ! $this->request->craftUser()?->can('triggerExportPlans'), 403);

        if (! $this->exportPlans->savePlan($plan)) {
            throw ValidationException::withMessages(array_filter($plan->errors()->getMessages()));
        }

        $started = $run && $this->startRun($plan);

        return $this->asModelSuccess(
            $plan,
            match (true) {
                ! $run => t('Export plan saved.'),
                $started => t('Export plan saved. Export started. You’ll get a notification when it’s ready to download.'),
                default => t('Export plan saved, but the export couldn’t be started.'),
            },
            'exportPlan',
            redirect: $this->getPostedRedirectUrl($plan) ?? route('craft.cp.export.index'),
        );
    }

    /**
     * Rebuilds the edit screen's form for its current values, such as when the source changes.
     */
    public function renderUi(): JsonResponse
    {
        $data = $this->request->validate([
            'values' => ['required', 'array'],
            'scope' => ['present', 'array'],
        ]);
        $uid = $data['values']['uid'] ?? null;
        $existing = $uid ? $this->exportPlans->getPlanByUid((string) $uid, editableOnly: true) : null;

        // the form only has the checkbox once a source is chosen, and a plan starts with all columns
        $data['values']['allColumns'] ??= true;

        return new JsonResponse([
            'ui' => new ExportPlanEditViewModel($this->planFromValues($data['values'], $existing), $this->uiResolver, canExportSensitiveData: $this->canExportSensitiveData())->ui(),
        ]);
    }

    public function duplicate(): Response
    {
        $plan = $this->editablePlanFromRequest();

        if (! $this->exportPlans->duplicatePlan($plan)) {
            return $this->asFailure(t('Couldn’t duplicate export plan.'));
        }

        return $this->asSuccess(t('“{name}” duplicated.', ['name' => $plan->name]));
    }

    public function destroy(): Response
    {
        $plan = $this->editablePlanFromRequest();
        $this->exportPlans->deletePlan($plan);

        return $this->asSuccess(t('“{name}” deleted.', ['name' => $plan->name]));
    }

    /**
     * Queues a run of a plan, whose file the user is told about when it's ready.
     */
    public function run(): Response
    {
        $uid = $this->request->input('uid');
        $handle = $this->request->input('handle');
        $plan = match (true) {
            is_string($uid) && $uid !== '' => $this->exportPlans->getPlanByUid($uid),
            is_string($handle) && $handle !== '' => $this->exportPlans->getPlanByHandle($handle),
            default => null,
        };
        abort_if($plan === null, 404, 'Export plan not found.');

        if ($plan->step === null) {
            return $this->asFailure(t('“{name}” can’t be run: {error}', ['name' => $plan->name, 'error' => (string) $plan->stepError]));
        }

        if (! $this->startRun($plan)) {
            return $this->asFailure(t('The export couldn’t be started.'));
        }

        return $this->asSuccess(t('Export started. You’ll get a notification when it’s ready to download.'));
    }

    /**
     * Queues a run of a plan for the current user, and returns whether it started.
     */
    private function startRun(ExportPlan $plan): bool
    {
        if ($plan->step === null) {
            return false;
        }

        try {
            $run = $this->export->dispatchExport($plan, ExportRunTrigger::ControlPanel, $this->request->craftUser()?->id);
        } catch (Throwable $e) {
            report($e);
            $run = null;
        }

        return $run !== null;
    }

    /**
     * Sends a run's file, to the user who started the run, or to anyone who can run export plans for a plan's run.
     *
     * Inertia can't download files, so its requests, such as from the notifications panel, are sent back to the URL
     * for the browser to load.
     */
    public function download(string $runId): Response
    {
        $run = $this->exportRuns->find($runId);
        abort_if($run === null, 404, 'Export not found.');
        abort_unless($this->exportRuns->canDownload($run, $this->request->craftUser()), 403);

        $disk = ExportRuns::disk();
        abort_if($run->path === null || ! $disk->exists($run->path), 404, t('This export’s file has been deleted.'));

        if ($this->request->inertia()) {
            return Inertia::location(ExportRuns::downloadUrl($run));
        }

        return response()->streamDownload(function () use ($disk, $run): void {
            $stream = $disk->readStream((string) $run->path);
            fpassthru($stream);
            fclose($stream);
        }, $run->filename, ['Content-Type' => $this->export->format($run->format)::mimeType()]);
    }

    /**
     * Saves a plan with an element index's source, filters, sort and visible columns, then opens it.
     */
    public function fromIndex(ElementIndexRequest $request, ExportSourceTypes $sourceTypes, ElementSources $elementSources, ElementIndexes $elementIndexes): Response
    {
        $data = $request->validate([
            'elementType' => ['required', 'string', new ElementTypeRule],
            'source' => ['required', 'string'],
            'columns' => ['sometimes', 'array'],
            'columns.*' => ['string'],
            'format' => ['sometimes', 'string'],
        ]);

        /** @var class-string<ElementInterface> $elementType */
        $elementType = $data['elementType'];
        $sourceClass = $sourceTypes->forElementType($elementType);
        abort_if($sourceClass === null, 400, 'No export source is registered for this element type.');

        [$sourceKey, $indexSource] = $elementIndexes->resolveSource($elementType, $data['source'], $request->context());
        abort_if($sourceKey === null, 400, 'Element index source not found.');

        $siteId = $request->input('criteria.siteId');
        $site = is_numeric($siteId) ? Sites::getSiteById((int) $siteId) : null;
        $condition = $request->filterConditionConfig() ?? $request->condition()?->getConfig();
        $sort = collect($request->array('sort'))->first(fn (mixed $item): bool => is_array($item) && is_string($item['field'] ?? null));

        // a section's source names the section, which the form can then change
        $section = str_starts_with($sourceKey, 'section:') ? substr($sourceKey, 8) : null;

        $source = new $sourceClass([
            'site' => $site?->handle,
            ...($section !== null && property_exists($sourceClass, 'section')
                ? ['section' => $section]
                : ['indexSource' => $sourceKey]),
            'condition' => $condition,
            'orderBy' => $sort !== null && preg_match('/^[\w.]+$/', $sort['field'])
                ? $sort['field'].' '.(($sort['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc')
                : null,
        ]);
        $columns = array_map(fn ($column): array => ['key' => $column->key], $source->columns($data['columns'] ?? null));
        $name = t('{source} export', ['source' => (string) ($indexSource['label'] ?? $elementType::pluralDisplayName())]);

        $plan = new ExportPlan(['editable' => true])
            ->name($name)
            ->handle($this->uniqueHandle(Str::camel(Str::ascii($name)) ?: 'export'))
            ->format(is_string($data['format'] ?? null) && app(ExportFormats::class)->get($data['format']) !== null ? $data['format'] : 'csv')
            ->source(new ExportStep($source, ExportColumnMode::Chosen, $columns));

        // opens the new plan's form with the index's settings, for the user to review and save
        return to_route('craft.cp.export.create')->with(self::INDEX_PLAN_SESSION_KEY, [
            'name' => $plan->name,
            'handle' => $plan->handle,
            'format' => $plan->format,
            'steps' => $plan->serializeSteps(),
        ]);
    }

    private function editScreen(ExportPlan $plan): CpScreenResponse
    {
        $canSave = $plan->isEditable() && (bool) $this->request->craftUser()?->can('saveExportPlans');
        $title = match (true) {
            $plan->uid === null && $plan->isEditable() => t('Create a new export plan'),
            default => (string) $plan->name,
        };

        return new CpScreenResponse()
            ->title($title)
            ->addCrumb(t('Export'), route('craft.cp.export.index'))
            ->inertiaPage('export/Edit', new ExportPlanEditViewModel(
                $plan,
                $this->uiResolver,
                readOnly: ! $canSave,
                canExportSensitiveData: $this->canExportSensitiveData(),
                canRun: (bool) $this->request->craftUser()?->can('triggerExportPlans'),
            ))
            ->when($canSave, function (CpScreenResponse $response): void {
                $response
                    ->redirectUrl('export')
                    ->saveShortcutRedirectUrl('export/{handle}')
                    ->addAltAction(t('Save and continue editing'), [
                        'redirect' => 'export/{handle}',
                        'shortcut' => true,
                        'retainScroll' => true,
                    ]);

                // saves, then starts a run, which the Export index lists
                if ($this->request->craftUser()?->can('triggerExportPlans')) {
                    $response->addAltAction(t('Save and run'), [
                        'params' => ['run' => true],
                    ]);
                }
            });
    }

    /**
     * Builds a plan from the edit screen's values.
     *
     * @param  array<string, mixed>  $values
     */
    private function planFromValues(array $values, ?ExportPlan $existing): ExportPlan
    {
        $type = is_string($values['type'] ?? null) && $values['type'] !== '' ? $values['type'] : null;
        $settings = is_array($values['settings'] ?? null) ? $values['settings'] : [];
        $all = filter_var($values['allColumns'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $columnMode = $all ? ExportColumnMode::All : ExportColumnMode::Chosen;

        $plan = new ExportPlan([
            'uid' => $existing?->uid,
            'editable' => true,
            'name' => $values['name'] ?? null,
            'handle' => $values['handle'] ?? null,
            'description' => ($values['description'] ?? '') !== '' ? $values['description'] : null,
        ]);
        $plan->format(
            is_string($values['format'] ?? null) && $values['format'] !== '' ? $values['format'] : 'csv',
            is_array($values['formatSettings'] ?? null) ? $values['formatSettings'] : [],
        );

        if ($type === null) {
            return $plan;
        }

        $plan->steps([[
            'uid' => $existing?->step?->uid,
            'type' => $type,
            'transformer' => $values['transformer'] ?? null,
            'batchSize' => $values['batchSize'] ?? null,
            'settings' => [
                ...$settings,
                'columnMode' => $columnMode->value,
                'columns' => ExportPlanEditViewModel::chosenColumns(is_array($values['columns'] ?? null) ? $values['columns'] : [], $all),
            ],
        ]]);

        // settings that name something deleted, or meant for another source, still show the source's fields
        if ($plan->step === null && is_subclass_of($type, ExportSource::class)) {
            $error = $plan->stepError;
            $plan->source(new ExportStep(new $type, $columnMode));
            $plan->stepError = $error;
        }

        if ($plan->step !== null) {
            $plan->step->columns = $this->normalizeColumns($plan->step->source->columns(), $plan->step->columns);
        }

        return $plan;
    }

    /**
     * Stores only the masks that differ from a column's default, so a column marked as sensitive data later is removed
     * rather than kept as it was. Only people with the `exportSensitiveData` permission can leave a sensitive column
     * unmasked; for anyone else, it gets its default mask. The fields of nested elements are stored the same way, for
     * the field layouts their column has.
     *
     * @param  list<ExportColumn>  $available  The columns the plan's columns can be.
     * @param  list<array<string, mixed>>  $columns
     * @return list<array<string, mixed>>
     */
    private function normalizeColumns(array $available, array $columns): array
    {
        $canExportSensitiveData = $this->canExportSensitiveData();
        $normalized = [];

        foreach ($columns as $chosen) {
            $column = array_find($available, fn (ExportColumn $column): bool => $column->matches((string) ($chosen['key'] ?? '')));

            if ($column !== null && $column->layouts !== []) {
                // set per layout, as each layout's field can differ
                $layouts = $this->normalizeLayouts($column, is_array($chosen['layouts'] ?? null) ? $chosen['layouts'] : []);
                unset($chosen['layouts'], $chosen['mask'], $chosen['settings']);

                if ($layouts !== []) {
                    $chosen['layouts'] = $layouts;
                }
            } elseif ($column !== null && isset($chosen['mask'])) {
                $mask = $this->normalizeMask($column, $chosen['mask'], $canExportSensitiveData);

                if ($mask === null) {
                    unset($chosen['mask']);
                } else {
                    $chosen['mask'] = $mask;
                }
            }

            if (isset($chosen['nested'])) {
                $nested = $column !== null && is_array($chosen['nested']) ? $this->normalizeNested($column, $chosen['nested']) : [];
                unset($chosen['nested']);

                if ($nested !== []) {
                    $chosen['nested'] = $nested;
                }
            }

            $normalized[] = $chosen;
        }

        return $normalized;
    }

    /**
     * Returns a mask chosen for a column, or null if it's the column's default.
     */
    private function normalizeMask(ExportColumn $column, mixed $mask, bool $canExportSensitiveData): ?string
    {
        $mask = ExportMask::resolve([$column], is_string($mask) ? [$column->key => $mask] : [], $canExportSensitiveData)[$column->key];
        $mask = $mask instanceof ExportMask ? $mask->value : $mask;

        return is_string($mask) && $mask !== ($column->sensitive ? $column->defaultMask : ExportMask::None->value) ? $mask : null;
    }

    /**
     * Normalizes the settings and mask a column that field layouts offer sets for each of them, keeping only what
     * differs from each layout's own defaults, for the layouts the column has, so layouts added later start from
     * theirs.
     *
     * @param  array<array-key, mixed>  $layouts
     * @return array<string, array{settings?: array<string, mixed>, mask?: string}>
     */
    private function normalizeLayouts(ExportColumn $column, array $layouts): array
    {
        $canExportSensitiveData = $this->canExportSensitiveData();
        $normalized = [];

        foreach ($layouts as $uid => $layout) {
            $layoutColumn = $column->layouts[(string) $uid] ?? null;

            if ($layoutColumn === null || ! is_array($layout)) {
                continue;
            }

            $settings = is_array($layout['settings'] ?? null) ? $layout['settings'] : [];
            $resolved = $layoutColumn->resolveSettings($settings);
            $defaults = $layoutColumn->resolveSettings([]);
            $settings = array_filter(
                array_intersect_key($resolved, $settings, $defaults),
                fn (mixed $value, string $name): bool => (string) $value !== (string) ($defaults[$name] ?? ''),
                ARRAY_FILTER_USE_BOTH,
            );
            $mask = isset($layout['mask']) ? $this->normalizeMask($layoutColumn, $layout['mask'], $canExportSensitiveData) : null;
            $entry = [
                ...($settings !== [] ? ['settings' => $settings] : []),
                ...($mask !== null ? ['mask' => $mask] : []),
            ];

            if ($entry !== []) {
                $normalized[(string) $uid] = $entry;
            }
        }

        return $normalized;
    }

    /**
     * Returns a slideout that sets a column's Export As setting or mask for each field layout that has it, for the
     * edit screen's current values. With `values`, it reads the slideout's posted values over the column's `layouts`
     * value. With `apply`, it returns what the column's `layouts` value should be.
     */
    public function layoutSettings(): JsonResponse
    {
        $data = $this->request->validate([
            'type' => ['required', 'string'],
            'settings' => ['sometimes', 'array'],
            'path' => ['required', 'array', 'size:1'],
            'path.*' => ['string'],
            'setting' => ['required', 'in:exportAs,mask'],
            'layouts' => ['sometimes', 'nullable', 'array'],
            'values' => ['sometimes', 'nullable', 'array'],
        ]);
        abort_unless(is_subclass_of($data['type'], ExportSource::class), 400, 'Invalid export source type.');

        try {
            $source = new $data['type']($data['settings'] ?? []);
        } catch (InvalidArgumentException $e) {
            abort(400, $e->getMessage());
        }

        $column = ExportPlanEditViewModel::columnAt($source, $data['path']);
        abort_if($column === null || $column->layouts === [], 400, 'Column not found.');

        $layouts = is_array($data['layouts'] ?? null) ? $data['layouts'] : [];

        foreach (is_array($data['values']['layouts'] ?? null) ? $data['values']['layouts'] : [] as $uid => $values) {
            if (isset($column->layouts[$uid]) && is_array($values) && array_key_exists($data['setting'], $values)) {
                $layouts[$uid][$data['setting']] = $values[$data['setting']];
            }
        }

        // the values as the table shows them: each layout's own, or its default
        $layouts = ExportPlanEditViewModel::layoutValues($column, ['layouts' => array_map(
            fn (mixed $layout): array => [
                'settings' => ['exportAs' => is_array($layout) ? ($layout['exportAs'] ?? null) : null],
                'mask' => is_array($layout) ? ($layout['mask'] ?? null) : null,
            ],
            $layouts,
        )], $this->canExportSensitiveData());

        if ($this->request->boolean('apply')) {
            return new JsonResponse(['layouts' => (object) $layouts]);
        }

        $readOnly = $this->request->boolean('readOnly') || ! $this->request->craftUser()?->can('saveExportPlans');
        $plan = new ExportPlan(['editable' => true])->source(new ExportStep($source));

        return new JsonResponse([
            'ui' => new ExportPlanEditViewModel($plan, $this->uiResolver, $readOnly, $this->canExportSensitiveData())
                ->layoutSettingsUi($column, $data['setting'], $layouts),
        ]);
    }

    /**
     * Normalizes how a column exports its nested fields, as `normalizeColumns()` does, leaving out field layouts the
     * column doesn't have, and those that export all their fields with their defaults.
     *
     * @param  array<array-key, mixed>  $nested
     * @return array<string, array{columnMode: string, columns: list<array<string, mixed>>}>
     */
    private function normalizeNested(ExportColumn $column, array $nested): array
    {
        $normalized = [];

        foreach ($nested as $uid => $layout) {
            if (! is_array($layout) || ! isset($column->nestedLayouts[$uid])) {
                continue;
            }

            $mode = ExportColumnMode::tryFrom((string) ($layout['columnMode'] ?? '')) ?? ExportColumnMode::All;
            $columns = $this->normalizeColumns(
                ElementExportSource::layoutColumns($column->nestedLayouts[$uid]['layout']),
                array_values(array_filter(is_array($layout['columns'] ?? null) ? $layout['columns'] : [], fn (mixed $column): bool => is_array($column) && is_string($column['key'] ?? null))),
            );

            // with all fields exported, a field that sets nothing needn't be listed
            if ($mode === ExportColumnMode::All) {
                $columns = array_values(array_filter($columns, fn (array $column): bool => count($column) > 1));
            }

            if ($mode === ExportColumnMode::Chosen || $columns !== []) {
                $normalized[(string) $uid] = ['columnMode' => $mode->value, 'columns' => $columns];
            }
        }

        return $normalized;
    }

    /**
     * Returns the slideout for the fields of a column's nested elements, such as a Matrix field's entries, for the
     * edit screen's current values. With `values`, it reads the slideout's posted values; otherwise, the column's
     * `nested` value. With `apply`, it returns what the column's `nested` value should be.
     */
    public function nestedColumns(): JsonResponse
    {
        $data = $this->request->validate([
            'type' => ['required', 'string'],
            'settings' => ['sometimes', 'array'],
            'path' => ['required', 'array', 'min:1'],
            'path.*' => ['string'],
            'nested' => ['sometimes', 'nullable', 'array'],
            'values' => ['sometimes', 'nullable', 'array'],
        ]);
        abort_unless(is_subclass_of($data['type'], ExportSource::class), 400, 'Invalid export source type.');

        try {
            $source = new $data['type']($data['settings'] ?? []);
        } catch (InvalidArgumentException $e) {
            abort(400, $e->getMessage());
        }

        $column = ExportPlanEditViewModel::columnAt($source, $data['path']);
        abort_if($column === null || $column->nestedLayouts === [], 400, 'Column not found.');

        $nested = $this->normalizeNested($column, isset($data['values'])
            ? ExportPlanEditViewModel::nestedColumns(is_array($data['values']['nested'] ?? null) ? $data['values']['nested'] : [])
            : $data['nested'] ?? []);

        if ($this->request->boolean('apply')) {
            return new JsonResponse(['nested' => (object) $nested]);
        }

        $readOnly = $this->request->boolean('readOnly') || ! $this->request->craftUser()?->can('saveExportPlans');
        $plan = new ExportPlan(['editable' => true])->source(new ExportStep($source));

        return new JsonResponse([
            'ui' => new ExportPlanEditViewModel($plan, $this->uiResolver, $readOnly, $this->canExportSensitiveData())->nestedUi($column, $data['path'], $nested),
        ]);
    }

    private function canExportSensitiveData(): bool
    {
        return (bool) $this->request->craftUser()?->can('exportSensitiveData');
    }

    private function editablePlanFromRequest(): ExportPlan
    {
        $uid = $this->request->input('uid');
        abort_unless(is_string($uid) && $uid !== '', 400, 'An export plan uid is required.');

        $plan = $this->exportPlans->getPlanByUid($uid, editableOnly: true);
        abort_if($plan === null, 404, "Invalid export plan UID: $uid");

        return $plan;
    }

    private function uniqueHandle(string $handle): string
    {
        $candidate = $handle;

        for ($i = 2; $this->exportPlans->getPlanByHandle($candidate) !== null; $i++) {
            $candidate = $handle.$i;
        }

        return $candidate;
    }
}
