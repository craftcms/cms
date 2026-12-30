<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\BaseOptionsField;
use craft\fields\Checkboxes;
use craft\fields\MultiSelect;
use craft\helpers\Json;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;

/**
 * Tests querying multi-option fields whose stored values aren't all lists.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.11
 */
class MultiOptionsFieldQueryTest extends TestCase
{
    private ?BaseOptionsField $field = null;
    /** @var EntryType[] */
    private array $entryTypes = [];
    private ?Section $section = null;

    protected function _after(): void
    {
        if ($this->section) {
            Craft::$app->getEntries()->deleteSection($this->section);
        }
        foreach ($this->entryTypes as $entryType) {
            Craft::$app->getEntries()->deleteEntryType($entryType);
        }
        if ($this->field) {
            Craft::$app->getFields()->deleteField($this->field);
        }
        parent::_after();
    }

    /** @param class-string<BaseOptionsField> $fieldType */
    #[DataProvider('fieldTypes')]
    public function testSingleStoredValues(string $fieldType, int $entryTypeCount): void
    {
        $this->field = new $fieldType([
            'name' => 'Options',
            'handle' => 'optionsValue',
            'options' => [
                ['label' => 'Option A', 'value' => 'a', 'default' => ''],
                ['label' => 'Option B', 'value' => 'b', 'default' => ''],
            ],
        ]);
        self::assertTrue(Craft::$app->getFields()->saveField($this->field));

        for ($i = 0; $i < $entryTypeCount; $i++) {
            $fieldLayout = new FieldLayout(['type' => Entry::class]);
            $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $fieldLayout]);
            $tab->setElements([new CustomField($this->field)]);
            $fieldLayout->setTabs([$tab]);
            $entryType = new EntryType(['name' => "Options $i", 'handle' => "optionsValue$i"]);
            $entryType->setFieldLayout($fieldLayout);
            self::assertTrue(Craft::$app->getEntries()->saveEntryType($entryType));
            $this->entryTypes[] = $entryType;
        }

        $this->section = new Section(['name' => 'Options', 'handle' => 'optionsValue', 'type' => Section::TYPE_CHANNEL]);
        $this->section->setEntryTypes($this->entryTypes);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'hasUrls' => false,
            ]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($this->section));

        $ids = [
            $this->_saveEntry(0, ['a']),
            $this->_saveEntry(1, ['a', 'b']),
            $this->_saveEntry(1, ['b']),
            $this->_saveEntry(0, 'a'),
            $this->_saveEntry(1, 'b'),
        ];

        $query = fn (mixed $value): array => Craft::configure(Entry::find()->id($ids)->orderBy('elements.id'), ['optionsValue' => $value])->ids();
        self::assertSame([$ids[0], $ids[1], $ids[3]], $query('a'));
        self::assertSame([$ids[2], $ids[4]], $query(['not', 'a']));
    }

    public static function fieldTypes(): array
    {
        return [
            'checkboxes' => [Checkboxes::class, 1],
            'checkboxes in two entry types' => [Checkboxes::class, 2],
            'multi-select' => [MultiSelect::class, 1],
            'multi-select in two entry types' => [MultiSelect::class, 2],
        ];
    }

    /**
     * Saves an entry, storing a string value as is, as the field would have if it used to be a Dropdown field.
     *
     * @param string[]|string $value
     */
    private function _saveEntry(int $entryTypeIndex, array|string $value): int
    {
        $entryType = $this->entryTypes[$entryTypeIndex % count($this->entryTypes)];
        $entry = new Entry(['sectionId' => $this->section->id, 'typeId' => $entryType->id]);

        if (is_array($value)) {
            $entry->setFieldValue('optionsValue', $value);
            self::assertTrue(Craft::$app->getElements()->saveElement($entry));
            return $entry->id;
        }

        self::assertTrue(Craft::$app->getElements()->saveElement($entry));
        $uid = $entryType->getFieldLayout()->getFieldByHandle('optionsValue')->layoutElement->uid;
        $content = Json::decode((new Query())
            ->select('content')
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $entry->id])
            ->scalar() ?: '{}');
        $content[$uid] = $value;
        Craft::$app->getDb()->createCommand()
            ->update(Table::ELEMENTS_SITES, ['content' => $content], ['elementId' => $entry->id])
            ->execute();

        return $entry->id;
    }
}
