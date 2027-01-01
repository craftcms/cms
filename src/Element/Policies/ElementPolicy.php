<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Policies;

use BadMethodCallException;
use CraftCms\Cms\Auth\Events\ElementAuthorizing;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Gate;
use ReflectionMethod;
use RuntimeException;

/**
 * @since 6.0.0
 */
#[Scoped]
class ElementPolicy
{
    private const array ABILITIES = [
        'view',
        'save',
        'saveCanonical',
        'saveWithOwners',
        'delete',
        'duplicate',
        'copy',
        'createDrafts',
        'deleteForSite',
        'duplicateAsDraft',
    ];

    private const array ELEMENT_AUTHORIZATION_METHODS = [
        'view' => 'canView',
        'save' => 'canSave',
        'delete' => 'canDelete',
        'duplicate' => 'canDuplicate',
        'copy' => 'canCopy',
        'createDrafts' => 'canCreateDrafts',
        'deleteForSite' => 'canDeleteForSite',
        'duplicateAsDraft' => 'canDuplicateAsDraft',
    ];

    /**
     * Runs before all ability checks.
     * Returns true/false to short-circuit, or null to continue.
     */
    public function before(CraftUser $user, string $ability, mixed $element): ?bool
    {
        if (! $element instanceof ElementInterface) {
            return null;
        }

        // Site authorization (for view, save, and duplicating, which creates content in the element's site)
        if ($this->shouldCheckSiteAuthorization($element)
            && in_array($ability, ['view', 'save', 'duplicate', 'duplicateAsDraft'], true)
            && $this->checkSiteAuthorization($user, $element) === false
        ) {
            return false;
        }

        // Nested element delegation
        $nestedResult = $this->checkNestedElementAuthorization($user, $ability, $element);
        if ($nestedResult !== null) {
            return $nestedResult;
        }

        event($event = new ElementAuthorizing($user, $element, $ability));

        return $event->authorized;
    }

    public function saveCanonical(CraftUser $user, ElementInterface $element): bool
    {
        if ($element->getIsUnpublishedDraft()) {
            $fakeCanonical = clone $element;
            $fakeCanonical->draftId = null;

            return Gate::forUser($user)->check('save', $fakeCanonical)
                && $this->canChangeOwnersContent($user, $fakeCanonical);
        }

        $canonical = $element->getCanonical(true);

        if (! Gate::forUser($user)->check('save', $canonical) || ! $this->canChangeOwnersContent($user, $canonical)) {
            return false;
        }

        // Applying a draft or reverting to a revision gives the canonical element the derivative's owners
        // (a request can set a draft's primaryOwnerId), so check them too
        if ($element->getIsDraft() || $element->getIsRevision()) {
            $published = clone $element;
            $published->draftId = null;
            $published->revisionId = null;

            return $this->canChangeOwnersContent($user, $published);
        }

        return true;
    }

    /**
     * Whether the user can save the element as it is, including the content it will become part of
     * in its owner and primary owner.
     *
     * Unlike `saveCanonical`, this checks the element itself rather than its canonical element,
     * so use it when the element (which may be a derivative) is what gets saved.
     */
    public function saveWithOwners(CraftUser $user, ElementInterface $element): bool
    {
        return Gate::forUser($user)->check('save', $element)
            && $this->canChangeOwnersContent($user, $element);
    }

    /**
     * Drafts share their canonical owner’s nested elements until they’re edited, so a draft the user can save
     * can authorize saving a shared nested element (to edit it within the draft). But saving a nested element
     * whose owner or primary owner is live changes that owner’s content, which needs permission to save it.
     */
    private function canChangeOwnersContent(CraftUser $user, ElementInterface $element): bool
    {
        if (! $element instanceof NestedElementInterface || $element->getIsDraft() || $element->getIsRevision()) {
            return true;
        }

        try {
            // Include every saved owner: one loaded through a draft can also belong to a live owner
            $owners = [$element->getPrimaryOwner(), $element->getOwner(), ...$element->getOwners(['revisions' => false])];
        } catch (RuntimeException) {
            return false;
        }

        $checkedIds = [];

        foreach (array_filter($owners) as $owner) {
            // The owner is usually the primary owner too; checking it again would repeat the recursion
            if (isset($checkedIds[$owner->id])) {
                continue;
            }
            $checkedIds[$owner->id] = true;

            if ($owner->getIsDraft() || ! $owner->getIsCanonical()) {
                // It belongs to a draft (including an unpublished one) or revision
                continue;
            }

            if (! Gate::forUser($user)->check('saveCanonical', $owner)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Default deny for all abilities not explicitly defined.
     *
     * @param  array<mixed>  $arguments
     */
    public function __call(string $method, array $arguments): bool
    {
        if (in_array($method, self::ABILITIES, true)) {
            [$user, $element] = $arguments + [null, null];

            if ($user instanceof CraftUser && $element instanceof ElementInterface && $this->hasCustomElementAuthorizationMethod($element, $method)) {
                return $element->{self::ELEMENT_AUTHORIZATION_METHODS[$method]}($user->asElement());
            }

            return false;
        }

        throw new BadMethodCallException("Method {$method} does not exist.");
    }

    private function hasCustomElementAuthorizationMethod(ElementInterface $element, string $ability): bool
    {
        $method = self::ELEMENT_AUTHORIZATION_METHODS[$ability] ?? null;

        if (! $method || ! method_exists($element, $method)) {
            return false;
        }

        return new ReflectionMethod($element, $method)
            ->getDeclaringClass()
            ->getName() !== Element::class;
    }

    protected function shouldCheckSiteAuthorization(ElementInterface $element): bool
    {
        return Sites::isMultiSite() && $element::isLocalized();
    }

    private function checkSiteAuthorization(CraftUser $user, ElementInterface $element): ?bool
    {
        if (! $siteId = $element->siteId) {
            return null;
        }

        if (! $site = Sites::getSiteById($siteId)) {
            return false;
        }

        return $user->can("editSite:$site->uid");
    }

    private function checkNestedElementAuthorization(
        CraftUser $user,
        string $ability,
        ElementInterface $element,
    ): ?bool {
        if (! $element instanceof NestedElementInterface) {
            return null;
        }

        $field = $element->getField();
        if (! $field instanceof ElementContainerFieldInterface) {
            return null;
        }

        $userElement = $user->asElement();

        return match ($ability) {
            'view', 'copy' => $field->canViewElement($element, $userElement),
            'save' => $this->checkNestedSaveAuthorization($element, $userElement, $field),
            'delete' => $field->canDeleteElement($element, $userElement),
            'duplicate', 'duplicateAsDraft' => $field->canDuplicateElement($element, $userElement),
            'deleteForSite' => $field->canDeleteElementForSite($element, $userElement),
            default => null,
        };
    }

    private function checkNestedSaveAuthorization(
        NestedElementInterface $element,
        User $user,
        ElementContainerFieldInterface $field,
    ): ?bool {
        if (! $authorized = $field->canSaveElement($element, $user)) {
            return $authorized;
        }

        if (! isset($field->layoutElement)) {
            return true;
        }

        if (! $owner = $element->getOwner()) {
            return false;
        }

        return $field->layoutElement->editable($owner);
    }
}
