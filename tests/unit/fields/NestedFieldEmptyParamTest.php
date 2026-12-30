<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\elements\Address;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Addresses;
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
 * Tests querying Addresses and Matrix fields by `:empty:` and `:notempty:`.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class NestedFieldEmptyParamTest extends TestCase
{
    /** @var FieldInterface[] */
    private array $fields = [];
    /** @var EntryType[] */
    private array $entryTypes = [];
    private Section $section;
    private EntryType $blockType;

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

        $this->blockType = $this->_saveEntryType('testEmptyParamBlock');
        $this->_saveField(new Addresses(['name' => 'Test Addresses', 'handle' => 'testAddresses']));
        $this->_saveField(new Addresses(['name' => 'Other Addresses', 'handle' => 'otherAddresses']));
        $matrix = new Matrix(['name' => 'Test Blocks', 'handle' => 'testBlocks']);
        $matrix->setEntryTypes([$this->blockType]);
        $this->_saveField($matrix);

        $ownerType = $this->_saveEntryType('testEmptyParamOwner', [
            new CustomField($this->fields['testAddresses']),
            new CustomField($this->fields['testBlocks']),
        ]);
        // Reuses the `testAddresses` handle for a different field
        $otherType = $this->_saveEntryType('testEmptyParamOther', [
            new CustomField($this->fields['otherAddresses'], ['handle' => 'testAddresses']),
        ]);

        $this->section = new Section([
            'name' => 'Test Empty Param Section',
            'handle' => 'testEmptyParamSection',
            'type' => Section::TYPE_CHANNEL,
        ]);
        $this->section->setEntryTypes([$ownerType, $otherType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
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
        foreach ($this->fields as $field) {
            Craft::$app->getFields()->deleteField($field);
        }
        foreach ($this->entryTypes as $entryType) {
            Craft::$app->getEntries()->deleteEntryType($entryType);
        }
        parent::_after();
    }

    /**
     * GraphQL passes `[QueryArgument]` arguments as lists, so `:notempty:` arrives as `[':notempty:']`.
     */
    #[DataProvider('fieldHandleDataProvider')]
    public function testEmptyParamsMatchAsStringOrOneItemList(string $handle): void
    {
        $filled = $this->_saveEntry('testEmptyParamOwner');
        $empty = $this->_saveEntry('testEmptyParamOwner');

        $field = $this->fields[$handle];
        $nested = $field instanceof Addresses
            ? new Address(['fieldId' => $field->id, 'ownerId' => $filled->id, 'countryCode' => 'US', 'title' => 'Home'])
            : new Entry(['fieldId' => $field->id, 'ownerId' => $filled->id, 'typeId' => $this->blockType->id, 'title' => 'Block']);
        $this->_saveElement($nested);

        $query = fn (): EntryQuery => Entry::find()->id([$filled->id, $empty->id]);

        self::assertSame([$filled->id], $query()->$handle(':notempty:')->ids());
        self::assertSame([$filled->id], $query()->$handle([':notempty:'])->ids());
        self::assertSame([$filled->id], $query()->$handle(['not :empty:'])->ids());
        self::assertSame([$empty->id], $query()->$handle(':empty:')->ids());
        self::assertSame([$empty->id], $query()->$handle([':empty:'])->ids());
        self::assertSame([$filled->id], $query()->$handle([$nested->id])->ids());
    }

    /**
     * Field layouts built from a request can give a field any handle, which must stay out of the SQL.
     *
     * @dataProvider fieldHandleDataProvider
     */
    public function testInstanceHandlesStayOutOfTheSql(string $handle): void
    {
        $filled = $this->_saveEntry('testEmptyParamOwner');
        $empty = $this->_saveEntry('testEmptyParamOwner');

        $field = $this->fields[$handle];
        $this->_saveElement($field instanceof Addresses
            ? new Address(['fieldId' => $field->id, 'ownerId' => $filled->id, 'countryCode' => 'US', 'title' => 'Home'])
            : new Entry(['fieldId' => $field->id, 'ownerId' => $filled->id, 'typeId' => $this->blockType->id, 'title' => 'Block']));

        $instance = (new CustomField($field, ['handle' => 'x`)) OR 1=1 #']))->getField();
        $params = [];
        $condition = $instance::queryCondition([$instance], ':notempty:', $params);
        $query = Entry::find()->id([$filled->id, $empty->id])->andWhere($condition, $params);

        self::assertSame([$filled->id], $query->ids());
    }

    public static function fieldHandleDataProvider(): array
    {
        return [
            'addresses' => ['testAddresses'],
            'matrix' => ['testBlocks'],
        ];
    }

    /**
     * `:empty:` must match only elements where every field sharing the handle is empty.
     */
    public function testOneItemListEmptyParamRequiresEveryFieldSharingTheHandleToBeEmpty(): void
    {
        $filled = $this->_saveEntry('testEmptyParamOwner');
        $other = $this->_saveEntry('testEmptyParamOther');
        $this->_saveElement(new Address([
            'fieldId' => $this->fields['testAddresses']->id,
            'ownerId' => $filled->id,
            'countryCode' => 'US',
            'title' => 'Home',
        ]));

        $ids = function (mixed $value) use ($filled, $other): array {
            $query = Entry::find()->id([$filled->id, $other->id]);
            Craft::configure($query, ['testAddresses' => $value]);
            return $query->ids();
        };

        self::assertSame([$other->id], $ids(':empty:'));
        self::assertSame([$other->id], $ids([':empty:']));
    }

    private function _saveField(FieldInterface $field): void
    {
        if (!Craft::$app->getFields()->saveField($field)) {
            throw new RuntimeException("Could not save the $field->handle field.");
        }
        $this->fields[$field->handle] = $field;
    }

    /**
     * @param CustomField[] $elements
     */
    private function _saveEntryType(string $handle, array $elements = []): EntryType
    {
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $fieldLayout]);
        $tab->setElements($elements);
        $fieldLayout->setTabs([$tab]);

        $entryType = new EntryType(['name' => $handle, 'handle' => $handle]);
        $entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($entryType)) {
            throw new RuntimeException("Could not save the $handle entry type.");
        }

        return $this->entryTypes[] = $entryType;
    }

    private function _saveEntry(string $typeHandle): Entry
    {
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => Craft::$app->getEntries()->getEntryTypeByHandle($typeHandle)->id,
            'title' => $typeHandle,
        ]);
        $this->_saveElement($entry);

        return $entry;
    }

    private function _saveElement(ElementInterface $element): void
    {
        if (!Craft::$app->getElements()->saveElement($element)) {
            throw new RuntimeException('Could not save element: ' . implode(', ', $element->getFirstErrors()));
        }
    }
}
