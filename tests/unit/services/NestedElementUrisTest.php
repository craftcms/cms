<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Craft;
use craft\base\FieldInterface;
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
use craft\services\Elements;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;

/**
 * Tests for nested entries whose URI formats build on `{owner.uri}`.
 *
 * A two-site page has a `groups` Matrix field holding a group entry, which holds a leaf entry in its own
 * `leaves` Matrix field. Every level uses a different URI format per site.
 *
 * @see https://github.com/craftcms/cms/issues/17778
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class NestedElementUrisTest extends TestCase
{
    protected Elements $elements;
    private EntryType $leafEntryType;
    private Matrix $leavesField;
    private EntryType $groupEntryType;
    private Matrix $groupsField;
    private EntryType $pageEntryType;
    private Section $section;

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
        $this->elements = Craft::$app->getElements();
        $fieldsService = Craft::$app->getFields();
        $entriesService = Craft::$app->getEntries();
        $siteA = Craft::$app->getSites()->getSiteById($this->_siteA());
        $siteB = Craft::$app->getSites()->getSiteById($this->_siteB());

        $this->leafEntryType = new EntryType();
        $this->leafEntryType->name = 'Leaf';
        $this->leafEntryType->handle = 'leaf';
        $this->leafEntryType->setFieldLayout($this->_makeFieldLayout());
        if (!$entriesService->saveEntryType($this->leafEntryType)) {
            throw new RuntimeException('Could not save leaf entry type.');
        }

        $this->leavesField = new Matrix();
        $this->leavesField->name = 'Leaves';
        $this->leavesField->handle = 'leaves';
        $this->leavesField->propagationMethod = PropagationMethod::All;
        $this->leavesField->siteSettings = [
            $siteA->uid => ['uriFormat' => '{owner.uri}/leaf-a/{slug}'],
            $siteB->uid => ['uriFormat' => '{owner.uri}/leaf-b/{slug}'],
        ];
        $this->leavesField->setEntryTypes([$this->leafEntryType]);
        if (!$fieldsService->saveField($this->leavesField)) {
            throw new RuntimeException('Could not save leaves field.');
        }

        $this->groupEntryType = new EntryType();
        $this->groupEntryType->name = 'Group';
        $this->groupEntryType->handle = 'group';
        $this->groupEntryType->setFieldLayout($this->_makeFieldLayout($this->leavesField));
        if (!$entriesService->saveEntryType($this->groupEntryType)) {
            throw new RuntimeException('Could not save group entry type.');
        }

        $this->groupsField = new Matrix();
        $this->groupsField->name = 'Groups';
        $this->groupsField->handle = 'groups';
        $this->groupsField->propagationMethod = PropagationMethod::All;
        $this->groupsField->siteSettings = [
            $siteA->uid => ['uriFormat' => '{owner.uri}/group-a/{slug}'],
            $siteB->uid => ['uriFormat' => '{owner.uri}/group-b/{slug}'],
        ];
        $this->groupsField->setEntryTypes([$this->groupEntryType]);
        if (!$fieldsService->saveField($this->groupsField)) {
            throw new RuntimeException('Could not save groups field.');
        }

        $this->pageEntryType = new EntryType();
        $this->pageEntryType->name = 'Page';
        $this->pageEntryType->handle = 'page';
        $this->pageEntryType->setFieldLayout($this->_makeFieldLayout($this->groupsField));
        if (!$entriesService->saveEntryType($this->pageEntryType)) {
            throw new RuntimeException('Could not save page entry type.');
        }

        $this->section = new Section();
        $this->section->name = 'Pages';
        $this->section->handle = 'pages';
        $this->section->type = Section::TYPE_CHANNEL;
        $this->section->propagationMethod = PropagationMethod::All;
        $this->section->setEntryTypes([$this->pageEntryType]);
        $this->section->setSiteSettings([
            $this->_siteA() => new Section_SiteSettings([
                'siteId' => $this->_siteA(),
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => 'site-a/{slug}',
            ]),
            $this->_siteB() => new Section_SiteSettings([
                'siteId' => $this->_siteB(),
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => 'site-b/{slug}',
            ]),
        ]);
        if (!$entriesService->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }
    }

    /**
     * @inheritdoc
     */
    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->pageEntryType);
        Craft::$app->getFields()->deleteField($this->groupsField);
        Craft::$app->getEntries()->deleteEntryType($this->groupEntryType);
        Craft::$app->getFields()->deleteField($this->leavesField);
        Craft::$app->getEntries()->deleteEntryType($this->leafEntryType);
        parent::_after();
    }

    public function testUpdatingOwnerUriUpdatesNestedEntries(): void
    {
        $page = $this->_createPage();
        $this->_changeSectionUriFormats();

        $this->elements->updateElementSlugAndUri($this->_page($page->id));

        self::assertSame($this->_expectedUrisAfterFormatChange(), $this->_storedUris($page));
    }

    public function testSavingOwnerWithNewSlugUpdatesNestedEntries(): void
    {
        $page = $this->_page($this->_createPage()->id);
        $page->slug = 'renamed';
        $this->_save($page);

        // Slugs are per site, so only site A’s page is renamed
        self::assertSame([
            'page' => [$this->_siteA() => 'site-a/renamed', $this->_siteB() => 'site-b/page'],
            'group' => [$this->_siteA() => 'site-a/renamed/group-a/group', $this->_siteB() => 'site-b/page/group-b/group'],
            'leaf' => [$this->_siteA() => 'site-a/renamed/group-a/group/leaf-a/leaf', $this->_siteB() => 'site-b/page/group-b/group/leaf-b/leaf'],
        ], $this->_storedUris($page));
    }

    private function _createPage(): Entry
    {
        $page = new Entry();
        $page->sectionId = $this->section->id;
        $page->typeId = $this->pageEntryType->id;
        $page->siteId = $this->_siteA();
        $page->title = 'Page';
        $page->slug = 'page';
        $page->setFieldValue('groups', [
            'new1' => [
                'type' => 'group',
                'title' => 'Group',
                'slug' => 'group',
                'fields' => [
                    'leaves' => [
                        'new1' => ['type' => 'leaf', 'title' => 'Leaf', 'slug' => 'leaf'],
                    ],
                ],
            ],
        ]);
        $this->_save($page);

        return $page;
    }

    private function _changeSectionUriFormats(): void
    {
        // Update the site settings directly, so saving the section doesn’t resave its entries
        foreach ([$this->_siteA() => 'new-a/{slug}', $this->_siteB() => 'new-b/{slug}'] as $siteId => $uriFormat) {
            Craft::$app->getDb()->createCommand()
                ->update(Table::SECTIONS_SITES, ['uriFormat' => $uriFormat], [
                    'sectionId' => $this->section->id,
                    'siteId' => $siteId,
                ])
                ->execute();
        }

        Craft::$app->getEntries()->reset();
    }

    private function _expectedUrisAfterFormatChange(): array
    {
        return [
            'page' => [$this->_siteA() => 'new-a/page', $this->_siteB() => 'new-b/page'],
            'group' => [$this->_siteA() => 'new-a/page/group-a/group', $this->_siteB() => 'new-b/page/group-b/group'],
            'leaf' => [$this->_siteA() => 'new-a/page/group-a/group/leaf-a/leaf', $this->_siteB() => 'new-b/page/group-b/group/leaf-b/leaf'],
        ];
    }

    /**
     * Returns the stored URIs of the page, its group, and the group’s leaf, keyed by level and site ID.
     *
     * @return array<string,array<int,string|null>>
     */
    private function _storedUris(Entry $page): array
    {
        $groupId = (int)(new Query())->select('elementId')->from(Table::ELEMENTS_OWNERS)->where(['ownerId' => $page->id])->scalar();
        $leafId = (int)(new Query())->select('elementId')->from(Table::ELEMENTS_OWNERS)->where(['ownerId' => $groupId])->scalar();
        $uris = [];

        foreach (['page' => $page->id, 'group' => $groupId, 'leaf' => $leafId] as $level => $id) {
            $rows = (new Query())
                ->select(['siteId', 'uri'])
                ->from(Table::ELEMENTS_SITES)
                ->where(['elementId' => $id, 'siteId' => [$this->_siteA(), $this->_siteB()]])
                ->orderBy(['siteId' => SORT_ASC])
                ->all();
            $uris[$level] = [];
            foreach ($rows as $row) {
                $uris[$level][(int)$row['siteId']] = $row['uri'];
            }
        }

        return $uris;
    }

    private function _save(Entry $entry): void
    {
        if (!$this->elements->saveElement($entry)) {
            throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
        }
    }

    private function _page(int $id): Entry
    {
        /** @var Entry|null $page */
        $page = Entry::find()->id($id)->siteId($this->_siteA())->status(null)->one();
        self::assertNotNull($page);
        return $page;
    }

    private function _makeFieldLayout(FieldInterface ...$fields): FieldLayout
    {
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([
            new EntryTitleField(),
            ...array_map(fn(FieldInterface $field): CustomField => new CustomField($field), $fields),
        ]);
        $fieldLayout->setTabs([$tab]);
        return $fieldLayout;
    }

    private function _siteA(): int
    {
        return (int)Craft::$app->getSites()->getPrimarySite()->id;
    }

    private function _siteB(): int
    {
        return (int)Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
    }
}
