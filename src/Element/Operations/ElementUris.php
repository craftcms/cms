<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Operations;

use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Events\ElementSlugAndUriUpdated;
use CraftCms\Cms\Element\Events\ElementSlugAndUriUpdating;
use CraftCms\Cms\Element\Events\SetElementUri;
use CraftCms\Cms\Element\Jobs\UpdateElementSlugsAndUris;
use CraftCms\Cms\Shared\Exceptions\OperationAbortedException;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Query;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;

/**
 * @internal
 *
 * @since 6.0.0
 */
#[Singleton]
readonly class ElementUris
{
    public function __construct(
        private Elements $elements,
        private ElementCaches $elementCaches,
        private CacheInvalidator $cacheInvalidator,
        private Sites $sites,
    ) {}

    /**
     * @throws OperationAbortedException
     */
    public function setElementUri(ElementInterface $element): void
    {
        event($event = new SetElementUri($element));

        if ($event->handled) {
            return;
        }

        ElementHelper::setUniqueUri($element);
    }

    /**
     * @throws OperationAbortedException
     */
    public function updateElementSlugAndUri(
        ElementInterface $element,
        bool $updateOtherSites = true,
        bool $updateDescendants = true,
        bool $queue = false,
    ): void {
        if ($queue) {
            dispatch(new UpdateElementSlugsAndUris(
                $element::class,
                $element->id,
                $element->siteId,
                $updateOtherSites,
                $updateDescendants,
            ));

            return;
        }

        $this->cacheInvalidator->deferInvalidations(function () use ($element, $updateOtherSites, $updateDescendants): void {
            if ($element::hasUris()) {
                $this->setElementUri($element);
            }

            event(new ElementSlugAndUriUpdating($element));

            $row = DB::table(Table::ELEMENTS_SITES)
                ->where('elementId', $element->id)
                ->where('siteId', $element->siteId);
            $oldUri = (clone $row)->value('uri');

            $row->update([
                'slug' => $element->slug,
                'uri' => $element->uri,
                'dateUpdated' => Query::prepareDateForDb(now()),
            ]);

            event(new ElementSlugAndUriUpdated($element, $oldUri));

            $this->elementCaches->invalidateForElement($element);

            if ($updateOtherSites) {
                $this->updateElementSlugAndUriInOtherSites($element);
            }

            if ($updateDescendants) {
                $this->updateDescendantSlugsAndUris($element, $updateOtherSites);
            }
        });
    }

    public function updateElementSlugAndUriInOtherSites(ElementInterface $element): void
    {
        foreach ($this->sites->getAllSiteIds() as $siteId) {
            if ($siteId === $element->siteId) {
                continue;
            }

            $elementInOtherSite = $element->getLocalizedQuery()
                ->siteId($siteId)
                ->status(null)
                ->one();

            if ($elementInOtherSite) {
                $this->updateElementSlugAndUri($elementInOtherSite, false, false);
            }
        }
    }

    public function updateDescendantSlugsAndUris(
        ElementInterface $element,
        bool $updateOtherSites = true,
        bool $queue = false,
    ): void {
        $query = $this->elements->createElementQuery($element::class)
            ->descendantOf($element)
            ->descendantDist(1)
            ->status(null)
            ->siteId($element->siteId);

        if ($queue) {
            $childIds = $query->ids();

            if (! empty($childIds)) {
                dispatch(new UpdateElementSlugsAndUris(
                    elementType: $element::class,
                    elementId: $childIds,
                    siteId: $element->siteId,
                    updateOtherSites: $updateOtherSites,
                    updateDescendants: true,
                ));
            }

            return;
        }

        $query->cursor()->each(fn (ElementInterface $child) => $this->updateElementSlugAndUri(
            element: $child,
            updateOtherSites: $updateOtherSites,
            updateDescendants: true,
            queue: false,
        ));
    }
}
