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
use craft\base\Field;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Money;
use craft\fields\Number;
use craft\fields\PlainText;
use craft\fields\Range;
use craft\helpers\Json;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;
use yii\db\Expression;
use yii\db\Schema;

/**
 * Tests that numeric custom field values keep their precision in query conditions and sorting.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class NumericValueSqlTest extends TestCase
{
    private ?FieldInterface $field = null;
    private ?EntryType $entryType = null;
    private ?Section $section = null;

    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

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

    /**
     * @param array $values Stored values, where the 1st and 3rd are at or above `$threshold`, and they sort as 2nd, 4th, 3rd, 1st
     */
    #[DataProvider('fieldDataProvider')]
    public function testValuesCompareAndSortWithFullPrecision(FieldInterface $field, array $values, string $threshold, string $match): void
    {
        $ids = $this->_saveEntries($field, $values);
        $query = function (?string $value = null) use ($ids): EntryQuery {
            $query = Entry::find()->id($ids)->orderBy('elements.id');
            Craft::configure($query, ['numericValue' => $value]);
            return $query;
        };

        self::assertSame([$ids[0], $ids[2]], $query(">= $threshold")->ids());
        self::assertSame([$ids[1], $ids[3]], $query("< $threshold")->ids());
        self::assertSame([$ids[2]], $query($match)->ids());

        $valueSql = $this->entryType->getFieldLayout()->getFieldByHandle('numericValue')->getValueSql();
        self::assertSame([$ids[1], $ids[3], $ids[2], $ids[0]], $query()->orderBy(new Expression($valueSql))->ids());
    }

    public function testValuesSavedBeforeAndAfterShowingAUnitCompareAndSort(): void
    {
        $field = new Number(['decimals' => 3, 'min' => null]);
        $ids = $this->_saveEntries($field, [10.5, -2.25]);

        foreach ([4.75, 2.125] as $value) {
            $entry = new Entry([
                'sectionId' => $this->section->id,
                'typeId' => $this->entryType->id,
                'title' => (string)$value,
            ]);
            /** @var Number $layoutField */
            $layoutField = $entry->getFieldLayout()->getFieldByHandle('numericValue');
            $layoutField->showUnit = true;
            $layoutField->units = ['mile'];
            $entry->setFieldValue('numericValue', ['value' => $value, 'unit' => 'mile']);
            if (!Craft::$app->getElements()->saveElement($entry)) {
                throw new RuntimeException('Could not save the entry: ' . implode(', ', $entry->getFirstErrors()));
            }
            $ids[] = $entry->id;
        }

        $layoutElement = $layoutField->layoutElement;
        $content = (new Query())
            ->select('content')
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $ids[2]])
            ->scalar();
        self::assertEquals(['value' => 4.75, 'unit' => 'mile'], Json::decode($content)[$layoutElement->uid]);

        $query = function (?string $value = null) use ($ids): EntryQuery {
            $query = Entry::find()->id($ids)->orderBy('elements.id');
            Craft::configure($query, ['numericValue' => $value]);
            return $query;
        };

        self::assertSame([$ids[0], $ids[2]], $query('>= 4')->ids());
        self::assertSame([$ids[1], $ids[3]], $query('< 4')->ids());
        self::assertSame([$ids[2]], $query('4.75')->ids());
        self::assertSame([$ids[1], $ids[3], $ids[2], $ids[0]], $query()->orderBy(new Expression($layoutField->getValueSql()))->ids());
        // Range fields, which Number fields can be converted to, read both shapes too
        $range = new Range(['min' => -10, 'max' => 20]);
        $range->layoutElement = $layoutField->layoutElement;
        self::assertSame([$ids[1], $ids[3], $ids[2], $ids[0]], $query()->orderBy(new Expression($range->getValueSql()))->ids());
        // So do Money fields
        $money = new Money(['currency' => 'USD']);
        $money->layoutElement = $layoutField->layoutElement;
        self::assertSame([$ids[1], $ids[3], $ids[2], $ids[0]], $query()->orderBy(new Expression($money->getValueSql()))->ids());

        // The unit is a string, even on PostgreSQL, which casts the value to a number
        self::assertSame([$ids[2], $ids[3]], $query()->andWhere(new Expression(sprintf("%s = 'mile'", $layoutField->getValueSql('unit'))))->ids());
    }

    #[DataProvider('incompatibleValues')]
    public function testSortingAfterChangingToNumber(int $decimals, string $incompatible): void
    {
        if (!Craft::$app->getDb()->getIsPgsql()) {
            self::markTestSkipped('PostgreSQL numeric field regression.');
        }

        $ids = $this->_saveEntries(new PlainText(), [$incompatible, '5555555555', '9']);
        $field = new Number(['decimals' => $decimals]);
        $field->layoutElement = $this->entryType->getFieldLayout()->getFieldByHandle('numericValue')->layoutElement;
        $query = Entry::find()->id($ids)->orderBy(new Expression($field->getValueSql()));
        self::assertSame([$ids[2], $ids[1], $ids[0]], $query->ids());
    }

    public static function incompatibleValues(): array
    {
        return [
            'text' => [0, 'unknown'],
            'fraction in a whole number field' => [0, '1.5'],
            'text in a decimal field' => [2, 'unknown'],
        ];
    }

    public static function fieldDataProvider(): array
    {
        $fractional = [10.5, -2.25, 4.75, 2.125];

        return [
            'fractional range' => [
                new Range(['min' => -10, 'max' => 20, 'step' => 0.125]),
                $fractional,
                '4',
                '4.75',
            ],
            // Amounts above 99,999,999.99 exceed DECIMAL(10,0) in minor units
            'large money' => [
                new Money(['currency' => 'USD']),
                ['20000000000', '1000', '15000000000', '5000'],
                '100000000',
                '150000000',
            ],
            'plugin decimal without precision' => [
                new NumericValueSqlTestField(['columnType' => Schema::TYPE_DECIMAL]),
                $fractional,
                '4',
                '4.75',
            ],
            'plugin decimal with precision' => [
                new NumericValueSqlTestField(['columnType' => 'decimal(12,3)']),
                $fractional,
                '4',
                '4.75',
            ],
        ];
    }

    /**
     * @return int[]
     */
    private function _saveEntries(FieldInterface $field, array $values): array
    {
        $field->name = 'Numeric Value';
        $field->handle = 'numericValue';
        if (!Craft::$app->getFields()->saveField($field)) {
            throw new RuntimeException('Could not save the field: ' . implode(', ', $field->getFirstErrors()));
        }
        $this->field = $field;

        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $fieldLayout]);
        $tab->setElements([new CustomField($field)]);
        $fieldLayout->setTabs([$tab]);
        $this->entryType = new EntryType(['name' => 'Numeric Value SQL', 'handle' => 'numericValueSql']);
        $this->entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save the entry type.');
        }

        $this->section = new Section([
            'name' => 'Numeric Value SQL',
            'handle' => 'numericValueSql',
            'type' => Section::TYPE_CHANNEL,
        ]);
        $this->section->setEntryTypes([$this->entryType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'hasUrls' => false,
            ]),
        ]);
        if (!Craft::$app->getEntries()->saveSection($this->section)) {
            throw new RuntimeException('Could not save the section.');
        }

        $ids = [];
        foreach ($values as $value) {
            $entry = new Entry([
                'sectionId' => $this->section->id,
                'typeId' => $this->entryType->id,
                'title' => (string)$value,
            ]);
            $entry->setFieldValue('numericValue', $value);
            if (!Craft::$app->getElements()->saveElement($entry)) {
                throw new RuntimeException('Could not save the entry: ' . implode(', ', $entry->getFirstErrors()));
            }
            $ids[] = $entry->id;
        }

        return $ids;
    }
}

/**
 * A plugin field type that stores numbers with a configurable column type.
 */
class NumericValueSqlTestField extends Field
{
    public string $columnType = Schema::TYPE_DECIMAL;

    public static function dbType(): string
    {
        return Schema::TYPE_DECIMAL;
    }

    protected function dbTypeForValueSql(): string
    {
        return $this->columnType;
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        return $value === null ? null : (float)$value;
    }
}
