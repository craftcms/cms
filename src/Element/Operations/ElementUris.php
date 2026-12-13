<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Operations;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Events\ElementSlugAndUriUpdated;
use CraftCms\Cms\Element\Events\ElementSlugAndUriUpdating;
use CraftCms\Cms\Element\Events\SetElementUri;
use CraftCms\Cms\Element\Jobs\UpdateElementSlugsAndUris;
use CraftCms\Cms\Element\Queries\Contracts\NestedElementQueryInterface;
use CraftCms\Cms\Shared\Exceptions\OperationAbortedException;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Query;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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

        $this->elementCaches->deferInvalidations(function () use ($element, $updateOtherSites, $updateDescendants): void {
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

            if ($oldUri !== $element->uri) {
                $this->updateNestedSlugsAndUris($element);
            }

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
                ->one();

            if ($elementInOtherSite) {
                $this->updateElementSlugAndUri($elementInOtherSite, false, false);
            }
        }
    }

    /**
     * Updates the slugs and URIs of the nested elements an element owns in its site, which may build on its URI.
     */
    public function updateNestedSlugsAndUris(ElementInterface $owner): void
    {
        if (! $owner->getIsCanonical()) {
            return;
        }

        $elementTypes = DB::table(Table::ELEMENTS_OWNERS, 'elements_owners')
            ->join(Table::ELEMENTS.' as elements', 'elements.id', '=', 'elements_owners.elementId')
            ->where('elements_owners.ownerId', $owner->id)
            ->distinct()
            ->pluck('elements.type');

        foreach ($elementTypes as $elementType) {
            if (! is_subclass_of($elementType, NestedElementInterface::class) || ! $elementType::hasUris()) {
                continue;
            }

            $query = $elementType::find();

            if (! $query instanceof NestedElementQueryInterface) {
                continue;
            }

            $query
                ->primaryOwnerId($owner->id)
                ->siteId($owner->siteId)
                ->status(null)
                ->offset(null)
                ->limit(null)
                ->cursor()
                ->each(function (ElementInterface $element) use ($owner) {
                    if ($element instanceof NestedElementInterface) {
                        $element->setOwner($owner);
                    }

                    try {
                        $this->updateElementSlugAndUri($element, false, false);
                    } catch (OperationAbortedException $e) {
                        Log::info("Couldn't update slug and URI for element $element->id: {$e->getMessage()}");
                    }
                });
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
