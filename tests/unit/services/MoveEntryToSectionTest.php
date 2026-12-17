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
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;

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
        Craft::$app->getQueue()->run();

        $siteIds = (new Query())
            ->select('siteId')
            ->distinct()
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => [$entry->id, $draft->id, $revisionId]])
            ->column();
        self::assertSame([$this->_primarySiteId()], array_map('intval', $siteIds));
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

        self::assertSame('new-b/moving', $this->_uris($entry->id)[$this->_otherSiteId()] ?? null);
        self::assertSame([$entry->id], Entry::find()->siteId($this->_otherSiteId())->search('moving')->ids());
    }

    private function _saveEntry(Section $section, string $slug): Entry
    {
        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $this->entryType->id,
            'siteId' => $this->_primarySiteId(),
            'title' => ucfirst($slug),
            'slug' => $slug,
        ]);
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
        }

        return $entry;
    }

    private function _createSection(string $prefix, ?string $otherSiteUriFormat = null, bool $withOtherSite = true): Section
    {
        $section = new Section();
        $section->name = "Move Test $prefix";
        $section->handle = "moveTest_$prefix";
        $section->type = Section::TYPE_CHANNEL;
        $section->propagationMethod = PropagationMethod::All;
        $section->setEntryTypes([$this->entryType]);
        $siteSettings = [
            new Section_SiteSettings([
                'siteId' => $this->_primarySiteId(),
                'hasUrls' => true,
                'uriFormat' => "$prefix-a/{slug}",
            ]),
        ];
        if ($withOtherSite) {
            $siteSettings[] = new Section_SiteSettings([
                'siteId' => $this->_otherSiteId(),
                'hasUrls' => true,
                'uriFormat' => $otherSiteUriFormat ?? "$prefix-b/{slug}",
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

    private function _primarySiteId(): int
    {
        return (int)Craft::$app->getSites()->getPrimarySite()->id;
    }

    private function _otherSiteId(): int
    {
        return (int)Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
    }
}
