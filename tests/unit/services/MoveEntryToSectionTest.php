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

    private function _createSection(string $prefix): Section
    {
        $section = new Section();
        $section->name = "Move Test $prefix";
        $section->handle = "moveTest_$prefix";
        $section->type = Section::TYPE_CHANNEL;
        $section->propagationMethod = PropagationMethod::All;
        $section->setEntryTypes([$this->entryType]);
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $this->_primarySiteId(),
                'hasUrls' => true,
                'uriFormat' => "$prefix-a/{slug}",
            ]),
            new Section_SiteSettings([
                'siteId' => $this->_otherSiteId(),
                'hasUrls' => true,
                'uriFormat' => "$prefix-b/{slug}",
            ]),
        ]);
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
