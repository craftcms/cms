<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\ViewModels;

use Closure;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Condition\Conditions;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Cp\Enums\ChipThumbSize;
use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Cp\Html\ElementRenderState;
use CraftCms\Cms\Cp\Navigation;
use CraftCms\Cms\Cp\RequestedSite;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementIndexes;
use CraftCms\Cms\Element\ElementIndexSourceSettings;
use CraftCms\Cms\Element\ElementIndexState;
use CraftCms\Cms\Element\ElementIndexViewStates;
use CraftCms\Cms\Element\Enums\ElementIndexViewMode;
use CraftCms\Cms\Element\Events\ElementSourceSortOptionsResolving;
use CraftCms\Cms\Element\Events\ElementSourceTableAttributesResolving;
use CraftCms\Cms\Element\Events\QueryForTableAttributePreparing;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\ViewModels\Attributes\UnaffectedByFilters;
use CraftCms\Cms\Image\Enums\ImageTransformMode;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Assets;
use CraftCms\Cms\Support\Facades\ElementActions;
use CraftCms\Cms\Support\Facades\ElementExporters;
use CraftCms\Cms\Support\Facades\ElementSources;
use CraftCms\Cms\Support\Facades\InputNamespace;
use CraftCms\Cms\Support\Facades\SiteGroups;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Support\Utils;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Inertia\RenderContext;
use Inertia\Support\Header;
use ReflectionMethod;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;
use function Termwind\render;

/**
 * The shared Inertia payload for an element index screen.
 *
 * Query building goes through the shared {@see ElementIndexes} kernel — the
 * same one the legacy XHR endpoints use — while everything page-shaped
 * (view state, pagination, bulk-action items, column/sort metadata, and
 * row/card serialization) lives here.
 *
 * Element-type view models extend this with their own payload keys (public
 * methods) and can supply a default source via {@see defaultSourceKey()} —
 * e.g. entries map a section-handle URL segment, assets a volume path.
 *
 * Public methods are payload keys (see {@see ViewModel}); shared intermediates
 * (resolved source, query, index data, pagination state) are memoized privately since
 * payload methods may be invoked in any order.
 *
 * @since 6.0.0
 */
abstract class ContentIndexViewModel extends ViewModel
{
    protected const string RENDER_CONTEXT = 'index';

    /**
     * The URL params the page's rows were rendered for that came from the
     * session's view state rather than the request (see
     * {@see storedViewStateQuery()}). The index treats them as its own view
     * state, not as the link's choice, so local storage still wins over them.
     *
     * @var string[]
     */
    public array $sessionViewStateParams = [];

    private ?ElementIndexSourceSettings $resolvedSourceSettings = null;

    private ?ElementQueryInterface $query = null;

    /** @var array<int, array{field: string, direction: string}>|null */
    private ?array $resolvedSort = null;

    /** @var array<string, mixed>|null */
    private ?array $resolvedViewState = null;

    /** @var array<string, mixed>|null */
    private ?array $indexData = null;

    /** @var array{perPage: int, page: int, total: int, pageParam: string}|null */
    private ?array $paginationState = null;

    /** @var string[]|null */
    private ?array $visibleColumns = null;

    /** @var list<array<string, mixed>>|null */
    protected ?array $resolvedSources = null;

    /** @var list<array<string, mixed>>|null */
    private ?array $unfilteredSources = null;

    private ?Site $resolvedSite = null;

    /** @var array{status: string, drafts: bool, trashed: bool}|null */
    private ?array $statusSelection = null;

    /** @var Collection<int, Site>|null */
    private ?Collection $selectableSites = null;

    /** @since 6.0.0 */
    protected private(set) ?ElementRenderState $rowState = null;

    public function __construct(
        /** @var class-string<ElementInterface> */
        protected readonly string $elementType,
        protected readonly ElementIndexRequest $request,
        protected readonly ?string $page = null,
    ) {}

    /**
     * The source key to fall back to when the request doesn't name one —
     * how a type-specific URL (section handle, volume path, …) selects its
     * source. `null` falls through to the “all elements” source.
     */
    protected function defaultSourceKey(): ?string
    {
        return null;
    }

    /**
     * Leaves the rows out of a page load that doesn't name a view mode.
     *
     * The view mode and thumbnail size the rows are rendered for live in the
     * browser's view state, which the server can't see. Rows rendered without
     * them would draw at the defaults until the index re-requested them, so
     * the page draws placeholders instead and requests the rows itself once it
     * has read its view state (see `useElementIndex`'s `restore()`). That visit
     * puts `viewMode` in the URL, so later visits come with rows again.
     *
     * Once the browser has pushed its view states for the session, index
     * pages render such a load for them instead (see
     * {@see storedViewStateQuery()}), so this only applies until then.
     */
    #[\Override]
    public function toInertiaProperties(RenderContext $context): array
    {
        $properties = parent::toInertiaProperties($context);

        return $context->request->header(Header::PARTIAL_COMPONENT) === $context->component
            ? $properties
            : $this->withoutDeferredRows($properties);
    }

    /**
     * Leaves the rows out of a payload whose request doesn't name the view
     * mode they're for.
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    protected function withoutDeferredRows(array $properties): array
    {
        if ($this->request->filled('viewMode')) {
            return $properties;
        }

        unset($properties['data'], $properties['pagination'], $properties['structure']);

        return $properties;
    }

    /**
     * The query params that render the rows for the view state the browser
     * pushed this session, or null when the server doesn't know it.
     *
     * An index page renders a load that names no view mode as though it named
     * these params, and gives the page a URL with them, so the response,
     * prefetched ones included, comes with rows. They're the params
     * `useElementIndex`'s `restore()` would request, so it has nothing left to
     * request unless local storage changed since they were pushed.
     *
     * Takes the view states as a parameter, which also keeps it out of the
     * page's props.
     *
     * @return array<string, mixed>|null
     */
    public function storedViewStateQuery(ElementIndexViewStates $viewStates): ?array
    {
        $sourceKey = $this->source()['key'] ?? null;

        if (! is_string($sourceKey) || ! $viewStates->synced()) {
            return null;
        }

        $viewState = $viewStates->get($this->elementType, $this->context()) ?? [];
        $sourceState = $viewState['sources'][$sourceKey] ?? [];

        if (! is_array($sourceState)) {
            $sourceState = [];
        }

        $structureId = $this->source()['structureId'] ?? null;
        $modes = array_column(array_filter(
            $this->viewModes(),
            fn (array $viewMode): bool => empty($viewMode['structuresOnly']) || $structureId,
        ), 'mode');
        $mode = collect([$sourceState['mode'] ?? null, $this->mode(), $modes[0] ?? null])
            ->first(fn (mixed $mode): bool => in_array($mode, $modes, true))
            ?? ElementIndexViewMode::Table->value;
        $query = ['viewMode' => $mode];

        [$thumbView, $defaultThumbSize] = match ($mode) {
            ElementIndexViewMode::Table->value, ElementIndexViewMode::Structure->value => ['table', ChipThumbSize::Sm->value],
            ElementIndexViewMode::Thumbs->value => ['thumbs', ChipThumbSize::Lg->value],
            default => [null, null],
        };
        $thumbSize = $thumbView !== null ? ($sourceState['thumbSizes'][$thumbView] ?? null) : null;

        if (is_string($thumbSize) && $thumbSize !== $defaultThumbSize) {
            $query['thumbSize'] = $thumbSize;
        }

        // Unknown and malformed columns are dropped when the rows are rendered.
        $columns = (array) ($sourceState['visible'] ?? []);

        if ($columns !== []) {
            $query['columns'] = $columns;
        }

        $sort = array_values(array_filter(array_map(
            fn (mixed $item): ?array => is_array($item) && is_string($item['field'] ?? null) && $item['field'] !== 'score'
                ? ['field' => $item['field'], 'direction' => ($item['direction'] ?? null) === 'desc' ? 'desc' : 'asc']
                : null,
            (array) ($sourceState['sort'] ?? []),
        )));

        if ($sort !== []) {
            $query['sort'] = $sort;
        }

        if (is_int($sourceState['pageSize'] ?? null) && $sourceState['pageSize'] > 0) {
            $query['per_page'] = $sourceState['pageSize'];
        }

        $collapsedElementIds = array_values(array_filter((array) ($viewState['collapsedElementIds'] ?? []), is_numeric(...)));

        if ($mode === ElementIndexViewMode::Structure->value && $collapsedElementIds !== []) {
            $query['collapsedElementIds'] = $collapsedElementIds;
        }

        return $query;
    }

