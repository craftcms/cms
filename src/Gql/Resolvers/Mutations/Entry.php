<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Resolvers\Mutations;

use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Gql\Concerns\PerformsStructureMutations;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\Resolvers\ElementMutationResolver;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Drafts;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use Error;
use GraphQL\Error\Error as GqlError;
use GraphQL\Error\UserError;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Support\Facades\Gate;
use Override;
use Throwable;

use function CraftCms\Cms\craftAuth;

/**
 * @since 6.0.0
 */
class Entry extends ElementMutationResolver
{
    use PerformsStructureMutations;

    #[Override]
    protected array $immutableAttributes = ['id', 'uid', 'draftId'];

    /** @param array<string, mixed> $arguments */
    public function saveEntry(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): EntryElement
    {
        $entry = $this->getEntryElement($arguments);

        // If saving an entry for a site and the enabled status is provided, honor it.
        if (array_key_exists('enabled', $arguments)) {
            try {
                $showStatusField = $entry->getType()->showStatusField;
            } catch (Throwable) {
                $showStatusField = true;
            }

            if ($showStatusField) {
                if (! empty($arguments['siteId'])) {
                    $entry->setEnabledForSite([$arguments['siteId'] => $arguments['enabled']]);
                    // Set the global status to true if it's currently disabled,
                    // and we're enabling entry for a site
                    if ($arguments['enabled'] && ! $entry->enabled) {
                        $entry->enabled = $arguments['enabled'];
                    }
                } else {
                    $entry->enabled = $arguments['enabled'];
                }
            }
            unset($arguments['enabled']);
        }

        // If saving an entry and the postDate is provided, check if we should allow changing it.
        if (array_key_exists('postDate', $arguments)) {
            try {
                $showPostDateField = $entry->getType()->showPostDateField;
            } catch (Throwable) {
                $showPostDateField = true;
            }

            if (! $showPostDateField) {
                unset($arguments['postDate']);
            }
        }

        // If saving an entry and the expiryDate is provided, check if we should allow changing it.
        if (array_key_exists('expiryDate', $arguments)) {
            try {
                $showExpiryDateField = $entry->getType()->showExpiryDateField;
            } catch (Throwable) {
                $showExpiryDateField = true;
            }

            if (! $showExpiryDateField) {
                unset($arguments['expiryDate']);
            }
        }

        // If saving an entry the slug is provided, check if we should allow changing it.
        if (array_key_exists('slug', $arguments)) {
            try {
                $showSlugField = $entry->getType()->showSlugField;
            } catch (Throwable) {
                $showSlugField = true;
            }

            if (! $showSlugField) {
                unset($arguments['slug']);
            }
        }

        // TODO refactor saving draft to its own method in 4.0
        if (array_key_exists('draftId', $arguments)) {
            $entry->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        }

        $canIdentify = ! empty($arguments['id']) || ! empty($arguments['uid']) || ! empty($arguments['draftId']);

        // Authenticated users can only change the authors if they’re allowed to, as in the control panel.
        // Check before populating the entry, because populating custom fields can save nested drafts.
        $user = GqlHelper::getSchemaUser();
        $authorArguments = array_intersect_key($arguments, ['authorId' => true, 'authorIds' => true]);
        if (
            $user &&
            $authorArguments !== [] &&
            isset($entry->sectionId) &&
            ! Gate::forUser($user)->allows('changeAuthor', $entry)
        ) {
            // Apply the arguments to a copy, the way populateElementWithData() would, to see if they change anything
            $newAuthors = clone $entry;
            foreach ($authorArguments as $argument => $value) {
                $newAuthors->{$argument} = $value;
            }
            if ($newAuthors->getAuthorIds() !== $entry->getAuthorIds()) {
                throw new GqlError('Unable to perform the action.');
            }
        }

        $entry = $this->populateElementWithData($entry, $arguments, $resolveInfo);

        if ($entry->fieldId) {
            $ownerId = $entry->getOwnerId();
            if (! $ownerId) {
                throw new UserError('Nested entries require an owner.');
            }
            if (! Elements::getElementTypeById($ownerId)) {
                throw new UserError('No such owner exists');
            }
        }

        if (array_key_exists('asUnpublishedDraft', $arguments) && $arguments['asUnpublishedDraft']) {
            $entry->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
            $this->requireUserAuthorization($entry, 'save');
            Drafts::saveElementAsDraft(
                $entry,
                creatorId: craftAuth()->id(),
                name: $arguments['draftName'] ?? null,
                notes: $arguments['draftNotes'] ?? null,
            );
        } else {
            $entry = $this->saveElement($entry);
        }

        $this->performStructureOperations($entry, $arguments);

        /** @var EntryQuery<EntryElement> $query */
        $query = Elements::createElementQuery(EntryElement::class)
            ->siteId($entry->siteId)
            ->status(null);

        // Refresh data from the DB
        if ($canIdentify) {
            $query = $this->identifyEntry($query, $arguments);
        } else {
            if (array_key_exists('asUnpublishedDraft', $arguments) && $arguments['asUnpublishedDraft']) {
                $query->drafts(null);
            }
            $query->id($entry->id);
        }

        return $query->first();
    }

