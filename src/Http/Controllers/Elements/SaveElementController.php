<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Elements;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Exceptions\UnsupportedSiteException;
use CraftCms\Cms\Element\UserInitiatedElementSave;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Http\Controllers\Elements\Concerns\SavesElement;
use CraftCms\Cms\Http\Requests\ElementRequest;
use CraftCms\Cms\Http\Responses\ElementResponse;
use CraftCms\Cms\Site\Sites;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class SaveElementController
{
    use SavesElement;

    public function __construct(
        protected ElementRequest $request,
        private Drafts $drafts,
        private Elements $elements,
        private Sites $sites,
        private UserInitiatedElementSave $userInitiatedElementSave,
    ) {}

    public function store(): Response
    {
        $element = $this->request->element();

        if ($element instanceof Response) {
            return $element;
        }

        if (! $element || $element->getIsDraft() || $element->getIsRevision()) {
            abort(400, 'No element was identified by the request.');
        }

        // Check save permissions before and after applying POST params to the element
        // in case the request was tampered with.
        // (A draft that shares a nested element can't authorize adding it to, or changing it in, a live owner.)
        Gate::authorize('saveWithOwners', $element);

        $this->applyParamsToElement($element);

        Gate::authorize('saveWithOwners', $element);

        try {
            $namespace = $this->request->header('X-Craft-Namespace');
            $actor = $this->request->craftUser();
            abort_if(! $actor, 401);

            $result = $this->userInitiatedElementSave->save(
                element: $element,
                actor: $actor,
                crossSiteValidate: (
                    $namespace === null
                    && $this->sites->isMultiSite()
                    && Gate::check('createDrafts', $element)
                ),
            );
        } catch (LockTimeoutException) {
            abort(500, 'Could not acquire a lock to save the element.');
        }

        $element = $result->element;

        if (! $result->successful) {
            return new ElementResponse()->failure($element, mb_ucfirst(t('Couldn’t save {type}.', [
                'type' => $element::lowerDisplayName(),
            ])));
        }

        return new ElementResponse()->success($element, t('{type} saved.', [
            'type' => $element::displayName(),
        ]), supportsAddAnother: true);
    }

    public function storeForDerivative(): Response
    {
        if (! $this->request->has('newOwnerId')) {
            abort(400, 'No new owner was identified by the request.');
        }

        $element = $this->request->element();

        if (
            ! $element instanceof NestedElementInterface ||
            ! $element->getOwnerId() ||
            ! $element->getIsDraft() ||
            $element->getIsCanonical()
        ) {
            abort(400, 'No element was identified by the request.');
        }

        // Check save permissions before and after applying POST params to the element
        // in case the request was tampered with.
        Gate::authorize('save', $element);

        // Get the new owner and make sure it's a derivative element,
        // and that its canonical element is the nested element's primary owner
        // (look in all sites, since non-localized nested elements like addresses always have the primary site ID,
        // which the owner might not be saved in)
        $newOwnerId = $this->request->integer('newOwnerId');
        $owner = $this->elements->getElementById($newOwnerId, siteId: '*', criteria: [
            'preferSites' => array_values(array_filter([$this->request->integer('siteId'), $element->siteId])),
            'unique' => true,
        ]);

        if (! $owner) {
            abort(400, "Invalid owner ID: $newOwnerId");
        }

        if ($owner->getIsCanonical()) {
            abort(400, 'The owner element must be a derivative.');
        }

        if ($owner->getCanonicalId() !== $element->getPrimaryOwnerId()) {
            // the owner might be a derivative of another canonical element
            $canonicalOwner = $owner->getCanonical();
            if ($canonicalOwner->getCanonicalId() !== $element->getPrimaryOwnerId()) {
                abort(400, 'The canonical owner element must be the primary owner of the nested element.');
            }
        }

        Gate::authorize('save', $owner);

        // Get the old sort order
        $sortOrder = DB::table(Table::ELEMENTS_OWNERS)
            ->where('elementId', $element->id)
            ->where('ownerId', $element->getOwnerId())
            ->value('sortOrder');

        $element->setSortOrder($sortOrder);

        $primaryOwnerId = $element->getPrimaryOwnerId();
        $ownerId = $element->getOwnerId();

        DB::beginTransaction();

        try {
            // Remove existing ownership data for the element within the canonical owner,
            // and for its canonical element within the derivative
            DB::table(Table::ELEMENTS_OWNERS)
                ->where('elementId', $element->id)
                ->where('ownerId', $owner->getCanonicalId())
                ->orWhere(fn (Builder $query) => $query
                    ->where('elementId', $element->getCanonicalId())
                    ->where('ownerId', $owner->id)
                )
                ->delete();

            // Remove existing ownership data for the element within the canonical owner
            DB::table(Table::ELEMENTS_OWNERS)
                ->where('elementId', $element->id)
                ->where('ownerId', $owner->getCanonicalId())
                ->delete();

            // Remove the draft data, but preserve the canonicalId
            $element->setPrimaryOwner($owner);
            $element->setOwner($owner);

            $this->elements->saveElement($element);

            $this->applyParamsToElement($element);

            Gate::authorize('save', $element);

            // Removing its draft data makes the element part of its owners' content, so the request can't change them
            // (a posted primaryOwnerId could otherwise put it in a live owner the derivative doesn't authorize)
            if ($element->getPrimaryOwnerId() !== $owner->id || $element->getOwnerId() !== $owner->id) {
                abort(403, 'The nested element’s owner can’t be changed.');
            }

            // It's also published in any other owner it was saved with, such as a live entry
            // that an earlier draft save gave it as its primary owner
            $otherOwnerIds = DB::table(Table::ELEMENTS_OWNERS)
                ->where('elementId', $element->id)
                ->where('ownerId', '!=', $owner->id)
                ->pluck('ownerId');

            foreach ($otherOwnerIds as $otherOwnerId) {
                $otherOwner = $this->elements->getElementById((int) $otherOwnerId, siteId: '*', criteria: ['unique' => true]);

                if ($otherOwner && ! $otherOwner->getIsDraft() && $otherOwner->getIsCanonical()) {
                    Gate::authorize('saveCanonical', $otherOwner);
                }
            }

            if ($element->enabled && $element->getEnabledForSite()) {
                $element->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
            }

            try {
                $success = $this->elements->saveElement($element);
            } catch (UnsupportedSiteException $e) {
                $element->errors()->add('siteId', $e->getMessage());
                $success = false;
            }

            if (! $success) {
                DB::rollBack();

                // The move to the new owner was rolled back, so the response shouldn't claim it.
                $element->setPrimaryOwnerId($primaryOwnerId);
                $element->setOwnerId($ownerId);

                return new ElementResponse()->failure($element, mb_ucfirst(t('Couldn’t save {type}.', [
                    'type' => $element::lowerDisplayName(),
                ])));
            }

            if ($element->getIsDraft()) {
                $this->drafts->removeDraftData($element);
            }

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return new ElementResponse()->success($element, t('{type} saved.', [
            'type' => $element::displayName(),
        ]));
    }
}