    /**
     * The props a search, status or filter change reloads. That's every payload key except the methods marked
     * {@see UnaffectedByFilters}, plus the shared `queue` prop, which reports the thumbnail jobs the new rows queue.
     *
     * @return list<string>
     */
    #[UnaffectedByFilters]
    public function filterProps(): array
    {
        $unaffected = fn (ReflectionMethod $method): bool => collect(class_parents($this) + [static::class => static::class])
            ->contains(fn (string $class): bool => method_exists($class, $method->getName())
                && new ReflectionMethod($class, $method->getName())->getAttributes(UnaffectedByFilters::class) !== []);

        return [
            ...array_keys(Utils::getPublicProperties($this)),
            ...collect($this->payloadMethods())
                ->reject($unaffected)
                ->map(fn (ReflectionMethod $method): string => $method->getName())
                ->values()
                ->all(),
            'queue',
        ];
    }

    /**
     * The render context — index screens always render in the `index`
     * context, and the client echoes it back on XHR element endpoints.
     */
    #[UnaffectedByFilters]
    public function context(): string
    {
        return static::RENDER_CONTEXT;
    }

    /**
     * The element status to filter by.
     *
     * The status menu's Drafts and Trashed options share its `status` param,
     * but they aren't element statuses (see {@see drafts()} and
     * {@see trashed()}), so they're never returned here.
     */
    public function status(): string
    {
        return $this->statusSelection()['status'];
    }

    /**
     * The status menu's selected option: an element status, `drafts` or
     * `trashed`.
     */
    public function statusMenuValue(): string
    {
        $selection = $this->statusSelection();

        return match (true) {
            $selection['trashed'] => 'trashed',
            $selection['drafts'] => 'drafts',
            default => $selection['status'],
        };
    }

    public function search(): ?string
    {
        return $this->request->input('search');
    }

    /**
     * Whether a search or filters narrow the listing.
     */
    protected function searchingOrFiltering(): bool
    {
        return ($this->search() ?? '') !== ''
            || ($this->request->condition()?->getConditionRules()->findRules(fn (): bool => true) ?? []) !== [];
    }

    /**
     * Criteria the index's query adds beyond its source, search, and status
     * menu, which requests that rebuild the query on the server, such as
     * element actions and exports, post along with them.
     *
     * @return array<string, mixed>
     */
    public function queryCriteria(): array
    {
        return [];
    }

    /** @return array<string, mixed>|null */
    #[UnaffectedByFilters]
    public function source(): ?array
    {
        return $this->sourceSettings()->source;
    }

    /** @return array{id: int, editable: bool, maxLevels: int|null}|null */
    public function structure(): ?array
    {
        if ($this->sourceState()[0] === null) {
            return null;
        }

        $indexData = $this->resolveIndexData();

        return isset($indexData['structure'])
            ? [
                'id' => $indexData['structure']->id,
                'editable' => $indexData['structureEditable'] ?? false,
                // Bounds the depth a row can be dragged to; null means unlimited.
                'maxLevels' => $indexData['structure']->maxLevels ?: null,
            ]
            : null;
    }