    /** @param array<string, mixed> $arguments */
    public function deleteEntry(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): bool
    {
        $entryId = $arguments['id'];
        $siteId = $arguments['siteId'] ?? null;
        $hardDelete = $arguments['hardDelete'] ?? false;

        if ($siteId) {
            $this->requireAllowedSite($siteId);
        }

        /** @var EntryElement|null $entry */
        $entry = Elements::getElementById($entryId, EntryElement::class, $siteId);

        if (! $entry) {
            return false;
        }

        $section = $entry->getSection();
        $this->requireSchemaAction("sections.$section->uid", 'delete');
        $this->requireAllowedSitesForElement($entry);
        $this->requireUserAuthorization($entry, 'delete');

        return Elements::deleteElementById($entryId, hardDelete: $hardDelete);
    }

    /** @param array<string, mixed> $arguments */
    public function createDraft(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        $entryId = $arguments['id'];
        $siteIds = array_map(fn (Site $site): ?int => $site->id, GqlHelper::getAllowedSites());

        if (empty($siteIds)) {
            throw new Error('Unable to perform the action.');
        }

        /** @var EntryElement|null $entry */
        $entry = Elements::getElementById($entryId, EntryElement::class, array_values($siteIds));

        if (! $entry) {
            throw new Error('Unable to perform the action.');
        }

        $section = $entry->getSection();
        $field = $entry->getField();

        if ($section) {
            $this->requireSchemaAction("sections.$section->uid", 'save');
        } elseif ($field) {
            $this->requireSchemaAction("nestedentryfields.$field->uid", 'save');
        } else {
            throw new Error('Unable to perform the action.');
        }

        $this->requireUserAuthorization($entry, 'createDrafts');

        return Drafts::createDraft(
            canonical: $entry,
            // Authenticated users can only create drafts for themselves
            creatorId: GqlHelper::getSchemaUser()->id ?? $arguments['creatorId'] ?? $entry->getAuthorId(),
            name: $arguments['name'] ?? '',
            notes: $arguments['notes'] ?? '',
            provisional: $arguments['provisional'] ?? false,
        )->draftId;
    }

    /** @param array<string, mixed> $arguments */
    public function publishDraft(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): int
    {
        /** @var EntryElement|null $draft */
        $draft = Elements::createElementQuery(EntryElement::class)
            ->status(null)
            ->provisionalDrafts($arguments['provisional'] ?? false)
            ->draftId($arguments['id'])
            ->one();

        if (! $draft) {
            throw new Error('Unable to perform the action.');
        }

        $section = $draft->getSection();
        $field = $draft->getField();

        if ($section) {
            $this->requireSchemaAction("sections.$section->uid", 'save');
        } elseif ($field) {
            $this->requireSchemaAction("nestedentryfields.$field->uid", 'save');
        } else {
            throw new Error('Unable to perform the action.');
        }

        // Publishing the draft affects every site its canonical entry is saved in
        $this->requireAllowedSitesForElement($draft);
        $this->requireUserAuthorization($draft, 'save');
        $this->requireUserAuthorization($draft, 'saveCanonical');

        /** @var EntryElement $draft */
        $draft = Drafts::applyDraft($draft);

        return $draft->id;
    }

