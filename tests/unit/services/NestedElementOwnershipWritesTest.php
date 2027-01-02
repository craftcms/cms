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
use craft\fieldlayoutelements\CustomField;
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

/**
 * Tests how drafts and revisions write their nested elements’ ownership rows.
 *
 * On MySQL, a statement that reads rows it locks, or a delete that matches nothing, takes gap locks, which
 * deadlock against other transactions inserting ownership rows for their own new elements (#22455).
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class NestedElementOwnershipWritesTest extends TestCase
{
    private PlainText $textField;
    private EntryType $blockEntryType;
    private Matrix $matrixField;
    private EntryType $pageEntryType;
    private Section $section;

    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    protected function _before(): void
    {
        parent::_before();

        $this->textField = new PlainText(['name' => 'Block Text', 'handle' => 'blockText']);
        if (!Craft::$app->getFields()->saveField($this->textField)) {
            throw new RuntimeException('Could not save text field.');
        }

        $this->blockEntryType = new EntryType(['name' => 'Test Block', 'handle' => 'testBlock']);
        $this->blockEntryType->setFieldLayout($this->_makeFieldLayout($this->textField));
        if (!Craft::$app->getEntries()->saveEntryType($this->blockEntryType)) {
            throw new RuntimeException('Could not save block entry type.');
        }

        $this->matrixField = new Matrix(['name' => 'Test Matrix', 'handle' => 'testMatrix']);
        $this->matrixField->setEntryTypes([$this->blockEntryType]);
        if (!Craft::$app->getFields()->saveField($this->matrixField)) {
            throw new RuntimeException('Could not save matrix field.');
        }

        $this->pageEntryType = new EntryType(['name' => 'Test Page', 'handle' => 'testPage']);
        $this->pageEntryType->setFieldLayout($this->_makeFieldLayout($this->matrixField));
        if (!Craft::$app->getEntries()->saveEntryType($this->pageEntryType)) {
            throw new RuntimeException('Could not save page entry type.');
        }

        $this->section = new Section([
            'name' => 'Test Page Section',
            'handle' => 'testPageSection',
            'type' => Section::TYPE_CHANNEL,
            'enableVersioning' => true,
        ]);
        $this->section->setEntryTypes([$this->pageEntryType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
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
        Craft::$app->getEntries()->deleteEntryType($this->pageEntryType);
        Craft::$app->getFields()->deleteField($this->matrixField);
        Craft::$app->getEntries()->deleteEntryType($this->blockEntryType);
        Craft::$app->getFields()->deleteField($this->textField);
        parent::_after();
    }

    public function testCreatingDraftCopiesNestedEntryPlacementsWithoutInsertSelect(): void
    {
        $page = $this->_savePage();
        $canonicalPlacements = $this->_placements($page->id);
        self::assertCount(2, $canonicalPlacements);

        $statements = $this->_recordStatements(function () use ($page, &$draft): void {
            $draft = Craft::$app->getDrafts()->createDraft($page, 1);
        });

        self::assertSame([], array_values(array_filter(
            $statements,
            fn (string $sql): bool => (bool)preg_match('/^\s*INSERT\s+INTO\s+\S*elements_owners\S*.*\bSELECT\b/is', $sql),
        )));
        self::assertEquals($canonicalPlacements, $this->_placements($draft->id));
    }

    public function testCreatingRevisionOnlyDeletesExistingOwnershipRows(): void
    {
        $page = $this->_savePage();

        $statements = $this->_recordStatements(function () use ($page, &$revisionId): void {
            $revisionId = Craft::$app->getRevisions()->createRevision($page, force: true);
        });

        self::assertSame([], array_values(array_filter(
            $statements,
            fn (string $sql): bool => (bool)preg_match('/^\s*DELETE\s+FROM\s+\S*elements_owners\S*\s/i', $sql),
        )));
        self::assertEqualsCanonicalizing(
            array_values($this->_placements($page->id)),
            array_values($this->_placements($revisionId)),
        );
    }

    private function _savePage(): Entry
    {
        $page = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->pageEntryType->id,
            'title' => 'Test Page',
        ]);
        $page->setFieldValue('testMatrix', [
            'entries' => [
                'new1' => ['type' => 'testBlock', 'fields' => ['blockText' => 'First']],
                'new2' => ['type' => 'testBlock', 'fields' => ['blockText' => 'Second']],
            ],
            'sortOrder' => ['new2', 'new1'],
        ]);
        if (!Craft::$app->getElements()->saveElement($page)) {
            throw new RuntimeException('Could not save page.');
        }

        return $page;
    }

    /**
     * @return array<int,int> The owner’s nested entry sort orders, indexed by nested entry ID
     */
    private function _placements(int $ownerId): array
    {
        return array_map(intval(...), (new Query())
            ->select(['elementId', 'sortOrder'])
            ->from(Table::ELEMENTS_OWNERS)
            ->where(['ownerId' => $ownerId])
            ->pairs());
    }

    private function _makeFieldLayout(\craft\base\FieldInterface $field): FieldLayout
    {
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new CustomField($field)]);
        $fieldLayout->setTabs([$tab]);
        return $fieldLayout;
    }

    /**
     * Records the SQL of every statement executed or queried within the callback.
     *
     * @return string[]
     */
    private function _recordStatements(callable $callback): array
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

        return RecordingCommand::stopRecordingStatements();
    }
}
