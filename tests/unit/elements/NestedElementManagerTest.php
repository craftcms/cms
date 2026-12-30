<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\elements;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\behaviors\RevisionBehavior;
use craft\db\Table;
use craft\elements\Address;
use craft\elements\db\AddressQuery;
use craft\elements\Entry;
use craft\elements\NestedElementManager;
use craft\elements\User;
use craft\enums\PropagationMethod;
use craft\errors\InvalidElementException;
use craft\gql\resolvers\mutations\Entry as EntryMutationResolver;
use craft\helpers\Gql;
use craft\mutex\Mutex;
use craft\queue\jobs\PruneRevisions;
use craft\services\Drafts;
use craft\services\Elements;
use craft\services\Revisions;
use craft\test\TestCase;
use crafttests\fixtures\NemFieldLayoutFixture;
use crafttests\fixtures\NemSectionFixture;
use crafttests\fixtures\SitesFixture;
use crafttests\fixtures\UserFixture;
use GraphQL\Type\Definition\ResolveInfo;
use UnitTester;

/**
 * Regression tests for historical NestedElementManager bugfixes.
 *
 * Each test guards a specific, previously-shipped bug in how Matrix/Address nested elements are
 * saved, duplicated, propagated across sites, or carried through drafts/revisions.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class NestedElementManagerTest extends TestCase
{
    protected UnitTester $tester;

    protected Elements $elements;
    protected Drafts $drafts;
    protected Revisions $revisions;

    public function _fixtures(): array
    {
        return [
            'sites' => ['class' => SitesFixture::class],
            'nemFieldLayout' => ['class' => NemFieldLayoutFixture::class],
            'nemSection' => ['class' => NemSectionFixture::class],
            'users' => ['class' => UserFixture::class],
        ];
    }

    protected function _before(): void
    {
        parent::_before();
        $this->elements = Craft::$app->getElements();
        $this->drafts = Craft::$app->getDrafts();
        $this->revisions = Craft::$app->getRevisions();
    }

    /**
     * Builds (and optionally saves) an owner entry for the NEM test section/entry type.
     *
     * @param array $matrixValue Raw serialized `nemMatrix` value (`craft\fields\Matrix`'s legacy flat format).
     * @param array<string, int> $attributes Additional attributes to set on the entry.
     */
    private function _makeOwner(array $matrixValue = [], array $attributes = []): Entry
    {
        $entry = new Entry(array_merge([
            'sectionId' => 3000,
            'typeId' => 3000,
            'title' => 'NEM Owner ' . mt_rand(),
            'nemMatrix' => $matrixValue,
        ], $attributes));

        if (!$this->elements->saveElement($entry)) {
            throw new InvalidElementException($entry);
        }

        return $entry;
    }

    /**
     * @return Entry[]
     */
    private function _nestedEntries(Entry $owner): array
    {
        return Entry::find()
            ->ownerId($owner->id)
            ->siteId($owner->siteId)
            ->status(null)
            ->orderBy(['elements_owners.sortOrder' => SORT_ASC])
            ->all();
    }

    // Fixed by c242290 "Fix error": getIsTranslatable() used to call renderObjectTemplate() even
    // when propagationKeyFormat was null, which threw when a Custom-propagation field/attribute
    // hadn't configured a key format yet. (Confirmed: reverting the fix throws a TypeError here.)
    public function testGetIsTranslatableWithCustomPropagationAndNoKeyFormat(): void
    {
        $manager = new NestedElementManager(
            Address::class,
            fn (): AddressQuery => Address::find(),
            [
                'attribute' => 'addresses',
                'propagationMethod' => PropagationMethod::Custom,
                'propagationKeyFormat' => null,
            ],
        );

        $owner = User::find()->username('user1')->one();
        self::assertNotNull($owner);

        // Should not throw, and should report translatable since Custom !== All
        self::assertTrue($manager->getIsTranslatable($owner));
        self::assertTrue($manager->getIsTranslatable(null));
    }

    // Fixed #14494 / "Fixed a bug": getSearchKeywords() (and other read paths) didn't set the owner
    // on the fetched nested elements before using them, and the owner-comparison in
    // setOwnerOnNestedElements() was comparing the element to itself instead of to $owner. (Exercises
    // the same code path as those fixes; reverting them didn't reproduce a failure here in this
    // single-level setup, so treat this as general coverage rather than a proven catch of that exact bug.)
    public function testSearchKeywordsIncludeNestedElementContent(): void
    {
        $owner = $this->_makeOwner([
            'new1' => [
                'type' => 'nemBlock',
                'fields' => ['nemText' => 'FindThisUniqueString'],
            ],
        ]);

        $field = $owner->getFieldLayout()->getFieldByHandle('nemMatrix');
        $this->assertInstanceOf(FieldInterface::class, $field);
        $keywords = $field->getSearchKeywords($owner->getFieldValue('nemMatrix'), $owner);

        self::assertStringContainsString('FindThisUniqueString', $keywords);
    }

    // Fixed last-block deletion (#14303) / 10069e2: `!$query->getCachedResult()` treated an empty
    // (but already-fetched) array as "not fetched yet", so deleting the last nested element and
    // resaving would silently re-query and resurrect it. (Confirmed: reverting to the falsy check
    // makes this test fail.)
    public function testDeletingLastNestedElementStaysDeleted(): void
    {
        $owner = $this->_makeOwner([
            'new1' => [
                'type' => 'nemBlock',
                'fields' => ['nemText' => 'Only block'],
            ],
        ]);
        self::assertCount(1, $this->_nestedEntries($owner));

        // Remove the only block
        $owner->setFieldValue('nemMatrix', []);
        if (!$this->elements->saveElement($owner)) {
            throw new InvalidElementException($owner);
        }
        self::assertCount(0, $this->_nestedEntries($owner));

        // Resave again with no changes - the deleted block must NOT come back
        $owner2 = Entry::find()->id($owner->id)->one();
        $owner2->setFieldValue('nemMatrix', []);
        if (!$this->elements->saveElement($owner2)) {
            throw new InvalidElementException($owner2);
        }
        self::assertCount(0, $this->_nestedEntries($owner2));
    }

    // Fixed #18453 / 966f484: new nested elements had `resaving` copied from the owner, which
    // suppressed NestedElementTrait::saveOwnership() and silently dropped their ownership row.
    // (Confirmed: reverting the fix drops the new block's ownership row.)
    public function testNewNestedElementSurvivesResavingOwner(): void
    {
        $owner = $this->_makeOwner([
            'new1' => [
                'type' => 'nemBlock',
                'fields' => ['nemText' => 'Original block'],
            ],
        ]);

        $originalNestedId = $this->_nestedEntries($owner)[0]->id;

        // Simulate a resave (as craft\services\Elements::resaveElements() would set) while also
        // adding a brand new, not-yet-saved nested block.
        $owner->resaving = true;
        $owner->setFieldValue('nemMatrix', [
            $originalNestedId => ['fields' => ['nemText' => 'Original block']],
            'new2' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Added during resave']],
        ]);
        if (!$this->elements->saveElement($owner)) {
            throw new InvalidElementException($owner);
        }

        $nested = $this->_nestedEntries($owner);
        self::assertCount(2, $nested);
        $added = array_values(array_filter($nested, fn (Entry $e): bool => $e->getFieldValue('nemText') === 'Added during resave'));
        self::assertCount(1, $added);

        // And the new element's ownership row must actually exist in the DB (not just be
        // reachable through an in-memory reference) - this is what `resaving` used to suppress.
        $ownershipRowExists = (new \craft\db\Query())
            ->from(Table::ELEMENTS_OWNERS)
            ->where(['elementId' => $added[0]->id, 'ownerId' => $owner->id])
            ->exists();
        self::assertTrue($ownershipRowExists);
    }

    // Fixed #14111 / e5d6cd8: duplicating an owner element didn't carry the nested elements'
    // sortOrder over, so duplicated Matrix content lost its original ordering. Also covers 3b0ede5's
    // "save as new" (duplicate-as-unpublished-draft) path. (sortOrder is now also preserved via the
    // normal element clone, so reverting e5d6cd8's line alone no longer reproduces a failure here -
    // treat this as general "save as new" duplication coverage.)
    public function testDuplicateEntryPreservesNestedElementSortOrder(): void
    {
        $owner = $this->_makeOwner([
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'First']],
            'new2' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Second']],
            'new3' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Third']],
        ]);

        $duplicate = $this->elements->duplicateElement($owner, [], true, true);
        $nested = $this->_nestedEntries($duplicate);

        self::assertCount(3, $nested);
        self::assertSame(['First', 'Second', 'Third'], array_map(fn (Entry $e): mixed => $e->getFieldValue('nemText'), $nested));

        $this->elements->deleteElement($duplicate, true);
    }

    public function testMutationReturnsNestedDraftsVisibleThroughOwner(): void
    {
        $user = User::find()->username('user1')->one();
        $owner = $this->_makeOwner([
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'First']],
        ], ['authorId' => $user->id]);
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
            'accessCp',
            'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
            'viewEntries:' . $owner->getSection()->uid,
            'saveEntries:' . $owner->getSection()->uid,
        ]);
        $entry = $this->_nestedEntries($owner)[0];
        $draft = $this->drafts->createDraft($entry, $user->id, 'Mine');
        self::assertTrue($this->elements->canView($draft, $user));
        $gql = Craft::$app->getGql();
        $gql->flushCaches();
        $identity = Craft::$app->getUser()->getIdentity();
        Craft::$app->getUser()->setIdentity($user);
        try {
            $result = $gql->executeQuery($gql->getSchemaForUser($user), <<<GQL
mutation {
  saved: save_nemMatrixField_nemBlock_Entry(id: $entry->id, ownerId: $owner->id) {
    drafts { draftName }
  }
}
GQL);
        } finally {
            Craft::$app->getUser()->setIdentity($identity);
        }
        self::assertSame([], $result['errors'] ?? []);
        self::assertSame([['draftName' => 'Mine']], $result['data']['saved']['drafts']);
    }

    public function testPublishingNestedEntryDraftPreservesOrder(): void
    {
        $owner = $this->_makeOwner([
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'First']],
            'new2' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Second']],
        ]);
        [$first, $second] = $this->_nestedEntries($owner);
        Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS, [
            'dateUpdated' => '2020-01-01 00:00:00',
        ], ['id' => $first->id], [], false)->execute();

        $this->tester->mockCraftMethods('gql', ['getActiveSchema' => Gql::createFullAccessSchema()]);
        $resolver = new EntryMutationResolver();
        $info = $this->make(ResolveInfo::class);
        $draftId = $resolver->createDraft(null, ['id' => $first->id], null, $info);
        self::assertSame($first->id, $resolver->publishDraft(null, ['id' => $draftId], null, $info));

        self::assertSame([$first->id, $second->id], array_column($this->_nestedEntries($owner), 'id'));
    }

    // Fixed #17630 / 82839a0: duplicateNestedElements() would choke on nested elements that don't
    // have an ID yet (e.g. still-unsaved elements sitting in an in-memory collection). (Confirmed:
    // reverting the fix throws "Attempting to duplicate an unsaved element.")
    public function testDuplicateNestedElementsIgnoresUnsavedElementsWithoutId(): void
    {
        $owner = $this->_makeOwner([
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Saved block']],
        ]);

        $unsaved = new Entry([
            'typeId' => 3001,
            'fieldId' => $owner->getFieldLayout()->getFieldByHandle('nemMatrix')->id,
        ]);
        self::assertNull($unsaved->id);

        // Seed the field's query with a cached result that includes the unsaved element, the way
        // an in-progress (not-yet-submitted) Matrix edit would leave it.
        $query = $owner->getFieldValue('nemMatrix');
        $query->setCachedResult([...$this->_nestedEntries($owner), $unsaved]);

        $duplicate = $this->elements->duplicateElement($owner);
        $nested = $this->_nestedEntries($duplicate);

        self::assertCount(1, $nested);
        self::assertSame('Saved block', $nested[0]->getFieldValue('nemText'));

        $this->elements->deleteElement($duplicate);
    }

    // Models the #18461 bug report (2726404, 9022194, ea90a03, 3b0ede5, 2344e21): repeatedly
    // editing a nested element inside a draft, then applying the draft, used to churn the nested
    // element's canonical ID instead of keeping it stable. (Reproduces the reported scenario
    // end-to-end and passes against current code; reverting the individual canonicalId/guard lines
    // I could identify from those commits didn't reproduce a failure in this exact setup, so this is
    // best read as a realistic regression scenario for the bug class rather than a proven catch of
    // one specific line - the interaction is deep enough that isolating it further was out of scope.)
    public function testEditingDraftNestedElementRepeatedlyThenApplyingKeepsSameCanonicalId(): void
    {
        // A 2-level-nested structure (owner -> blockA -> blockB), matching the original bug
        // report: Matrix nested inside a Matrix block.
        $owner = $this->_makeOwner([
            'new1' => [
                'type' => 'nemBlock',
                'fields' => [
                    'nemText' => 'A',
                    'nemInnerMatrix' => [
                        'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'v1']],
                    ],
                ],
            ],
        ]);
        $blockA = $this->_nestedEntries($owner)[0];
        $originalNestedId = $this->_nestedEntries($blockA)[0]->id;

        /** @var Entry $draft */
        $draft = $this->drafts->createDraft($owner, 1);
        $draftBlockA = $this->_nestedEntries($draft)[0];

        $draftBlockB = $this->_nestedEntries($draftBlockA)[0];
        $draftBlockA->setFieldValue('nemInnerMatrix', [
            $draftBlockB->id => ['fields' => ['nemText' => 'v2']],
        ]);
        if (!$this->elements->saveElement($draftBlockA)) {
            throw new InvalidElementException($draftBlockA);
        }

        $draftBlockB = $this->_nestedEntries($draftBlockA)[0];
        $draftBlockA->setFieldValue('nemInnerMatrix', [
            $draftBlockB->id => ['fields' => ['nemText' => 'v3']],
        ]);
        if (!$this->elements->saveElement($draftBlockA)) {
            throw new InvalidElementException($draftBlockA);
        }

        $this->drafts->applyDraft($draft);

        $owner = Entry::find()->id($owner->id)->one();
        $blockA = $this->_nestedEntries($owner)[0];
        $finalNested = $this->_nestedEntries($blockA);

        self::assertCount(1, $finalNested);
        self::assertSame($originalNestedId, $finalNested[0]->id);
        self::assertSame('v3', $finalNested[0]->getFieldValue('nemText'));
    }

    // Fixed #20226: "Save as a new draft" from an explicit draft (ElementsController::actionDuplicate()
    // passing the source draft's draftId) produced a new draft with no nested elements, because
    // maintainNestedElements() skipped drafts and expected Drafts::createDraft() to copy them.
    public function testDuplicatingDraftAsNewDraftKeepsNestedElements(): void
    {
        $owner = $this->_makeOwner([
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Shared']],
            'new2' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Original']],
        ]);
        [$canonicalShared, $canonicalEdited] = $this->_nestedEntries($owner);

        /** @var Entry $draft */
        $draft = $this->drafts->createDraft($owner, 1);
        $draft->setFieldValue('nemMatrix', [
            $canonicalShared->id => [],
            $canonicalEdited->id => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Edited']],
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Added']],
        ]);
        if (!$this->elements->saveElement($draft)) {
            throw new InvalidElementException($draft);
        }
        $draft = Entry::find()->id($draft->id)->drafts()->one();
        $draftNested = $this->_nestedEntries($draft);
        $draftAdded = $draftNested[2];

        /** @var Entry $newDraft */
        $newDraft = $this->elements->duplicateElement($draft, [
            'isProvisionalDraft' => false,
            'draftId' => $draft->draftId,
        ], copyModifiedFields: true);
        self::assertNotSame($draft->draftId, $newDraft->draftId);
        self::assertSame($owner->id, $newDraft->getCanonicalId());

        // Discard the source draft so nothing it owns can leak into the new draft
        $this->elements->deleteElement($draft, true);

        $newDraft = Entry::find()->id($newDraft->id)->drafts()->one();
        $newNested = $this->_nestedEntries($newDraft);
        self::assertSame(['Shared', 'Edited', 'Added'], array_map(fn (Entry $e): mixed => $e->getFieldValue('nemText'), $newNested));
        // Unmodified nested entries stay shared with the canonical owner
        self::assertSame($canonicalShared->id, $newNested[0]->id);
        // Modified ones are the new draft's own, still derived from the canonical nested entry
        self::assertSame($newDraft->id, $newNested[1]->getPrimaryOwnerId());
        self::assertSame($canonicalEdited->id, $newNested[1]->getCanonicalId());
        // Entries added in the source draft must not point back at the source draft's copies
        self::assertSame($newDraft->id, $newNested[2]->getPrimaryOwnerId());
        self::assertNotSame($draftAdded->id, $newNested[2]->getCanonicalId());

        $this->drafts->applyDraft($newDraft);

        $owner = Entry::find()->id($owner->id)->one();
        $finalNested = $this->_nestedEntries($owner);
        self::assertSame(['Shared', 'Edited', 'Added'], array_map(fn (Entry $e): mixed => $e->getFieldValue('nemText'), $finalNested));
        self::assertSame($canonicalShared->id, $finalNested[0]->id);
        self::assertSame($canonicalEdited->id, $finalNested[1]->id);
    }

    // #20226 follow-up: the draft’s own nested entries must keep their modified-field tracking when duplicated,
    // or edits to doubly-nested entries get dropped when the new draft is applied.
    public function testDuplicatingDraftAsNewDraftKeepsDoublyNestedEdits(): void
    {
        $owner = $this->_makeOwner([
            'new1' => [
                'type' => 'nemBlock',
                'fields' => [
                    'nemText' => 'A',
                    'nemInnerMatrix' => [
                        'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'v1']],
                    ],
                ],
            ],
        ]);
        $originalInnerId = $this->_nestedEntries($this->_nestedEntries($owner)[0])[0]->id;

        /** @var Entry $draft */
        $draft = $this->drafts->createDraft($owner, 1);
        $blockA = $this->_nestedEntries($draft)[0];
        $draft->setFieldValue('nemMatrix', [
            $blockA->id => [
                'type' => 'nemBlock',
                'fields' => [
                    'nemInnerMatrix' => [
                        $originalInnerId => ['type' => 'nemBlock', 'fields' => ['nemText' => 'v2']],
                    ],
                ],
            ],
        ]);
        if (!$this->elements->saveElement($draft)) {
            throw new InvalidElementException($draft);
        }
        $draft = Entry::find()->id($draft->id)->drafts()->one();

        /** @var Entry $newDraft */
        $newDraft = $this->elements->duplicateElement($draft, [
            'isProvisionalDraft' => false,
            'draftId' => $draft->draftId,
        ], copyModifiedFields: true);
        $this->elements->deleteElement($draft, true);

        $newDraft = Entry::find()->id($newDraft->id)->drafts()->one();
        $this->drafts->applyDraft($newDraft);

        $owner = Entry::find()->id($owner->id)->one();
        $finalInner = $this->_nestedEntries($this->_nestedEntries($owner)[0]);
        self::assertCount(1, $finalInner);
        self::assertSame('v2', $finalInner[0]->getFieldValue('nemText'));
        self::assertSame($originalInnerId, $finalInner[0]->id);
    }

    // Models "fixes an issue where nested content could be lost or overwritten when adding new
    // site" (e2e4698) and d39f1f9: with a Matrix field whose propagation method is more restrictive
    // than its owner, adding a new site to the owner must duplicate the nested elements into that
    // site rather than losing/overwriting content. (e2e4698's specific fix - `in_array($siteId,
    // $newSiteIds)` instead of `!empty($newSiteIds)` - only diverges when a 3rd, unrelated site is
    // also in play; with just one new site added, both are equivalent, so this test currently
    // verifies the overall behavior but doesn't isolate that one line.)
    public function testSavingOwnerWithNewSiteDuplicatesNestedElementsWithoutLosingContent(): void
    {
        $owner = $this->_makeOwner([
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Default site content']],
        ], ['siteId' => 1]);

        self::assertCount(1, $this->_nestedEntries($owner));

        // Simulate the owner becoming available in a new site (as ElementHelper::supportedSitesForElement()
        // + Elements::propagateElement() would trigger via $owner->newSiteIds during propagation)
        $ownerInNewSite = Entry::find()->id($owner->id)->siteId(1000)->status(null)->one();
        self::assertNotNull($ownerInNewSite, 'Owner should have propagated to the new site');

        $ownerInNewSite->newSiteIds = [1000];
        if (!$this->elements->saveElement($ownerInNewSite)) {
            throw new InvalidElementException($ownerInNewSite);
        }

        // Original site content must still be intact
        $defaultSiteNested = $this->_nestedEntries(Entry::find()->id($owner->id)->siteId(1)->status(null)->one());
        self::assertCount(1, $defaultSiteNested);
        self::assertSame('Default site content', $defaultSiteNested[0]->getFieldValue('nemText'));

        // New site must have received its own duplicated copy, not be empty
        $newSiteNested = $this->_nestedEntries(Entry::find()->id($owner->id)->siteId(1000)->status(null)->one());
        self::assertCount(1, $newSiteNested);
        self::assertSame('Default site content', $newSiteNested[0]->getFieldValue('nemText'));
        self::assertNotSame($defaultSiteNested[0]->id, $newSiteNested[0]->id);
    }

    // Fixed #18281: adding a site to a draft whose unchanged top-level Matrix entry is still shared
    // with the canonical owner used to throw "Attempting to duplicate an element in an unsupported
    // site." The top-level entry propagated to the new site, but was then re-fetched there without
    // its owner context, so it fell back to its primary (canonical) owner, which doesn't exist in
    // that site, and duplicating its own non-propagating nested entries into the site failed.
    public function testAddingSiteToDraftDuplicatesDoublyNestedElements(): void
    {
        $owner = new Entry([
            'sectionId' => 3001,
            'typeId' => 3002,
            'siteId' => 1,
            'title' => 'NEM Owner ' . mt_rand(),
        ]);
        $owner->setFieldValue('nemPropagatingMatrix', [
            'new1' => [
                'type' => 'nemBlock',
                'fields' => [
                    'nemText' => 'Top level',
                    'nemInnerMatrix' => [
                        'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Nested']],
                    ],
                ],
            ],
        ]);
        if (!$this->elements->saveElement($owner)) {
            throw new InvalidElementException($owner);
        }

        self::assertNull(Entry::find()->id($owner->id)->siteId(1000)->status(null)->one());
        $topLevel = $this->_nestedEntries($owner)[0];
        $nested = $this->_nestedEntries($topLevel)[0];

        /** @var Entry $draft */
        $draft = $this->drafts->createDraft($owner, 1);
        $draft->setEnabledForSite([1 => true, 1000 => true]);
        if (!$this->elements->saveElement($draft)) {
            throw new InvalidElementException($draft);
        }

        $draftInNewSite = Entry::find()->draftId($draft->draftId)->siteId(1000)->status(null)->one();
        self::assertNotNull($draftInNewSite, 'Draft should have propagated to the new site');

        $newSiteTopLevel = $this->_nestedEntries($draftInNewSite);
        self::assertCount(1, $newSiteTopLevel);
        self::assertSame($topLevel->id, $newSiteTopLevel[0]->id);

        $newSiteNested = $this->_nestedEntries($newSiteTopLevel[0]);
        self::assertCount(1, $newSiteNested);
        self::assertSame('Nested', $newSiteNested[0]->getFieldValue('nemText'));
        self::assertNotSame($nested->id, $newSiteNested[0]->id);
    }

    // Models the scenario behind "Avoid internal server error - SQLSTATE Integrity constraint
    // violation on elements_owners" (a11e6d1), "Fix nested element deletion bug when restoring a
    // revision" (#18950 / 5f0dff9), and "Fix another nested element deletion bug" (011db82):
    // reverting to an old revision whose nested element ownership row might already exist must not
    // throw, and must restore the nested content. (Verifiably exercises revert-to-revision +
    // nested-element restoration end-to-end; reverting a11e6d1's specific upsert-vs-insert line
    // didn't reproduce a constraint violation in this exact setup, so treat this as general coverage
    // of the revert-to-revision path rather than a proven catch of that one line.)
    public function testRestoringOldRevisionRestoresNestedElementWithoutIntegrityError(): void
    {
        $owner = $this->_makeOwner([
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Revision 1 content']],
        ]);

        sleep(1);
        $v1 = Entry::find()
            ->revisionOf($owner)
            ->siteId($owner->siteId)
            ->status(null)
            ->orderBy(['num' => SORT_DESC])
            ->one();
        self::assertNotNull($v1);

        // Remove the nested block and save again, creating a second revision without it
        $owner->setFieldValue('nemMatrix', []);
        if (!$this->elements->saveElement($owner)) {
            throw new InvalidElementException($owner);
        }
        self::assertCount(0, $this->_nestedEntries($owner));

        // Reverting to the first revision must not throw, and must bring the nested block back
        $this->revisions->revertToRevision($v1, 1);

        $owner = Entry::find()->id($owner->id)->one();
        $restoredNested = $this->_nestedEntries($owner);
        self::assertCount(1, $restoredNested);
        self::assertSame('Revision 1 content', $restoredNested[0]->getFieldValue('nemText'));
    }

    // Fixed #20042: when pruning revisions, deleteNestedElements() only looked for nested element
    // revisions in the owner's own site, because the Matrix query factory resets the query's site
    // to the owner's. Nested revisions in other sites weren't reassigned to a newer revision that
    // still used them, and were hard-deleted along with the pruned revision.
    public function testPruningRevisionsKeepsOtherSitesNestedElementsUsedByNewerRevisions(): void
    {
        $owner = $this->_makeOwner([
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Site 1 v1']],
        ], ['siteId' => 1]);

        // Give the other site its own content, then only edit the primary site
        sleep(1);
        $ownerInSite2 = Entry::find()->id($owner->id)->siteId(1000)->status(null)->one();
        $ownerInSite2->setFieldValue('nemMatrix', [
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Site 2 content']],
        ]);
        if (!$this->elements->saveElement($ownerInSite2)) {
            throw new InvalidElementException($ownerInSite2);
        }

        foreach (['Site 1 v2', 'Site 1 v3'] as $text) {
            sleep(1);
            $owner = Entry::find()->id($owner->id)->siteId(1)->status(null)->one();
            $owner->setFieldValue('nemMatrix', [
                'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => $text]],
            ]);
            if (!$this->elements->saveElement($owner)) {
                throw new InvalidElementException($owner);
            }
        }

        // Prune down to the two newest revisions, which both still use the other site's nested revision
        (new PruneRevisions([
            'elementType' => Entry::class,
            'canonicalId' => $owner->id,
            'siteId' => 1,
            'maxRevisions' => 2,
        ]))->execute(Craft::$app->getQueue());

        $revisions = Entry::find()
            ->revisionOf($owner)
            ->siteId(1000)
            ->status(null)
            ->orderBy(['num' => SORT_ASC])
            ->all();
        self::assertCount(2, $revisions);

        /** @var RevisionBehavior|ElementInterface $revision */
        foreach ($revisions as $revision) {
            $nested = $revision->getFieldValue('nemMatrix')->status(null)->all();
            self::assertCount(1, $nested, "Revision $revision->revisionNum lost the other site's nested elements");
            self::assertSame('Site 2 content', $nested[0]->getFieldValue('nemText'));
        }
    }

    // Fixed #20838: when a non-propagating Matrix field was required, maintainNestedElements() always
    // saved the nested elements rather than merging canonical changes, even though the owner's
    // propagateRequired flag wasn't set. Merging canonical changes into a draft created before
    // another site's nested entry was replaced copied the current site's nested entries to that
    // site, and applying the draft then deleted the other site's live nested entry.
    public function testMergingCanonicalChangesWithRequiredFieldKeepsOtherSitesNestedElements(): void
    {
        $layoutElement = Craft::$app->getEntries()->getEntryTypeById(3000)
            ->getFieldLayout()
            ->getFieldByHandle('nemMatrix')
            ->layoutElement;
        $layoutElement->required = true;

        try {
            $owner = $this->_makeOwner([
                'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Site 1 block']],
            ], ['siteId' => 1]);

            $ownerInSite2 = Entry::find()->id($owner->id)->siteId(1000)->status(null)->one();
            $ownerInSite2->setFieldValue('nemMatrix', [
                'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Site 2 block']],
            ]);
            if (!$this->elements->saveElement($ownerInSite2)) {
                throw new InvalidElementException($ownerInSite2);
            }

            /** @var Entry $draft */
            $draft = $this->drafts->createDraft($owner, 1, provisional: true);

            // Replace the other site's block on the canonical entry after the draft was created
            sleep(1);
            $ownerInSite2 = Entry::find()->id($owner->id)->siteId(1000)->status(null)->one();
            $ownerInSite2->setFieldValue('nemMatrix', [
                'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'New site 2 block']],
            ]);
            if (!$this->elements->saveElement($ownerInSite2)) {
                throw new InvalidElementException($ownerInSite2);
            }
            $site2Block = $this->_nestedEntries($ownerInSite2)[0];

            $draft = Entry::find()->id($draft->id)->siteId(1)->drafts()->provisionalDrafts()->status(null)->one();
            $this->elements->mergeCanonicalChanges($draft);

            $draftInSite2 = Entry::find()->id($draft->id)->siteId(1000)->drafts()->provisionalDrafts()->status(null)->one();
            $draftSite2Blocks = $this->_nestedEntries($draftInSite2);
            self::assertCount(1, $draftSite2Blocks);
            self::assertSame($site2Block->id, $draftSite2Blocks[0]->id);

            $draft = Entry::find()->id($draft->id)->siteId(1)->drafts()->provisionalDrafts()->status(null)->one();
            $this->drafts->applyDraft($draft);

            $site2Blocks = $this->_nestedEntries(Entry::find()->id($owner->id)->siteId(1000)->status(null)->one());
            self::assertCount(1, $site2Blocks);
            self::assertSame($site2Block->id, $site2Blocks[0]->id);
            self::assertSame('New site 2 block', $site2Blocks[0]->getFieldValue('nemText'));
        } finally {
            $layoutElement->required = false;
        }
    }

    // Fixed #22192: restoreNestedElements() queried every site with the owner in the restored site,
    // and the Matrix query factory scopes the query to its owner's site, so a non-propagating
    // field only got back the restored site's nested elements.
    #[DataProvider('archivedOwnerDataProvider')]
    public function testRestoringOwnerRestoresEachSitesNestedElements(bool $archived): void
    {
        $owner = $this->_makeOwner([
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Site 1 block']],
        ], ['siteId' => 1]);

        $ownerInSite2 = Entry::find()->id($owner->id)->siteId(1000)->status(null)->one();
        $ownerInSite2->setFieldValue('nemMatrix', [
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Site 2 block']],
        ]);
        if (!$this->elements->saveElement($ownerInSite2)) {
            throw new InvalidElementException($ownerInSite2);
        }

        Craft::$app->getDb()->createCommand()
            ->update(Table::ELEMENTS, ['archived' => $archived], ['id' => $owner->id])
            ->execute();

        $this->elements->deleteElement(Entry::find()->id($owner->id)->siteId(1)->status(null)->archived($archived)->one());
        $trashedOwner = Entry::find()->id($owner->id)->siteId(1000)->status(null)->archived($archived)->trashed()->one();
        self::assertTrue($this->elements->restoreElement($trashedOwner));

        foreach ([1 => 'Site 1 block', 1000 => 'Site 2 block'] as $siteId => $text) {
            $siteOwner = Entry::find()->id($owner->id)->siteId($siteId)->status(null)->archived($archived)->one();
            $nested = $this->_nestedEntries($siteOwner);
            self::assertCount(1, $nested, "Site $siteId didn't get its nested elements back");
            self::assertSame($text, $nested[0]->getFieldValue('nemText'));
        }
    }

    // Deleting an archived owner skipped its other sites, because deleteNestedElements() loaded the
    // owner in each site without including archived elements, so those sites' nested elements stayed live.
    #[DataProvider('archivedOwnerDataProvider')]
    public function testDeletingOwnerDeletesEachSitesNestedElements(bool $archived): void
    {
        $owner = $this->_makeOwner([
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Site 1 block']],
        ], ['siteId' => 1]);

        $ownerInSite2 = Entry::find()->id($owner->id)->siteId(1000)->status(null)->one();
        $ownerInSite2->setFieldValue('nemMatrix', [
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Site 2 block']],
        ]);
        if (!$this->elements->saveElement($ownerInSite2)) {
            throw new InvalidElementException($ownerInSite2);
        }

        Craft::$app->getDb()->createCommand()
            ->update(Table::ELEMENTS, ['archived' => $archived], ['id' => $owner->id])
            ->execute();

        self::assertTrue($this->elements->deleteElement(Entry::find()->id($owner->id)->siteId(1)->status(null)->archived($archived)->one()));

        foreach ([1, 1000] as $siteId) {
            $query = Entry::find()->primaryOwnerId($owner->id)->siteId($siteId)->status(null);
            self::assertSame(0, (int)$query->count(), "Site $siteId's nested elements weren't deleted");
            self::assertSame(1, (int)$query->trashed()->andWhere(['elements.deletedWithOwner' => true])->count());
        }
    }

    // #22349: creating an owner revision called Revisions::createRevision() for every nested element,
    // which took a lock and looked up its latest revision one element at a time, even though nearly
    // all of them hadn't changed since then.
    public function testOwnerRevisionReusesUnchangedNestedRevisionsWithoutCreatingThem(): void
    {
        $owner = $this->_makeOwner([
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'First']],
            'new2' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Second']],
            'new3' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Third']],
        ], ['siteId' => 1]);
        $before = $this->_latestNestedRevisionIds($owner);

        // Edit one nested entry on its own, then save the owner
        sleep(1);
        [$unchanged, $changed] = $this->_nestedEntries($owner);
        $changed->setFieldValue('nemText', 'Second, changed');
        if (!$this->elements->saveElement($changed)) {
            throw new InvalidElementException($changed);
        }

        // An orphaned revision row with a higher number mustn't keep the latest intact revision from being reused
        Craft::$app->getDb()->createCommand()
            ->insert(Table::REVISIONS, ['canonicalId' => $unchanged->id, 'num' => 99])
            ->execute();

        $mutex = Craft::$app->getMutex();
        $countingMutex = new class(['mutex' => $mutex]) extends Mutex {
            public array $revisionLocks = [];

            protected function acquireLock($name, $timeout = 0): bool
            {
                if (str_starts_with($name, 'revision:')) {
                    $this->revisionLocks[] = $name;
                }
                return parent::acquireLock($name, $timeout);
            }
        };
        Craft::$app->set('mutex', $countingMutex);
        try {
            $owner = Entry::find()->id($owner->id)->siteId(1)->status(null)->one();
            if (!$this->elements->saveElement($owner)) {
                throw new InvalidElementException($owner);
            }
        } finally {
            Craft::$app->set('mutex', $mutex);
        }

        // Only the owner and the changed nested entry got new revisions
        self::assertEqualsCanonicalizing(["revision:$owner->id", "revision:$changed->id"], $countingMutex->revisionLocks);

        $after = $this->_latestNestedRevisionIds($owner);
        self::assertSame([$before[1][0], $before[1][2]], [$after[1][0], $after[1][2]]);
        self::assertNotSame($before[1][1], $after[1][1]);
        self::assertSame($before[1000], $after[1000]);

        $revision = Entry::find()->revisionOf($owner)->siteId(1)->status(null)->orderBy(['num' => SORT_DESC])->one();
        $texts = array_map(fn (Entry $entry): mixed => $entry->getFieldValue('nemText'), $revision->getFieldValue('nemMatrix')->status(null)->all());
        self::assertSame(['First', 'Second, changed', 'Third'], $texts);
    }

    public function testOwnerRevisionReplacesNestedRevisionWithMissingData(): void
    {
        $owner = $this->_makeOwner([
            'new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'First']],
        ], ['siteId' => 1]);
        $before = $this->_latestNestedRevisionIds($owner);

        // The nested revision lost its content in the primary site, so it can't be reused
        Craft::$app->getDb()->createCommand()
            ->delete(Table::ELEMENTS_SITES, ['elementId' => $before[1][0], 'siteId' => 1])
            ->execute();

        sleep(1);
        $owner = Entry::find()->id($owner->id)->siteId(1)->status(null)->one();
        if (!$this->elements->saveElement($owner)) {
            throw new InvalidElementException($owner);
        }

        $after = $this->_latestNestedRevisionIds($owner);
        self::assertCount(1, $after[1]);
        self::assertNotSame($before[1][0], $after[1][0]);
        self::assertSame($before[1000], $after[1000]);
    }

    /**
     * Returns the IDs of the nested elements of the owner’s latest revision, indexed by site ID.
     *
     * @return array<int, int[]>
     */
    private function _latestNestedRevisionIds(Entry $owner): array
    {
        $ids = [];
        foreach ([1, 1000] as $siteId) {
            $revision = Entry::find()->revisionOf($owner)->siteId($siteId)->status(null)->orderBy(['num' => SORT_DESC])->one();
            $ids[$siteId] = $revision->getFieldValue('nemMatrix')->status(null)->ids();
        }
        return $ids;
    }

    public static function archivedOwnerDataProvider(): array
    {
        return [
            'live owner' => [false],
            'archived owner' => [true],
        ];
    }
}
