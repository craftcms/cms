<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\FieldInterface;
use craft\behaviors\DraftBehavior;
use craft\controllers\ElementsController;
use craft\elements\Address;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Addresses;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Unit tests for ElementsController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.1
 */
class ElementsControllerTest extends TestCase
{
    private Addresses $addressesField;
    private PlainText $textField;
    private EntryType $itemEntryType;
    private Matrix $itemsField;
    private EntryType $groupEntryType;
    private Matrix $groupsField;
    private EntryType $entryType;
    private Section $section;
    private ?string $originalRequestMethod = null;

    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    /**
     * @see https://github.com/craftcms/cms/issues/20413
     */
    public function testSaveNestedAddressForDerivativeInNonPrimarySite(): void
    {
        $elementsService = Craft::$app->getElements();
        $draftsService = Craft::$app->getDrafts();
        $siteId = (int)Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
        $userId = Craft::$app->getUser()->getId();

        // An entry that isn't saved in the primary site, with an address
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'siteId' => $siteId,
            'title' => 'Test Entry',
        ]);
        self::assertTrue($elementsService->saveElement($entry), implode(', ', $entry->getFirstErrors()));

        $address = new Address([
            'fieldId' => $this->addressesField->id,
            'ownerId' => $entry->id,
            'title' => 'Test Address',
            'countryCode' => 'NL',
            'locality' => 'Amsterdam',
            'postalCode' => '1011 AB',
            'addressLine1' => 'Original',
        ]);
        self::assertTrue($elementsService->saveElement($address), implode(', ', $address->getFirstErrors()));

        // Provisional drafts of the entry and address, as the element editors create them
        $entryDraft = $draftsService->createDraft($entry, $userId, provisional: true);
        $addressDraft = $draftsService->createDraft($address, $userId, provisional: true);

        $response = $this->_saveNestedElementForDerivative([
            'elementId' => $address->id,
            'draftId' => $addressDraft->draftId,
            'provisional' => true,
            'siteId' => $siteId,
            'newOwnerId' => $entryDraft->id,
            'addressLine1' => 'Changed',
        ]);
        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));

        // The address is now owned by the entry draft, and the canonical entry’s address is untouched
        $draftAddress = Address::find()->ownerId($entryDraft->id)->status(null)->one();
        self::assertNotNull($draftAddress);
        self::assertSame('Changed', $draftAddress->addressLine1);
        self::assertSame($entryDraft->id, $draftAddress->getPrimaryOwnerId());
        self::assertSame($address->id, $draftAddress->getCanonicalId());
        self::assertSame('Original', Address::find()->id($address->id)->status(null)->one()->addressLine1);
    }

    /**
     * @see https://github.com/craftcms/cms/issues/22189
     */
    public function testSaveDoublyNestedEntryForDerivativeKeepsItOutOfLiveOwner(): void
    {
        $elementsService = Craft::$app->getElements();
        $draftsService = Craft::$app->getDrafts();
        $siteId = (int)Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
        $userId = Craft::$app->getUser()->getId();

        // An entry with a group, which has an item
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'siteId' => $siteId,
            'title' => 'Test Entry',
        ]);
        $entry->setFieldValue('groups', [
            'new1' => [
                'type' => 'group',
                'title' => 'A',
                'fields' => [
                    'items' => [
                        'new1' => ['type' => 'item', 'fields' => ['text' => 'a1']],
                    ],
                ],
            ],
        ]);
        self::assertTrue($elementsService->saveElement($entry), implode(', ', $entry->getFirstErrors()));
        $group = Entry::find()->ownerId($entry->id)->fieldId($this->groupsField->id)->siteId($siteId)->one();
        $item = Entry::find()->ownerId($group->id)->fieldId($this->itemsField->id)->siteId($siteId)->one();

        // A saved draft of the entry
        $entryDraft = $draftsService->createDraft($entry, $userId);

        // Change the group in the draft, as its slideout does
        $groupDraft = $draftsService->createDraft($this->_nestedEntry($group->id, $entryDraft->id, $siteId), $userId, provisional: true);
        $response = $this->_saveNestedElementForDerivative([
            'elementId' => $group->id,
            'draftId' => $groupDraft->draftId,
            'provisional' => true,
            'ownerId' => $entryDraft->id,
            'siteId' => $siteId,
            'newOwnerId' => $entryDraft->id,
            'fields' => ['text' => 'Changed'],
        ]);
        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        $draftGroup = Entry::find()->ownerId($entryDraft->id)->fieldId($this->groupsField->id)->siteId($siteId)->one();
        self::assertSame($group->id, $draftGroup->getCanonicalId());

        // Open the draft’s group again, and change its item
        $draftGroupDraft = $draftsService->createDraft($this->_nestedEntry($draftGroup->id, $entryDraft->id, $siteId), $userId, provisional: true);
        $itemDraft = $draftsService->createDraft($this->_nestedEntry($item->id, $draftGroupDraft->id, $siteId), $userId, provisional: true);
        $response = $this->_saveNestedElementForDerivative([
            'elementId' => $item->id,
            'draftId' => $itemDraft->draftId,
            'provisional' => true,
            'ownerId' => $draftGroupDraft->id,
            'siteId' => $siteId,
            'newOwnerId' => $draftGroupDraft->id,
            'fields' => ['text' => 'a1 draft'],
        ]);
        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));

        // The changed item belongs to the group’s provisional draft, and the live group still only has the original
        $itemTitles = fn (int $ownerId) => Entry::find()
            ->ownerId($ownerId)
            ->fieldId($this->itemsField->id)
            ->siteId($siteId)
            ->status(null)
            ->collect()
            ->map(fn (Entry $entry): mixed => $entry->getFieldValue('text'))
            ->all();
        self::assertSame(['a1 draft'], $itemTitles($draftGroupDraft->id));
        self::assertSame(['a1'], $itemTitles($group->id));
    }

    public function testSaveOmitsNewInvalidNestedElementsFromInvalidNestedElementIds(): void
    {
        $siteId = (int)Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'siteId' => $siteId,
            'title' => 'Test Entry',
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($entry), implode(', ', $entry->getFirstErrors()));

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams([
            'elementId' => $entry->id,
            'siteId' => $siteId,
            'fields' => [
                'testAddresses' => [
                    'new1' => ['countryCode' => 'US'],
                ],
            ],
        ]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new ElementsController('elements', Craft::$app);
        $controller->enableCsrfValidation = false;
        self::assertTrue($controller->beforeAction($controller->createAction('save')));
        $response = $controller->actionSave();
        $this->assertInstanceOf(\yii\web\Response::class, $response);

        self::assertSame(400, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertArrayHasKey('testAddresses', $response->data['errors']);
        self::assertSame([], $response->data['invalidNestedElementIds']);
    }

    /**
     * Returns a nested entry as it's loaded within the given owner.
     */
    private function _nestedEntry(int $id, int $ownerId, int $siteId): Entry
    {
        $entry = Entry::find()->id($id)->ownerId($ownerId)->siteId($siteId)->status(null)->drafts(null)->one();
        self::assertNotNull($entry);
        return $entry;
    }

    private function _saveNestedElementForDerivative(array $bodyParams): Response
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams($bodyParams);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new ElementsController('elements', Craft::$app);
        $controller->enableCsrfValidation = false;
        self::assertTrue($controller->beforeAction($controller->createAction('save-nested-element-for-derivative')));
        $response = $controller->actionSaveNestedElementForDerivative();
        self::assertInstanceOf(Response::class, $response);
        return $response;
    }

    public function testRevertToRevisionWithUnavailableEntryType(): void
    {
        $elementsService = Craft::$app->getElements();
        $siteId = (int)Craft::$app->getSites()->getSiteByHandle('testSite1')->id;

        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'siteId' => $siteId,
            'title' => 'Original Title',
        ]);
        self::assertTrue($elementsService->saveElement($entry), implode(', ', $entry->getFirstErrors()));
        $revisionId = Craft::$app->getRevisions()->createRevision($entry);
        $revision = Entry::find()->id($revisionId)->revisions()->siteId($siteId)->status(null)->one();

        // The section now only offers another entry type, which the entry has switched to
        $newEntryType = new EntryType(['name' => 'New Type', 'handle' => 'newType']);
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($newEntryType));

        try {
            $this->section->setEntryTypes([$newEntryType]);
            self::assertTrue(Craft::$app->getEntries()->saveSection($this->section));

            $entry = Entry::find()->id($entry->id)->siteId($siteId)->status(null)->one();
            $entry->setTypeId($newEntryType->id);
            self::assertTrue($elementsService->saveElement($entry), implode(', ', $entry->getFirstErrors()));

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $request = Craft::$app->getRequest();
            $request->setBodyParams([
                'elementId' => $entry->id,
                'revisionId' => $revision->revisionId,
                'siteId' => $siteId,
            ]);
            $request->getHeaders()->set('Accept', 'application/json');

            $controller = new ElementsController('elements', Craft::$app);
            $controller->enableCsrfValidation = false;
            self::assertTrue($controller->beforeAction($controller->createAction('revert')));
            $response = $controller->actionRevert();

            self::assertSame(400, $response->getStatusCode());
            self::assertSame(
                Craft::t('app', 'This revision’s entry type is no longer available. You can still view it, but not revert to it.'),
                $response->data['message'],
            );

            self::assertSame($newEntryType->id, Entry::find()->id($entry->id)->siteId($siteId)->status(null)->one()->typeId);
        } finally {
            $this->section->setEntryTypes([$this->entryType]);
            Craft::$app->getEntries()->saveSection($this->section);
            Craft::$app->getEntries()->deleteEntryType($newEntryType);
        }
    }

    #[DataProvider('saveResultDataProvider')]
    public function testSaveOmitsEditUrlForUsersWithoutControlPanelAccess(array $fields, int $statusCode): void
    {
        $site = Craft::$app->getSites()->getSiteByHandle('testSite1');
        $author = new User([
            'username' => 'author',
            'email' => 'author@example.com',
            'active' => true,
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($author));
        try {
            Craft::$app->getUserPermissions()->saveUserPermissions($author->id, [
                "editSite:$site->uid",
                "viewEntries:{$this->section->uid}",
                "saveEntries:{$this->section->uid}",
            ]);
            $entry = new Entry([
                'sectionId' => $this->section->id,
                'typeId' => $this->entryType->id,
                'siteId' => $site->id,
                'authorId' => $author->id,
                'title' => 'Test Entry',
            ]);
            self::assertTrue(Craft::$app->getElements()->saveElement($entry), implode(', ', $entry->getFirstErrors()));
            Craft::$app->getUser()->setIdentity($author);
            self::assertFalse($author->can('accessCp'));

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $request = Craft::$app->getRequest();
            $request->setBodyParams([
                'elementId' => $entry->id,
                'siteId' => $site->id,
                'fields' => $fields,
            ]);
            $request->getHeaders()->set('Accept', 'application/json');

            $controller = new ElementsController('elements', Craft::$app);
            $controller->enableCsrfValidation = false;
            self::assertTrue($controller->beforeAction($controller->createAction('save')));
            $response = $controller->actionSave();
            self::assertInstanceOf(Response::class, $response);

            self::assertSame($statusCode, $response->getStatusCode(), (string)json_encode($response->data));
            self::assertSame($entry->id, $response->data['element']['id']);
            self::assertArrayNotHasKey('cpEditUrl', $response->data['element']);
        } finally {
            Craft::$app->getElements()->deleteElement($author, true);
        }
    }

    public static function saveResultDataProvider(): array
    {
        return [
            'success' => [[], 200],
            // A new address without the fields its country requires
            'failure' => [['testAddresses' => ['new1' => ['countryCode' => 'US']]], 400],
        ];
    }

    /**
     * @see https://github.com/craftcms/cms/issues/22423
     */
    public function testBulkDuplicateKeepsDraftsAsDrafts(): void
    {
        $userId = Craft::$app->getUser()->getId();
        $live = $this->_entry('Live');
        $draft = Craft::$app->getDrafts()->createDraft($live, $userId, 'My Draft', 'My notes');
        $draft->setFieldValue('text', 'Draft');
        self::assertTrue(Craft::$app->getElements()->saveElement($draft), implode(', ', $draft->getFirstErrors()));
        $unpublishedDraft = $this->_unpublishedDraft('Unpublished draft');

        $response = $this->_bulkDuplicate([$live, $draft, $unpublishedDraft], [
            'sectionId' => $this->section->id,
            'siteId' => $live->siteId,
        ]);

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        [$newLive, $newDraft, $newUnpublishedDraft] = array_map(
            fn (array $info): Entry => Entry::find()->id($info['id'])->siteId($live->siteId)->status(null)->drafts(null)->one(),
            $response->data['newElements'],
        );

        self::assertSame('Live', $newLive->getFieldValue('text'));
        self::assertFalse($newLive->getIsDraft());
        self::assertSame(Entry::STATUS_LIVE, $newLive->getStatus());

        foreach (['Draft' => $newDraft, 'Unpublished draft' => $newUnpublishedDraft] as $text => $entry) {
            self::assertSame($text, $entry->getFieldValue('text'));
            self::assertTrue($entry->getIsUnpublishedDraft());
            self::assertSame($this->section->id, $entry->sectionId);
            /** @var DraftBehavior $draftBehavior */
            $draftBehavior = $entry->getBehavior('draft');
            self::assertSame('First draft', $draftBehavior->draftName);
            self::assertNull($draftBehavior->draftNotes);
            self::assertSame($userId, $draftBehavior->creatorId);
        }

        // The copied draft is still a draft of the live entry
        $draft = Entry::find()->draftId($draft->draftId)->siteId($live->siteId)->status(null)->one();
        self::assertInstanceOf(Entry::class, $draft);
        self::assertSame($live->id, $draft->getCanonicalId());
    }

    /**
     * A provisional draft gets deleted when it’s duplicated as an unpublished draft, but copying it shouldn’t do that.
     */
    public function testBulkDuplicateKeepsProvisionalDraft(): void
    {
        $live = $this->_entry('Live');
        $draft = Craft::$app->getDrafts()->createDraft($live, Craft::$app->getUser()->getId(), provisional: true);

        $response = $this->_bulkDuplicate([$draft], ['sectionId' => $this->section->id, 'siteId' => $live->siteId]);

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertTrue(Entry::find()->draftId($draft->draftId)->provisionalDrafts()->siteId($live->siteId)->status(null)->exists());
    }

    /**
     * Nested entries shouldn’t be drafts themselves, and Matrix fields wouldn’t show them after they’re pasted.
     */
    public function testBulkDuplicateIntoOwnerDoesNotCreateDrafts(): void
    {
        $owner = $this->_entry('Owner');
        $attributes = ['sectionId' => null, 'typeId' => $this->groupEntryType->id, 'fieldId' => $this->groupsField->id, 'ownerId' => $owner->id];
        $nested = $this->_entry('Nested', $attributes);
        // New nested entries are unpublished drafts until their owner is saved
        $newNested = $this->_unpublishedDraft('New nested', $attributes);

        $newOwner = $this->_unpublishedDraft('New owner');
        $response = $this->_bulkDuplicate([$nested, $newNested], [
            'primaryOwnerId' => $newOwner->id,
            'ownerId' => $newOwner->id,
            'fieldId' => $this->groupsField->id,
            'siteId' => $owner->siteId,
        ]);

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertSame(
            ['Nested', 'New nested'],
            Entry::find()
                ->ownerId($newOwner->id)
                ->siteId($owner->siteId)
                ->status(null)
                ->orderBy(['elements.id' => SORT_ASC])
                ->collect()
                ->map(fn (Entry $entry): mixed => $entry->getFieldValue('text'))
                ->all(),
        );
    }

    /**
     * Users who can’t save live entries should still be able to paste drafts.
     */
    public function testBulkDuplicateDraftWithoutSavePermission(): void
    {
        $site = Craft::$app->getSites()->getSiteByHandle('testSite1');
        $live = $this->_entry('Live');
        $draft = $this->_unpublishedDraft('Draft');
        $user = new User(['username' => 'contributor', 'email' => 'contributor@example.com', 'active' => true]);
        self::assertTrue(Craft::$app->getElements()->saveElement($user));

        try {
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
                'accessCp',
                "editSite:$site->uid",
                "viewEntries:{$this->section->uid}",
                "viewPeerEntries:{$this->section->uid}",
                "viewPeerEntryDrafts:{$this->section->uid}",
                "createEntries:{$this->section->uid}",
            ]);
            Craft::$app->getUser()->setIdentity($user);
            $attributes = ['sectionId' => $this->section->id, 'siteId' => $site->id];

            $response = $this->_bulkDuplicate([$draft], $attributes);
            self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
            self::assertNotNull($response->data['newElements'][0]['draftId']);

            $this->expectException(ForbiddenHttpException::class);
            $this->_bulkDuplicate([$live], $attributes);
        } finally {
            Craft::$app->getElements()->deleteElement($user, true);
        }
    }

    private function _newEntry(string $text, array $attributes): Entry
    {
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'siteId' => Craft::$app->getSites()->getSiteByHandle('testSite1')->id,
            ...$attributes,
        ]);
        $entry->setFieldValue('text', $text);
        return $entry;
    }

    private function _entry(string $text, array $attributes = []): Entry
    {
        $entry = $this->_newEntry($text, $attributes);
        self::assertTrue(Craft::$app->getElements()->saveElement($entry), implode(', ', $entry->getFirstErrors()));
        return $entry;
    }

    private function _unpublishedDraft(string $text, array $attributes = []): Entry
    {
        $entry = $this->_newEntry($text, $attributes);
        self::assertTrue(Craft::$app->getDrafts()->saveElementAsDraft($entry, Craft::$app->getUser()->getId()));
        return $entry;
    }

    /**
     * Pastes elements, with the same params as `Craft.cp.pasteElements()`.
     *
     * @param Entry[] $entries
     */
    private function _bulkDuplicate(array $entries, array $newAttributes): Response
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams([
            'elements' => array_map(fn (Entry $entry): array => [
                'type' => Entry::class,
                'id' => $entry->id,
                'draftId' => $entry->draftId,
                'fieldId' => $entry->fieldId,
                'ownerId' => $entry->ownerId,
                'siteId' => $entry->siteId,
            ], $entries),
            'newAttributes' => $newAttributes,
        ]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new ElementsController('elements', Craft::$app);
        $controller->enableCsrfValidation = false;
        self::assertTrue($controller->beforeAction($controller->createAction('bulk-duplicate')));
        $response = $controller->actionBulkDuplicate();
        self::assertInstanceOf(Response::class, $response);
        return $response;
    }

    protected function _before(): void
    {
        parent::_before();

        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());

        $this->addressesField = new Addresses([
            'name' => 'Test Addresses',
            'handle' => 'testAddresses',
        ]);
        if (!Craft::$app->getFields()->saveField($this->addressesField)) {
            throw new RuntimeException('Could not save Addresses field.');
        }

        $this->textField = new PlainText(['name' => 'Text', 'handle' => 'text']);
        if (!Craft::$app->getFields()->saveField($this->textField)) {
            throw new RuntimeException('Could not save Text field.');
        }

        $this->itemEntryType = new EntryType(['name' => 'Item', 'handle' => 'item']);
        $this->itemEntryType->setFieldLayout($this->_fieldLayout($this->textField));
        if (!Craft::$app->getEntries()->saveEntryType($this->itemEntryType)) {
            throw new RuntimeException('Could not save Item entry type.');
        }

        $this->itemsField = new Matrix(['name' => 'Items', 'handle' => 'items']);
        $this->itemsField->setEntryTypes([$this->itemEntryType]);
        if (!Craft::$app->getFields()->saveField($this->itemsField)) {
            throw new RuntimeException('Could not save Items field.');
        }

        $this->groupEntryType = new EntryType(['name' => 'Group', 'handle' => 'group']);
        $this->groupEntryType->setFieldLayout($this->_fieldLayout($this->textField, $this->itemsField));
        if (!Craft::$app->getEntries()->saveEntryType($this->groupEntryType)) {
            throw new RuntimeException('Could not save Group entry type.');
        }

        $this->groupsField = new Matrix(['name' => 'Groups', 'handle' => 'groups']);
        $this->groupsField->setEntryTypes([$this->groupEntryType]);
        if (!Craft::$app->getFields()->saveField($this->groupsField)) {
            throw new RuntimeException('Could not save Groups field.');
        }

        $this->entryType = new EntryType([
            'name' => 'Test Addresses Owner',
            'handle' => 'testAddressesOwner',
        ]);
        $this->entryType->setFieldLayout($this->_fieldLayout($this->addressesField, $this->groupsField, $this->textField));
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        // Only enabled for a non-primary site
        $this->section = new Section([
            'name' => 'Test Addresses Section',
            'handle' => 'testAddressesSection',
            'type' => Section::TYPE_CHANNEL,
        ]);
        $this->section->setEntryTypes([$this->entryType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getSiteByHandle('testSite1')->id,
                'enabledByDefault' => true,
                'hasUrls' => false,
            ]),
        ]);
        if (!Craft::$app->getEntries()->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getFields()->deleteField($this->addressesField);
        Craft::$app->getFields()->deleteField($this->groupsField);
        Craft::$app->getEntries()->deleteEntryType($this->groupEntryType);
        Craft::$app->getFields()->deleteField($this->itemsField);
        Craft::$app->getEntries()->deleteEntryType($this->itemEntryType);
        Craft::$app->getFields()->deleteField($this->textField);
        Craft::$app->getUser()->logout(false);

        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }

        parent::_after();
    }

    private function _fieldLayout(FieldInterface ...$fields): FieldLayout
    {
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements(array_map(fn (FieldInterface $field): CustomField => new CustomField($field), $fields));
        $fieldLayout->setTabs([$tab]);
        return $fieldLayout;
    }
}
