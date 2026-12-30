<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\resolvers\mutations;

use Craft;
use craft\base\Element;
use craft\base\ElementContainerFieldInterface;
use craft\behaviors\DraftBehavior;
use craft\elements\db\EntryQuery;
use craft\elements\Entry as EntryElement;
use craft\gql\base\ElementMutationResolver;
use craft\gql\base\StructureMutationTrait;
use craft\helpers\Gql;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Site;
use Exception;
use GraphQL\Error\Error;
use GraphQL\Type\Definition\ResolveInfo;
use Throwable;
use yii\base\InvalidConfigException;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.5.0
 */
class Entry extends ElementMutationResolver
{
    use StructureMutationTrait;

    protected array $immutableAttributes = ['id', 'uid', 'draftId'];

    /**
     * Save an entry or draft using the passed arguments.
     *
     * @throws Throwable if reasons.
     * @param array<string, mixed> $arguments
     */
    public function saveEntry(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): EntryElement
    {
        $entry = $this->getEntryElement($arguments);

        // If saving an entry for a site and the enabled status is provided, honor it.
        if (array_key_exists('enabled', $arguments)) {
            try {
                $showStatusField = $entry->getType()->showStatusField;
            } catch (InvalidConfigException) {
                $showStatusField = true;
            }

            if ($showStatusField) {
                if (!empty($arguments['siteId'])) {
                    $entry->setEnabledForSite([$arguments['siteId'] => $arguments['enabled']]);
                    // Set the global status to true if it's currently disabled,
                    // and we're enabling entry for a site
                    if ($arguments['enabled'] && !$entry->enabled) {
                        $entry->enabled = $arguments['enabled'];
                    }
                } else {
                    $entry->enabled = $arguments['enabled'];
                }
            }
            unset($arguments['enabled']);
        }

        // If saving an entry the slug is provided, check if we should allow changing it.
        if (array_key_exists('slug', $arguments)) {
            try {
                $showSlugField = $entry->getType()->showSlugField;
            } catch (InvalidConfigException) {
                $showSlugField = true;
            }

            if (!$showSlugField) {
                unset($arguments['slug']);
            }
        }

        // TODO refactor saving draft to its own method in 4.0
        if (array_key_exists('draftId', $arguments)) {
            $entry->setScenario(Element::SCENARIO_ESSENTIALS);
        }

        $canIdentify = !empty($arguments['id']) || !empty($arguments['uid']) || !empty($arguments['draftId']);

        // Authenticated users can only change the authors if they’re allowed to, as in the control panel.
        // Check before populating the entry, because populating custom fields can save nested drafts.
        $user = Gql::getSchemaUser();
        $authorArguments = array_intersect_key($arguments, ['authorId' => true, 'authorIds' => true]);
        if (
            $user &&
            $authorArguments !== [] &&
            isset($entry->sectionId) &&
            !$entry->canChangeAuthor($user)
        ) {
            // Apply the arguments to a copy, the way populateElementWithData() would, to see if they change anything
            $newAuthors = clone $entry;
            foreach ($authorArguments as $argument => $value) {
                $newAuthors->$argument = $value;
            }
            if ($newAuthors->getAuthorIds() !== $entry->getAuthorIds()) {
                throw new Error('Unable to perform the action.');
            }
        }

        $entry = $this->populateElementWithData($entry, $arguments, $resolveInfo);

        if ($entry->fieldId) {
            $ownerId = $entry->getOwnerId();
            if (!$ownerId) {
                throw new Error('Nested entries require an owner.');
            }
            if (!Craft::$app->getElements()->getElementTypeById($ownerId)) {
                throw new Error('No such owner exists');
            }
        }

        if (array_key_exists('asUnpublishedDraft', $arguments) && $arguments['asUnpublishedDraft']) {
            $entry->setScenario(Element::SCENARIO_ESSENTIALS);
            $this->requireUserAuthorization($entry, 'save');
            Craft::$app->getDrafts()->saveElementAsDraft($entry);
        } else {
            $entry = $this->saveElement($entry);
        }

        $this->performStructureOperations($entry, $arguments);

        /** @var EntryQuery $query */
        $query = Craft::$app->getElements()->createElementQuery(EntryElement::class)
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

        return $query->one();
    }