    /**
     * Whether the index is listing drafts or trashed elements. Both disable
     * structure reordering: a move only makes sense against the canonical tree.
     *
     * Where the status menu offers them, they're its selection; elsewhere they
     * come from the request's criteria, which only those indexes apply.
     */
    public function drafts(): bool
    {
        if ($this->offersDraftsAndTrashed()) {
            return $this->statusSelection()['drafts'];
        }

        return filter_var(
            $this->request->criteria()['drafts'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
        );
    }

    public function trashed(): bool
    {
        if ($this->offersDraftsAndTrashed()) {
            return $this->statusSelection()['trashed'];
        }

        return filter_var(
            $this->request->criteria()['trashed'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
        );
    }

    /**
     * The status menu's options for listing drafts or trashed elements in
     * place of the canonical ones. The menu shows them after the element
     * statuses.
     *
     * @return list<array{label: string, value: string, icon: string}>
     */
    private function draftsAndTrashedOptions(): array
    {
        if (! $this->offersDraftsAndTrashed()) {
            return [];
        }

        return [
            ...($this->canHaveDrafts() ? [['label' => t('Drafts'), 'value' => 'drafts', 'icon' => 'draft']] : []),
            ['label' => t('Trashed'), 'value' => 'trashed', 'icon' => 'trash'],
        ];
    }

    /**
     * Whether the status menu offers Drafts and Trashed. Craft 5 offers them
     * on the index screen and the embedded index.
     */
    private function offersDraftsAndTrashed(): bool
    {
        return in_array(static::RENDER_CONTEXT, [
            ElementSources::CONTEXT_INDEX,
            ElementSources::CONTEXT_EMBEDDED_INDEX,
        ], true);
    }

    /**
     * The `status` param, split into an element status and the Drafts and
     * Trashed options that share it.
     *
     * @return array{status: string, drafts: bool, trashed: bool}
     */
    private function statusSelection(): array
    {
        if ($this->statusSelection !== null) {
            return $this->statusSelection;
        }

        $status = $this->request->input('status');

        return $this->statusSelection = $this->offersDraftsAndTrashed()
            ? app(ElementIndexes::class)->statusSelection($this->elementType, $status)
            : ['status' => is_string($status) ? $status : '', 'drafts' => false, 'trashed' => false];
    }

    /**
     * The criteria the status menu's selection adds to the index query. On
     * the index screen, as in Craft 5, picking an element status also leaves
     * out unpublished drafts, which only belong under Drafts.
     *
     * @return array<string, mixed>
     */
    private function statusMenuCriteria(): array
    {
        if (! $this->offersDraftsAndTrashed()) {
            return [];
        }

        $criteria = app(ElementIndexes::class)->statusSelectionCriteria($this->statusSelection());

        if (
            $criteria === [] &&
            static::RENDER_CONTEXT === ElementSources::CONTEXT_INDEX &&
            $this->status() !== '' &&
            $this->canHaveDrafts()
        ) {
            return ['drafts' => false];
        }

        return $criteria;
    }

    /** @return array<string, mixed>|null */
    public function currentCondition(): ?array
    {
        $condition = $this->request->condition();

        // Signed like the posted config was, so the browser can send it back
        return $condition ? app(Conditions::class)->configForRequest($condition) : null;
    }

    /** @return array<string, mixed> */
    public function viewState(): array
    {
        if ($this->resolvedViewState !== null) {
            return $this->resolvedViewState;
        }

        $orderBy = array_values(array_filter(
            $this->sort(),
            fn (array $sortItem): bool => ! empty($sortItem['field']),
        ));

        // Structure mode *is* the structure ordering: indexData() only walks the
        // tree (`structureId()` + `orderBy('lft')`) when it sees `order:
        // structure`, so the mode pins the order rather than leaving it to
        // whichever sort the user last chose for this source.
        $structureMode = $this->mode() === ElementIndexViewMode::Structure->value;

        // The client treats the URL as the source of truth for sorting, so the
        // requested sort maps into order/sort/orderHistory, which indexData()
        // then applies. The resolved visible columns go into `tableColumns` so
        // indexData() prepares (eager-loads) exactly what will render.
        return $this->resolvedViewState = [
            ...$this->request->viewState(),
            ...$this->sourceViewState(),
            'mode' => $this->mode(),
            'tableColumns' => $this->resolveVisibleColumns(),
            'order' => $structureMode ? 'structure' : ($orderBy[0]['field'] ?? null),
            'sort' => $structureMode ? 'asc' : ($orderBy[0]['direction'] ?? 'asc'),
            'orderHistory' => $structureMode ? [] : array_map(
                fn (array $sortItem): array => [$sortItem['field'], $sortItem['direction'] ?? 'asc'],
                array_slice($orderBy, 1),
            ),
            'returnUrl' => $this->request->returnUrl(),
            // Inline edits are saved to the current user's provisional drafts, so indexData() shows those
            ...($this->request->boolean('editable') ? ['inlineEditing' => true] : []),
        ];
    }

    /**
     * The status menu's options: All, the element statuses, then Drafts and
     * Trashed. Element types without statuses only get All, Drafts and
     * Trashed, since filtering by status is a no-op for them. A status defined
     * with a `label` and `color` passes its color on to the option.
     *
     * @return list<array{label: string, value: string, icon?: string, color?: string}>
     */
    #[UnaffectedByFilters]
    public function statusOptions(): array
    {
        $showStatusMenu = $this->showStatusMenu();
        $draftsAndTrashedOptions = $this->draftsAndTrashedOptions();

        if (! $showStatusMenu && ! $draftsAndTrashedOptions) {
            return [];
        }

        return [
            ['label' => t('All'), 'value' => ''],
            ...($showStatusMenu
                ? collect($this->elementType::statuses())
                    ->map(function ($status, $value): array {
                        if (! is_array($status)) {
                            return ['label' => $status, 'value' => $value];
                        }

                        $color = $status['color'] ?? null;

                        return array_filter([
                            'label' => $status['label'] ?? ucfirst((string) $value),
                            'value' => $value,
                            'color' => $color instanceof Color ? $color->value : $color,
                        ], fn ($option): bool => $option !== null);
                    })
                    ->values()
                    ->all()
                : []),
            ...$draftsAndTrashedOptions,
        ];
    }

    #[UnaffectedByFilters]
    public function showStatusMenu(): bool
    {
        return $this->indexState()->showStatusMenu($this->elementType);
    }

    #[UnaffectedByFilters]
    public function showSiteMenu(): bool
    {
        // The shared resolution is just "is the element type localized?"; the
        // Inertia index additionally only ever offers the menu on multi-site
        // installs, where there's something to switch between.
        return Sites::isMultiSite() && $this->indexState()->showSiteMenu($this->elementType);
    }

    /**
     * The site the index is listing, which everything else here is scoped to:
     * the `?site=` handle the rest of the CP addresses sites by.
     *
     * Taken at its word, even when this index has no sources for it. The site
     * crumb is shared chrome that offers every editable site, so silently
     * showing a different site's content than the one it names would be a lie;
     * an index with nothing on this site comes up empty instead.
     *
     * Not a payload key — the client gets {@see siteId()} and {@see Sites()}.
     */
    protected function site(): Site
    {
        return $this->resolvedSite ??= $this->requestedSite() ?? Sites::getCurrentSite();
    }

    /**
     * The site the request asked for.
     *
     * `RequestedSite` reads the `?site=` query param, which covers an index
     * page. The selector modal posts its index params in the body instead, so
     * an explicit `site` input is honored first and reaches both.
     */
    private function requestedSite(): ?Site
    {
        $handle = $this->request->input('site');

        if (is_string($handle) && $handle !== '') {
            $site = Sites::getSiteByHandle($handle, true);

            if ($site !== null) {
                return $site;
            }
        }

        return app(RequestedSite::class)->get();
    }

    #[UnaffectedByFilters]
    public function siteId(): int
    {
        return $this->sourceSettings()->siteId;
    }

    /**
     * The sites the site menu offers, as the client needs them.
     *
     * Empty unless the menu is being shown at all, so a single-site install
     * (or an element type that isn't localized) ships nothing.
     *
     * @return list<array{id: int, handle: string, name: string, group: ?string}>
     */
    #[UnaffectedByFilters]
    public function sites(): array
    {
        if (! $this->showSiteMenu()) {
            return [];
        }

        return $this->selectableSites()
            ->map(fn (Site $site): array => [
                'id' => $site->id,
                'handle' => $site->handle,
                'name' => t($site->name, category: 'site'),
                // Only a heading for the menu, so an unresolvable group leaves
                // the site ungrouped rather than failing the whole payload.
                'group' => ($group = SiteGroups::getGroupById($site->groupId)) !== null
                    ? t($group->name, category: 'site')
                    : null,
            ])
            ->values()
            ->all();
    }

    /**
     * The editable sites this index has something to show on.
     *
     * When every source is site-specific the list narrows to the sites those
     * sources between them cover, so the menu never offers a site the index
     * would come up empty on.
     *
     * @return Collection<int, Site>
     */
    protected function selectableSites(): Collection
    {
        if ($this->selectableSites !== null) {
            return $this->selectableSites;
        }

        $sites = Sites::getEditableSites();
        $sources = collect($this->allSources())
            ->reject(fn (array $source): bool => $source['type'] === ElementSources::TYPE_HEADING);

        if ($sources->isNotEmpty() && $sources->every(fn (array $source): bool => isset($source['sites']))) {
            $represented = $sources->flatMap(fn (array $source): array => (array) $source['sites'])->all();
            $narrowed = $sites->filter(fn (Site $site): bool => in_array($site->id, $represented));

            // Every source being scoped away from all the editable sites would
            // leave no menu at all; keep the full list rather than none.
            if ($narrowed->isNotEmpty()) {
                $sites = $narrowed;
            }
        }

        return $this->selectableSites = $sites->values();
    }

    /**
     * The element index page title: the selected source's name — “All entries”,
     * “Posts”, a volume, a user group — since that's what the screen is
     * actually showing.
     *
     * The screen it belongs to is named by the breadcrumb above it
     * ({@see crumbs()}), so the title doesn't repeat it. Falls back to the
     * index's own name — a custom index page's, otherwise the element type's
     * plural display name — when no source resolves.
     */
    #[UnaffectedByFilters]
    public function title(): string
    {
        $sourceLabel = $this->sourceState()[1]['label'] ?? null;

        if (is_string($sourceLabel) && $sourceLabel !== '') {
            return $sourceLabel;
        }

        return $this->indexTitle();
    }

    /**
     * The index screen's own name: a custom index page's wins, otherwise the
     * element type's plural display name.
     */
    protected function indexTitle(): string
    {
        if ($this->page !== null) {
            $pageName = $this->sources()[0]['page'] ?? null;

            if ($pageName !== null) {
                return t($pageName, category: 'site');
            }
        }

        return $this->elementType::pluralDisplayName();
    }

    /**
     * The breadcrumb trail for the CP header bar (`PageScreen`'s `crumbs` page
     * prop): the index screen itself, then the selected source — including the
     * “all elements” source the bare index opens on, which gets a crumb of its
     * own (“All entries”, “All users”) rather than being left implicit.
     *
     * The source crumb carries the screen's other sources as an action menu, so
     * it doubles as a source switcher. That's the same trail, in the same
     * shape, that an element's own edit screen opens with (see the element
     * types' own `crumbs()`) — so stepping from an index into an element on it
     * doesn't move the breadcrumbs around.
     *
     * Screens with no URL of their own ({@see indexUrl()}) opt out: the element
     * selector modal has no header to put a trail in.
     *
     * @return list<ActionItem|array<string, mixed>>
     */
    #[UnaffectedByFilters]
    public function crumbs(): array
    {
        $indexUrl = $this->indexUrl();

        if ($indexUrl === null) {
            return [];
        }

        $crumbs = [
            // The index's own name, not title() — that now names the selected
            // source, which is the crumb below this one. The site crumb that
            // leads the whole trail is shared chrome ({@see SiteSwitcher}),
            // added by the screen rather than by any one index.
            new ActionItem()->label($this->indexTitle())->href($indexUrl),
        ];

        [$sourceKey] = $this->sourceState();

        if ($sourceKey === null) {
            return $crumbs;
        }

        $options = $this->sourceCrumbOptions($sourceKey);
        // The options mirror the sources sidebar, headings and all, so the
        // selectable ones are a level down inside any group.
        $choices = collect($options)->flatMap(
            fn (array $option): array => $option['type'] === 'group' ? $option['items'] : [$option],
        );
        $current = $choices->first(fn (array $option): bool => $option['selected']);

        // A page with one source has nothing to choose between, and the page
        // crumb already names it, so a crumb for the source would repeat it.
        if ($current === null || ($this->elementType::multiPageSources() && $choices->count() === 1)) {
            return $crumbs;
        }

        // A crumb is an action item like the options are, so the full set
        // doubles as the current one's switcher menu. One source is no choice
        // at all, so it gets a plain crumb. It names the page you're on, so it
        // doesn't link to it.
        $crumbs[] = new ActionItem()
            ->label($current['label'])
            ->items($choices->count() > 1 ? $options : []);

        return $crumbs;
    }

    /**
     * The index's sources, as the active site sees them: anything scoped to
     * other sites is gone, and headings left over nothing with it.
     *
     * Everything downstream reads this rather than {@see allSources()}, so a
     * source hidden for the site can't be the crumb switcher's current option
     * and can't be resolved by {@see sourceState()} either — which is how the
     * selected source clears itself when the site changes out from under it.
     *
     * @return list<array<string, mixed>>
     */
    #[UnaffectedByFilters]
    public function sources(): array
    {
        return $this->resolvedSources ??= ElementSources::filterSourcesBySite(
            collect($this->allSources()),
            $this->siteId(),
        )->all();
    }

    /**
     * Every source on the index, before the active site narrows them down.
     *
     * Resolving the site needs these ({@see selectableSites()}), so this is
     * the one place that can't ask which site is active.
     *
     * @return list<array<string, mixed>>
     */
    protected function allSources(): array
    {
        // The context is deliberately left at ElementSources' `index` default,
        // which is what this method has always resolved under. (sourceState()
        // passes static::RENDER_CONTEXT explicitly — the same value today.)
        return $this->unfilteredSources ??= $this->indexState()->sources(
            $this->elementType,
            withDisabled: true,
            page: $this->page,
        )->all();
    }

    /** @return class-string<ElementInterface> */
    #[UnaffectedByFilters]
    public function elementType(): string
    {
        return $this->elementType;
    }

    #[UnaffectedByFilters]
    public function page(): ?string
    {
        return $this->page;
    }

    #[UnaffectedByFilters]
    public function elementDisplayName(): string
    {
        return $this->elementType::displayName();
    }

    #[UnaffectedByFilters]
    public function elementPluralDisplayName(): string
    {
        return $this->elementType::pluralDisplayName();
    }

    #[UnaffectedByFilters]
    public function elementLowerDisplayName(): string
    {
        return $this->elementType::lowerDisplayName();
    }

    #[UnaffectedByFilters]
    public function elementPluralLowerDisplayName(): string
    {
        return $this->elementType::pluralLowerDisplayName();
    }

    #[UnaffectedByFilters]
    public function canHaveDrafts(): bool
    {
        return $this->elementType::hasDrafts();
    }

    /** @return array<array-key, mixed> */
    public function viewModes(): array
    {
        $viewModes = $this->sourceSettings()->viewModes;

        if (! $this->drafts() && ! $this->trashed()) {
            return $viewModes;
        }

        // Drafts and trashed elements aren't part of the structure.
        return array_values(array_filter(
            $viewModes,
            fn (array $viewMode): bool => ($viewMode['mode'] ?? null) !== ElementIndexViewMode::Structure->value,
        ));
    }

    #[UnaffectedByFilters]
    public function selectedSubnavItem(): ?string
    {
        return $this->page !== null
            ? ElementSources::pageNameId($this->page)
            : null;
    }

    /**
     * The sortable attributes: the element type's own sort options plus the
     * source's field-layout options. `orderBy` can be a query expression or
     * closure, so only string attributes are addressable from the client.
     *
     * @return array<int, array{label: string, value: string, defaultDir: string}>
     */
    #[UnaffectedByFilters]
    public function sortOptions(): array
    {
        return $this->sourceSettings()->publicSortOptions();
    }

    /**
     * Selectable columns: common attributes plus the source's field columns,
     * with how each one's values align (numbers align to the end).
     *
     * @return array<int, array{label: string, value: string, align: 'start'|'end'}>
     */
    #[UnaffectedByFilters]
    public function tableColumns(): array
    {
        return $this->sourceSettings()->tableColumns;
    }

    /** @return string[] */
    #[UnaffectedByFilters]
    public function defaultTableColumns(): array
    {
        return $this->sourceSettings()->defaultTableColumns;
    }

    /**
     * The sort the source falls back to when none is requested.
     *
     * @return array<int, array{field: string, direction: string}>
     */
    #[UnaffectedByFilters]
    public function defaultSort(): array
    {
        return $this->sourceSettings()->defaultSort;
    }

    /**
     * How the source's cards show their thumbnails, going by its first field
     * layout that provides them, so the placeholders drawn while its rows and
     * cards load can match them. Null when the source's elements have none.
     *
     * @return array{style: string, alignment: 'start'|'end'}|null
     */
    #[UnaffectedByFilters]
    public function cardThumbs(): ?array
    {
        $sourceKey = $this->sourceState()[0];
        $fieldLayouts = collect($this->sourceSettings()->fieldLayouts
            ?: ($sourceKey !== null ? ElementSources::getFieldLayoutsForSource($this->elementType, $sourceKey) : []));
        $hasOwnThumbs = $this->elementType::hasThumbs();
        $fieldLayout = $hasOwnThumbs
            ? $fieldLayouts->first()
            : $fieldLayouts->first(fn (FieldLayout $fieldLayout): bool => $fieldLayout->hasThumbField());

        if (! $hasOwnThumbs && $fieldLayout === null) {
            return null;
        }

        return [
            'style' => $fieldLayout?->getCardThumbStyle() ?? (is_a($this->elementType, Asset::class, true) ? 'auto' : 'normal'),
            'alignment' => $fieldLayout?->getCardThumbAlignment() === 'start' ? 'start' : 'end',
        ];
    }

    /** @return list<array<string, mixed>> */
    public function data(): array
    {
        if ($this->sourceState()[0] === null) {
            return [];
        }

        $elements = $this->resolveIndexData()['elements'] ?? [];
        $this->prepareElements($elements);

        try {
            return match ($this->mode()) {
                ElementIndexViewMode::Cards->value => $this->cardData($elements),
                ElementIndexViewMode::Thumbs->value => $this->thumbData($elements),
                default => $this->tableRows($elements),
            };
        } finally {
            $this->rowState = null;
        }
    }

    /**
     * Loads the transform indexes for the images in the rows' thumbnails and card covers with one query per size,
     * rather than one per row.
     *
     * @param  list<ElementInterface|array<string, mixed>>  $elements
     */
    protected function prepareElements(array $elements): void
    {
        $cards = $this->mode() === ElementIndexViewMode::Cards->value;
        $thumbs = [];
        $covers = [];

        foreach ($elements as $element) {
            $thumb = $element instanceof ElementInterface ? $element->getThumb() : null;

            if (! $asset = $thumb?->getAsset()) {
                continue;
            }

            $mode = $thumb->getAssetTransformMode() ?? ImageTransformMode::Fit;
            $thumbs[$mode->value][] = $asset;

            // The same styles as ElementHtml::cardAttributes() shows covers for
            $coverStyle = $element->getFieldLayout()?->getCardThumbStyle() ?? ($element instanceof Asset ? 'auto' : 'normal');

            if ($cards && ($coverStyle === 'cover' || ($coverStyle === 'auto' && $asset->canCoverCard()))) {
                $covers[] = $asset;
            }
        }

        $sizes = match ($this->mode()) {
            ElementIndexViewMode::Cards->value => [120, 240],
            ElementIndexViewMode::Thumbs->value => [
                $size = $this->thumbSize()->pixels() ?? ElementHtml::CHIP_THUMB_SIZE,
                $size * 2,
            ],
            // Table rows show plain chips, whose small thumbnails are 30px
            default => [$size = $this->thumbSize()->pixels() ?? 30, $size * 2],
        };

        foreach ($thumbs as $mode => $assets) {
            Assets::preloadThumbs($assets, $sizes, ImageTransformMode::from($mode));
        }

        Assets::preloadThumbs($covers, [Asset::CARD_COVER_SIZE], ImageTransformMode::Crop);
    }

    /** @return array<int, array<string, mixed>>|null */
    public function actions(): ?array
    {
        [$sourceKey] = $this->sourceState();

        if ($sourceKey === null) {
            return null;
        }

        $sourceSettings = $this->sourceSettings();

        if (! $sourceSettings->actionsEnabled) {
            return [];
        }

        $availableActions = ElementActions::availableActions($this->elementType, $sourceKey, $this->resolveQuery());

        return empty($availableActions)
            ? null
            : ElementActions::serializeActionItems($availableActions);
    }

    /** @return array<int, array<string, mixed>> */
    #[UnaffectedByFilters]
    public function exporters(): array
    {
        [$sourceKey] = $this->sourceState();

        $exporters = $sourceKey === null
            ? null
            : app(ElementIndexes::class)->availableExporters($this->elementType, $sourceKey, $this->request->isMobileBrowser());

        return $exporters ? ElementExporters::serializeExporters($exporters) : [];
    }

    /**
     * The effective sort: a requested sort wins; otherwise the source's
     * configured `defaultSort` (`[attribute, direction]`), then a sensible
     * default.
     *
     * @return array<int, array{field: string, direction: string}>
     */
    public function sort(): array
    {
        if ($this->resolvedSort !== null) {
            return $this->resolvedSort;
        }

        return $this->resolvedSort = $this->sourceSettings()->sort($this->request->array('sort'));
    }

    /**
     * @return array{
     *     total: int,
     *     per_page: int,
     *     current_page: int,
     *     last_page: int,
     *     next_page_url: string|null,
     *     prev_page_url: string|null,
     *     from: int|null,
     *     to: int|null,
     * }
     */
    public function pagination(): array
    {
        if ($this->sourceState()[0] === null) {
            return [
                'total' => 0,
                'per_page' => $this->sourceSettings()->pageSize,
                'current_page' => 1,
                'last_page' => 1,
                'next_page_url' => null,
                'prev_page_url' => null,
                'from' => null,
                'to' => null,
            ];
        }

        $props = $this->partialEntryProps();
        $countOnly = in_array('pagination', $props, true)
            && ! array_intersect($props, ['data', 'structure'])
            && ! Event::hasListeners(QueryForTableAttributePreparing::class);

        if ($countOnly) {
            // Validate the return URL even when the response only includes pagination links.
            $this->viewState();
            $elements = [];
        } else {
            $elements = $this->resolveIndexData()['elements'] ?? [];
        }

        $state = $this->resolvePaginationState();
        $offset = ($state['page'] - 1) * $state['perPage'];

        $paginator = new LengthAwarePaginator($elements, $state['total'], $state['perPage'], $state['page'], [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'pageName' => $state['pageParam'],
        ]);
        $paginator->appends($this->request->except($state['pageParam']));

        return [
            'total' => $paginator->total(),
            'per_page' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'next_page_url' => $paginator->nextPageUrl(),
            'prev_page_url' => $paginator->previousPageUrl(),
            'from' => $countOnly && $state['total'] ? $offset + 1 : $paginator->firstItem(),
            'to' => $countOnly && $state['total'] ? min($state['total'], $offset + $state['perPage']) : $paginator->lastItem(),
        ];
    }

    /**
     * The index screen's own URL — the breadcrumb trail's first crumb, and what
     * per-source URLs hang off.
     *
     * `null` (the default) opts the screen out of breadcrumbs entirely; see
     * {@see crumbs()} for which screens do and why.
     */
    protected function indexUrl(): ?string
    {
        return null;
    }

    /**
     * The URL that selects a source on this index.
     *
     * Defaults to the `?source=` query the sidebar's source links use. Screens
     * whose sources have tidier URLs of their own — a section handle, a user
     * group slug — override this so a crumb lands on the same URL the rest of
     * the CP links that source by.
     *
     * @param  array<string, mixed>  $source
     */
    protected function sourceUrl(array $source): ?string
    {
        $indexUrl = $this->indexUrl();

        if ($indexUrl === null) {
            return null;
        }

        // The “all elements” source is what the bare index shows, so it's
        // addressed by the index's own URL rather than a query naming it.
        return $source['key'] === '*'
            ? $indexUrl
            : Url::urlWithParams($indexUrl, ['source' => (string) $source['key']]);
    }

    /**
     * The index's sources as navigation entries, headings and all.
     *
     * The control panel puts an index's sources in the secondary nav, which a
     * screen fills from its `subnav` prop. A heading becomes a group over the
     * sources that follow it, the same way the sidebar drew it.
     *
     * @return list<NavItem>
     */
    #[UnaffectedByFilters]
    public function sourceNavItems(): array
    {
        if ($this->indexUrl() === null) {
            return [];
        }

        [$sourceKey] = $this->sourceState();
        $items = [];
        $group = null;

        foreach ($this->sources() as $source) {
            if ($source['type'] === ElementSources::TYPE_HEADING) {
                $items[] = new NavItem()
                    ->label($source['heading'] ?? '')
                    ->group(true)
                    ->subnav([]);
                $group = array_key_last($items);

                continue;
            }

            $key = $source['key'] ?? null;
            $url = $key !== null ? $this->sourceUrl($source) : null;

            if ($url === null) {
                continue;
            }

            $item = new NavItem()
                ->label($source['label'] ?? $key)
                ->href($url)
                ->selected($key === $sourceKey)
                ->status($source['status'] ?? null)
                ->badgeCount($this->sourceBadgeCount($source))
                ->badgeLabel(isset($source['badgeLabel']) ? (string) $source['badgeLabel'] : null);

            if ($group === null) {
                $items[] = $item;

                continue;
            }

            $items[$group]->add($item);
        }

        /** A heading that collected nothing has nothing to head. */
        return array_values(array_filter(
            $items,
            fn (NavItem $item): bool => ! $item->group || $item->subnav !== [],
        ));
    }

    /**
     * A source's count for the secondary nav.
     *
     * Types the main nav lists get theirs from there, after the page loads,
     * so only other element types are counted here.
     *
     * @param  array<string, mixed>  $source
     */
    private function sourceBadgeCount(array $source): int
    {
        if (isset($source['badgeCount'])) {
            return (int) $source['badgeCount'];
        }

        if (
            Navigation::countsSources($this->elementType) ||
            ! ElementSources::showsBadgeCount($this->elementType, $source)
        ) {
            return 0;
        }

        return $this->elementType::sourceBadgeCount($source, $this->siteId());
    }

    /**
     * The index's sources as action items, with the current one flagged — the
     * source crumb, and the switcher menu hanging off it.
     *
     * Headings come through as groups over the sources they head, so the menu
     * reads the same as the sources sidebar beside it rather than flattening
     * into an ungrouped list.
     *
     * @return list<
     *     array{type: 'link', label: string, href: string, selected: bool}
     *     |array{type: 'group', heading: string, items: list<array{type: 'link', label: string, href: string, selected: bool}>}
     * >
     */
    private function sourceCrumbOptions(string $sourceKey): array
    {
        $options = [];
        // A heading collects the sources after it, so the switcher groups them
        // the way the sources sidebar does.
        $groupIndex = null;

        foreach ($this->sources() as $source) {
            if ($source['type'] === ElementSources::TYPE_HEADING) {
                $options[] = [
                    'type' => 'group',
                    'heading' => $source['heading'] ?? '',
                    'items' => [],
                ];
                $groupIndex = array_key_last($options);

                continue;
            }

            $key = $source['key'] ?? null;

            if ($key === null) {
                continue;
            }

            $url = $this->sourceUrl($source);

            if ($url === null) {
                continue;
            }

            $option = [
                'type' => 'link',
                'label' => $source['label'] ?? $key,
                'href' => $url,
                'selected' => $key === $sourceKey,
            ];

            if ($groupIndex !== null) {
                $options[$groupIndex]['items'][] = $option;
            } else {
                $options[] = $option;
            }
        }

        // A heading whose sources the user can't reach is left standing on its
        // own, so drop it rather than show a heading over nothing.
        return array_values(array_filter(
            $options,
            fn (array $option): bool => $option['type'] !== 'group' || count($option['items']) > 0,
        ));
    }

    /** @return array{0: ?string, 1: ?array<string, mixed>} */
    protected function sourceState(): array
    {
        $settings = $this->sourceSettings();

        return [$settings->sourceKey, $settings->source];
    }

    protected function resolveSourceSettings(): ElementIndexSourceSettings
    {
        $siteId = $this->site()->id;
        [$sourceKey, $source] = $this->resolvePageSourceState($siteId);
        $fieldLayouts = $this->request->fieldLayouts();
        $sourceDefaultSort = $source['defaultSort'] ?? null;
        $defaultSort = is_array($sourceDefaultSort) && is_string($sourceDefaultSort[0] ?? null)
            ? [[
                'field' => $sourceDefaultSort[0],
                'direction' => ($sourceDefaultSort[1] ?? 'asc') === 'desc' ? 'desc' : 'asc',
            ]]
            : [['field' => 'dateCreated', 'direction' => 'desc']];

        $props = $this->partialEntryProps();
        $defaultKeys = null;
        $sortOptions = null;
        $commonOnly = false;

        // Field columns have namespaced keys. A source listener can add other keys or change a common column.
        if (
            $sourceKey !== null && $fieldLayouts === null &&
            array_intersect($props, ['data', 'pagination', 'structure']) &&
            ! array_intersect($props, ['tableColumns', 'sortOptions']) &&
            ! Event::hasListeners(ElementSourceTableAttributesResolving::class) &&
            ! Event::hasListeners(ElementSourceSortOptionsResolving::class)
        ) {
            $sortOptions = $this->commonSortOptions($source);
            $defaultKeys = ElementSources::getDefaultTableAttributeKeys($this->elementType, $sourceKey);
            $columns = array_merge(array_values($defaultKeys), $this->request->array('columns'));
            $sort = $this->request->array('sort') ?: $defaultSort;
            $commonOnly = array_all($columns, fn (mixed $key): bool => is_string($key) && ! str_contains($key, ':'))
                && array_all($sort, function (mixed $item) use ($sortOptions): bool {
                    $field = $item['field'] ?? null;

                    return is_string($field) && ! str_contains($field, ':') && isset($sortOptions[$field]);
                });
        }

        $offers = null;
        if ($commonOnly) {
            // A null value tells indexData() to load all the source's layouts for the visible columns.
            $fieldLayouts = [];
        } elseif ($sourceKey !== null) {
            $offers = $this->sourceOffersAttribute($sourceKey, $source);
            $sortOptions ??= $this->commonSortOptions($source);
            $indexState = $this->indexState();

            foreach (ElementSources::getSourceSortOptions($this->elementType, $sourceKey, $fieldLayouts) as $key => $option) {
                $this->addSortOption($sortOptions, $indexState->normalizeSortOption($option, $key));
            }

            if ($offers !== null) {
                $sortOptions = array_filter($sortOptions, fn (array $option): bool => $offers($option['value']));
            }
        }

        $tableColumns = $sourceKey === null
            ? []
            : $this->indexState()
                ->tableColumns($this->elementType, $commonOnly ? null : $sourceKey)
                ->filter(fn (array $attribute, string $key): bool => $offers === null || $offers($key))
                ->map(fn (array $attribute, string $key): array => [
                    'label' => $attribute['label'],
                    'value' => $key,
                    'align' => $attribute['align'] ?? 'start',
                ])
                ->values()
                ->all();
        $defaultTableColumns = $sourceKey === null
            ? []
            : ElementSources::getTableAttributes(
                elementType: $this->elementType,
                sourceKey: $sourceKey,
                customAttributes: $defaultKeys,
                fieldLayouts: $fieldLayouts,
            )
                ->map(fn (array $attribute) => $attribute[0])
                ->filter(fn (string $attribute): bool => $attribute !== 'title' && ($offers === null || $offers($attribute)))
                ->values()
                ->all();

        return new ElementIndexSourceSettings(
            sourceKey: $sourceKey,
            source: $source,
            siteId: $siteId,
            viewModes: $this->elementType::indexViewModes(),
            sortOptions: array_values($sortOptions ?? []),
            tableColumns: $tableColumns,
            defaultTableColumns: $defaultTableColumns,
            defaultSort: $defaultSort,
            defaultViewMode: is_string($source['defaultViewMode'] ?? null) ? $source['defaultViewMode'] : 'table',
            pageSize: max(1, $this->request->integer('per_page', 50)),
            showHeaderColumn: $this->request->boolean('showHeaderColumn', true),
            fieldLayouts: $fieldLayouts,
        );
    }

    /** @return array<string, mixed> */
    protected function sourceViewState(): array
    {
        return $this->sourceSettings()->viewState();
    }

    /** @return array{0: ?string, 1: ?array<string, mixed>} */
    private function resolvePageSourceState(int $siteId): array
    {
        // An explicit ?source= wins; otherwise the element type's default
        // (e.g. a section-handle or volume-path URL) selects its source.
        $requestedSource = $this->request->input('source') ?? $this->defaultSourceKey();

        if ($requestedSource !== null) {
            $resolved = app(ElementIndexes::class)
                ->resolveSource($this->elementType, $requestedSource, static::RENDER_CONTEXT);

            // resolveSource() looks the key up directly, so it'll happily find
            // a source the active site doesn't have — the case Craft 5 handles
            // by clearing the selection in updateSourceVisibility(). Fall
            // through to a visible source rather than list a hidden one.
            if (
                $resolved[0] !== null &&
                ($resolved[1] === null || ElementSources::sourceIsAvailableForSite($resolved[1], $siteId)) &&
                $this->allowsSource($resolved[0])
            ) {
                return $resolved;
            }
        }

        // Not every element type has a `*` source (assets index per-volume,
        // for example), so mirror the legacy index's behavior and fall back
        // to the first available source.
        // Headings are keyed too, but only head the sources beneath them.
        $sources = array_filter($this->sourceCandidates($siteId), fn (array $source): bool => isset($source['key'])
            && ($source['type'] ?? null) !== ElementSources::TYPE_HEADING
            && ! ($source['disabled'] ?? false));
        // A nested source, such as an asset subfolder, is requested by its own key, which only the listed sources
        // can resolve to its full key path.
        $source = array_find($sources, fn (array $source): bool => $source['key'] === ($requestedSource ?? '*'))
            ?? array_first($sources);

        return [$source['keyPath'] ?? $source['key'] ?? null, $source];
    }

    /**
     * Whether a requested source key can be opened, for indexes that only allow some of their sources.
     */
    protected function allowsSource(string $sourceKey): bool
    {
        return true;
    }

    /** @return list<array<string, mixed>> */
    protected function sourceCandidates(int $siteId): array
    {
        return ElementSources::filterSourcesBySite(collect($this->allSources()), $siteId)->all();
    }

    /**
     * Returns a callback that tells whether the source offers a sort option or
     * column, or `null` if it offers all of them.
     *
     * @param  array<string, mixed>|null  $source
     * @return (Closure(string): bool)|null
     */
    protected function sourceOffersAttribute(string $sourceKey, ?array $source): ?Closure
    {
        return null;
    }

    /** @return list<string> */
    private function partialEntryProps(): array
    {
        if (! $this instanceof EntryIndexViewModel || $this->request->header(Header::PARTIAL_COMPONENT) !== 'content/Index') {
            return [];
        }

        $only = explode(',', $this->request->header(Header::PARTIAL_ONLY, ''));

        return array_map(fn (string $path): string => explode('.', $path, 2)[0], $only);
    }

    /**
     * @param  array<string, mixed>|null  $source
     * @return array<string, array{label: string, value: string, defaultDir: string, fixedDir?: string}>
     */
    private function commonSortOptions(?array $source): array
    {
        $indexState = $this->indexState();
        $options = [];

        if (isset($source['structureId'])) {
            $options['structure'] = [
                'label' => t('Structure'),
                'value' => 'structure',
                'defaultDir' => 'asc',
            ];
        }

        foreach ($indexState->sortOptions($this->elementType) as $option) {
            $this->addSortOption($options, $option);
        }

        return $options;
    }

    /**
     * @param  array<string, array{label: string, value: string, defaultDir: string, fixedDir?: string}>  $options
     * @param  array{attribute: mixed, defaultDir: mixed, label: mixed, option: mixed, ...}  $option
     */
    private function addSortOption(array &$options, array $option): void
    {
        $value = self::addressableSortAttribute($option);

        if ($value === null || isset($options[$value])) {
            return;
        }

        $rawOption = is_array($option['option']) ? $option['option'] : [];
        $fixedDirection = $rawOption['fixedDir'] ?? null;
        $options[$value] = [
            'label' => is_string($option['label']) ? $option['label'] : $value,
            'value' => $value,
            'defaultDir' => $option['defaultDir'] === 'desc' ? 'desc' : 'asc',
            ...(in_array($fixedDirection, ['asc', 'desc'], true) ? ['fixedDir' => $fixedDirection] : []),
        ];
    }

    /**
     * The shared server-side index state — source, column, sort-option and
     * menu resolution, shared with the server-rendered index shell.
     */
    protected function indexState(): ElementIndexState
    {
        return app(ElementIndexState::class);
    }

    private function sourceSettings(): ElementIndexSourceSettings
    {
        return $this->resolvedSourceSettings ??= $this->resolveSourceSettings();
    }

    /**
     * The client addresses sort options by attribute name, so options that only
     * sort by a query expression or closure aren't offered.
     *
     * @param  array{attribute: mixed, ...}  $option
     */
    private static function addressableSortAttribute(array $option): ?string
    {
        $attribute = $option['attribute'];

        return is_string($attribute) && $attribute !== '' ? $attribute : null;
    }

    /**
     * The view mode: sent as a string when the user switches views (see the
     * `useElementIndexViewMode` composable), falling back to the persisted
     * view state, then the default table mode.
     *
     * @TODO this should maybe return the ElementIndexViewMode enum?
     */
    protected function mode(): string
    {
        $mode = $this->request->input('viewMode')
            ?: $this->request->input('viewState.mode')
            ?: $this->sourceSettings()->defaultViewMode;

        // Without structure mode on offer, show the first mode that is, as the
        // client does.
        if ($mode === ElementIndexViewMode::Structure->value && ($this->drafts() || $this->trashed())) {
            return $this->viewModes()[0]['mode'] ?? ElementIndexViewMode::Table->value;
        }

        return $mode;
    }

    /** @return string[] */
    private function resolveVisibleColumns(): array
    {
        if ($this->visibleColumns !== null) {
            return $this->visibleColumns;
        }

        $available = array_column($this->tableColumns(), 'value');

        $requested = array_values(array_unique(array_intersect(
            array_filter($this->request->array('columns'), is_string(...)),
            $available,
        )));

        return $this->visibleColumns = $requested !== []
            ? $requested
            : $this->defaultTableColumns();
    }

    protected function resolveQuery(): ElementQueryInterface
    {
        if ($this->query !== null) {
            return $this->query;
        }

        $query = app(ElementIndexes::class)->buildQueryState(
            elementType: $this->elementType,
            source: $this->sourceState()[1],
            condition: $this->request->condition(),
            baseCriteria: $this->baseCriteria(),
            criteria: static::RENDER_CONTEXT === ElementSources::CONTEXT_MODAL ? $this->request->criteria() : $this->statusMenuCriteria(),
            // Collapsed subtrees are excluded by the query itself, so a
            // collapsed branch never reaches the client (and never counts
            // toward pagination). Only structure mode collapses anything —
            // honoring the param elsewhere would silently hide flat rows.
            collapsedElementIds: $this->mode() === ElementIndexViewMode::Structure->value
                ? $this->request->collapsedElementIds()
                : [],
        )['query'];

        // Applied on top of the filters, which the user can change, so they can't widen what's selectable
        $this->request->selectionCondition()?->modifyQuery($query);

        // Ahead of the source's own criteria, which shouldn't get to override
        // the site the user picked (the legacy index drops `criteria.siteId`
        // for the same reason).
        $query->siteId($this->siteId());

        $query->status($this->status() ?: ($this->sourceState()[1]['criteria']['status'] ?? null));

        if (($search = $this->search()) !== null && $search !== '') {
            $query->search($search);
        }

        return $this->query = $query;
    }

    /**
     * Includes saved unpublished drafts alongside canonical elements, matching
     * the baseline criteria used by the Craft 5 element index.
     *
     * @return array<string, mixed>
     */
    protected function baseCriteria(): array
    {
        return [
            ...app(ElementIndexes::class)->baseCriteria($this->elementType),
            ...($this->sourceState()[1]['criteria'] ?? []),
        ];
    }

    /**
     * indexData() applies the ordering and table-attribute preparation to the
     * query and returns the shared index variables (structure info, resolved
     * columns, view flags) — the same data that backs the legacy HTML index —
     * so the two indexes stay in sync.
     */
    /** @return array<string, mixed> */
    private function resolveIndexData(): array
    {
        if ($this->indexData !== null) {
            return $this->indexData;
        }

        $query = $this->resolveQuery();
        $viewState = [
            ...$this->viewState(),
            ...$this->indexViewState(),
        ];

        // Bound the query to the requested page before indexData() runs its
        // element fetch, so indexElements() sees the offset/limit it needs —
        // e.g. assets page folders and files together through that method.
        $this->resolvePaginationState();

        // Reset any ordering applied while building the query so the requested
        // sort stays authoritative, then let indexData() apply it.
        if ($viewState['order'] !== null && $this->shouldResetQueryOrder($viewState['order'])) {
            $query->getQuery()->reorder();
        }

        [$sourceKey] = $this->sourceState();

        return $this->indexData = $this->elementType::indexData(
            elementQuery: $query,
            disabledElementIds: $this->request->array('disabledElementIds'),
            viewState: $viewState,
            sourceKey: $sourceKey,
            context: static::RENDER_CONTEXT,
            selectable: true,
            sortable: false,
        );
    }

    /** @return array<string, mixed> */
    protected function indexViewState(): array
    {
        return $this->sourceSettings()->indexViewState();
    }

    protected function shouldResetQueryOrder(string $order): bool
    {
        return $this->sourceSettings()->shouldResetQueryOrder($order);
    }

    /** @return array{perPage: int, page: int, total: int, pageParam: string} */
    private function resolvePaginationState(): array
    {
        if ($this->paginationState !== null) {
            return $this->paginationState;
        }

        [$sourceKey] = $this->sourceState();
        $query = $this->resolveQuery();

        $perPage = $this->sourceSettings()->pageSize;
        $pageParam = Cms::config()->routing->getPageTriggerParam();

        $total = $this->elementType::indexElementCount($query, $sourceKey);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $this->request->integer($pageParam, 1)), $lastPage);

        $query->offset(($page - 1) * $perPage)->limit($perPage);

        return $this->paginationState = [
            'perPage' => $perPage,
            'page' => $page,
            'total' => $total,
            'pageParam' => $pageParam,
        ];
    }

