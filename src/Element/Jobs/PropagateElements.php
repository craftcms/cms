<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Jobs;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Operations\ElementWrites;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Queue\BatchedElementJob;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Typecast;
use Illuminate\Contracts\Database\Query\Builder;
use Override;

/**
 * Propagates elements to other sites.
 *
 * @since 6.0.0
 */
class PropagateElements extends BatchedElementJob
{
    /**
     * The site ID(s) that the elements should be propagated to.
     *
     * If null, elements will be propagated to all supported sites, except the one they were queried in.
     *
     * @var int|int[]|null
     */
    public int|array|null $siteId = null;

    /**
     * Creates a new PropagateElements job.
     *
     * @param  class-string<ElementInterface>  $elementType  The element type to propagate.
     * @param  array<string, mixed>  $criteria  The element criteria.
     * @param  int|int[]|null  $siteId  The site ID(s) to propagate to.
     * @param  bool  $isNewSite  Whether this is for a newly-added site.
     */
    public function __construct(
        protected string $elementType,
        protected array $criteria = [],
        int|array|null $siteId = null,
        public bool $isNewSite = false,
    ) {
        parent::__construct();

        $this->siteId = $siteId !== null
            ? array_map(fn ($id) => $id, Arr::wrap($siteId))
            : null;
    }

    #[Override]
    protected function getQuery(): Builder
    {
        $query = $this->elementType::find()
            ->status(null)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->offset(null)
            ->limit(null)
            ->orderBy('elements.id');

        if (! empty($this->criteria)) {
            Typecast::configure($query, $this->criteria);
        }

        return $query;
    }

    protected function processElement(ElementInterface $element): void
    {
        $element->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        $element->newSiteIds = [];
        $element->isNewSite = $this->isNewSite;
        $supportedSiteIds = array_map(fn ($siteInfo) => $siteInfo['siteId'], ElementHelper::supportedSitesForElement($element));
        $elementSiteIds = $this->siteId !== null ? array_intersect($this->siteId, $supportedSiteIds) : $supportedSiteIds;
        $siteElements = [];

        foreach ($elementSiteIds as $siteId) {
            if ($siteId !== $element->siteId) {
                // Make sure the site element wasn't updated more recently than the main one
                $siteElement = Elements::getElementById($element->id, $element::class, $siteId, [
                    'archived' => $element->archived,
                    'trashed' => null,
                ]);

                if ($siteElement === null || $siteElement->dateUpdated < $element->dateUpdated) {
                    $siteElements[$siteId] = Elements::propagateElement($element, $siteId, $siteElement ?? false);
                }
            }
        }

        // It's now fully duplicated and propagated
        $element->markAsDirty();
        app(ElementWrites::class)->afterPropagate($element, false, $siteElements);
    }

    #[Override]
    protected function defaultDescription(): string
    {
        $totalItems = $this->totalItems();

        return I18N::prep('Propagating {type}', [
            'type' => $totalItems === 1
                ? $this->elementType::lowerDisplayName()
                : $this->elementType::pluralLowerDisplayName(),
        ]);
    }
}