    /**
     * Delete an entry identified by the passed arguments.
     *
     * @throws Throwable if reasons.
     * @param array<string, mixed> $arguments
     */
    public function deleteEntry(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): bool
    {
        $entryId = $arguments['id'];
        $siteId = $arguments['siteId'] ?? null;
        $hardDelete = $arguments['hardDelete'] ?? false;

        if ($siteId) {
            $this->requireAllowedSite($siteId);
        }

        $elementService = Craft::$app->getElements();
        /** @var EntryElement|null $entry */
        $entry = $elementService->getElementById($entryId, EntryElement::class, $siteId);

        if (!$entry) {
            return false;
        }

        $section = $entry->getSection();
        $this->requireSchemaAction("sections.$section->uid", 'delete');
        $this->requireAllowedSitesForElement($entry);
        $this->requireUserAuthorization($entry, 'delete');

        return $elementService->deleteElementById($entryId, hardDelete: $hardDelete);
    }

    /**
     * Create a new draft for the entry ID identified by the arguments
     *
     * @throws Throwable if reasons.
     * @param array<string, mixed> $arguments
     */
    public function createDraft(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        $entryId = $arguments['id'];
        $siteIds = array_map(fn (Site $site): ?int => $site->id, Gql::getAllowedSites());

        if ($siteIds === []) {
            throw new Error('Unable to perform the action.');
        }

        /** @var EntryElement|null $entry */
        $entry = Craft::$app->getElements()->getElementById($entryId, EntryElement::class, array_values($siteIds));

        if (!$entry) {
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

        $draftName = $arguments['name'] ?? '';
        $draftNotes = $arguments['notes'] ?? '';
        $provisional = $arguments['provisional'] ?? false;
        // Authenticated users can only create drafts for themselves
        $creatorId = Gql::getSchemaUser()->id ?? $arguments['creatorId'] ?? null;

        $draft = Craft::$app->getDrafts()->createDraft($entry, $creatorId ?? $entry->getAuthorId(), $draftName, $draftNotes, [], $provisional);

        return $draft->draftId;
    }

    /**
     * Publish a draft identified by the arguments.
     *
     * @throws Throwable if reasons.
     * @param array<string, mixed> $arguments
     */
    public function publishDraft(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): int
    {
        /** @var EntryElement|DraftBehavior|null $draft */
        $draft = Craft::$app->getElements()
            ->createElementQuery(EntryElement::class)
            ->status(null)
            ->provisionalDrafts($arguments['provisional'] ?? false)
            ->draftId($arguments['id'])
            ->one();

        if (!$draft) {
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
        $draft = Craft::$app->getDrafts()->applyDraft($draft);

        return $draft->id;
    }

    /**
     * Get the entry based on the arguments.
     *
     * @throws Exception if reasons
     * @param array<string, mixed> $arguments
     */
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
            $section?->type === Section::TYPE_SINGLE ||
            !empty($arguments['id']) ||
            !empty($arguments['uid']) ||
            !empty($arguments['draftId'])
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

        $elementService = Craft::$app->getElements();

        if ($canIdentify) {
            if (isset($arguments['siteId'])) {
                $siteId = $arguments['siteId'];
            } else {
                $siteId = array_map(fn (Site $site): ?int => $site->id, Gql::getAllowedSites());
                $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
                if (in_array($primarySiteId, $siteId)) {
                    $siteId = $primarySiteId;
                }
            }

            // Prepare the element query
            /** @var EntryQuery $entryQuery */
            $entryQuery = $elementService->createElementQuery(EntryElement::class)->status(null)->siteId($siteId);
            $entryQuery = $this->identifyEntry($entryQuery, $arguments);

            $entry = $entryQuery->one();

            if (!$entry) {
                throw new Error('No such entry exists');
            }
        } else {
            $entry = $elementService->createElement(EntryElement::class);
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
     * Identify the entry element.
     *
     * @param array<string, mixed> $arguments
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
        if (!empty($arguments['draftId'])) {
            $entryQuery->draftId($arguments['draftId']);

            if (array_key_exists('provisional', $arguments)) {
                $entryQuery->provisionalDrafts($arguments['provisional']);
            }
        } elseif ($section?->type === Section::TYPE_SINGLE) {
            $entryQuery->sectionId($section->id)->typeId($entryType->id);
        } elseif (!empty($arguments['uid'])) {
            $entryQuery->uid($arguments['uid']);
        } elseif (!empty($arguments['id'])) {
            $entryQuery->id($arguments['id']);
        } else {
            // Unable to identify, make sure nothing is returned.
            $entryQuery->id(-1);
        }

        return $entryQuery;
    }
}