    /**
     * @param  list<ElementInterface>  $elements
     * @return list<ActionItem|array<string, mixed>>
     */
    private function tableRows(array $elements): array
    {
        $attributes = array_values(array_unique(['title', ...$this->resolveVisibleColumns()]));
        $descendantFlags = $this->mode() === ElementIndexViewMode::Structure->value
            ? $this->descendantFlags(array_values($elements))
            : [];

        return array_map(function (ElementInterface $element) use ($attributes, $descendantFlags): array {
            $row = [
                'id' => $this->rowId($element),
                ...$this->baseRowData($element),
                ...$this->structureRowData($element, $descendantFlags[$element->id] ?? false),
                ...$this->inlineRowData($element, $attributes),
            ];
            $cells = collect($attributes)
                ->mapWithKeys(fn (string $attribute): array => [
                    $attribute => $attribute === 'title'
                        ? $this->titleLinkHtml($element)
                        : (string) $element->getAttributeHtml($attribute),
                ])
                ->all();

            // A cell whose attribute shares a name with the row's own data, such as the ID column, which shows a draft's
            // canonical ID, goes under `cells`, so it can't replace the row's ID that selection and actions use.
            $overlappingCells = array_intersect_key($cells, $row);

            return [
                ...$cells,
                ...$row,
                ...($overlappingCells !== [] ? ['cells' => $overlappingCells] : []),
            ];
        }, $elements);
    }

