<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Craft;
use craft\db\Table;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Matrix;
use craft\helpers\Db;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\services\Elements;
use craft\test\TestCase;
use RuntimeException;
use yii\base\Exception;

/**
 * Tests how nested entries keep their owners through drafts, revisions, and restores.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class NestedEntryOwnershipTest extends TestCase
{
    protected Elements $elements;
    private EntryType $blockEntryType;
    private Matrix $matrixField;
    private EntryType $pageEntryType;
    private Section $section;

    /**
     * @inheritdoc
     */
    protected function _before(): void
    {
        parent::_before();
        $this->elements = Craft::$app->getElements();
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
            Craft::$app->getSites()->getPrimarySite()->uid => ['uriFormat' => '{owner.title}/{id}'],
        ];
        if (!Craft::$app->getFields()->saveField($this->matrixField)) {
            throw new RuntimeException('Could not save Matrix field.');
        }

        $this->pageEntryType = new EntryType();
        $this->pageEntryType->name = 'Page';
        $this->pageEntryType->handle = 'page';
        $this->pageEntryType->setFieldLayout($this->_makeFieldLayout(new CustomField($this->matrixField)));
        if (!$entriesService->saveEntryType($this->pageEntryType)) {
            throw new RuntimeException('Could not save page entry type.');
        }

        $this->section = new Section();
        $this->section->name = 'Pages';
        $this->section->handle = 'pages';
        $this->section->type = Section::TYPE_CHANNEL;
        $this->section->enableVersioning = true;
        $this->section->setEntryTypes([$this->pageEntryType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'enabledByDefault' => true,
                'hasUrls' => false,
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
        Craft::$app->getFields()->deleteField($this->matrixField);
        Craft::$app->getEntries()->deleteEntryType($this->blockEntryType);
        parent::_after();
    }

    public function testRevertDoesNotAddRestoredBlockToDraftCreatedWhileItWasTrashed(): void
    {
        $page = $this->_savePage('Page', ['new1' => 'A', 'new2' => 'B']);
        [, $blockB] = $this->_blockIds($page->id);
        $revisionId = Craft::$app->getRevisions()->createRevision($this->_page($page->id), force: true);

        // Remove A, which trashes it but keeps its placement
        sleep(1);
        $page = $this->_page($page->id);
        $page->setFieldValue('blocks', [
            'sortOrder' => [$blockB],
            'entries' => [$blockB => []],
        ]);
        $this->_save($page);

        sleep(1);
        /** @var Entry $draft */
        $draft = Craft::$app->getDrafts()->createDraft($this->_page($page->id), 1, 'Draft');
        $draft->setFieldValue('blocks', [
            'sortOrder' => [$blockB],
            'entries' => [$blockB => ['type' => 'block', 'title' => 'B draft']],
        ]);
        $this->_save($draft);

        sleep(1);
        /** @var Entry $revision */
        $revision = Entry::find()->revisionId(null)->id($revisionId)->revisions()->status(null)->one();
        Craft::$app->getRevisions()->revertToRevision($revision, 1);

        self::assertSame(['A', 'B'], $this->_blockTitles($page->id));
        self::assertSame(['B draft'], $this->_blockTitles($draft->id));
    }

    public function testOwnerStaysTrashedWhenItsBlocksCanNotBeRestored(): void
    {
        $page = $this->_savePage('Light', ['new1' => 'A']);
        [$blockId] = $this->_blockIds($page->id);

        self::assertTrue($this->elements->deleteElement($page));

        // A URI can't contain spaces, so the block fails essential validation once it takes the owner's new title
        Db::update(Table::ELEMENTS_SITES, ['title' => 'Invalid owner'], ['elementId' => $page->id]);

        $trashedPage = Entry::find()->id($page->id)->trashed()->status(null)->one();

        try {
            $this->elements->restoreElements([$trashedPage]);
            self::fail('The owner was restored without its blocks.');
        } catch (Exception $e) {
            self::assertStringContainsString("Unable to restore the nested elements of element $page->id", $e->getMessage());
        }

        self::assertNotNull(Entry::find()->id($page->id)->trashed()->status(null)->one());
        self::assertNotNull(Entry::find()->id($blockId)->trashed()->status(null)->one());
    }

    /**
     * @param string[] $blocks
     */
    private function _savePage(string $title, array $blocks): Entry
    {
        $page = new Entry();
        $page->sectionId = $this->section->id;
        $page->typeId = $this->pageEntryType->id;
        $page->title = $title;
        $page->setFieldValue('blocks', [
            'sortOrder' => array_keys($blocks),
            'entries' => array_map(fn(string $title): array => ['type' => 'block', 'title' => $title], $blocks),
        ]);
        $this->_save($page);
        return $page;
    }

    private function _save(Entry $entry): void
    {
        if (!$this->elements->saveElement($entry)) {
            throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
        }
    }

    private function _page(int $id): Entry
    {
        return Entry::find()->id($id)->status(null)->one();
    }

    /**
     * @return int[]
     */
    private function _blockIds(int $ownerId): array
    {
        return Entry::find()->fieldId($this->matrixField->id)->ownerId($ownerId)->status(null)->ids();
    }

    /**
     * @return string[]
     */
    private function _blockTitles(int $ownerId): array
    {
        return Entry::find()
            ->fieldId($this->matrixField->id)
            ->ownerId($ownerId)
            ->drafts(null)
            ->status(null)
            ->select(['elements_sites.title'])
            ->column();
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
}
