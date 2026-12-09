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
use craft\helpers\StringHelper;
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
        $handler = function() use (&$elementQueries): void {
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
     * Nested entries should get their field layout from the entry type their field provides.
     */
    public function testNestedEntryUsesItsFieldsEntryTypeFieldLayout(): void
    {
        [$entryType] = $this->_provideFieldEntryType();

        $nestedEntry = new Entry([
            'fieldId' => $this->matrixField->id,
            'typeId' => $entryType->id,
        ]);

        self::assertSame($entryType->getFieldLayout(), $nestedEntry->getFieldLayout());
        self::assertSame($entryType, $nestedEntry->getType());
        self::assertSame($entryType->getFieldLayout(), $nestedEntry->getFieldLayout());
    }

    /**
     * Nested entries should be populated with the field layout of the entry type their field provides.
     */
    public function testNestedEntryIsPopulatedWithItsFieldsEntryTypeFieldLayout(): void
    {
        [$entryType, $layoutElement] = $this->_provideFieldEntryType();

        /** @var Entry $nestedEntry */
        $nestedEntry = Entry::find()->createElement([
            'fieldId' => $this->matrixField->id,
            'typeId' => $entryType->id,
            'content' => [$layoutElement->uid => 'Field text'],
        ]);

        self::assertSame($entryType, $nestedEntry->getType());
        self::assertSame('Field text', $nestedEntry->getFieldValue('nestedQueryText'));
    }

    /**
     * Nested entries with an invalid field ID shouldn’t have a field layout.
     */
    public function testNestedEntryWithInvalidFieldHasNoFieldLayout(): void
    {
        $nestedEntry = new Entry([
            'fieldId' => 999999,
            'typeId' => $this->blockType->id,
        ]);

        self::assertNull($nestedEntry->getFieldLayout());
    }

    /**
     * Nested entries with an invalid entry type ID shouldn’t have a field layout.
     */
    public function testNestedEntryWithInvalidTypeHasNoFieldLayout(): void
    {
        $nestedEntry = new Entry([
            'fieldId' => $this->matrixField->id,
            'typeId' => 999999,
        ]);

        self::assertNull($nestedEntry->getFieldLayout());
    }

    /**
     * @return array{EntryType, CustomField}
     */
    private function _provideFieldEntryType(): array
    {
        $layoutElement = new CustomField($this->textField, ['uid' => StringHelper::UUID()]);
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $fieldLayout]);
        $tab->setElements([$layoutElement]);
        $fieldLayout->setTabs([$tab]);

        $entryType = new EntryType([
            'id' => $this->blockType->id,
            'name' => 'Field Block',
            'handle' => 'fieldBlock',
        ]);
        $entryType->setFieldLayout($fieldLayout);

        $field = Craft::$app->getFields()->getFieldById($this->matrixField->id);
        self::assertInstanceOf(Matrix::class, $field);
        $field->setEntryTypes([$entryType]);

        return [$entryType, $layoutElement];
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