    /** @return array<string, mixed> */
    private function structureRowData(ElementInterface $element, bool $hasDescendants): array
    {
        if ($this->mode() !== ElementIndexViewMode::Structure->value || ! isset($element->level)) {
            return [];
        }

        return [
            'level' => (int) $element->level,
            'hasDescendants' => $hasDescendants,
            'siteId' => $element->siteId,
        ];
    }

    /**
     * @param  list<ElementInterface>  $elements
     * @return array<int, bool>
     */
    private function descendantFlags(array $elements): array
    {
        $baseQuery = $this->resolveIndexData()['elementQuery'] ?? null;
        $collapsedIds = array_map(intval(...), $this->request->collapsedElementIds());
        $flags = [];

        foreach ($elements as $index => $element) {
            if (! isset($element->lft, $element->rgt, $element->level) || $element->rgt <= $element->lft + 1) {
                $flags[$element->id] = false;

                continue;
            }

            $next = $elements[$index + 1] ?? null;

            if ($next !== null && ! in_array($element->isProvisionalDraft ? $element->getCanonicalId() : $element->id, $collapsedIds, true)) {
                $flags[$element->id] = $next->level > $element->level;

                continue;
            }

            $flags[$element->id] = $baseQuery instanceof ElementQueryInterface && (clone $baseQuery)
                ->offset(null)
                ->limit(null)
                ->structureId($element->structureId)
                ->descendantOf($element)
                ->exists();
        }

        return $flags;
    }

