<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\queue\jobs\ResaveElements;
use craft\queue\Queue;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;
use yii\base\Event;
use yii\queue\PushEvent;
use yii\queue\Queue as BaseQueue;

/**
 * Tests for `craft\services\Entries::moveEntryToSection()`.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class MoveEntryToSectionTest extends TestCase
{
    private EntryType $entryType;
    /** @var Section[] */
    private array $sections = [];

    /**
     * @inheritdoc
     */
    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    /**
     * @inheritdoc
     */
    protected function _before(): void
    {
        parent::_before();

        $this->entryType = new EntryType();
        $this->entryType->name = 'Move Test';
        $this->entryType->handle = 'moveTest';
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }
    }

    /**
     * @inheritdoc
     */
    protected function _after(): void
    {
        foreach ($this->sections as $section) {
            Craft::$app->getEntries()->deleteSection($section);
        }
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        parent::_after();
    }

    public static function moveDataProvider(): array
    {
        return [
            'default' => [false],
            'archived entry' => [true],
        ];
    }

    /**
     * @dataProvider moveDataProvider
     */
    public function testEveryTargetSiteGetsNewUriFormat(bool $archived): void
    {
        $primarySiteId = $this->_primarySiteId();
        $otherSiteId = $this->_otherSiteId();
        $sourceSection = $this->_createSection('old');
        $targetSection = $this->_createSection('new');

        $entry = new Entry([
            'sectionId' => $sourceSection->id,
            'typeId' => $this->entryType->id,
            'siteId' => $primarySiteId,
            'title' => 'Moving',
            'slug' => 'moving',
        ]);
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
        }

        // A disabled site should get the new URI too
        Db::update(Table::ELEMENTS_SITES, ['enabled' => false], [
            'elementId' => $entry->id,
            'siteId' => $otherSiteId,
        ]);

        if ($archived) {
            Db::update(Table::ELEMENTS, ['archived' => true], ['id' => $entry->id]);
        }

        self::assertSame([
            $primarySiteId => 'old-a/moving',
            $otherSiteId => 'old-b/moving',
        ], $this->_uris($entry->id));

        $entry = Entry::find()
            ->id($entry->id)
            ->siteId($primarySiteId)
            ->status(null)
            ->archived($archived)
            ->one();
        self::assertNotNull($entry);

        Craft::$app->getEntries()->moveEntryToSection($entry, $targetSection);

        self::assertSame([
            $primarySiteId => 'new-a/moving',
            $otherSiteId => 'new-b/moving',
        ], $this->_uris($entry->id));
    }

    public function testUriCollisionInOtherSiteDoesNotAbortMove(): void
    {
        $primarySiteId = $this->_primarySiteId();
        $otherSiteId = $this->_otherSiteId();
        $sourceSection = $this->_createSection('old');
        // Without a {slug} tag, every entry gets the same URI in the other site
        $targetSection = $this->_createSection('new', 'new-b/fixed');

        $existing = $this->_saveEntry($targetSection, 'existing');
        $entry = $this->_saveEntry($sourceSection, 'moving');

        Craft::$app->getEntries()->moveEntryToSection(
            Craft::$app->getEntries()->getEntryById($entry->id, $primarySiteId),
            $targetSection,
        );

        self::assertSame($targetSection->id, Craft::$app->getEntries()->getEntryById($entry->id, $primarySiteId)->sectionId);
        self::assertSame([
            $primarySiteId => 'new-a/moving',
            $otherSiteId => 'old-b/moving',
        ], $this->_uris($entry->id));
        self::assertSame('new-b/fixed', $this->_uris($existing->id)[$otherSiteId]);
    }

    public function testDraftsAndRevisionsLeaveSitesTheNewSectionDoesNotSupport(): void
    {
        $sourceSection = $this->_createSection('old');
        $targetSection = $this->_createSection('new', withOtherSite: false);
        $entry = $this->_saveEntry($sourceSection, 'moving');
        $draft = Craft::$app->getDrafts()->createDraft($entry);
        $archivedDraft = Craft::$app->getDrafts()->createDraft($entry, newAttributes: ['archived' => true]);
        $revisionId = Craft::$app->getRevisions()->createRevision($entry, force: true);

        Craft::$app->getEntries()->moveEntryToSection(
            Craft::$app->getEntries()->getEntryById($entry->id, $this->_primarySiteId()),
            $targetSection,
        );
        $this->_runQueue();

        foreach ([$entry->id, $draft->id, $revisionId] as $elementId) {
            self::assertSame([$this->_primarySiteId()], $this->_siteIds([$elementId]));
        }
        self::assertSame([$this->_primarySiteId()], $this->_siteIds([$archivedDraft->id]));
        self::assertSame($targetSection->id, (int)(new Query())
            ->select('sectionId')
            ->from(Table::ENTRIES)
            ->where(['id' => $archivedDraft->id])
            ->scalar());
    }

    public function testMovedEntryIsAddedToSitesOnlyTheNewSectionSupports(): void
    {
        $sourceSection = $this->_createSection('old', withOtherSite: false);
        $targetSection = $this->_createSection('new');
        $entry = $this->_saveEntry($sourceSection, 'moving');

        Craft::$app->getEntries()->moveEntryToSection(
            Craft::$app->getEntries()->getEntryById($entry->id, $this->_primarySiteId()),
            $targetSection,
        );

        $this->_runQueue();

        self::assertSame('new-b/moving', $this->_uris($entry->id)[$this->_otherSiteId()] ?? null);
        self::assertTrue($this->_isIndexed($entry->id, $this->_otherSiteId()));
    }

    public function testDraftsLeaveSitesOnlyTheyWereSavedIn(): void
    {
        $sourceSection = $this->_createSection('old', propagationMethod: PropagationMethod::Custom);
        $targetSection = $this->_createSection('new', withOtherSite: false);
        $entry = $this->_saveEntry($sourceSection, 'moving');
        $draft = Craft::$app->getDrafts()->createDraft($entry);
        Db::insert(Table::ELEMENTS_SITES, [
            'elementId' => $draft->id,
            'siteId' => $this->_otherSiteId(),
            'slug' => 'moving',
            'enabled' => true,
        ]);

        Craft::$app->getEntries()->moveEntryToSection(
            Craft::$app->getEntries()->getEntryById($entry->id, $this->_primarySiteId()),
            $targetSection,
        );
        $this->_runQueue();

        self::assertSame([$this->_primarySiteId()], $this->_siteIds([$draft->id]));
    }

    public function testDraftsLeaveTheirPreferredSiteWhenTheNewSectionDropsIt(): void
    {
        $sourceSection = $this->_createSection('old');
        $targetSection = $this->_createSection('new', withPrimarySite: false);
        $entry = $this->_saveEntry($sourceSection, 'moving');
        $draft = Craft::$app->getDrafts()->createDraft($entry);

        Craft::$app->getEntries()->moveEntryToSection(
            Craft::$app->getEntries()->getEntryById($entry->id, $this->_otherSiteId()),
            $targetSection,
        );
        $this->_runQueue();

        self::assertSame([$this->_otherSiteId()], $this->_siteIds([$draft->id]));
    }

    public function testDraftsAreQueuedForResavingAfterTheMoveCommits(): void
    {
        $sourceSection = $this->_createSection('old');
        $targetSection = $this->_createSection('new', withOtherSite: false);
        $entry = $this->_saveEntry($sourceSection, 'moving');
        Craft::$app->getDrafts()->createDraft($entry);
        $db = Craft::$app->getDb();
        $levelBeforeMove = $db->getTransaction()?->level;
        $pushLevels = [];
        $handler = function(PushEvent $event) use ($db, &$pushLevels): void {
            if ($event->job instanceof ResaveElements) {
                $pushLevels[] = $db->getTransaction()?->level;
            }
        };
        Event::on(BaseQueue::class, BaseQueue::EVENT_AFTER_PUSH, $handler);

        try {
            Craft::$app->getEntries()->moveEntryToSection(
                Craft::$app->getEntries()->getEntryById($entry->id, $this->_primarySiteId()),
                $targetSection,
            );
        } finally {
            Event::off(BaseQueue::class, BaseQueue::EVENT_AFTER_PUSH, $handler);
        }

        self::assertNotEmpty($pushLevels);
        self::assertSame([$levelBeforeMove], array_values(array_unique($pushLevels)));
    }

    public function testArchivedDraftsKeepTheirSitesWithCustomPropagation(): void
    {
        $sourceSection = $this->_createSection('old', propagationMethod: PropagationMethod::Custom);
        $thirdSiteId = (int)Craft::$app->getSites()->getSiteByHandle('testSite2')->id;
        $targetSection = $this->_createSection('new', propagationMethod: PropagationMethod::Custom, extraSiteIds: [$thirdSiteId]);
        $entry = $this->_saveEntry($sourceSection, 'moving', [$this->_primarySiteId(), $this->_otherSiteId()]);
        $archivedDraft = Craft::$app->getDrafts()->createDraft($entry, newAttributes: ['archived' => true]);

        Craft::$app->getEntries()->moveEntryToSection(
            Craft::$app->getEntries()->getEntryById($entry->id, $this->_primarySiteId()),
            $targetSection,
        );
        $this->_runQueue();

        self::assertSame([$this->_primarySiteId(), $this->_otherSiteId()], $this->_siteIds([$archivedDraft->id]));
    }

    public function testTrashedDraftsLeaveSitesTheNewSectionDoesNotSupport(): void
    {
        $sourceSection = $this->_createSection('old');
        $targetSection = $this->_createSection('new', withOtherSite: false);
        $entry = $this->_saveEntry($sourceSection, 'moving');
        $trashedDraft = Craft::$app->getDrafts()->createDraft($entry);
        Craft::$app->getElements()->deleteElement($trashedDraft);

        Craft::$app->getEntries()->moveEntryToSection(
            Craft::$app->getEntries()->getEntryById($entry->id, $this->_primarySiteId()),
            $targetSection,
        );
        $this->_runQueue();

        self::assertSame([$this->_primarySiteId()], $this->_siteIds([$trashedDraft->id]));
    }

    public function testDraftsAreIndexedInSitesOnlyTheNewSectionSupports(): void
    {
        $sourceSection = $this->_createSection('old', withOtherSite: false);
        $targetSection = $this->_createSection('new');
        $entry = $this->_saveEntry($sourceSection, 'moving');
        $draft = Craft::$app->getDrafts()->createDraft($entry);

        Craft::$app->getEntries()->moveEntryToSection(
            Craft::$app->getEntries()->getEntryById($entry->id, $this->_primarySiteId()),
            $targetSection,
        );
        $this->_runQueue();

        self::assertTrue($this->_isIndexed($draft->id, $this->_otherSiteId()));
    }

    public function testTrashedEntryKeepsItsSitesWhenMoved(): void
    {
        $sourceSection = $this->_createSection('old');
        $targetSection = $this->_createSection('new');
        $entry = $this->_saveEntry($sourceSection, 'moving');
        Craft::$app->getElements()->deleteElement($entry);

        Craft::$app->getEntries()->moveEntryToSection(
            Entry::find()->id($entry->id)->siteId($this->_primarySiteId())->trashed()->one(),
            $targetSection,
        );

        self::assertSame([$this->_primarySiteId(), $this->_otherSiteId()], $this->_siteIds([$entry->id]));
    }

    public function testArchivingKeepsCustomPropagationSites(): void
    {
        $section = $this->_createSection('custom', propagationMethod: PropagationMethod::Custom);
        $entry = $this->_saveEntry($section, 'archiving', [$this->_primarySiteId(), $this->_otherSiteId()]);

        $entry = Craft::$app->getEntries()->getEntryById($entry->id, $this->_primarySiteId());
        $entry->archived = true;
        self::assertTrue(Craft::$app->getElements()->saveElement($entry));

        self::assertSame([$this->_primarySiteId(), $this->_otherSiteId()], $this->_siteIds([$entry->id]));
    }

    public function testGeneratedFieldsAreStoredInSitesTheMovedEntryIsAddedTo(): void
    {
        $fieldLayout = $this->entryType->getFieldLayout();
        $fieldLayout->setGeneratedFields([
            ['uid' => 'generated', 'handle' => 'siteTitle', 'template' => '{{ object.slug }} {{ object.siteId }}'],
        ]);
        Craft::$app->getEntries()->saveEntryType($this->entryType);
        $sourceSection = $this->_createSection('old', withOtherSite: false);
        $targetSection = $this->_createSection('new');
        $entry = $this->_saveEntry($sourceSection, 'moving');

        Craft::$app->getEntries()->moveEntryToSection(
            Craft::$app->getEntries()->getEntryById($entry->id, $this->_primarySiteId()),
            $targetSection,
        );

        $content = (new Query())
            ->select('content')
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $entry->id, 'siteId' => $this->_otherSiteId()])
            ->scalar();
        self::assertSame("moving {$this->_otherSiteId()}", Json::decode($content)['generated'] ?? null);
    }

    /**
     * @param int[] $siteIds The sites to enable the entry for, with Custom propagation
     */
    private function _saveEntry(Section $section, string $slug, array $siteIds = []): Entry
    {
        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $this->entryType->id,
            'siteId' => $this->_primarySiteId(),
            'title' => ucfirst($slug),
            'slug' => $slug,
        ]);
        if ($siteIds !== []) {
            $entry->setEnabledForSite(array_fill_keys($siteIds, true));
        }
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
        }

        return $entry;
    }

    private function _createSection(
        string $prefix,
        ?string $otherSiteUriFormat = null,
        bool $withOtherSite = true,
        bool $withPrimarySite = true,
        PropagationMethod $propagationMethod = PropagationMethod::All,
        array $extraSiteIds = [],
    ): Section {
        $section = new Section();
        $section->name = "Move Test $prefix";
        $section->handle = "moveTest_$prefix";
        $section->type = Section::TYPE_CHANNEL;
        $section->propagationMethod = $propagationMethod;
        $section->setEntryTypes([$this->entryType]);
        $siteSettings = [];
        if ($withPrimarySite) {
            $siteSettings[] = new Section_SiteSettings([
                'siteId' => $this->_primarySiteId(),
                'hasUrls' => true,
                'uriFormat' => "$prefix-a/{slug}",
            ]);
        }
        if ($withOtherSite) {
            $siteSettings[] = new Section_SiteSettings([
                'siteId' => $this->_otherSiteId(),
                'hasUrls' => true,
                'uriFormat' => $otherSiteUriFormat ?? "$prefix-b/{slug}",
            ]);
        }
        foreach ($extraSiteIds as $siteId) {
            $siteSettings[] = new Section_SiteSettings([
                'siteId' => $siteId,
                'hasUrls' => true,
                'uriFormat' => "$prefix-$siteId/{slug}",
            ]);
        }
        $section->setSiteSettings($siteSettings);
        if (!Craft::$app->getEntries()->saveSection($section)) {
            throw new RuntimeException('Could not save section: ' . implode(', ', $section->getFirstErrors()));
        }

        return $this->sections[] = $section;
    }

    /**
     * @return array<int,string|null>
     */
    private function _uris(int $entryId): array
    {
        return (new Query())
            ->select(['uri', 'siteId'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $entryId])
            ->orderBy(['siteId' => SORT_ASC])
            ->indexBy('siteId')
            ->column();
    }

    /**
     * @param int[] $elementIds
     * @return int[]
     */
    private function _siteIds(array $elementIds): array
    {
        return array_map(intval(...), (new Query())
            ->select('siteId')
            ->distinct()
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $elementIds])
            ->orderBy(['siteId' => SORT_ASC])
            ->column());
    }

    private function _isIndexed(int $elementId, int $siteId): bool
    {
        return (new Query())
            ->from(Table::SEARCHINDEX)
            ->where(['elementId' => $elementId, 'siteId' => $siteId, 'attribute' => 'slug'])
            ->andWhere(['like', 'keywords', 'moving'])
            ->exists();
    }

    private function _runQueue(): void
    {
        /** @var Queue $queue */
        $queue = Craft::$app->getQueue();
        $queue->run();
    }

    private function _primarySiteId(): int
    {
        return (int)Craft::$app->getSites()->getPrimarySite()->id;
    }

    private function _otherSiteId(): int
    {
        return (int)Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
    }
}