    /** @param array<string, mixed> $arguments */
    protected function getEntryElement(array $arguments): EntryElement
    {
        if (isset($arguments['siteId'])) {
            $this->requireAllowedSite($arguments['siteId']);
        }

        /** @var Section|null $section */
        $section = $this->getResolutionData('section');
        /** @var ElementContainerFieldInterface|null $field */
        $field = $this->getResolutionData('field');
        /** @var EntryType $entryType */
        $entryType = $this->getResolutionData('entryType');

        // Figure out whether the mutation is about an already saved entry
        $canIdentify = (
            $section?->type === SectionType::Single ||
            ! empty($arguments['id']) ||
            ! empty($arguments['uid']) ||
            ! empty($arguments['draftId'])
        );

        // Check if relevant schema is present
        $action = $canIdentify ? 'save' : 'create';
        if ($section) {
            $this->requireSchemaAction("sections.$section->uid", $action);
        } elseif ($field) {
            $this->requireSchemaAction("nestedentryfields.$field->uid", $action);
        } else {
            throw new Error('Unable to perform the action.');
        }

        if ($canIdentify) {
            if (isset($arguments['siteId'])) {
                $siteId = $arguments['siteId'];
            } else {
                $siteId = array_map(fn (Site $site): ?int => $site->id, GqlHelper::getAllowedSites());
                $primarySiteId = Sites::getPrimarySite()->id;
                if (in_array($primarySiteId, $siteId)) {
                    $siteId = $primarySiteId;
                }
            }

            // Prepare the element query
            /** @var EntryQuery<EntryElement> $entryQuery */
            $entryQuery = Elements::createElementQuery(EntryElement::class)->status(null)->siteId($siteId);
            $entryQuery = $this->identifyEntry($entryQuery, $arguments);

            /** @var EntryElement|null $entry */
            $entry = $entryQuery->one();

            if (! $entry) {
                throw new UserError('No such entry exists');
            }
        } else {
            /** @var EntryElement $entry */
            $entry = Elements::createElement(EntryElement::class);
        }

        // If they are identifying a specific entry, don't allow changing the section/field ID.
        if ($canIdentify) {
            if ($section) {
                if ($entry->sectionId !== $section->id) {
                    throw new Error('Impossible to change the section of an existing entry');
                }
            } elseif ($entry->fieldId !== $field->id) {
                throw new Error('Impossible to change the field of an existing entry');
            }
        }

        $entry->sectionId = $section?->id;
        $entry->fieldId = $field?->id;

        // Null the field layout ID in case the entry type changes.
        if ($entry->getTypeId() !== $entryType->id) {
            $entry->fieldLayoutId = null;
        }

        $entry->setTypeId($entryType->id);

        return $entry;
    }

    /**
     * @param  EntryQuery<EntryElement>  $entryQuery
     * @param  array<string, mixed>  $arguments
     * @return EntryQuery<EntryElement>
     */
    protected function identifyEntry(EntryQuery $entryQuery, array $arguments): EntryQuery
    {
        /** @var Section|null $section */
        $section = $this->getResolutionData('section');
        /** @var ElementContainerFieldInterface|null $field */
        $field = $this->getResolutionData('field');
        /** @var EntryType $entryType */
        $entryType = $this->getResolutionData('entryType');

        if ($field) {
            // nested entries won’t be queried if a field param isn’t set
            $entryQuery->fieldId($field->id);
        }
        if (! empty($arguments['draftId'])) {
            $entryQuery->draftId((int) $arguments['draftId']);

            if (array_key_exists('provisional', $arguments)) {
                $entryQuery->provisionalDrafts($arguments['provisional']);
            }
        } elseif ($section?->type === SectionType::Single) {
            $entryQuery->sectionId($section->id)->typeId($entryType->id);
        } elseif (! empty($arguments['uid'])) {
            $entryQuery->uid($arguments['uid']);
        } elseif (! empty($arguments['id'])) {
            $entryQuery->id($arguments['id']);
        } else {
            // Unable to identify, make sure nothing is returned.
            $entryQuery->id(-1);
        }

        return $entryQuery;
    }
}