    /**
     * Renders a title cell's chip, linked to wherever clicking the element
     * should go.
     *
     * Only the label is the link, so the rest of the chip (its status
     * indicator, say) behaves like the rest of the row.
     */
    protected function titleLinkHtml(ElementInterface $element): string
    {
        $editUrl = $this->editUrl($element);

        if ($editUrl === null) {
            return $this->chipHtml($element);
        }

        return $this->labelLinkedChipHtml($element, $editUrl, 'CpLink', ['bare' => true]);
    }

    /**
     * Renders a title cell's chip with only its label linked, so the rest of the
     * chip (its status indicator, say) behaves like the rest of the row.
     *
     * @param  array<string, mixed>  $attributes  Additional attributes for the label link
     */
    protected function labelLinkedChipHtml(ElementInterface $element, string $url, string $tag = 'a', array $attributes = []): string
    {
        return $this->chipHtml($element, [
            'hyperlink' => true,
            'hyperlinkUrl' => $url,
            'hyperlinkTag' => $tag,
            'hyperlinkAttributes' => $attributes,
        ]);
    }

    /**
     * Renders a title cell's chip.
     *
     * Rendered once per cell: rendering resolves the chip's thumbnail URLs,
     * which can queue transforms or fire `ThumbUrlResolving` handlers.
     *
     * The chip isn't refreshed in place when its element is saved: the index
     * compiles it as a Vue template, and reloads its rows itself.
     *
     * @param  array<string, mixed>  $config  Additional {@see ElementHtml::elementChipHtml()} config
     */
    protected function chipHtml(ElementInterface $element, array $config = []): string
    {
        return app(ElementHtml::class)->elementChipHtml($element, [
            'autoReload' => false,
            'context' => static::RENDER_CONTEXT,
            'renderState' => $this->rowState,
            'appearance' => 'plain',
            'thumbSize' => $this->thumbSize(),
            ...$config,
        ]);
    }

