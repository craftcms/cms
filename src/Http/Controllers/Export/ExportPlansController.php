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
use CraftCms\Cms\Export\ExportPlans;
use CraftCms\Cms\Export\ExportRuns;
use CraftCms\Cms\Export\ExportSourceTypes;
use CraftCms\Cms\Export\Formats\ExportFormats;
use CraftCms\Cms\Export\Models\ExportRun;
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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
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
     * How many of each plan's runs the plans index lists.
     */
    private const int RECENT_RUNS = 3;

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
                    'runs' => $this->exportRuns->forPlan($plan)
                        ->with('user')
                        ->latest('dateCreated')
                        ->latest('id')
                        ->limit(self::RECENT_RUNS)
                        ->get()
                        ->map(fn (ExportRun $run): array => $this->exportRuns->toArray($run, $user))
                        ->all(),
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

        if (! $this->exportPlans->savePlan($plan)) {
            throw ValidationException::withMessages(array_filter($plan->errors()->getMessages()));
        }

        return $this->asModelSuccess(
            $plan,
            t('Export plan saved.'),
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

        try {
            $run = $this->export->dispatchExport($plan, ExportRunTrigger::ControlPanel, $this->request->craftUser()?->id);
        } catch (Throwable $e) {
            report($e);
            $run = null;
        }

        if ($run === null) {
            return $this->asFailure(t('The export couldn’t be started.'));
        }

        return $this->asSuccess(t('Export started. You’ll get a notification when it’s ready to download.'));
    }

    /**
     * Sends a run's file, to the user who started the run, or to anyone who can run export plans for a plan's run.
     */
    public function download(string $runId): StreamedResponse
    {
        $run = $this->exportRuns->find($runId);
        abort_if($run === null, 404, 'Export not found.');
        abort_unless($this->exportRuns->canDownload($run, $this->request->craftUser()), 403);

        $disk = ExportRuns::disk();
        abort_if($run->path === null || ! $disk->exists($run->path), 404, t('This export’s file has been deleted.'));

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
        return redirect()->route('craft.cp.export.create')->with(self::INDEX_PLAN_SESSION_KEY, [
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
            ->inertiaPage('Ui', new ExportPlanEditViewModel($plan, $this->uiResolver, readOnly: ! $canSave, canExportSensitiveData: $this->canExportSensitiveData()))
            ->when($canSave, function (CpScreenResponse $response): void {
                $response
                    ->redirectUrl('export')
                    ->saveShortcutRedirectUrl('export/{handle}')
                    ->addAltAction(t('Save and continue editing'), [
                        'redirect' => 'export/{handle}',
                        'shortcut' => true,
                        'retainScroll' => true,
                    ]);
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
        $columnMode = ExportColumnMode::tryFrom((string) ($values['columnMode'] ?? '')) ?? ExportColumnMode::All;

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
                'columns' => ExportPlanEditViewModel::chosenColumns(is_array($values['columns'] ?? null) ? $values['columns'] : []),
            ],
        ]]);

        // settings that name something deleted, or meant for another source, still show the source's fields
        if ($plan->step === null && is_subclass_of($type, ExportSource::class)) {
            $error = $plan->stepError;
            $plan->source(new ExportStep(new $type, $columnMode));
            $plan->stepError = $error;
        }

        if ($plan->step !== null) {
            $plan->step->columns = $this->normalizeMasks($plan->step);
        }

        return $plan;
    }

    /**
     * Stores only the masks that differ from a column's default, so a column marked as sensitive data later is removed
     * rather than kept as it was. Only people with the `exportSensitiveData` permission can leave a sensitive column
     * unmasked; for anyone else, it gets its default mask.
     *
     * @return list<array{key: string, label?: string|null, settings?: array<string, mixed>, mask?: string}>
     */
    private function normalizeMasks(ExportStep $step): array
    {
        $canExportSensitiveData = $this->canExportSensitiveData();
        $columns = [];

        foreach ($step->columns as $chosen) {
            $column = $step->source->columns([$chosen['key']])[0] ?? null;

            if ($column !== null && isset($chosen['mask'])) {
                $mask = ExportMask::resolve([$column], [$column->key => $chosen['mask']], $canExportSensitiveData)[$column->key];
                $mask = $mask instanceof ExportMask ? $mask->value : $mask;

                if ($mask === ($column->sensitive ? $column->defaultMask : ExportMask::None->value)) {
                    unset($chosen['mask']);
                } else {
                    $chosen['mask'] = $mask;
                }
            }

            $columns[] = $chosen;
        }

        return $columns;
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
