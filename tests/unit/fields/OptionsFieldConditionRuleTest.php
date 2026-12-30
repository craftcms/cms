<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\BaseOptionsField;
use craft\fields\Checkboxes;
use craft\fields\conditions\OptionsFieldConditionRule;
use craft\fields\Dropdown;
use craft\fields\MultiSelect;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;

/**
 * Tests that condition rules can match option values that are also query operators.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.9
 */
class OptionsFieldConditionRuleTest extends TestCase
{
    private ?BaseOptionsField $field = null;
    private ?EntryType $entryType = null;
    private ?Section $section = null;

    protected function _after(): void
    {
        if ($this->section) {
            Craft::$app->getEntries()->deleteSection($this->section);
        }
        if ($this->entryType) {
            Craft::$app->getEntries()->deleteEntryType($this->entryType);
        }
        if ($this->field) {
            Craft::$app->getFields()->deleteField($this->field);
        }
        parent::_after();
    }

    /** @param class-string<BaseOptionsField> $fieldType */
    #[DataProvider('fieldTypes')]
    public function testLogicalOperatorValues(string $fieldType): void
    {
        $options = ['x', 'or', 'and', 'not'];
        $ids = $this->_saveEntries($fieldType, $options);

        foreach ([['or'], ['and'], ['not'], ['or', 'x'], ['x', 'or'], ['not', 'and']] as $values) {
            foreach (['in', 'ni'] as $operator) {
                $condition = Entry::createCondition();
                $condition->setFieldLayouts([$this->entryType->getFieldLayout()]);
                $condition->setConditionRules([
                    new OptionsFieldConditionRule([
                        'fieldUid' => $this->field->uid,
                        'operator' => $operator,
                        'values' => $values,
                    ]),
                ]);
                self::assertCount(1, $condition->getConditionRules());

                $query = Entry::find()->id($ids)->orderBy('elements.id');
                $entries = $query->collect();
                $condition->modifyQuery($query);

                $expected = [];
                foreach ($options as $i => $option) {
                    if (in_array($option, $values, true) === ($operator === 'in')) {
                        $expected[] = $ids[$i];
                    }
                }
                $message = sprintf('%s [%s]', $operator, implode(', ', $values));
                self::assertSame($expected, $query->ids(), "Query: $message");
                self::assertSame($expected, $entries->filter($condition->matchElement(...))->pluck('id')->values()->all(), "Elements: $message");
            }
        }
    }

    public static function fieldTypes(): array
    {
        return [
            'checkboxes' => [Checkboxes::class],
            'dropdown' => [Dropdown::class],
            'multi-select' => [MultiSelect::class],
        ];
    }

    /**
     * Saves an entry for each option.
     *
     * @param class-string<BaseOptionsField> $fieldType
     * @param string[] $options
     * @return int[]
     */
    private function _saveEntries(string $fieldType, array $options): array
    {
        $this->field = new $fieldType([
            'name' => 'Options',
            'handle' => 'optionsValue',
            'options' => array_map(fn (string $option): array => ['label' => $option, 'value' => $option, 'default' => ''], $options),
        ]);
        self::assertTrue(Craft::$app->getFields()->saveField($this->field));

        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $fieldLayout]);
        $tab->setElements([new CustomField($this->field)]);
        $fieldLayout->setTabs([$tab]);
        $this->entryType = new EntryType(['name' => 'Options', 'handle' => 'optionsValue']);
        $this->entryType->setFieldLayout($fieldLayout);
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($this->entryType));

        $this->section = new Section(['name' => 'Options', 'handle' => 'optionsValue', 'type' => Section::TYPE_CHANNEL]);
        $this->section->setEntryTypes([$this->entryType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'hasUrls' => false,
            ]),
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($this->section));

        $ids = [];
        foreach ($options as $option) {
            $entry = new Entry(['sectionId' => $this->section->id, 'typeId' => $this->entryType->id]);
            $entry->setFieldValue('optionsValue', $this->field instanceof Dropdown ? $option : [$option]);
            self::assertTrue(Craft::$app->getElements()->saveElement($entry));
            $ids[] = $entry->id;
        }

        return $ids;
    }
}