    /**
     * The size of the index's thumbnails, as chosen in the View menu (see the
     * `useElementIndexThumbSize` composable); their chips take a size to suit.
     * Tiles come in every size and default to a card's thumbnail size; table
     * rows stop at that size and default to small.
     */
    protected function thumbSize(): ChipThumbSize
    {
        $thumbs = $this->mode() === ElementIndexViewMode::Thumbs->value;
        $size = ChipThumbSize::tryFrom((string) $this->request->input('thumbSize'));

        if ($size !== null && ($thumbs || in_array($size, [ChipThumbSize::Sm, ChipThumbSize::Md, ChipThumbSize::Lg], true))) {
            return $size;
        }

        return $thumbs ? ChipThumbSize::Lg : ChipThumbSize::Sm;
    }

    /**
     * @param  list<ElementInterface>  $elements
     * @return list<ActionItem|array<string, mixed>>
     */
    private function cardData(array $elements): array
    {
        $elementHtml = app(ElementHtml::class);

        return array_map(function (ElementInterface $element) use ($elementHtml): array {
            $row = $this->baseRowData($element);

            // A per-element `id` is shared across the full card and its parts
            // so the header/body/footer line up if they're recomposed
            // client-side, while staying unique per card.
            $cardConfig = [
                'id' => sprintf('card-%s', mt_rand()),
                'context' => static::RENDER_CONTEXT,
                // Folders (no edit URL) navigate via their own card handler, so
                // don't wrap them in a link that would swallow the click.
                // Trashed elements can't be edited.
                'hyperlink' => ! $element->trashed && $this->editUrl($element) !== null,
                'showEditButton' => false,
                'autoReload' => false,
                'selectable' => false,
                'sortable' => false,
                ...$this->cardConfig($element),
            ];

            return [
                'id' => $this->rowId($element),
                ...$row,
                ...$elementHtml->elementCardData($element, [
                    ...$cardConfig,
                    'renderState' => $this->rowState,
                ]),
            ];
        }, $elements);
    }

