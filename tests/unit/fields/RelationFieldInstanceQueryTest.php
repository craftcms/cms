<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Table;
use craft\elements\conditions\entries\EntryCondition;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\conditions\RelationalFieldConditionRule;
use craft\fields\Entries;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;
use yii\db\Connection;

/**
 * Tests querying a relation field that is used more than once in a field layout.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.7
 */
class RelationFieldInstanceQueryTest extends TestCase
{
    private Entries $field;
    private EntryType $entryType;
    private EntryType $singleInstanceEntryType;
    private EntryType $otherHandlesEntryType;
    private Section $section;
    /** @var int[] */
    private array $sourceIds = [];
    private int $targetA;
    private int $targetB;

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

        $this->field = new Entries(['name' => 'Related Entries', 'handle' => 'relatedEntries', 'localizeRelations' => true]);
        if (!Craft::$app->getFields()->saveField($this->field)) {
            throw new RuntimeException('Could not save the field.');
        }

        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $fieldLayout]);
        $tab->setElements([
            new CustomField($this->field, ['handle' => 'firstEntries']),
            new CustomField($this->field, ['handle' => 'secondEntries']),
        ]);
        $fieldLayout->setTabs([$tab]);
        $this->entryType = new EntryType(['name' => 'Instance Query', 'handle' => 'instanceQuery']);
        $this->entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save the entry type.');
        }

        // Uses the field once, with the same handle as the first instance above
        $singleInstanceLayout = new FieldLayout(['type' => Entry::class]);
        $singleInstanceTab = new FieldLayoutTab(['name' => 'Content', 'layout' => $singleInstanceLayout]);
        $singleInstanceTab->setElements([new CustomField($this->field, ['handle' => 'firstEntries'])]);
        $singleInstanceLayout->setTabs([$singleInstanceTab]);
        $this->singleInstanceEntryType = new EntryType(['name' => 'Single Instance Query', 'handle' => 'singleInstanceQuery']);
        $this->singleInstanceEntryType->setFieldLayout($singleInstanceLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->singleInstanceEntryType)) {
            throw new RuntimeException('Could not save the entry type.');
        }

        // Uses the field more than once, under other handles
        $otherHandlesLayout = new FieldLayout(['type' => Entry::class]);
        $otherHandlesTab = new FieldLayoutTab(['name' => 'Content', 'layout' => $otherHandlesLayout]);
        $otherHandlesTab->setElements([
            new CustomField($this->field, ['handle' => 'thirdEntries']),
            new CustomField($this->field, ['handle' => 'fourthEntries']),
        ]);
        $otherHandlesLayout->setTabs([$otherHandlesTab]);
        $this->otherHandlesEntryType = new EntryType(['name' => 'Other Handles Query', 'handle' => 'otherHandlesQuery']);
        $this->otherHandlesEntryType->setFieldLayout($otherHandlesLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->otherHandlesEntryType)) {
            throw new RuntimeException('Could not save the entry type.');
        }

        $this->section = new Section([
            'name' => 'Instance Query',
            'handle' => 'instanceQuery',
            'type' => Section::TYPE_CHANNEL,
        ]);
        $this->section->setEntryTypes([$this->entryType, $this->singleInstanceEntryType, $this->otherHandlesEntryType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'hasUrls' => false,
            ]),
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getSiteByHandle('testSite1')->id,
                'hasUrls' => false,
            ]),
        ]);
        if (!Craft::$app->getEntries()->saveSection($this->section)) {
            throw new RuntimeException('Could not save the section.');
        }

        $this->targetA = $this->_saveEntry([]);
        $this->targetB = $this->_saveEntry([]);
        $this->sourceIds = [
            $this->_saveEntry(['firstEntries' => [$this->targetA], 'secondEntries' => [$this->targetB]]),
            $this->_saveEntry(['firstEntries' => [$this->targetB], 'secondEntries' => []]),
            $this->_saveEntry(['firstEntries' => [], 'secondEntries' => [$this->targetA, $this->targetB]]),
            $this->_saveEntry(['firstEntries' => [$this->targetA]], $this->singleInstanceEntryType),
            $this->_saveEntry(['thirdEntries' => [$this->targetA, $this->targetB]], $this->otherHandlesEntryType),
        ];

        // Entries saved before Craft 5.3 only have their relations in the relations table
        Craft::$app->getDb()->createCommand()
            ->update(Table::ELEMENTS_SITES, ['content' => null], ['elementId' => $this->sourceIds[3]])
            ->execute();
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getEntries()->deleteEntryType($this->singleInstanceEntryType);
        Craft::$app->getEntries()->deleteEntryType($this->otherHandlesEntryType);
        Craft::$app->getFields()->deleteField($this->field);
        parent::_after();
    }

    /**
     * @param int[] $expected Indexes of the source entries that should match
     */
    #[DataProvider('queryDataProvider')]
    public function testMatchesTargetsOnlyInTheQueriedInstance(string $handle, callable $value, array $expected): void
    {
        $query = Entry::find()->id($this->sourceIds)->orderBy('elements.id');
        Craft::configure($query, [$handle => $value($this->targetA, $this->targetB)]);

        self::assertSame(
            array_map(fn (int $i): int => $this->sourceIds[$i], $expected),
            $query->ids(),
        );
    }

    public function testKeepsTheQuerySiteWhenResolvingATargetQuery(): void
    {
        // Relate the single-instance layout entry in the primary site only
        $entry = Entry::find()->id($this->sourceIds[3])->site('testSite1')->status(null)->one();
        $entry->setFieldValue('firstEntries', []);
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException('Could not save the entry.');
        }

        // Resolving a target query with custom field params clears the active query
        $target = Entry::find()->id($this->targetA)->status(null);
        Craft::configure($target, ['secondEntries' => ':empty:']);
        $query = Entry::find()->site('testSite1')->id($this->sourceIds)->orderBy('elements.id');
        Craft::configure($query, ['firstEntries' => $target]);

        self::assertSame([$this->sourceIds[0]], $query->ids());
    }

    public function testResolvesATargetQueryOnce(): void
    {
        $target = new class(Entry::class) extends EntryQuery {
            public int $idsCalls = 0;

            public function ids(?Connection $db = null): array
            {
                $this->idsCalls++;
                return parent::ids($db);
            }
        };
        $target->id($this->targetA)->status(null);

        // `firstEntries` is in a multi-instance layout and a single-instance layout
        $query = Entry::find()->id($this->sourceIds)->orderBy('elements.id');
        Craft::configure($query, ['firstEntries' => $target]);

        self::assertSame([$this->sourceIds[0], $this->sourceIds[3]], $query->ids());
        self::assertSame(1, $target->idsCalls);
    }

    /**
     * Conditions built from a request can carry their own field layouts, whose handles haven't been validated.
     */
    public function testConditionLayoutHandlesStayOutOfTheSql(): void
    {
        $layoutElementUid = StringHelper::UUID();
        /** @var EntryCondition $condition */
        $condition = Craft::$app->getConditions()->createConditionFromRequest([
            'class' => EntryCondition::class,
            'elementType' => Entry::class,
            'fieldLayouts' => [
                [
                    'tabs' => [
                        [
                            'name' => 'Content',
                            'elements' => [
                                [
                                    'type' => CustomField::class,
                                    'fieldUid' => $this->field->uid,
                                    'uid' => $layoutElementUid,
                                    'handle' => 'x`)) OR 1=1 #',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'conditionRules' => [
                [
                    'class' => RelationalFieldConditionRule::class,
                    'fieldUid' => $this->field->uid,
                    'layoutElementUid' => $layoutElementUid,
                    'operator' => 'notempty',
                ],
            ],
        ]);

        $query = Entry::find()
            ->id([...$this->sourceIds, $this->targetA, $this->targetB])
            ->orderBy('elements.id');
        $condition->modifyQuery($query);

        self::assertSame($this->sourceIds, $query->ids());
    }

    public static function queryDataProvider(): array
    {
        return [
            'first, ID' => ['firstEntries', fn (int $a, int $b): array => [$b], [1]],
            'second, ID' => ['secondEntries', fn (int $a, int $b): array => [$a], [2]],
            'first, ID in a single-instance layout' => ['firstEntries', fn (int $a, int $b): array => [$a], [0, 3]],
            'first, any of' => ['firstEntries', fn (int $a, int $b): array => [$a, $b], [0, 1, 3]],
            'first, all of' => ['firstEntries', fn (int $a, int $b): array => ['and', $a, $b], []],
            'third, ID' => ['thirdEntries', fn (int $a, int $b): array => [$a], [4]],
            'second, all of' => ['secondEntries', fn (int $a, int $b): array => ['and', $a, $b], [2]],
            'first, element' => ['firstEntries', fn (int $a, int $b): array => [Entry::find()->id($b)->status(null)->one()], [1]],
            'second, element query' => ['secondEntries', fn (int $a, int $b): EntryQuery => Entry::find()->id($b)->status(null), [0, 2]],
            'first, unsaved element' => ['firstEntries', fn (int $a, int $b): array => [new Entry()], []],
            'first, any of with an unsaved element' => ['firstEntries', fn (int $a, int $b): array => [$b, new Entry()], [1]],
            'first, all of with an unsaved element' => ['firstEntries', fn (int $a, int $b): array => ['and', $b, new Entry()], []],
        ];
    }

    private function _saveEntry(array $values, ?EntryType $entryType = null): int
    {
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => ($entryType ?? $this->entryType)->id,
            'title' => 'Entry',
        ]);
        $entry->setFieldValues($values);
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException('Could not save the entry: ' . implode(', ', $entry->getFirstErrors()));
        }

        return $entry->id;
    }
}
