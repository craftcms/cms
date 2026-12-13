<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\controllers;

use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\PropagationMethod;
use craft\errors\InvalidElementException;
use craft\errors\MutexException;
use craft\errors\UnsupportedSiteException;
use craft\fields\Matrix;
use craft\helpers\ArrayHelper;
use craft\helpers\Cp;
use craft\helpers\DateTimeHelper;
use craft\helpers\ElementHelper;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use Exception;
use Illuminate\Support\Collection;
use Throwable;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\web\ServerErrorHttpException;

/**
 * The EntriesController class is a controller that handles various entry related tasks such as retrieving, saving,
 * swapping between entry types, and deleting entries.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class EntriesController extends BaseEntriesController
{
    /**
     * @since 5.9.0
     */
    public function actionIndex(): Response
    {
        $firstPage = Craft::$app->getElementSources()->getFirstPage(Entry::class);
        $slug = $firstPage ? StringHelper::toKebabCase($firstPage) : 'entries';
        return $this->redirect("content/$slug");
    }

    /**
     * Creates a new unpublished draft and redirects to its edit page.
     *
     * @param string|null $section The section’s handle
     * @throws BadRequestHttpException
     * @throws ForbiddenHttpException
     * @throws ServerErrorHttpException
     */
    public function actionCreate(?string $section = null): ?Response
    {
        if ($section) {
            $sectionHandle = $section;
        } else {
            $sectionHandle = $this->request->getRequiredBodyParam('section');
        }

        $section = Craft::$app->getEntries()->getSectionByHandle($sectionHandle);
        if (!$section) {
            throw new BadRequestHttpException("Invalid section handle: $sectionHandle");
        }

        $sitesService = Craft::$app->getSites();
        $siteId = $this->request->getBodyParam('siteId');

        if ($siteId) {
            $site = $sitesService->getSiteById($siteId);
            if (!$site) {
                throw new BadRequestHttpException("Invalid site ID: $siteId");
            }
        } else {
            $site = Cp::requestedSite();
            if (!$site) {
                throw new ForbiddenHttpException('User not authorized to edit content in any sites.');
            }
        }

        $editableSiteIds = $this->editableSiteIds($section);

        if (!in_array($site->id, $editableSiteIds)) {
            // If there’s more than one possibility and entries doesn’t propagate to all sites, let the user choose
            if (count($editableSiteIds) > 1 && $section->propagationMethod !== PropagationMethod::All) {
                return $this->renderTemplate('_special/sitepicker.twig', [
                    'siteIds' => $editableSiteIds,
                    'baseUrl' => sprintf('%s/new', $section->getCpIndexUri()),
                ]);
            }

            // Go with the first one
            $site = $sitesService->getSiteById($editableSiteIds[0]);
        }

        $user = static::currentUser();

        // Create & populate the draft
        $entry = Craft::createObject(Entry::class);
        $entry->siteId = $site->id;
        $entry->sectionId = $section->id;

        if ($section->maxAuthors !== 0) {
            $entry->setAuthorIds(
                $this->request->getQueryParam('authorIds') ??
                $this->request->getQueryParam('authorId') ??
                $user->id
            );
        }

        // Type
        if (($typeHandle = $this->request->getParam('type')) !== null) {
            $type = ArrayHelper::firstWhere($entry->getAvailableEntryTypes(), 'handle', $typeHandle);
            if ($type === null) {
                throw new BadRequestHttpException("Invalid entry type handle: $typeHandle");
            }
            $entry->typeId = $type->id;
        } else {
            $entry->typeId = $this->request->getParam('typeId') ?? $entry->getAvailableEntryTypes()[0]->id;
        }

        // Status
        if (($status = $this->request->getParam('status')) !== null) {
            $enabled = $status === 'enabled';
        } else {
            // Set the default status based on the section's settings
            /** @var Section_SiteSettings $siteSettings */
            $siteSettings = ArrayHelper::firstWhere($section->getSiteSettings(), 'siteId', $entry->siteId);
            $enabled = $siteSettings->enabledByDefault;
        }
        if (Craft::$app->getIsMultiSite() && count($entry->getSupportedSites()) > 1) {
            $entry->enabled = true;
            $entry->setEnabledForSite($enabled);
        } else {
            $entry->enabled = $enabled;
            $entry->setEnabledForSite(true);
        }

        // Structure parent
        if (
            $section->type === Section::TYPE_STRUCTURE &&
            (int)$section->maxLevels !== 1
        ) {
            // Set the initially selected parent
            $entry->setParentId($this->request->getParam('parentId'));
        }

        // Make sure the user is allowed to create this entry
        if (!Craft::$app->getElements()->canSave($entry, $user)) {
            throw new ForbiddenHttpException('User not authorized to create this entry.');
        }

        // Title & slug
        $entry->title = $this->request->getParam('title');
        $entry->slug = $this->request->getParam('slug');
        if ($entry->title && !$entry->slug) {
            $entry->slug = ElementHelper::generateSlug($entry->title, null, $site->language);
        }
        if (!$entry->slug) {
            $entry->slug = ElementHelper::tempSlug();
        }

        // Post & expiry dates
        if (($postDate = $this->request->getParam('postDate')) !== null) {
            $entry->postDate = DateTimeHelper::toDateTime($postDate);
        }

        if (($expiryDate = $this->request->getParam('expiryDate')) !== null) {
            $entry->expiryDate = DateTimeHelper::toDateTime($expiryDate);
        }

        // Custom fields
        foreach ($entry->getFieldLayout()->getCustomFields() as $field) {
            if (($value = $this->request->getParam($field->handle)) !== null) {
                $entry->setFieldValue($field->handle, $value);
            }
        }

        // Save it
        $entry->setScenario(Element::SCENARIO_ESSENTIALS);
        $success = Craft::$app->getDrafts()->saveElementAsDraft($entry, $user->id, markAsSaved: false);

        if (!$success) {
            return $this->asModelFailure($entry, StringHelper::upperCaseFirst(Craft::t('app', 'Couldn’t create {type}.', [
                'type' => Entry::lowerDisplayName(),
            ])), 'entry');
        }

        // Set its position in the structure if a before/after param was passed
        if ($section->type === Section::TYPE_STRUCTURE) {
            if ($nextId = $this->request->getParam('before')) {
                $nextEntry = Craft::$app->getEntries()->getEntryById($nextId, $site->id, [
                    'structureId' => $section->structureId,
                ]);
                Craft::$app->getStructures()->moveBefore($section->structureId, $entry, $nextEntry);
            } elseif ($prevId = $this->request->getParam('after')) {
                $prevEntry = Craft::$app->getEntries()->getEntryById($prevId, $site->id, [
                    'structureId' => $section->structureId,
                ]);
                Craft::$app->getStructures()->moveAfter($section->structureId, $entry, $prevEntry);
            }
        }

        $editUrl = $entry->getCpEditUrl();

        $response = $this->asModelSuccess($entry, Craft::t('app', '{type} created.', [
            'type' => Entry::displayName(),
        ]), 'entry', array_filter([
            'cpEditUrl' => $this->request->getIsCpRequest() ? $editUrl : null,
        ]));

        if (!$this->request->getAcceptsJson()) {
            $response->redirect(UrlHelper::urlWithParams($editUrl, [
                'fresh' => 1,
            ]));
        }

        return $response;
    }

    /**
     * Saves an entry.
     *
     * @param bool $duplicate Whether the entry should be duplicated
     * @throws ServerErrorHttpException if reasons
     * @throws ForbiddenHttpException
     */
    public function actionSaveEntry(bool $duplicate = false): ?Response
    {
        $this->requirePostRequest();

        $entry = $this->_getEntryModel();
        $entryVariable = $this->request->getValidatedBodyParam('entryVariable') ?? 'entry';
        // Permission enforcement
        $this->enforceSitePermission($entry->getSite());
        $this->enforceEditEntryPermissions($entry, $duplicate);

        $transaction = $duplicate ? Craft::$app->getDb()->beginTransaction() : null;
        $success = false;
        try {
            // Keep track of whether the entry was disabled as a result of duplication
            $forceDisabled = false;

            // If we're duplicating the entry, swap $entry with the duplicate
            if ($duplicate) {
                $source = $entry;
                try {
                    $entry = clone $source;
                    $entry->draftId = null;
                    $entry->isProvisionalDraft = false;
                    $entry = Craft::$app->getElements()->duplicateElement($entry);
                    $forceDisabled = $source->enabled && !$entry->enabled;
                } catch (InvalidElementException $e) {
                    /** @var Entry $clone */
                    $clone = $e->element;

                    if ($this->request->getAcceptsJson()) {
                        return $this->asModelFailure($clone);
                    }

                    // Send the original entry back to the template, with any validation errors on the clone
                    $source->addErrors($clone->getErrors());

                    return $this->asModelFailure(
                        $source,
                        Craft::t('app', 'Couldn’t duplicate {type}.', [
                            'type' => Entry::lowerDisplayName(),
                        ]),
                        'entry'
                    );
                } catch (Throwable $e) {
                    throw new ServerErrorHttpException(Craft::t('app', 'An error occurred when duplicating the entry.'), 0, $e);
                }
            }

            // Populate the entry with post data
            $this->_populateEntryModel($entry);

            $this->enforceEditEntryPermissions($entry, $duplicate);

            if ($forceDisabled) {
                $entry->enabled = false;
            }

            // Save the entry (finally!)
            if ($entry->enabled && $entry->getEnabledForSite()) {
                $entry->setScenario(Element::SCENARIO_LIVE);
            }

            $isNotNew = (bool)$entry->id;
            if ($isNotNew) {
                $lockKey = "entry:$entry->id";
                $mutex = Craft::$app->getMutex();
                if (!$mutex->acquire($lockKey, 15)) {
                    throw new MutexException($lockKey, 'Could not acquire a lock to save the entry.');
                }
            }

            try {
                $success = Craft::$app->getElements()->saveElement($entry);
            } catch (UnsupportedSiteException $e) {
                $entry->addError('siteId', $e->getMessage());
            } finally {
                if ($isNotNew) {
                    $mutex->release($lockKey);
                }
            }

            if (!$success && isset($source)) {
                // Bind the submitted values to the original IDs without creating drafts of shared Matrix entries.
                $canonicalId = $source->getCanonicalId();
                $source->setCanonicalId(null);
                $this->_populateEntryModel($source);
                $source->setCanonicalId($canonicalId);

                // Rebuild inline errors on the nested entries the form will render.
                $attributes = [];
                foreach ($source->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                    if ($field instanceof Matrix && $entry->hasErrors("$field->handle.*")) {
                        $attributes[$field->handle] = "field:$field->handle";
                    }
                }
                $errors = $entry->getErrors();
                if ($attributes) {
                    $source->setScenario($entry->getScenario());
                    $source->validate(array_values($attributes));
                    foreach (array_keys($errors) as $attribute) {
                        $handle = explode('[', $attribute, 2)[0];
                        if (isset($attributes[$handle]) && $source->hasErrors("$handle.*")) {
                            unset($errors[$attribute]);
                        }
                    }
                }
                $source->addErrors($errors);
                $entry = $source;
            }
        } finally {
            if ($transaction) {
                $success ? $transaction->commit() : $transaction->rollBack();
            }
        }

        if (!$success) {
            return $this->asModelFailure(
                $entry,
                Craft::t('app', 'Couldn’t save entry.'),
                $entryVariable
            );
        }

        // See if the user happens to have a provisional entry. If so delete it.
        /** @var Entry|null $provisional */
        $provisional = Entry::find()
            ->provisionalDrafts()
            ->draftOf($entry->id)
            ->draftCreator(static::currentUser())
            ->siteId($entry->siteId)
            ->status(null)
            ->one();

        if ($provisional) {
            Craft::$app->getElements()->deleteElement($provisional, true);
        }

        $data = [];

        if ($this->request->getAcceptsJson()) {
            $data['id'] = $entry->id;
            $data['title'] = $entry->title;
            $data['slug'] = $entry->slug;

            if ($this->request->getIsCpRequest()) {
                $data['cpEditUrl'] = $entry->getCpEditUrl();
            }

            if (($author = $entry->getAuthor()) !== null) {
                $data['authorUsername'] = $author->username;
            }

            $data['dateCreated'] = DateTimeHelper::toIso8601($entry->dateCreated);
            $data['dateUpdated'] = DateTimeHelper::toIso8601($entry->dateUpdated);
            $data['postDate'] = ($entry->postDate ? DateTimeHelper::toIso8601($entry->postDate) : null);

            if ($this->request->getIsCpRequest()) {
                $data['elementHtml'] = Cp::elementChipHtml($entry);
            }
        }

        return $this->asModelSuccess(
            $entry,
            Craft::t('app', '{type} saved.', ['type' => Entry::displayName()]),
            data: $data,
        );
    }

    /**
     * Get sections that we can move selected entries to and return the list html for the modal.
     *
     * @throws BadRequestHttpException
     * @since 5.3.0
     */
    public function actionMoveToSectionModalData(): Response
    {
        $this->requireCpRequest();

        $entryIds = $this->request->getRequiredParam('entryIds');
        $siteId = $this->request->getRequiredParam('siteId');
        $currentSectionUid = $this->request->getRequiredParam('currentSectionUid');

        // get entry types by entry IDs
        $entryTypes = (new Query())
            ->select(['et.id'])
            ->from(['et' => Table::ENTRYTYPES])
            ->leftJoin(['e' => Table::ENTRIES], '[[e.typeId]] = [[et.id]]')
            ->where(['in', 'e.id', $entryIds])
            ->distinct()
            ->all();
        $entryTypes = array_map(fn(array $item): mixed => $item['id'], $entryTypes);

        $user = Craft::$app->getUser()->getIdentity();

        // filter all sections to those that have all the entry types we just got
        $compatibleSections = Collection::make(Craft::$app->getEntries()->getEditableSections())
            ->filter(function(Section $section) use ($entryTypes, $siteId, $currentSectionUid, $user): bool {
                // don't allow moving to a single section
                if ($section->type === Section::TYPE_SINGLE) {
                    return false;
                }

                // limit to the sections available for the site we're doing this for
                if (!isset($section->getSiteSettings()[$siteId])) {
                    return false;
                }

                // exclude section we started this move from
                if ($currentSectionUid !== null && $section->uid === $currentSectionUid) {
                    return false;
                }

                // ensure person can save entries in the section we're moving to
                if (!$user->can("saveEntries:$section->uid")) {
                    return false;
                }

                $sectionEntryTypes = array_map(fn($et) => $et->id, $section->entryTypes);

                return !empty($entryTypes) && empty(array_diff($entryTypes, $sectionEntryTypes));
            })
            ->sortBy(fn(Section $section): string => $section->getUiLabel())
            ->all();

        if (empty($compatibleSections)) {
            $listHtml = Html::tag(
                'p',
                Craft::t('app', 'Couldn’t find any sections that all selected elements could be moved to.'),
                ['class' => 'zilch']
            );
        } else {
            $listHtml = '';
            foreach ($compatibleSections as $section) {
                $listHtml .= Cp::chipHtml($section, [
                    'selectable' => true,
                    'class' => 'fullwidth',
                ]);
            }
        }

        return $this->asJson(['listHtml' => $listHtml]);
    }

    /**
     * Move entries to a new section.
     *
     * @throws BadRequestHttpException
     * @since 5.3.0
     */
    public function actionMoveToSection(): Response
    {
        $this->requireCpRequest();

        $sectionId = $this->request->getRequiredParam('sectionId');
        $entryIds = $this->request->getRequiredParam('entryIds');
        if (empty($entryIds)) {
            throw new BadRequestHttpException('entryIds cannot be empty.');
        }

        $section = Craft::$app->getEntries()->getSectionById($sectionId);
        if (!$section) {
            throw new BadRequestHttpException('Cannot find the section to move the entries to.');
        }

        $this->requirePermission("saveEntries:$section->uid");

        /** @var Entry[] $entries */
        $entries = Entry::find()
            ->id($entryIds)
            ->status(null)
            ->drafts(null)
            ->site('*')
            ->unique()
            ->all();

        if (empty($entries)) {
            throw new BadRequestHttpException('Cannot find the entries to move to the new section.');
        }

        foreach ($entries as $entry) {
            if (!$entry->canMove()) {
                throw new ForbiddenHttpException('User is not authorized to perform this action.');
            }
        }

        $sectionEntryTypeIds = array_map(fn($entryType) => $entryType->id, $section->getEntryTypes());
        $entryTypeIds = array_unique(array_map(fn(Entry $entry) => $entry->typeId, $entries));

        if (!empty(array_diff($entryTypeIds, $sectionEntryTypeIds))) {
            throw new BadRequestHttpException('Not all entries have a type supported by the target section.');
        }

        $errors = [];
        foreach ($entries as $entry) {
            try {
                Craft::$app->getEntries()->moveEntryToSection($entry, $section);
            } catch (Exception|InvalidElementException|UnsupportedSiteException $e) {
                Craft::error('Could not delete move entry to a different section: ' . $e->getMessage(), __METHOD__);
                $errors[] = $e->getMessage();
            }
        }

        if (!empty($errors)) {
            if (count($errors) === count($entries)) {
                return $this->asFailure(Craft::t(
                    'app',
                    'Couldn’t move entries to the “{name}” section.',
                    ['name' => $section->name]
                ));
            }

            return $this->asSuccess(Craft::t(
                'app',
                'Some entries have been moved to the “{name}” section.',
                ['name' => $section->name]
            ));
        }

        return $this->asSuccess(Craft::t(
            'app',
            'Entries have been moved to the “{name}” section.',
            ['name' => $section->name]
        ));
    }

    /**
     * Fetches or creates an Entry.
     *
     * @throws NotFoundHttpException if the requested entry cannot be found
     */
    private function _getEntryModel(): Entry
    {
        $entryId = $this->request->getBodyParam('canonicalId') ?? $this->request->getBodyParam('sourceId') ?? $this->request->getBodyParam('entryId');
        $siteId = $this->request->getBodyParam('siteId');

        if ($entryId) {
            // Is this a provisional draft?
            $provisional = $this->request->getBodyParam('provisional');
            if ($provisional) {
                /** @var Entry|null $entry */
                $entry = Entry::find()
                    ->provisionalDrafts()
                    ->draftOf($entryId)
                    ->draftCreator(static::currentUser())
                    ->siteId($siteId)
                    ->status(null)
                    ->one();

                if ($entry) {
                    return $entry;
                }
            }

            $entry = Craft::$app->getEntries()->getEntryById($entryId, $siteId);

            if ($entry) {
                return $entry;
            }

            throw new NotFoundHttpException('Entry not found');
        }

        // Pass the config into the constructor so they're in place for ensureBehaviors()
        return new Entry(array_filter([
            'sectionId' => $this->request->getRequiredBodyParam('sectionId'),
            'siteId' => $siteId,
        ]));
    }

    /**
     * Populates an Entry with post data.
     */
    private function _populateEntryModel(Entry $entry): void
    {
        // Set the entry attributes, defaulting to the existing values for whatever is missing from the post data
        $entry->setAttributesFromRequest(array_filter([
            'authorIds' => $this->request->getBodyParam('authors') ?? $this->request->getBodyParam('author') ?? $entry->getAuthorId() ?? static::currentUser()->id,
            'expiryDate' => $this->request->getBodyParam('expiryDate'),
            'postDate' => $this->request->getBodyParam('postDate'),
            'slug' => $this->request->getBodyParam('slug'),
            'title' => $this->request->getBodyParam('title'),
            'typeId' => $this->request->getBodyParam('typeId'),
        ], fn($value): bool => $value !== null));

        $enabledForSite = $this->enabledForSiteValue();
        if (is_array($enabledForSite)) {
            // Set the global status to true if it's enabled for *any* sites, or if already enabled.
            $entry->enabled = in_array(true, $enabledForSite, false) || $entry->enabled;
        } else {
            $entry->enabled = (bool)$this->request->getBodyParam('enabled', $entry->enabled);
        }
        $entry->setEnabledForSite($enabledForSite ?? $entry->getEnabledForSite());

        if (!$entry->typeId) {
            // Default to the section's first entry type
            $entry->typeId = $entry->getAvailableEntryTypes()[0]->id;
        }

        // Authors
        if (empty($entry->getAuthorIds()) && !$entry->id) {
            $entry->setAuthor(static::currentUser());
        }

        // Parent
        if (($parentId = $this->request->getBodyParam('parentId')) !== null) {
            $entry->setParentId($parentId);
        }

        // Prevent the last entry type's field layout from being used
        $entry->fieldLayoutId = null;

        // Set the custom field values now that everything that could affect field conditions has been set
        $fieldsLocation = $this->request->getParam('fieldsLocation', 'fields');
        $entry->setFieldValuesFromRequest($fieldsLocation);

        // Is fresh?
        if ($this->request->getBodyParam('isFresh')) {
            $entry->setIsFresh();
        }

        // Revision notes
        $entry->setRevisionNotes($this->request->getBodyParam('notes'));
    }

    /**
     * @since 5.10.0
     */
    public function actionReassignModal(): Response
    {
        $this->requireCpRequest();
        $this->requireAcceptsJson();
        $this->requirePermission('deleteUsers');

        $oldUserIds = $this->request->getRequiredParam('oldUserIds');

        return $this->asCpModal()
            ->action('entries/reassign')
            ->contentHtml(fn(): string =>
                Cp::elementSelectFieldHtml([
                    'label' => Craft::t('app', 'Choose a new author'),
                    'name' => 'newUserId',
                    'elementType' => User::class,
                    'criteria' => [
                        'id' => array_map(fn($id): string => "not $id", $oldUserIds),
                    ],
                    'single' => true,
                ]) .
                implode('', array_map(fn($id) => Html::hiddenInput('oldUserIds[]', $id), $oldUserIds))
            )
            ->submitButtonLabel(Craft::t('app', 'Reassign'));
    }

    /**
     * @since 5.10.0
     */
    public function actionReassign(): Response
    {
        $this->requireCpRequest();
        $this->requireAcceptsJson();
        $this->requirePermission('deleteUsers');

        $oldUserIds = array_map(fn($id): int => (int)$id, $this->request->getRequiredParam('oldUserIds'));
        $newUserId = (int)$this->request->getRequiredBodyParam('newUserId');

        if (!$newUserId) {
            return $this->asFailure(Craft::t('app', 'No new author selected.'));
        }

        $count = Craft::$app->getEntries()->reassignEntries($oldUserIds, $newUserId);

        return $this->asSuccess(Craft::t('app', '{type} reassigned.', [
            'type' => $count === 1 ? Entry::displayName() : Entry::pluralDisplayName(),
        ]));
    }
}
