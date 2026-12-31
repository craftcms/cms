<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\Element;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\data\NumberData;
use craft\fields\Number;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;

/**
 * Tests applying drafts of Number field values whose unit was deselected in the field’s settings.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class NumberUnitDraftTest extends TestCase
{
    private Number $field;
    private EntryType $entryType;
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

        $this->field = new Number([
            'name' => 'Distance',
            'handle' => 'testDistance',
            'showUnit' => true,
            'unitType' => 'distance',
            'units' => ['kilometer', 'mile'],
        ]);
        if (!Craft::$app->getFields()->saveField($this->field)) {
            throw new RuntimeException('Could not save the field.');
        }

        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new CustomField($this->field)]);
        $fieldLayout->setTabs([$tab]);

        $this->entryType = new EntryType(['name' => 'Test Number Units', 'handle' => 'testNumberUnits']);
        $this->entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save the entry type.');
        }

        $this->section = new Section([
            'name' => 'Test Number Units',
            'handle' => 'testNumberUnits',
            'type' => Section::TYPE_CHANNEL,
        ]);
        $this->section->setEntryTypes([$this->entryType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'enabledByDefault' => true,
                'hasUrls' => false,
            ]),
        ]);
        if (!Craft::$app->getEntries()->saveSection($this->section)) {
            throw new RuntimeException('Could not save the section.');
        }
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getFields()->deleteField($this->field);
        parent::_after();
    }

    #[DataProvider('unitProvider')]
    public function testDraftsKeepAUnitRemovedFromTheSettingsWhenTheyreApplied(string $unit, bool $valid): void
    {
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'title' => 'Test Entry',
        ]);
        $entry->setFieldValue('testDistance', new NumberData(5, 'mile'));
        self::assertTrue(Craft::$app->getElements()->saveElement($entry), implode(', ', $entry->getFirstErrors()));

        $draft = Craft::$app->getDrafts()->createDraft($this->fetch($entry->id), provisional: true);
        // Deselect the unit in the copy of the field that the draft validates against
        $field = $draft->getFieldLayout()->getFieldByHandle('testDistance');
        self::assertInstanceOf(Number::class, $field);
        $field->units = ['kilometer'];
        $draft->setFieldValue('testDistance', ['value' => 8, 'unit' => $unit]);
        // Validate and save the draft like the element editor does before applying it
        $draft->setScenario(Element::SCENARIO_LIVE);

        self::assertSame($valid, Craft::$app->getElements()->saveElement($draft));
        self::assertSame($valid ? [] : ['Distance unit is invalid.'], $draft->getErrors('testDistance'));

        if ($valid) {
            Craft::$app->getDrafts()->applyDraft($draft);
            self::assertEquals(new NumberData(8, 'mile'), $this->fetch($entry->id)->getFieldValue('testDistance'));
        }
    }

    #[DataProvider('archivedProvider')]
    public function testArchivedElementsKeepAUnitRemovedFromTheSettings(bool $unarchive): void
    {
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'title' => 'Test Entry',
        ]);
        $entry->setFieldValue('testDistance', new NumberData(5, 'mile'));
        self::assertTrue(Craft::$app->getElements()->saveElement($entry), implode(', ', $entry->getFirstErrors()));
        $entry->archived = true;
        self::assertTrue(Craft::$app->getElements()->saveElement($entry), implode(', ', $entry->getFirstErrors()));

        $entry = Entry::find()->id($entry->id)->archived()->one();
        self::assertNotNull($entry);
        $entry->archived = !$unarchive;
        $field = $entry->getFieldLayout()->getFieldByHandle('testDistance');
        self::assertInstanceOf(Number::class, $field);
        $field->units = ['kilometer'];
        $entry->setFieldValue('testDistance', ['value' => 8, 'unit' => 'mile']);
        $entry->validate();

        self::assertSame([], $entry->getErrors('testDistance'));
    }

    public static function archivedProvider(): array
    {
        return [
            'still archived' => [false],
            'being unarchived' => [true],
        ];
    }

    #[DataProvider('foreignUnitProvider')]
    public function testSubmittedUnitsThatArentOfTheUnitTypeAreRejected(string $unit): void
    {
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'title' => 'Test Entry',
        ]);
        $field = $entry->getFieldLayout()->getFieldByHandle('testDistance');
        self::assertInstanceOf(Number::class, $field);
        $field->units = ['kilometer'];

        $entry->setFieldValueFromRequest('testDistance', ['value' => '5', 'unit' => $unit]);
        $entry->validate();

        self::assertSame(['Distance unit is invalid.'], $entry->getErrors('testDistance'));
        // Stored values are read in the default unit
        self::assertEquals(new NumberData(5, 'kilometer'), $field->normalizeValue(['value' => 5, 'unit' => $unit], null));
    }

    public static function foreignUnitProvider(): array
    {
        return [
            'another type’s unit' => ['pound'],
            'an unknown unit' => ['parsec'],
        ];
    }

    public static function unitProvider(): array
    {
        return [
            'the saved, removed unit' => ['mile', true],
            'another unselected unit' => ['meter', false],
        ];
    }

    private function fetch(int $id): Entry
    {
        $entry = Entry::find()->id($id)->status(null)->one();
        self::assertNotNull($entry);
        return $entry;
    }
}
