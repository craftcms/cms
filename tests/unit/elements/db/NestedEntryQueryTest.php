<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\elements\db;

use Craft;
use craft\elements\db\ElementQuery;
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
use yii\base\Event;

/**
 * Unit tests for querying nested entries without their owners.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class NestedEntryQueryTest extends TestCase
{
    private PlainText $textField;
    private Matrix $matrixField;
    private EntryType $blockType;
    private EntryType $ownerType;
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
        $fieldsService = Craft::$app->getFields();
        $entriesService = Craft::$app->getEntries();

        $this->textField = new PlainText(['name' => 'Nested Query Text', 'handle' => 'nestedQueryText']);
        if (!$fieldsService->saveField($this->textField)) {
            throw new RuntimeException('Could not save text field.');
        }

        $this->blockType = $this->_saveEntryType('nestedQueryBlock', new CustomField($this->textField));

        $this->matrixField = new Matrix(['name' => 'Nested Query Blocks', 'handle' => 'nestedQueryBlocks']);
        $this->matrixField->setEntryTypes([
            [
                'id' => $this->blockType->id,
                'name' => 'Relabelled Block',
                'handle' => 'relabelledBlock',
            ],
        ]);
        if (!$fieldsService->saveField($this->matrixField)) {
            throw new RuntimeException('Could not save Matrix field.');
        }

        $this->ownerType = $this->_saveEntryType('nestedQueryOwner', new CustomField($this->matrixField));

        $this->section = new Section([
            'name' => 'Nested Query Section',
            'handle' => 'nestedQuerySection',
            'type' => Section::TYPE_CHANNEL,
        ]);
        $this->section->setEntryTypes([$this->ownerType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'hasUrls' => false,
            ]),
        ]);
        if (!$entriesService->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getFields()->deleteField($this->matrixField);
        Craft::$app->getFields()->deleteField($this->textField);
        Craft::$app->getEntries()->deleteEntryType($this->ownerType);
        Craft::$app->getEntries()->deleteEntryType($this->blockType);
        parent::_after();
    }

    /**
     * Nested entries queried without their owners shouldn’t query for each owner while they’re populated.
     */
    public function testNestedEntriesDontQueryOwnersWhenPopulated(): void
    {
        $ownerIds = [];
        $texts = [];
        for ($i = 1; $i <= 2; $i++) {
            $owner = new Entry([
                'sectionId' => $this->section->id,
                'typeId' => $this->ownerType->id,
                'title' => "Owner $i",
            ]);
            $this->_saveEntry($owner);

            for ($j = 1; $j <= 2; $j++) {
                $nestedEntry = new Entry([
                    'fieldId' => $this->matrixField->id,
                    'ownerId' => $owner->id,
                    'typeId' => $this->blockType->id,
                    'title' => "Block $i.$j",
                ]);
                $nestedEntry->setFieldValue('nestedQueryText', "Text $i.$j");
                $this->_saveEntry($nestedEntry);
                $ownerIds[$nestedEntry->id] = $owner->id;
                $texts[$nestedEntry->id] = "Text $i.$j";
            }
        }

        $elementQueries = 0;
        $handler = function () use (&$elementQueries): void {
            $elementQueries++;
        };
        Event::on(ElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $handler);

        try {
            /** @var Entry[] $nestedEntries */
            $nestedEntries = Entry::find()
                ->fieldId($this->matrixField->id)
                ->status(null)
                ->all();
        } finally {
            Event::off(ElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $handler);
        }

        self::assertCount(4, $nestedEntries);
        self::assertSame(1, $elementQueries);

        foreach ($nestedEntries as $nestedEntry) {
            self::assertSame($texts[$nestedEntry->id], $nestedEntry->getFieldValue('nestedQueryText'));

            $fieldLayout = $nestedEntry->getFieldLayout();
            self::assertNotNull($fieldLayout);
            self::assertSame('relabelledBlock', $nestedEntry->getType()->handle);
            self::assertSame($fieldLayout, $nestedEntry->getType()->getFieldLayout());
            self::assertSame($ownerIds[$nestedEntry->id], $nestedEntry->getOwner()->id);
        }
    }

    /**
     * Nested entries should eager-load their query result’s owners, but a clone should only look up its own owner.
     */
    public function testClonedNestedEntriesLookUpTheirOwnPrimaryOwner(): void
    {
        $ownerIds = [];
        for ($i = 1; $i <= 2; $i++) {
            $owner = $this->_saveOwner("Owner $i");
            foreach ($this->_saveNestedEntries($owner, 2) as $nestedEntry) {
                $ownerIds[$nestedEntry->id] = $owner->id;
            }
        }

        /** @var Entry[] $nestedEntries */
        $nestedEntries = Entry::find()
            ->fieldId($this->matrixField->id)
            ->status(null)
            ->all();
        self::assertCount(4, $nestedEntries);

        $clone = clone $nestedEntries[3];
        self::assertSame(1, $this->_countElementQueries(fn () => self::assertSame($ownerIds[$clone->id], $clone->getPrimaryOwner()->id)));

        self::assertSame(1, $this->_countElementQueries(function () use ($nestedEntries, $ownerIds): void {
            foreach ($nestedEntries as $nestedEntry) {
                self::assertSame($ownerIds[$nestedEntry->id], $nestedEntry->getPrimaryOwner()->id);
            }
        }));
    }

    /**
     * A clone of a nested entry owned by a draft should only look up its own owner.
     */
    public function testClonedNestedEntriesLookUpTheirOwnOwner(): void
    {
        $owner = $this->_saveOwner('Owner');
        $this->_saveNestedEntries($owner, 2);
        $draft = Craft::$app->getDrafts()->createDraft($owner);

        /** @var Entry[] $nestedEntries */
        $nestedEntries = Entry::find()
            ->fieldId($this->matrixField->id)
            ->ownerId($draft->id)
            ->status(null)
            ->all();
        self::assertCount(2, $nestedEntries);
        self::assertSame($owner->id, $nestedEntries[1]->getPrimaryOwnerId());

        $clone = clone $nestedEntries[1];
        self::assertSame(1, $this->_countElementQueries(fn () => self::assertSame($draft->id, $clone->getOwner()->id)));

        self::assertSame(1, $this->_countElementQueries(function () use ($nestedEntries, $draft): void {
            foreach ($nestedEntries as $nestedEntry) {
                self::assertSame($draft->id, $nestedEntry->getOwner()->id);
            }
        }));
    }

    private function _saveOwner(string $title): Entry
    {
        $owner = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->ownerType->id,
            'title' => $title,
        ]);
        $this->_saveEntry($owner);
        return $owner;
    }

    /**
     * @return Entry[]
     */
    private function _saveNestedEntries(Entry $owner, int $count): array
    {
        $nestedEntries = [];
        for ($i = 1; $i <= $count; $i++) {
            $nestedEntry = new Entry([
                'fieldId' => $this->matrixField->id,
                'ownerId' => $owner->id,
                'typeId' => $this->blockType->id,
                'title' => "$owner->title Block $i",
            ]);
            $this->_saveEntry($nestedEntry);
            $nestedEntries[] = $nestedEntry;
        }
        return $nestedEntries;
    }

    private function _countElementQueries(callable $callback): int
    {
        $elementQueries = 0;
        $handler = function () use (&$elementQueries): void {
            $elementQueries++;
        };
        Event::on(ElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $handler);

        try {
            $callback();
        } finally {
            Event::off(ElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $handler);
        }

        return $elementQueries;
    }

    private function _saveEntryType(string $handle, CustomField $element): EntryType
    {
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $fieldLayout]);
        $tab->setElements([$element]);
        $fieldLayout->setTabs([$tab]);

        $entryType = new EntryType(['name' => $handle, 'handle' => $handle]);
        $entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($entryType)) {
            throw new RuntimeException("Could not save the $handle entry type.");
        }

        return $entryType;
    }

    private function _saveEntry(Entry $entry): void
    {
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
        }
    }
}
