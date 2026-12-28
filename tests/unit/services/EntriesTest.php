<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\PropagationMethod;
use craft\helpers\Db;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\queue\Queue;
use craft\services\Entries;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use crafttests\fixtures\UserFixture;
use RuntimeException;
use UnitTester;

/**
 * Unit tests for the Entries service.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class EntriesTest extends TestCase
{
    protected UnitTester $tester;

    protected Entries $entries;

    protected Entry $entryA;

    protected Entry $entryB;

    protected User $userA;

    protected User $userB;

    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
            'users' => [
                'class' => UserFixture::class,
            ],
        ];
    }

    public function testFailedSingleSavePreservesPendingProjectConfig(): void
    {
        $section = new Section([
            'name' => 'Team',
            'handle' => 'team',
            'type' => Section::TYPE_SINGLE,
        ]);
        $section->setEntryTypes([$this->entries->getEntryTypeById(1000)]);
        $section->setSiteSettings([new Section_SiteSettings([
            'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
            'hasUrls' => true,
            'uriFormat' => 'about us',
        ])]);
        $projectConfig = Craft::$app->getProjectConfig();
        $projectConfig->set('custom.pending', 'keep');
        $config = $projectConfig->get();
        $changes = $projectConfig->getAppliedChanges();
        try {
            $this->entries->saveSection($section);
            self::fail('The Single URI should be invalid.');
        } catch (\yii\base\Exception $e) {
            self::assertStringContainsString('Couldn’t save single entry', $e->getMessage());
        }
        self::assertSame($config, $projectConfig->get());
        self::assertSame($changes, $projectConfig->getAppliedChanges());
        self::assertNull($section->id);
        self::assertNull($this->entries->getSectionByHandle('team'));
    }

    /**
     * @throws \Throwable
     */
    public function testReassignEntries(): void
    {
        $count = $this->entries->reassignEntries($this->userA->id, $this->userB->id);
        self::assertSame(1, $count);

        /** @var Entry $reassignedEntry */
        $reassignedEntry = Entry::find()->id($this->entryA->id)->one();
        self::assertSame($this->userB->id, $reassignedEntry->getAuthorId());

        // The entry that already belonged to the new author should be untouched.
        /** @var Entry $untouchedEntry */
        $untouchedEntry = Entry::find()->id($this->entryB->id)->one();
        self::assertSame($this->userB->id, $untouchedEntry->getAuthorId());
    }

    /**
     * @throws \Throwable
     */
    public function testSaveAuthorsAvoidsDeletingMissingRows(): void
    {
        $entry = new Entry([
            'sectionId' => 1000,
            'typeId' => 1000,
            'title' => 'Save Authors Test',
            'authorId' => $this->userA->id,
        ]);

        $commands = $this->_captureAuthorWriteCommands(fn () => $this->tester->saveElement($entry));
        $entryId = $entry->id;
        self::assertNotNull($entryId);

        self::assertSame(['INSERT'], $commands);
        self::assertSame([
            [$this->userA->id, 1],
        ], $this->_savedAuthors($entryId));

        $entry->authorId = $this->userB->id;
        $commands = $this->_captureAuthorWriteCommands(fn () => $this->tester->saveElement($entry));

        self::assertSame(['DELETE', 'INSERT'], $commands);
        self::assertSame([
            [$this->userB->id, 1],
        ], $this->_savedAuthors($entryId));

        $section = $entry->getSection();
        self::assertNotNull($section);
        $oldMinAuthors = $section->minAuthors;
        $section->minAuthors = 0;
        $authorlessEntry = new Entry([
            'sectionId' => 1000,
            'typeId' => 1000,
            'title' => 'Save Without Authors Test',
            'authorIds' => [],
        ]);

        try {
            $commands = $this->_captureAuthorWriteCommands(fn () => $this->tester->saveElement($authorlessEntry));
        } finally {
            $section->minAuthors = $oldMinAuthors;
        }
        $authorlessEntryId = $authorlessEntry->id;
        self::assertNotNull($authorlessEntryId);

        self::assertSame([], $commands);
        self::assertSame([], $this->_savedAuthors($authorlessEntryId));
    }

    /**
     * @throws \Throwable
     */
    public function testRevisionsRecordOnlyChangedEntryAttributes(): void
    {
        $revisionAttributes = fn (Entry $entry): array => (new Query())
            ->select(['c.attribute'])
            ->from(['c' => Table::CHANGEDATTRIBUTES])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[c.elementId]]')
            ->where(['e.canonicalId' => $entry->id])
            ->andWhere(['not', ['e.revisionId' => null]])
            ->column();

        $entry = new Entry([
            'sectionId' => 1004,
            'typeId' => 1004,
            'title' => 'Revision Changes Test',
            'authorId' => $this->userA->id,
        ]);
        $this->tester->saveElement($entry);

        // A new record’s columns, such as `id`, `sectionId` and `status`, are all dirty, but nobody changed them
        self::assertSame([], $revisionAttributes($entry));

        // Revisions are only created when the entry’s `dateUpdated` second has changed
        sleep(1);

        // Moving the post date into the future also changes the stored status, which isn’t an attribute
        $entry = Entry::find()->id($entry->id)->status(null)->one();
        $entry->postDate = (new \DateTime())->modify('+1 week');
        $this->tester->saveElement($entry);

        self::assertSame(['postDate'], $revisionAttributes($entry));
    }

    public static function draftAuthorEdits(): array
    {
        return [
            ['revision'],
            ['draft'],
            ['live'],
        ];
    }

    #[DataProvider('draftAuthorEdits')]
    public function testPublishingADraftMergesAuthorsAcrossSites(string $change): void
    {
        $revisions = Craft::$app->getRevisions();
        $entryType = $this->entries->getEntryTypeById(1000);
        $siteA = Craft::$app->getSites()->getPrimarySite()->id;
        $siteB = Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
        $section = $this->_makeSection('articles', Section::TYPE_CHANNEL, $entryType, [$siteA => null, $siteB => null]);
        try {
            foreach ([$this->userA, $this->userB] as $author) {
                Craft::$app->getUserPermissions()->saveUserPermissions($author->id, ["viewEntries:$section->uid"]);
            }
            $entry = $this->_makeEntry($section, $entryType, 'article', $siteA);
            $entry->getSection()->maxAuthors = 2;
            $entry->setAuthorIds([$this->userB->id, $this->userA->id]);
            $this->tester->saveElement($entry);
            $authors = [[$this->userB->id, 1], [$this->userA->id, 2]];
            self::assertSame($authors, $this->_savedAuthors($entry->id));
            $revisionId = $revisions->createRevision(Entry::find()->id($entry->id)->one(), $this->userB->id, force: true);
            self::assertSame($authors, $this->_savedAuthors($revisionId));
            $revision = Entry::find()->id($revisionId)->revisions()->status(null)->one();
            $canonical = $revision->getCanonical();
            self::assertInstanceOf(Entry::class, $canonical);
            self::assertSame([$this->userB->id, $this->userA->id], $canonical->getAuthorIds());

            $entry->setAuthorIds([$this->userB->id]);
            $this->tester->saveElement($entry);
            self::assertSame([[$this->userB->id, 1]], $this->_savedAuthors($entry->id));

            sleep(1);
            $drafts = Craft::$app->getDrafts();
            $draft = $drafts->createDraft($entry, $this->userB->id);
            self::assertSame([[$this->userB->id, 1]], $this->_savedAuthors($draft->id));
            if ($change === 'draft') {
                $draft->setAuthorIds([$this->userA->id]);
                self::assertTrue(Craft::$app->getElements()->saveElement($draft, propagate: false));
                self::assertSame([[$this->userA->id, 1]], $this->_savedAuthors($draft->id));
            }

            if ($change === 'live') {
                $entry->setAuthorIds([$this->userB->id, $this->userA->id]);
                self::assertTrue(Craft::$app->getElements()->saveElement($entry, propagate: false));
            } else {
                $revisions->revertToRevision($revision, $this->userB->id);
            }
            self::assertSame($authors, $this->_savedAuthors($entry->id));

            $draft = Entry::find()->draftId($draft->draftId)->siteId($siteB)->status(null)->one();
            self::assertSame([$change === 'draft' ? $this->userA->id : $this->userB->id], $draft->getAuthorIds());
            $published = $drafts->applyDraft($draft);
            self::assertSame($change === 'draft' ? [[$this->userA->id, 1]] : $authors, $this->_savedAuthors($published->id));
        } finally {
            $this->entries->deleteSection($section);
        }
    }

    public static function derivativeTypes(): array
    {
        return [
            ['draft'],
            ['publish'],
            ['revision'],
        ];
    }

    #[DataProvider('derivativeTypes')]
    public function testMissingRequiredAuthorsDoNotReplaceLiveAuthors(string $type): void
    {
        $entry = $this->entryA;
        $drafts = Craft::$app->getDrafts();
        $revisions = Craft::$app->getRevisions();
        sleep(1);
        $id = $type === 'revision'
            ? $revisions->createRevision($entry, $this->userB->id, force: true)
            : $drafts->createDraft($entry, $this->userB->id)->id;
        Db::delete(Table::ENTRIES_AUTHORS, ['entryId' => $id]);
        self::assertSame([], $this->_savedAuthors($id));
        $entry->title = 'Updated title';
        $this->tester->saveElement($entry);

        $user = Craft::$app->getUser();
        $identity = $user->getIdentity();
        $user->setIdentity($this->userB);
        try {
            if ($type === 'revision') {
                $revisions->revertToRevision(Entry::find()->id($id)->revisions()->status(null)->one(), $this->userB->id);
            } else {
                $draft = Entry::find()->id($id)->drafts()->status(null)->one();
                if ($type === 'publish') {
                    $draft->applyingDraft = true;
                    $draft->title = 'Draft title';
                    $draft->setFieldValue('plainTextField', 'Draft text');
                    $draft->setScenario(Entry::SCENARIO_LIVE);
                    $this->tester->saveElement($draft);
                    $draft->applyingDraft = false;
                    self::assertSame([$this->userA->id], $draft->getAuthorIds());
                    self::assertSame('Draft title', Entry::find()->id($id)->drafts()->status(null)->one()->title);
                }
                $drafts->applyDraft($draft);
                if ($type === 'publish') {
                    self::assertSame('Draft title', Entry::find()->id($entry->id)->status(null)->one()->title);
                }
            }
        } finally {
            $user->setIdentity($identity);
        }
        self::assertSame([[$this->userA->id, 1]], $this->_savedAuthors($entry->id));
    }

    public static function authorOverrideScopes(): array
    {
        return [
            'global' => [false],
            'site' => [true],
        ];
    }

    #[DataProvider('authorOverrideScopes')]
    public function testPublishingADraftHonorsAnExplicitAuthor(bool $siteOverride): void
    {
        $drafts = Craft::$app->getDrafts();
        sleep(1);
        $draft = $drafts->createDraft($this->entryA, $this->userB->id);
        Db::delete(Table::ENTRIES_AUTHORS, ['entryId' => $draft->id]);
        $draft = Entry::find()->draftId($draft->draftId)->status(null)->one();
        $attributes = $siteOverride
            ? ['siteAttributes' => [$draft->siteId => ['authorIds' => [$this->userB->id]]]]
            : ['authorId' => $this->userB->id];
        $published = $drafts->applyDraft($draft, $attributes);
        self::assertSame([[$this->userB->id, 1]], $this->_savedAuthors($published->id));
    }

    #[DataProvider('authorOverrideScopes')]
    public function testClearingAuthorsOnDraftCreationCarriesOverToOtherDrafts(bool $siteOverride): void
    {
        $drafts = Craft::$app->getDrafts();
        $entry = $this->entryA;
        $section = $entry->getSection();
        $minAuthors = $section->minAuthors;
        $section->minAuthors = 0;
        try {
            sleep(1);
            $older = $drafts->createDraft($entry, $this->userA->id);
            $attributes = ['authorIds' => []];
            if ($siteOverride) {
                $attributes = ['siteAttributes' => [$entry->siteId => $attributes]];
            }
            $draft = $drafts->createDraft($entry, $this->userB->id, newAttributes: $attributes);
            self::assertSame([], $this->_savedAuthors($draft->id));
            $drafts->applyDraft(Entry::find()->draftId($draft->draftId)->status(null)->one());
            self::assertSame([], $this->_savedAuthors($entry->id));
            $published = $drafts->applyDraft(Entry::find()->draftId($older->draftId)->status(null)->one());
            self::assertSame([], $this->_savedAuthors($published->id));
        } finally {
            $section->minAuthors = $minAuthors;
        }
    }

    /**
     * @see https://github.com/craftcms/cms/issues/21634
     * @throws \Throwable
     */
    public function testMergingCanonicalChangesKeepsTheDraftId(): void
    {
        $draft = Craft::$app->getDrafts()->createDraft($this->entryA, $this->userA->id);

        // Reverting to a revision saved by an older Craft version could record `id` as changed on the canonical entry
        Craft::$app->getDb()->createCommand()
            ->upsert(Table::CHANGEDATTRIBUTES, [
                'elementId' => $this->entryA->id,
                'siteId' => $this->entryA->siteId,
                'attribute' => 'id',
                'dateUpdated' => Db::prepareDateForDb(new \DateTime()),
                'propagated' => false,
            ])
            ->execute();

        $draft = Entry::find()->draftId($draft->draftId)->status(null)->one();
        Craft::$app->getElements()->mergeCanonicalChanges($draft);

        self::assertNotSame($this->entryA->id, $draft->id);
        self::assertTrue(Entry::find()->id($this->entryA->id)->status(null)->exists());
    }

    /**
     * @throws \Throwable
     */
    public function testChangedAuthorsAreOnlyRecordedOnTheSaveThatChangesThem(): void
    {
        /** @var Entry $entry */
        $entry = Entry::find()->id($this->entryA->id)->one();
        $authorsChanged = fn () => (new Query())
            ->from(Table::CHANGEDATTRIBUTES)
            ->where(['elementId' => $entry->id, 'attribute' => 'authorIds'])
            ->exists();

        $entry->setAuthorIds([$this->userB->id]);
        $this->tester->saveElement($entry);
        self::assertTrue($authorsChanged());

        Craft::$app->getDb()->createCommand()
            ->delete(Table::CHANGEDATTRIBUTES, ['elementId' => $entry->id])
            ->execute();
        $this->tester->saveElement($entry);
        self::assertFalse($authorsChanged());

        $entry->setAuthorIds([$this->userA->id]);
        $this->tester->saveElement($entry);
        self::assertTrue($authorsChanged());
    }

    /**
     * @throws \Throwable
     */
    public function testMoveEntryOutOfStructureUpdatesChildUris(): void
    {
        $entryType = $this->entries->getEntryTypeById(1000);
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $structureSection = $this->_makeSection('moveStructure', Section::TYPE_STRUCTURE, $entryType, [
            $siteId => "{parent.uri ?? 'pages'}/{slug}",
        ]);
        $channel = $this->_makeSection('moveChannel', Section::TYPE_CHANNEL, $entryType, [$siteId => null]);

        try {
            $parent = $this->_makeEntry($structureSection, $entryType, 'parent', $siteId);
            $child = $this->_makeEntry($structureSection, $entryType, 'child', $siteId, $parent->id);
            $this->_runQueue();

            self::assertSame('pages/parent/child', $this->_uri($child->id, $siteId));

            $this->entries->moveEntryToSection(Entry::find()->id($parent->id)->one(), $channel);
            $this->_runQueue();

            /** @var Entry $movedChild */
            $movedChild = Entry::find()->id($child->id)->one();
            self::assertSame(1, $movedChild->level);
            self::assertSame('pages/child', $this->_uri($child->id, $siteId));
        } finally {
            $this->entries->deleteSection($structureSection);
            $this->entries->deleteSection($channel);
        }
    }

    /**
     * @throws \Throwable
     */
    public function testMoveEntryOutOfStructureUpdatesChildUrisInEachSite(): void
    {
        $entryType = $this->entries->getEntryTypeById(1000);
        $siteA = Craft::$app->getSites()->getPrimarySite()->id;
        $siteB = Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
        $structureSection = $this->_makeSection('moveStructure', Section::TYPE_STRUCTURE, $entryType, [
            $siteA => '{slug}',
            $siteB => "{parent.uri ?? 'pages'}/{slug}",
        ], PropagationMethod::Custom);
        $channel = $this->_makeSection('moveChannel', Section::TYPE_CHANNEL, $entryType, [$siteA => null, $siteB => null]);

        try {
            $parent = $this->_makeEntry($structureSection, $entryType, 'parent', $siteA, null, [$siteA, $siteB]);
            $child = $this->_makeEntry($structureSection, $entryType, 'child', $siteA, $parent->id, [$siteA, $siteB]);
            $grandchild = $this->_makeEntry($structureSection, $entryType, 'grandchild', $siteA, $child->id, [$siteA, $siteB]);
            $siteBChild = $this->_makeEntry($structureSection, $entryType, 'site-b-child', $siteB, $parent->id);
            $this->_runQueue();

            self::assertSame('pages/parent/child/grandchild', $this->_uri($grandchild->id, $siteB));
            self::assertSame('pages/parent/site-b-child', $this->_uri($siteBChild->id, $siteB));

            $this->entries->moveEntryToSection(Entry::find()->id($parent->id)->siteId($siteA)->one(), $channel);
            $this->_runQueue();

            // The child's URI doesn't change in site A, but its descendants' URIs still change in site B
            self::assertSame('child', $this->_uri($child->id, $siteA));
            self::assertSame('pages/child', $this->_uri($child->id, $siteB));
            self::assertSame('pages/child/grandchild', $this->_uri($grandchild->id, $siteB));
            // Children that don't exist in the moved entry's site are updated too
            self::assertSame('pages/site-b-child', $this->_uri($siteBChild->id, $siteB));
        } finally {
            $this->entries->deleteSection($structureSection);
            $this->entries->deleteSection($channel);
        }
    }

    public function testSplittingStructureEntriesAcrossSitesKeepsParentUris(): void
    {
        $entryType = $this->entries->getEntryTypeById(1000);
        $siteA = Craft::$app->getSites()->getPrimarySite()->id;
        $siteB = Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
        $section = $this->_makeSection('splitStructure', Section::TYPE_STRUCTURE, $entryType, [
            $siteA => '{parent.uri}/{slug}',
            $siteB => '{parent.uri}/{slug}',
        ]);

        try {
            $this->_makeEntry($section, $entryType, 'first', $siteA);
            $parent = $this->_makeEntry($section, $entryType, 'parent', $siteA);
            $child = $this->_makeEntry($section, $entryType, 'child', $siteA, $parent->id);
            $this->_runQueue();
            self::assertSame('parent/child', $this->_uri($child->id, $siteA));

            $section = $this->entries->getSectionById($section->id);
            $section->propagationMethod = PropagationMethod::None;
            self::assertTrue($this->entries->saveSection($section));
            self::assertSame($section->structureId, $this->entries->getSectionById($section->id)->structureId);
            $this->_runQueue();

            $copy = Entry::find()->sectionId($section->id)->siteId($siteB)->slug('child')->one();
            self::assertNotSame($child->id, $copy->id);
            self::assertSame('parent/child', $this->_uri($child->id, $siteA));
            self::assertSame('parent/child', $copy->uri);
        } finally {
            $this->entries->deleteSection($section);
        }
    }

    public function testDisablingPropagationKeepsTheEntryAuthorInEachSite(): void
    {
        $entryType = $this->entries->getEntryTypeById(1000);
        $siteA = Craft::$app->getSites()->getPrimarySite()->id;
        $siteB = Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
        $section = $this->_makeSection('articles', Section::TYPE_CHANNEL, $entryType, [$siteA => null, $siteB => null]);

        try {
            $entry = $this->_makeEntry($section, $entryType, 'article', $siteA);
            $author = User::find()->admin()->one();
            $entry->setAuthorIds([$author->id]);
            $this->tester->saveElement($entry);
            self::assertSame([$author->id], Entry::find()->id($entry->id)->siteId($siteB)->one()->getAuthorIds());

            $section->propagationMethod = PropagationMethod::None;
            self::assertTrue($this->entries->saveSection($section));
            $this->_runQueue();

            $copy = Entry::find()->sectionId($section->id)->siteId($siteB)->status(null)->one();
            self::assertNotSame($entry->id, $copy->id);
            self::assertSame([$author->id], $copy->getAuthorIds());
        } finally {
            $this->entries->deleteSection($section);
        }
    }

    public static function restoreNestingDataProvider(): array
    {
        return [
            'enabled parent' => [true],
            'disabled parent' => [false],
        ];
    }

    /**
     * @throws \Throwable
     */
    #[DataProvider('restoreNestingDataProvider')]
    public function testRestoringADeletedStructureSectionKeepsItsNesting(bool $parentEnabled): void
    {
        $entryType = $this->entries->getEntryTypeById(1000);
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $section = $this->_makeSection('restoreStructure', Section::TYPE_STRUCTURE, $entryType, [$siteId => '{slug}']);

        try {
            $about = $this->_makeEntry($section, $entryType, 'about', $siteId);
            $contact = $this->_makeEntry($section, $entryType, 'contact', $siteId);
            $pricing = $this->_makeEntry($section, $entryType, 'pricing', $siteId, $about->id);
            if (!$parentEnabled) {
                Db::update(Table::ELEMENTS, ['enabled' => false], ['id' => $about->id]);
            }
            $projectConfig = Craft::$app->getProjectConfig();
            $config = $projectConfig->get("sections.$section->uid");

            $this->entries->deleteSection($section);
            $projectConfig->set("sections.$section->uid", $config);

            $restored = Entry::find()->sectionId($section->id)->status(null)->all();
            self::assertSame(
                [[$about->id, 1], [$pricing->id, 2], [$contact->id, 1]],
                array_map(fn (Entry $entry): array => [$entry->id, $entry->level], $restored),
            );
        } finally {
            $this->entries->deleteSectionById($section->id);
        }
    }

    private function _runQueue(): void
    {
        /** @var Queue $queue */
        $queue = Craft::$app->getQueue();
        $queue->run();
    }

    private function _uri(int $elementId, int $siteId): string|false|null
    {
        return (new Query())
            ->select('uri')
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $elementId, 'siteId' => $siteId])
            ->scalar();
    }

    /**
     * @param array<int,string|null> $uriFormats URI formats indexed by site ID, or `null` for sites without URLs
     */
    private function _makeSection(
        string $handle,
        string $type,
        EntryType $entryType,
        array $uriFormats,
        PropagationMethod $propagationMethod = PropagationMethod::All,
    ): Section {
        $section = new Section([
            'name' => $handle,
            'handle' => $handle,
            'type' => $type,
            'propagationMethod' => $propagationMethod,
        ]);
        $section->setEntryTypes([$entryType]);
        $section->setSiteSettings(array_map(fn (int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'hasUrls' => $uriFormats[$siteId] !== null,
            'uriFormat' => $uriFormats[$siteId],
        ]), array_keys($uriFormats)));

        if (!$this->entries->saveSection($section)) {
            throw new RuntimeException("Could not save section \"$handle\".");
        }

        return $section;
    }

    /**
     * @param int[] $siteIds The sites the entry should exist in, besides `$siteId`
     */
    private function _makeEntry(
        Section $section,
        EntryType $entryType,
        string $slug,
        int $siteId,
        ?int $parentId = null,
        array $siteIds = [],
    ): Entry {
        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $entryType->id,
            'siteId' => $siteId,
            'title' => $slug,
            'slug' => $slug,
        ]);

        if ($siteIds !== []) {
            $entry->setEnabledForSite(array_fill_keys($siteIds, true));
        }

        if ($parentId) {
            $entry->setParentId($parentId);
        }

        $this->tester->saveElement($entry);

        return $entry;
    }

    /**
     * @param callable(): mixed $callback
     * @return string[]
     */
    private function _captureAuthorWriteCommands(callable $callback): array
    {
        $db = Craft::$app->getDb();
        $oldCommandClass = $db->commandClass;
        $db->commandClass = RecordingCommand::class;
        RecordingCommand::startRecording();

        try {
            $callback();
        } finally {
            $db->commandClass = $oldCommandClass;
        }

        $commands = [];

        foreach (RecordingCommand::stopRecording() as $sql) {
            $sql = ltrim($sql);
            if (
                str_contains($sql, 'entries_authors') &&
                preg_match('/^(DELETE|INSERT)\b/i', $sql, $matches)
            ) {
                $commands[] = strtoupper($matches[1]);
            }
        }

        return $commands;
    }

    /**
     * @return int[][]
     */
    private function _savedAuthors(int $entryId): array
    {
        $rows = (new Query())
            ->select(['authorId', 'sortOrder'])
            ->from(Table::ENTRIES_AUTHORS)
            ->where(['entryId' => $entryId])
            ->orderBy(['sortOrder' => SORT_ASC])
            ->all();

        return array_map(
            fn (array $row): array => [(int)$row['authorId'], (int)$row['sortOrder']],
            $rows,
        );
    }

    protected function _before(): void
    {
        parent::_before();

        $this->entries = Craft::$app->getEntries();

        $this->userA = User::find()->username('user2')->one();
        $this->userB = User::find()->username('user3')->one();

        $this->entryA = new Entry([
            'sectionId' => 1000,
            'typeId' => 1000,
            'title' => 'Reassign Entries Test A',
            'authorId' => $this->userA->id,
        ]);
        $this->tester->saveElement($this->entryA);

        $this->entryB = new Entry([
            'sectionId' => 1000,
            'typeId' => 1000,
            'title' => 'Reassign Entries Test B',
            'authorId' => $this->userB->id,
        ]);
        $this->tester->saveElement($this->entryB);
    }

    protected function _after(): void
    {
        $this->tester->deleteElement($this->entryA);
        $this->tester->deleteElement($this->entryB);

        parent::_after();
    }
}
