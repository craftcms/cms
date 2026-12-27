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
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Matrix;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;

/**
 * Tests which sites nested entries are saved in, and with which URIs.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class NestedEntrySitesTest extends TestCase
{
    private EntryType $blockEntryType;
    private Matrix $matrixField;
    private EntryType $ownerEntryType;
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
        $entriesService = Craft::$app->getEntries();

        $this->blockEntryType = new EntryType();
        $this->blockEntryType->name = 'Block';
        $this->blockEntryType->handle = 'block';
        $this->blockEntryType->setFieldLayout($this->_makeFieldLayout());
        if (!$entriesService->saveEntryType($this->blockEntryType)) {
            throw new RuntimeException('Could not save block entry type.');
        }

        $this->matrixField = new Matrix();
        $this->matrixField->name = 'Blocks';
        $this->matrixField->handle = 'blocks';
        $this->matrixField->propagationMethod = PropagationMethod::All;
        $this->matrixField->setEntryTypes([$this->blockEntryType]);
        $this->matrixField->siteSettings = [
            Craft::$app->getSites()->getPrimarySite()->uid => ['uriFormat' => '{owner.uri}/{slug}'],
            Craft::$app->getSites()->getSiteById($this->_otherSiteId())->uid => ['uriFormat' => '{owner.uri}/{slug}'],
        ];
        if (!Craft::$app->getFields()->saveField($this->matrixField)) {
            throw new RuntimeException('Could not save Matrix field.');
        }

        $this->ownerEntryType = new EntryType();
        $this->ownerEntryType->name = 'Group';
        $this->ownerEntryType->handle = 'group';
        $this->ownerEntryType->setFieldLayout($this->_makeFieldLayout(new CustomField($this->matrixField)));
        if (!$entriesService->saveEntryType($this->ownerEntryType)) {
            throw new RuntimeException('Could not save owner entry type.');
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
        Craft::$app->getEntries()->deleteEntryType($this->ownerEntryType);
        Craft::$app->getFields()->deleteField($this->matrixField);
        Craft::$app->getEntries()->deleteEntryType($this->blockEntryType);
        parent::_after();
    }

    public function testNewOwnersBlocksGetEachSitesOwnerUri(): void
    {
        $section = $this->_createSection('first', 'second');
        $owner = new Entry([
            'sectionId' => $section->id,
            'typeId' => $this->ownerEntryType->id,
            'siteId' => $this->_primarySiteId(),
            'title' => 'Group',
            'slug' => 'group',
        ]);
        $owner->setFieldValue('blocks', [
            'sortOrder' => ['new1'],
            'entries' => ['new1' => ['type' => 'block', 'title' => 'Block', 'slug' => 'block']],
        ]);

        // The control panel validates a new owner in every site it’s saved to
        self::assertTrue(Craft::$app->getElements()->saveElement($owner, crossSiteValidate: true));

        $blockId = Entry::find()->ownerId($owner->id)->fieldId($this->matrixField->id)->status(null)->one()->id;
        self::assertSame([
            $this->_primarySiteId() => 'first/group/block',
            $this->_otherSiteId() => 'second/group/block',
        ], $this->_uris($blockId));
    }

    /**
     * @see https://github.com/craftcms/cms/issues/22046
     */
    public function testEagerlyLoadsBlocksFromEachOwnersSite(): void
    {
        $section = $this->_createSection('first', 'second');
        $owner = new Entry([
            'sectionId' => $section->id,
            'typeId' => $this->ownerEntryType->id,
            'title' => 'Group',
        ]);
        $owner->setFieldValue('blocks', [
            'sortOrder' => ['new1'],
            'entries' => ['new1' => ['type' => 'block', 'title' => 'Primary block']],
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($owner));

        $otherSiteBlock = Entry::find()->ownerId($owner->id)->fieldId($this->matrixField->id)->siteId($this->_otherSiteId())->status(null)->one();
        $otherSiteBlock->title = 'Other block';
        self::assertTrue(Craft::$app->getElements()->saveElement($otherSiteBlock));

        $titles = array_map(
            fn (Entry $entry) => $entry->getFieldValue('blocks')->eagerly()->status(null)->one()?->title,
            Entry::find()->id($owner->id)->site('*')->status(null)->orderBy('elements_sites.siteId')->all(),
        );

        self::assertSame(['Primary block', 'Other block'], $titles);
    }

    public function testSavingABlockKeepsBothSitesAfterItsOwnerIsArchived(): void
    {
        $section = $this->_createSection('first', 'second');
        $owner = new Entry([
            'sectionId' => $section->id,
            'typeId' => $this->ownerEntryType->id,
            'title' => 'Group',
            'slug' => 'group',
        ]);
        $owner->setFieldValue('blocks', ['new1' => ['type' => 'block', 'title' => 'Block', 'slug' => 'block']]);
        $elements = Craft::$app->getElements();
        self::assertTrue($elements->saveElement($owner));
        $owner->archived = true;
        self::assertTrue($elements->saveElement($owner));

        $block = Entry::find()->ownerId($owner->id)->status(null)->one();
        $uris = $this->_uris($block->id);
        self::assertCount(2, $uris);

        $block->title = 'Updated';
        self::assertTrue($elements->saveElement($block));
        self::assertSame($uris, $this->_uris($block->id));
    }

    private function _createSection(string $primaryPrefix, ?string $otherPrefix = null): Section
    {
        $section = new Section();
        $section->name = "Nested Sites $primaryPrefix";
        $section->handle = "nestedSites_$primaryPrefix";
        $section->type = Section::TYPE_CHANNEL;
        $section->setEntryTypes([$this->ownerEntryType]);
        $siteSettings = [
            new Section_SiteSettings([
                'siteId' => $this->_primarySiteId(),
                'hasUrls' => true,
                'uriFormat' => "$primaryPrefix/{slug}",
            ]),
        ];
        if ($otherPrefix !== null) {
            $siteSettings[] = new Section_SiteSettings([
                'siteId' => $this->_otherSiteId(),
                'hasUrls' => true,
                'uriFormat' => "$otherPrefix/{slug}",
            ]);
        }
        $section->setSiteSettings($siteSettings);
        if (!Craft::$app->getEntries()->saveSection($section)) {
            throw new RuntimeException('Could not save section: ' . implode(', ', $section->getFirstErrors()));
        }
        $this->sections[] = $section;

        return $section;
    }

    private function _makeFieldLayout(CustomField ...$fields): FieldLayout
    {
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new EntryTitleField(), ...$fields]);
        $fieldLayout->setTabs([$tab]);

        return $fieldLayout;
    }

    /**
     * @return array<int,string|null>
     */
    private function _uris(int $elementId): array
    {
        return (new Query())
            ->select(['uri', 'siteId'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $elementId])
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
