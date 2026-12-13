<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Jobs;

use CraftCms\Cms\Database\Expressions\OrderByPlaceholderExpression;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Models\ElementSiteSettings;
use CraftCms\Cms\Element\Operations\ElementWrites;
use CraftCms\Cms\Element\Operations\ResaveMutation;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Queue\ArrayBatcher;
use CraftCms\Cms\Queue\BatchedElementJob;
use CraftCms\Cms\Queue\Contracts\Batchable;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Contracts\Database\Query\Builder;
use Override;
use Throwable;

/**
 * @since 6.0.0
 */
class ResaveElements extends BatchedElementJob
{
    /** @var array{int, int}|null */
    private ?array $lastElementSite = null;

    private ?int $maxSiteSettingsId = null;

    /** @var list<int>|null */
    private ?array $orderedSiteSettingsIds = null;

    /** @var array<int, int>|null Sites that matched for the current element before propagation, keyed by site ID. */
    private ?array $remainingSites = null;

    private bool $archived = false;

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
    protected function loadData(): Batchable
    {
        $data = parent::loadData();

        return $this->orderedSiteSettingsIds !== null
            ? new ArrayBatcher($this->orderedSiteSettingsIds)
            : $data;
    }

    #[Override]
    protected function getQuery(): Builder
    {
        $query = parent::getQuery();
        assert($query instanceof ElementQuery);

        if (is_iterable($query->siteId) || (is_string($query->siteId) && ! is_numeric($query->siteId))) {
            // Don't let copies created by an earlier batch displace original matches.
            $this->maxSiteSettingsId ??= (int) ElementSiteSettings::query()->max('id');
            $query->where('elements_sites.id', '<=', $this->maxSiteSettingsId);
        }

        if (! isset($this->setEnabledForSite)) {
            return $query;
        }

        // QueryBatcher owns pagination, including when find() supplies defaults.
        $query->limit(null)->offset(null);
        $orders = array_filter($query->getQuery()->orders ?? [], fn (array $order): bool => ! (($order['column'] ?? null) instanceof OrderByPlaceholderExpression));
        $descending = (array_first($orders)['direction'] ?? 'asc') === 'desc';
        $reverse = $this->isReversed();
        $query->orderBy('elements_sites.siteId')->inReverse($reverse);
        if (! in_array(array_first($orders)['column'] ?? null, ['elements.id', 'id'], true)) {
            // A custom sort can interleave copies of different elements, so an ID cursor can't resume it.
            $this->orderedSiteSettingsIds ??= $query->offset($this->queryOffset())->limit($this->queryLimit())
                ->pluck('elements_sites.id')->all();

            return $query;
        }

        if ($this->lastElementSite === null) {
            if (! $query->unique && isset($this->maxSiteSettingsId) &&
                ($descending || count($orders) > 1 || (isset($this->propagateTo) && $query->status))) {
                $this->remainingSites = [];
            }

            return $query;
        }

        $operator = $descending !== $reverse ? '<' : '>';
        if (! $query->unique && $this->remainingSites === null) {
            $query->getQuery()->whereRowValues(['elements.id', 'elements_sites.siteId'], $operator, $this->lastElementSite);

            return $query;
        }

        if ($this->remainingSites) {
            $pending = (clone $query)->status(null)->archived($this->archived)
                ->where('elements.id', $this->lastElementSite[0])
                ->siteId(array_keys($this->remainingSites));
            if ($pending->exists()) {
                return $pending;
            }

            $this->remainingSites = [];
        }

        return $query->where('elements.id', $operator, $this->lastElementSite[0]);
    }

    private function isReversed(): bool
    {
        return Env::normalizeBooleanValue($this->criteria['inReverse'] ?? false) ?? false;
    }

    #[Override]
    protected function queryOffset(): int
    {
        // Changing a site's status can remove rows from the query. Resume at the cursor instead.
        return $this->lastElementSite === null ? parent::queryOffset() : -$this->itemOffset;
    }

    #[Override]
    protected function processItem(mixed $item): void
    {
        if ($this->orderedSiteSettingsIds === null) {
            parent::processItem($item);

            return;
        }

        $query = parent::getQuery();
        assert($query instanceof ElementQuery);
        $element = $query->offset(null)
            ->status([$this->elementType::STATUS_ENABLED, $this->elementType::STATUS_DISABLED, $this->elementType::STATUS_ARCHIVED])
            ->where('elements_sites.id', $item)->one();
        if ($element !== null) {
            $this->processElement($element);
        }
    }

    protected function processElement(ElementInterface $element): void
    {
        if (isset($this->setEnabledForSite)) {
            // Capture the remaining copies in query order before a save changes their status or sort values.
            if ($this->remainingSites !== null) {
                if (($this->lastElementSite[0] ?? null) !== $element->id) {
                    $query = parent::getQuery();
                    assert($query instanceof ElementQuery);
                    $this->archived = $element->archived;
                    $this->remainingSites = $query->limit(null)->offset(null)
                        ->where('elements.id', $element->id)
                        ->orderBy('elements_sites.siteId')->inReverse($this->isReversed())
                        ->pluck('elements_sites.id', 'elements_sites.siteId')
                        ->skipUntil(fn (int $id, int $siteId): bool => $siteId === $element->siteId)
                        ->skip(1)->take($this->totalItems() - $this->itemOffset - 1)->all();
                } else {
                    unset($this->remainingSites[$element->siteId]);
                }
            }

            $this->lastElementSite = [$element->id, $element->siteId];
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