    /** @return array<string, mixed> */
    protected function cardConfig(ElementInterface $element): array
    {
        return [];
    }

    /**
     * @param  ElementInterface[]  $elements
     * @return list<ActionItem|array<string, mixed>>
     */
    private function thumbData(array $elements): array
    {
        return array_map(fn (ElementInterface $element): array => [
            'id' => $this->rowId($element),
            ...$this->baseRowData($element),
            'url' => $this->linksToElements() && ! $element->trashed
                ? $this->editUrl($element)
                : null,
            'thumbHtml' => $element->getThumbHtml($this->thumbSize()->pixels() ?? ElementHtml::CHIP_THUMB_SIZE, ImageTransformMode::Fit),
            ...$this->extraThumbData($element),
        ], $elements);
    }

    /**
     * Additional data for an element's thumb. A thumb with no `url` can still
     * link its label, by setting `labelUrl` (and optionally
     * `labelLinkAttributes`).
     *
     * @return array{labelUrl?: string, labelLinkAttributes?: array<string, mixed>}
     */
    protected function extraThumbData(ElementInterface $element): array
    {
        return [];
    }

    /**
     * Adds this index, as it's currently shown, to an element's edit URL as the
     * editor's `returnUrl` param. The index takes its source from the URL alone,
     * so without it the editor would return to the index's first source.
     *
     * Only index screens have a URL worth returning to; a modal or embedded
     * index lives inside another page.
     */
    private function withEditReturnUrl(?string $url): ?string
    {
        // Encrypted once and shared by every row.
        $returnUrl = once(fn (): ?string => static::RENDER_CONTEXT === ElementSources::CONTEXT_INDEX
            ? Crypt::encrypt($this->request->fullUrl())
            : null);

        return $url !== null && $returnUrl !== null ? Url::urlWithParams($url, ['returnUrl' => $returnUrl]) : $url;
    }

    /**
     * A stable, unique row id for the client's table/selection keying. Defaults
     * to the element id; element types with non-element rows (e.g. asset
     * folders, which have no element id) override this to stay collision-free.
     * A provisional draft's row has its canonical element's ID.
     */
    protected function rowId(ElementInterface $element): string|int|null
    {
        return $element->isProvisionalDraft ? $element->getCanonicalId() : $element->id;
    }

    /** @return array<string, mixed> */
    protected function extraRowData(ElementInterface $element): array
    {
        return [];
    }

    /**
     * Capabilities an element type adds to its rows, for bulk actions whose
     * `selectionAttribute` names them.
     *
     * @return array<string, bool>
     */
    protected function extraCapabilities(ElementInterface $element): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    private function baseRowData(ElementInterface $element): array
    {
        $this->rowState = new ElementRenderState($element, static::RENDER_CONTEXT);
        $capabilities = [
            ...$this->rowState->capabilities(),
            ...$this->extraCapabilities($element),
        ];
        if (! $element->trashed && $this->rowState->canView) {
            $this->rowState->indexEditUrl = $this->withEditReturnUrl($this->rowState->cpEditUrl());
        }

        return [
            'label' => $element->getUiLabel(),
            'cpEditUrl' => $this->rowState->indexEditUrl,
            'viewUrl' => $element->getUrl(),
            'capabilities' => $capabilities,
            // So Compare is only offered for two elements with the same field layout.
            ...($capabilities['comparable'] ? ['fieldLayoutId' => $element->getFieldLayout()?->id] : []),
            ...$this->extraRowData($element),
        ];
    }

    /**
     * @param  list<string>  $attributes
     * @return array<string, mixed>
     */
    private function inlineRowData(ElementInterface $element, array $attributes): array
    {
        if (
            static::RENDER_CONTEXT === ElementSources::CONTEXT_MODAL ||
            ($this->viewState()['static'] ?? false) ||
            $element->trashed ||
            ! $this->rowState->canSave()
        ) {
            return [];
        }

        return [
            'inlineEditable' => true,
            ...($this->request->boolean('editable') ? [
                // A provisional draft's inputs are named after the draft, but its row has its canonical element's ID
                'inlineInputId' => $element->id,
                'inlineInputHtml' => collect($attributes)
                    ->mapWithKeys(fn (string $attribute): array => [
                        $attribute => InputNamespace::namespaceInputs(
                            fn (): string => (string) $element->getInlineAttributeInputHtml($attribute),
                            "inline[element-$element->id]".(str_starts_with($attribute, 'field:') || str_starts_with($attribute, 'fieldInstance:') || str_starts_with($attribute, 'contentBlock:') ? '[fields]' : ''),
                        ),
                    ])
                    ->all(),
            ] : []),
        ];
    }

    /**
     * Whether titles and thumbnails link to their elements. A modal's don't,
     * since a click there selects.
     */
    protected function linksToElements(): bool
    {
        return static::RENDER_CONTEXT !== ElementSources::CONTEXT_MODAL;
    }

    /**
     * Returns the element's edit URL, or `null` if the current user may not view it,
     * since its edit page would refuse them.
     */
    protected function editUrl(ElementInterface $element): ?string
    {
        if ($this->rowState?->element === $element) {
            return $this->rowState->indexEditUrl;
        }

        return currentUser()?->can('view', $element) ? $this->withEditReturnUrl($element->getCpEditUrl()) : null;
    }
}
