<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Jobs;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Models\ElementSiteSettings;
use CraftCms\Cms\Element\Operations\ElementWrites;
use CraftCms\Cms\Element\Operations\ResaveMutation;
use CraftCms\Cms\Element\Queries\Contracts\NestedElementQueryInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Queue\BatchedElementJob;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Override;
use Throwable;

/**
 * @since 6.0.0
 */
class ResaveElements extends BatchedElementJob
{
    protected ?string $selectionKey = null;

    protected ?int $lastSiteSettingsId = null;

    protected ?int $lastOwnerId = null;

    protected bool $selectByOwner = false;

    protected ?int $maxSiteSettingsId = null;

    /**
     * Creates a new ResaveElements job.
     *
     * @param  class-string<ElementInterface>  $elementType  The element type to resave.
     * @param  array<string, mixed>  $criteria  The element query criteria.
     * @param  bool  $updateSearchIndex  Whether to update search indexes.
     * @param  string|null  $set  An attribute to set on each element.
     * @param  string|null  $to  The value to set on the attribute.
     * @param  bool  $ifEmpty  Only set if the attribute is empty.
     * @param  bool  $ifInvalid  Only set if the current value is invalid.
     * @param  bool  $touch  Whether to update the dateUpdated timestamp.
     * @param  string[]  $withFields
     * @param  int[]|null  $propagateTo
     */
    public function __construct(
        protected string $elementType,
        protected array $criteria = [],
        public bool $updateSearchIndex = false,
        public array $withFields = [],
        public ?string $set = null,
        public ?string $to = null,
        public bool $toDefault = false,
        public bool $ifEmpty = false,
        public bool $ifInvalid = false,
        public bool $touch = false,
        int $batchSize = 100,
        protected ?string $description = null,
        public ?array $propagateTo = null,
        public ?bool $setEnabledForSite = null,
    ) {
        parent::__construct();

        $this->batchSize = $batchSize;
    }

    #[Override]
    public function handle(): void
    {
        if (isset($this->setEnabledForSite) && $this->selectionKey === null) {
            // A worker can retry even after handle() returns. Leave cleanup to DeleteStaleBulkOpData.
            $key = $this->job?->uuid() ?? (string) Str::uuid();
            $initialized = Cache::lock("resave-selection:$key", $this->timeout)->get(function () use ($key): bool {
                $rows = DB::table(Table::ELEMENTS_RESAVES)->where('key', $key);
                $first = (clone $rows)->first();
                if ($first !== null) {
                    $this->totalItems = $rows->count('siteSettingsId');
                    $this->selectByOwner = $first->ownerId !== null;
                } else {
                    $this->captureSelection($key);
                    // A null site settings ID records an empty selection without matching any site copy.
                    if ($this->totalItems === 0) {
                        $rows->insert(['key' => $key, 'timestamp' => Query::prepareDateForDb(now())]);
                    }
                }

                return true;
            });
            if (! $initialized) {
                $this->release(5);

                return;
            }
            $this->selectionKey = $key;
            // Keep the hydration context without reapplying filters that may no longer match.
            $this->criteria = Arr::only($this->criteria, ['fieldId', 'field', 'ownerId', 'owner', 'trashed']);
        }

        parent::handle();
    }

    private function captureSelection(string $key): void
    {
        $query = $this->getQuery();
        assert($query instanceof ElementQuery);
        if (isset($this->criteria['inReverse'])) {
            $query->inReverse(Env::normalizeBooleanValue($this->criteria['inReverse']) ?? false);
        }
        $selection = $query->orderBy('elements_sites.siteId')
            ->offset($this->queryOffset())->limit($this->queryLimit() ?? PHP_INT_MAX)
            ->toBase();
        // Shared nested elements have one match per owner for the same site settings row.
        $columns = ['siteSettingsId'];
        $this->selectByOwner = ! empty($query->ownerId) && $selection->joinsTable(Table::ELEMENTS_OWNERS.' as elements_owners');
        if ($this->selectByOwner) {
            $columns[] = 'ownerId';
        }
        // Apply ordering and limits before dropping any aliases referenced by ORDER BY.
        $this->totalItems = DB::table(Table::ELEMENTS_RESAVES)->insertUsing(
            [...$columns, 'key', 'timestamp'],
            DB::query()->fromSub($selection, 'selected')->select($columns)
                ->selectRaw('?, ?', [$key, Query::prepareDateForDb(now())]),
        );
    }

