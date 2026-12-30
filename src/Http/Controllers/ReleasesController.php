<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Http\Requests\TableRequest;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Http\ViewModels\ReleaseDateGroup;
use CraftCms\Cms\Http\ViewModels\ReleaseEditViewModel;
use CraftCms\Cms\Http\ViewModels\ReleaseViewModel;
use CraftCms\Cms\Release\Enums\ReleaseStatus;
use CraftCms\Cms\Release\Models\Release;
use CraftCms\Cms\Release\Releases;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Enums\CreateActionPosition;
use CraftCms\Cms\Ui\Nodes\Table as UiTable;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\RenderContext;
use Inertia\Response as InertiaResponse;
use IntlDateFormatter;
use Symfony\Component\HttpFoundation\Response;
use Tpetry\QueryExpressions\Function\Conditional\Coalesce;
use Tpetry\QueryExpressions\Operator\Comparison\IsNull;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class ReleasesController
{
    use RespondsWithFlash;

    public function __construct(
        private readonly Releases $releases,
    ) {}

    public function index(TableRequest $request): CpScreenResponse
    {
        $canManage = Gate::check('manageReleases');
        $searchTerm = trim($request->search() ?? '');

        $paginator = Release::query()
            ->withCount('items')
            ->when($searchTerm !== '', fn ($query) => $query->whereLike('name', "%{$searchTerm}%"))
            ->when(ReleaseStatus::tryFrom((string) $request->input('status')), fn ($query, ReleaseStatus $status) => $query->where('status', $status))
            ->tap(function (Builder $query) use ($request): void {
                $direction = $request->input('sort.0.direction') === 'desc' ? 'desc' : 'asc';

                match ($request->input('sort.0.field')) {
                    'name' => $query->orderBy('name', $direction),
                    'date' => $query
                        ->orderBy(new IsNull($releaseDate = new Coalesce(['publishedAt', 'targetDate'])))
                        ->orderBy($releaseDate, $direction),
                    default => null,
                };
            })
            ->orderByDesc('dateCreated')
            ->orderByDesc('id')
            ->paginate($request->limit(), pageName: Cms::config()->routing->getPageTriggerParam(), page: $request->page())
            ->appends($request->except(Cms::config()->routing->getPageTriggerParam()));

        $formatter = new IntlDateFormatter(I18N::getFormattingLocale()->id, IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, Cms::timezone(), IntlDateFormatter::TRADITIONAL);
        $actor = $request->craftUser();
        $readiness = Gate::any(['manageReleases', 'publishReleases'])
            ? $this->releases->checkReadinessOfMany($paginator->getCollection()->filter(
                fn (Release $release): bool => in_array($release->status, [ReleaseStatus::Draft, ReleaseStatus::Scheduled], true),
            ), $actor)
            : [];
        $rows = $paginator->getCollection()->map(function (Release $release) use ($formatter, $readiness): array {
            $date = $release->publishedAt ?? $release->targetDate;
            $canDelete = $release->status->isMutable() && Gate::allows('manage', $release);
            $blocked = isset($readiness[$release->id]) && $readiness[$release->id]->itemErrors !== [];

            return [
                'id' => $release->id,
                'name' => ['label' => $release->name, 'url' => route('craft.cp.releases.show', $release)],
                'status' => ['html' => Html::tag('div', implode('', array_filter([
                    Html::tag('craft-badge', Html::encode($release->status->label()), [
                        'fill' => $release->status->color()->value,
                    ]),
                    $blocked ? Html::tag('craft-badge', Html::encode(t('Blocked')), [
                        'fill' => Color::Red->value,
                    ]) : null,
                ])), ['class' => 'flex flex-wrap gap-xs'])],
                'date' => $date === null ? t('Not set') : ['html' => Html::tag('time',
                    Html::encode(($formatted = $formatter->format($date))
                        ? $formatted.' '.DateTimeHelper::timeZoneAbbreviation(Cms::timezone(), $date)
                        : t('Not set')),
                    ['datetime' => $date->toIso8601String()],
                )],
                'itemCount' => (int) $release->items_count,
                '_deletable' => $canDelete,
                '_deleteUrl' => $canDelete ? route('craft.cp.releases.destroy', $release) : null,
                '_deleteLabel' => t('Delete {name}', ['name' => $release->name]),
                '_deleteConfirmMessage' => t('Delete “{name}”? Its unpublished drafts will be preserved.', ['name' => $release->name]),
            ];
        });

        $table = UiTable::make('releases')
            ->columns([
                ['key' => 'name', 'label' => t('Name'), 'sortable' => true],
                ['key' => 'status', 'label' => t('Status')],
                ['key' => 'date', 'label' => t('Date'), 'sortable' => true],
                ['key' => 'itemCount', 'label' => t('Entries')],
            ])
            ->rows($rows)
            ->perPage($paginator->perPage())
            ->pagination(Arr::only($paginator->toArray(), [
                'total', 'per_page', 'current_page', 'last_page',
                'next_page_url', 'prev_page_url', 'from', 'to',
            ]))
            ->searchable()
            ->statusFilter(array_map(fn (ReleaseStatus $status): array => [
                'value' => $status->value,
                'label' => $status->label(),
                'fill' => $status->color()->value,
            ], [ReleaseStatus::Draft, ReleaseStatus::Scheduled, ReleaseStatus::Published, ReleaseStatus::Failed]))
            ->emptyMessage(t('No releases exist yet.'))
            ->when($canManage, fn (UiTable $table): UiTable => $table
                ->deletable()
                ->createAction(t('New release'), route('craft.cp.releases.create'))
                ->createActionPosition(CreateActionPosition::Header));

        return new CpScreenResponse()
            ->title(t('Releases'))
            ->ui(Ui::make([$table]));
    }

    public function create(): InertiaResponse
    {
        Gate::authorize('manageReleases');

        return Inertia::render('Ui', [
            'title' => t('Create a release'),
            'crumbs' => [
                new ActionItem()->label(t('Releases'))->href(route('craft.cp.releases.index')),
                new ActionItem()->label(t('Create a release')),
            ],
            app(ReleaseEditViewModel::class, ['release' => null]),
        ]);
    }

    public function show(Release $release, Request $request): InertiaResponse
    {
        $viewModel = app(ReleaseViewModel::class, [
            'release' => $release,
            'actor' => $request->craftUser(),
            'releases' => $this->releases,
        ]);

        return Inertia::render($component = 'releases/Show', [
            'title' => $release->name,
            'crumbs' => [
                new ActionItem()->label(t('Releases'))->href(route('craft.cp.releases.index')),
                new ActionItem()->label($release->name),
            ],
            // Spread, not passed as a property provider: Inertia expands a provider after any
            // page prop whose key is also a shared prop, such as `readOnly`, so the view model's
            // plain closure would replace that prop's `always()` wrapper.
            ...$viewModel->toInertiaProperties(new RenderContext($component, $request)),
            'release' => Inertia::always($viewModel->release(...)),
            'readiness' => Inertia::always($viewModel->readiness(...)),
            'readOnly' => Inertia::always($viewModel->readOnly(...)),
            'showReadOnlyNotice' => false,
            'actionMenu' => Inertia::always($viewModel->actionMenu(...)),
            'formActions' => Inertia::always($viewModel->formActions(...)),
            'redirectUrl' => Inertia::always($viewModel->redirectUrl(...)),
        ]);
    }

    /**
     * The release screen with its preview open: Live Preview's layout, with
     * the release's drafts to step through in place of the editor.
     */
    public function preview(Release $release, Request $request): InertiaResponse
    {
        $response = $this->show($release, $request);
        $preview = app(ReleaseViewModel::class, [
            'release' => $release,
            'actor' => $request->craftUser(),
            'releases' => $this->releases,
        ])->preview($request->integer('item') ?: null);

        abort_if($preview['selectedItemId'] === null, 404, t('This release has no drafts to preview.'));

        return $response->with('preview', $preview);
    }

    public function store(Request $request): Response
    {
        $data = $this->validateReleaseData($request);

        $release = $this->releases->create(
            $data['name'],
            $this->dateTime($data['targetDate'] ?? null),
            $request->craftUser(),
            $data['description'] ?? null,
        );

        return $this->asSuccess(
            t('Release created.'),
            data: [
                'release' => $release->toArray(),
            ],
            redirect: route('craft.cp.releases.show', $release),
        );
    }

    public function update(Release $release, Request $request): Response
    {
        $data = $this->validateReleaseData($request);

        $this->releases->update(
            $release,
            $data['name'],
            // Scheduled releases don't show the Target Date field, so leave it alone when it isn't posted.
            array_key_exists('targetDate', $data) ? $this->dateTime($data['targetDate']) : $release->targetDate,
            $request->craftUser(),
            $data['description'] ?? null,
        );

        return $this->asSuccess(t('Release saved.'));
    }

    public function destroy(Release $release, Request $request): Response
    {
        $this->releases->delete($release, $request->craftUser());

        return $this->asSuccess(
            t('Release deleted.'),
            redirect: route('craft.cp.releases.index'),
        );
    }

    public function validateRelease(Release $release, Request $request): Response
    {
        $readiness = $this->releases->checkReadiness($release, $request->craftUser());

        return $this->asSuccess(t('Release checked.'), ['readiness' => $readiness->toArray()]);
    }

    public function scheduleModal(Release $release, UiResolver $uiResolver): JsonResponse
    {
        Gate::authorize('schedule', $release);

        $ui = $uiResolver->resolve(Ui::make([
            ReleaseDateGroup::dateTimeField('publishAt', t('Publication date'), min: now(Cms::timezone())->format('Y-m-d'))
                ->required(),
        ]), new UiContext(values: [
            'publishAt' => ReleaseDateGroup::dateTimeValue($release->publishedAt ?? $release->targetDate),
        ]));

        return new JsonResponse([
            'ui' => $ui,
            'title' => t('Schedule release'),
            'submitLabel' => t('Schedule'),
        ]);
    }

    public function schedule(Release $release, Request $request): Response
    {
        $validated = $request->validate([
            'publishAt' => ['required', 'array'],
            'publishAt.date' => ['required', 'date_format:Y-m-d'],
            'publishAt.time' => ['required', 'date_format:H:i'],
        ]);

        $publishAt = $this->dateTime($validated['publishAt']);

        if ($publishAt === null) {
            throw ValidationException::withMessages(['publishAt.date' => t('Enter a valid publication date and time.')]);
        }

        if ($publishAt <= now()) {
            throw ValidationException::withMessages(['publishAt.date' => t('The scheduled publication time must be in the future.')]);
        }

        $this->releases->schedule($release, $publishAt, $request->craftUser());

        return $this->asSuccess(t('Release scheduled.'));
    }

    public function unschedule(Release $release, Request $request): Response
    {
        $this->releases->unschedule($release, $request->craftUser());

        return $this->asSuccess(t('Release unscheduled.'));
    }

    /**
     * The release's drafts, as listed on its page, for confirming publication.
     */
    public function publishModal(Release $release, Request $request): JsonResponse
    {
        abort_unless(Gate::check('publishReleases') && $release->status->canTransitionTo(ReleaseStatus::Publishing), Response::HTTP_FORBIDDEN);

        $viewModel = app(ReleaseViewModel::class, [
            'release' => $release,
            'actor' => $request->craftUser(),
            'releases' => $this->releases,
        ]);

        return new JsonResponse([
            'ui' => $viewModel->ui(),
            'title' => t('Publish release'),
            'submitLabel' => t('Publish'),
            'submitDisabled' => ! $viewModel->readiness()?->ready,
            'submitDisabledReason' => $viewModel->publishDisabledReason(),
        ]);
    }

    public function publish(Release $release, Request $request): Response
    {
        $this->releases->publish($release, $request->craftUser());

        return $this->asSuccess(t('Release published.'));
    }

    public function attach(Release $release, Request $request): Response
    {
        $validated = $request->validate([
            'draftId' => ['required', 'integer'],
            'siteId' => ['nullable', 'integer'],
        ]);

        $draftElement = $this->draftElement((int) $validated['draftId'], isset($validated['siteId']) ? (int) $validated['siteId'] : null);

        $this->releases->attach($release, $draftElement, $request->craftUser());

        return $this->asSuccess(
            t('Draft added to “{name}”.', ['name' => $release->name]),
            data: ['draftId' => $draftElement->draftId],
            redirect: $draftElement->getCpEditUrl(),
        );
    }

    public function detach(Release $release, int $draft, Request $request): Response
    {
        $this->releases->detach($release, $draft, $request->craftUser());

        return $this->asSuccess(t('Draft removed from the release.'));
    }

    /** @return array{name: string, description?: string|null, targetDate?: array{date?: string, time?: string, timezone?: string}|null} */
    private function validateReleaseData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'targetDate' => ['nullable', 'array'],
            'targetDate.date' => ['nullable', 'date_format:Y-m-d'],
            'targetDate.time' => ['nullable', 'date_format:H:i'],
        ]);
    }

    /**
     * Parses a submitted release date and time in the user’s time zone, which
     * is the zone the control presents them in.
     *
     * @param  array{date?: string, time?: string}|null  $value
     */
    private function dateTime(?array $value): ?\DateTimeInterface
    {
        if (($value['date'] ?? '') === '') {
            return null;
        }

        return DateTimeHelper::toDateTime([
            'datetime' => trim(sprintf('%s %s', $value['date'], $value['time'] ?? '00:00')),
            'timezone' => Cms::timezone(),
        ]) ?: null;
    }

    private function draftElement(int $draftId, ?int $siteId): ElementInterface
    {
        $elementType = DB::table(Table::ELEMENTS)->where('draftId', $draftId)->value('type');
        abort_unless(is_string($elementType) && is_a($elementType, ElementInterface::class, true), 404);

        $draftElement = $elementType::find()
            ->draftId($draftId)
            ->provisionalDrafts(false)
            ->siteId($siteId ?? '*')
            ->status(null)
            ->one();

        abort_unless($draftElement instanceof ElementInterface, 404);

        return $draftElement;
    }
}