    #[Override]
    protected function getQuery(): Builder
    {
        $query = parent::getQuery();
        assert($query instanceof ElementQuery);

        if ($this->selectionKey !== null) {
            $query->limit(null)->offset(null)->unique(false)
                ->site('*')->drafts(null)->provisionalDrafts(null)->revisions(null)
                ->status([$this->elementType::STATUS_ENABLED, $this->elementType::STATUS_DISABLED, $this->elementType::STATUS_ARCHIVED])
                ->join(Table::ELEMENTS_RESAVES.' as resaves', 'resaves.siteSettingsId', 'elements_sites.id')
                ->where('resaves.key', $this->selectionKey)
                // Apply the cursor order after getQuery() overrides. The selection already includes their ordering.
                ->beforeQuery(static fn (ElementQuery $query) => $query->inReverse(false)->reorder('resaves.id'));
            if ($query instanceof NestedElementQueryInterface) {
                $query->allowOwnerDrafts()->allowOwnerRevisions();
            }
            if ($this->selectByOwner) {
                $query->whereColumn('resaves.ownerId', 'elements_owners.ownerId');
            }
            if ($this->lastSiteSettingsId !== null) {
                $query->where('resaves.id', '>', DB::table(Table::ELEMENTS_RESAVES)->select('id')
                    ->where('key', $this->selectionKey)->where('siteSettingsId', $this->lastSiteSettingsId)
                    ->where('ownerId', $this->lastOwnerId));
            }
        } elseif (! isset($this->setEnabledForSite) && (is_iterable($query->siteId) || (is_string($query->siteId) && ! is_numeric($query->siteId)))) {
            // Don't let copies created by an earlier batch displace original matches.
            $this->maxSiteSettingsId ??= (int) ElementSiteSettings::query()->max('id');
            $query->where('elements_sites.id', '<=', $this->maxSiteSettingsId);
        }

        return $query;
    }

    #[Override]
    protected function queryOffset(): int
    {
        return $this->selectionKey === null ? parent::queryOffset() : -$this->itemOffset;
    }

    protected function processElement(ElementInterface $element): void
    {
        if ($this->selectionKey !== null) {
            $this->lastSiteSettingsId = $element->siteSettingsId;
            $this->lastOwnerId = $this->selectByOwner && $element instanceof NestedElementInterface ? $element->getOwnerId() : null;
        }

        // Jobs queued before the site options were added have neither property initialized.
        ResaveMutation::applySiteStatus($element, $this->propagateTo ?? null, $this->setEnabledForSite ?? null);
        if (isset($this->propagateTo)) {
            try {
                app(ElementWrites::class)->propagateToSites($element, $this->propagateTo);
            } catch (Throwable $e) {
                report($e);
            }

            return;
        }

        ResaveMutation::apply(
            $element,
            $this->set,
            $this->to,
            $this->toDefault,
            $this->toDefault && ! $this->set
                ? array_filter(array_map(Fields::getFieldByHandle(...), $this->withFields))
                : [],
            $this->ifEmpty,
            $this->ifInvalid,
        );

        $element->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        $element->resaving = true;

        try {
            Elements::saveElement(
                element: $element,
                updateSearchIndex: $this->updateSearchIndex,
                forceTouch: $this->touch,
                saveContent: true,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    #[Override]
    protected function defaultDescription(): string
    {
        return I18N::prep('Resaving {type}', [
            'type' => $this->elementType::pluralLowerDisplayName(),
        ]);
    }
}
