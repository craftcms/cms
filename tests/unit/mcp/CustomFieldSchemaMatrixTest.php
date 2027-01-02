<?php

namespace crafttests\unit\mcp;

use Craft;
use craft\elements\ContentBlock as ContentBlockElement;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\errors\InvalidElementException;
use craft\fieldlayoutelements\CustomField;
use craft\fields\ContentBlock;
use craft\fields\Matrix;
use craft\gql\GqlEntityRegistry;
use craft\mcp\schema\CustomFieldSchema;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\test\TestCase;
use crafttests\fixtures\NemFieldLayoutFixture;
use crafttests\fixtures\NemSectionFixture;
use crafttests\fixtures\SitesFixture;
use Mcp\Server\Exception\ToolCallException;
use UnitTester;

class CustomFieldSchemaMatrixTest extends TestCase
{
    protected UnitTester $tester;

    public function _fixtures(): array
    {
        return [
            'sites' => ['class' => SitesFixture::class],
            'nemFieldLayout' => ['class' => NemFieldLayoutFixture::class],
            'nemSection' => ['class' => NemSectionFixture::class],
        ];
    }

    public function testNewEntriesAreSavedWithoutSortOrder(): void
    {
        $owner = $this->save($this->owner(), [
            'entries' => [
                ['nemBlock' => ['id' => 'new1', 'nemText' => 'First']],
                ['nemBlock' => ['nemText' => 'Second']],
            ],
        ]);

        self::assertSame(['First', 'Second'], $this->texts($owner));
    }

    public function testNewEntriesWithoutSortOrderAreAddedAfterExistingEntries(): void
    {
        $owner = $this->save($this->owner(), [
            'sortOrder' => ['new1'],
            'entries' => [['nemBlock' => ['id' => 'new1', 'nemText' => 'Existing']]],
        ]);

        $owner = $this->save(Entry::find()->id($owner->id)->one(), [
            'entries' => [['nemBlock' => ['id' => 'new1', 'nemText' => 'Added']]],
        ]);

        self::assertSame(['Existing', 'Added'], $this->texts($owner));
    }

    public function testNestedTimeFieldsAcceptTimesOfDay(): void
    {
        $owner = $this->save($this->owner(), [
            'entries' => [['nemBlock' => ['nemText' => 'Evening', 'nemTime' => '16:30']]],
        ]);

        $entry = Entry::find()->ownerId($owner->id)->status(null)->one();
        self::assertSame('16:30', $entry->getFieldValue('nemTime')?->format('H:i'));
    }

    public function testNestedLinkFieldsKeepTheAdvancedAttributesAnUpdateLeavesOut(): void
    {
        $owner = $this->save($this->owner(), [
            'entries' => [['nemBlock' => ['nemLink' => ['type' => 'url', 'value' => 'https://example.com', 'target' => '_blank', 'title' => 'Example site']]]],
        ]);
        [$id] = $this->ids($owner);

        $this->save(Entry::find()->id($owner->id)->one(), [
            'entries' => [['nemBlock' => ['id' => $id, 'nemLink' => ['type' => 'url', 'value' => 'https://example.com/new']]]],
        ]);

        $link = $this->entries($owner, 'nemMatrix')[0]->getFieldValue('nemLink');
        self::assertSame('https://example.com/new', $link->getUrl());
        self::assertSame('_blank', $link->target);
        self::assertSame('Example site', $link->title);
    }

    public function testLinkFieldsInContentBlocksKeepTheAdvancedAttributesAnUpdateLeavesOut(): void
    {
        $contentBlock = new ContentBlock(['name' => 'NEM Content Block', 'handle' => 'nemContentBlock']);
        $contentBlockLayout = new FieldLayout(['type' => ContentBlockElement::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $contentBlockLayout]);
        $tab->setElements([new CustomField(Craft::$app->getFields()->getFieldByHandle('nemLink'))]);
        $contentBlockLayout->setTabs([$tab]);
        $contentBlock->setFieldLayout($contentBlockLayout);
        self::assertTrue(Craft::$app->getFields()->saveField($contentBlock));

        $layout = Craft::$app->getEntries()->getEntryTypeByHandle('nemBlock')->getFieldLayout();
        $tab = $layout->getTabs()[0];
        $tab->setElements([...$tab->getElements(), new CustomField($contentBlock)]);
        self::assertTrue(Craft::$app->getFields()->saveLayout($layout));
        Craft::$app->getEntries()->refreshEntryTypes();
        GqlEntityRegistry::flush();

        $owner = $this->save($this->owner(), [
            'entries' => [['nemBlock' => ['nemContentBlock' => ['nemLink' => ['type' => 'url', 'value' => 'https://example.com', 'target' => '_blank']]]]],
        ]);
        [$id] = $this->ids($owner);

        $this->save(Entry::find()->id($owner->id)->one(), [
            'entries' => [['nemBlock' => ['id' => $id, 'nemContentBlock' => ['nemLink' => ['type' => 'url', 'value' => 'https://example.com/new']]]]],
        ]);

        $link = $this->entries($owner, 'nemMatrix')[0]->getFieldValue('nemContentBlock')->getFieldValue('nemLink');
        self::assertSame('https://example.com/new', $link->getUrl());
        self::assertSame('_blank', $link->target);
    }

    public function testSchemaListsOnlyTheAdvancedAttributesNestedLinkFieldsShow(): void
    {
        $schema = (new CustomFieldSchema())->forElement($this->owner());
        $link = $schema['properties']['nemMatrix']['properties']['entries']['items']['properties']['nemBlock']['properties']['nemLink'];

        self::assertSame(['type', 'value', 'label', 'target', 'title'], array_keys($link['properties']));
    }

    public function testNestedTimeFieldsRejectUnparseableValues(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('nemMatrix: nemTime: The value couldn’t be parsed.');

        (new CustomFieldSchema())->prepareValues($this->owner(), ['nemMatrix' => [
            'entries' => [['nemBlock' => ['nemTime' => 'not-a-time']]],
        ]]);
    }

    public function testNestedMoneyFieldsTakeIntegersInTheMinorUnit(): void
    {
        $owner = $this->save($this->owner(), [
            'entries' => [['nemBlock' => ['nemPrice' => 1250]]],
        ]);

        $entry = Entry::find()->ownerId($owner->id)->status(null)->one();
        self::assertSame('1250', $entry->getFieldValue('nemPrice')?->getAmount());

        $schema = (new CustomFieldSchema())->forElement($owner);
        $price = $schema['properties']['nemMatrix']['properties']['entries']['items']['properties']['nemBlock']['properties']['nemPrice'];
        self::assertSame(['type' => ['integer', 'null'], 'description' => 'An integer amount in the minor unit of USD. For example, 1234 is 12.34 USD.'], $price);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Invalid fields: /nemMatrix/entries/0/nemBlock/nemPrice: ');

        (new CustomFieldSchema())->prepareValues($this->owner(), ['nemMatrix' => [
            'entries' => [['nemBlock' => ['nemPrice' => 12.5]]],
        ]]);
    }

    public function testSortOrderMustListNewEntries(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('nemMatrix: Add new2 to `sortOrder`');

        (new CustomFieldSchema())->prepareValues($this->owner(), ['nemMatrix' => [
            'sortOrder' => ['new1'],
            'entries' => [
                ['nemBlock' => ['id' => 'new1', 'nemText' => 'Listed']],
                ['nemBlock' => ['id' => 'new2', 'nemText' => 'Unlisted']],
            ],
        ]]);
    }

    public function testSortOrderMustListExistingEntries(): void
    {
        $owner = $this->save($this->owner(), [
            'entries' => [['nemBlock' => ['nemText' => 'First']], ['nemBlock' => ['nemText' => 'Second']]],
        ]);
        [$first, $second] = $this->ids($owner);

        try {
            $this->save(Entry::find()->id($owner->id)->one(), ['sortOrder' => [$second]]);
            self::fail('Leaving an existing entry out of sortOrder should be rejected.');
        } catch (ToolCallException $exception) {
            self::assertStringContainsString("nemMatrix: `sortOrder` leaves out existing entries $first.", $exception->getMessage());
        }

        self::assertSame(['First', 'Second'], $this->texts($owner));
    }

    public function testEmptyValuesKeepExistingEntries(): void
    {
        $owner = $this->save($this->owner(), [
            'entries' => [['nemBlock' => ['nemText' => 'First']], ['nemBlock' => ['nemText' => 'Second']]],
        ]);

        $this->save(Entry::find()->id($owner->id)->one(), ['delete' => []]);
        $this->save(Entry::find()->id($owner->id)->one(), []);

        self::assertSame(['First', 'Second'], $this->texts($owner));
    }

    public function testEntriesGivenByUidAreCheckedLikeIds(): void
    {
        $owner = $this->save($this->owner(), [
            'entries' => [['nemBlock' => ['nemText' => 'First']], ['nemBlock' => ['nemText' => 'Second']]],
        ]);
        [$first, $second] = array_map(fn (int $id): mixed => Entry::find()->id($id)->status(null)->one(), $this->ids($owner));

        try {
            $this->save(Entry::find()->id($owner->id)->one(), ['sortOrder' => [$second->uid]]);
            self::fail('Leaving an existing entry out of sortOrder by UID should be rejected.');
        } catch (ToolCallException $exception) {
            self::assertStringContainsString("leaves out existing entries $first->id.", $exception->getMessage());
        }

        $this->save(Entry::find()->id($owner->id)->one(), [
            'delete' => [$first->uid],
            'entries' => [['nemBlock' => ['id' => "uid:$second->uid", 'nemText' => 'Edited']]],
        ]);

        self::assertSame(['Edited'], $this->texts($owner));
        self::assertSame([$second->id], $this->ids($owner));
    }

    public function testDeleteRemovesOnlyListedEntries(): void
    {
        $owner = $this->save($this->owner(), [
            'entries' => [['nemBlock' => ['nemText' => 'First']], ['nemBlock' => ['nemText' => 'Second']], ['nemBlock' => ['nemText' => 'Third']]],
        ]);
        [, $second, $third] = $this->ids($owner);

        $owner = $this->save(Entry::find()->id($owner->id)->one(), ['delete' => [$second]]);
        self::assertSame(['First', 'Third'], $this->texts($owner));

        $owner = $this->save(Entry::find()->id($owner->id)->one(), [
            'sortOrder' => ['new1'],
            'delete' => [$this->ids($owner)[0], $third],
            'entries' => [['nemBlock' => ['id' => 'new1', 'nemText' => 'Replacement']]],
        ]);
        self::assertSame(['Replacement'], $this->texts($owner));
    }

    public function testNestedMatrixValuesFollowTheSameRules(): void
    {
        $this->nestMatrixInBlocks();
        $owner = $this->save($this->owner(), [
            'entries' => [['nemBlock' => ['nemText' => 'Column', 'nemInner' => ['entries' => [
                ['nemBlock' => ['nemText' => 'A']],
                ['nemBlock' => ['nemText' => 'B']],
            ]]]]],
        ]);
        $column = $this->ids($owner)[0];
        [$a, $b] = $this->ids(Entry::find()->id($column)->status(null)->one(), 'nemInner');
        $reload = fn (): mixed => Entry::find()->id($owner->id)->one();
        $update = fn (array $inner, int|string|null $id = null): array => ['entries' => [['nemBlock' => ['id' => $id ?? $column, 'nemInner' => $inner]]]];

        // The parent entry can be given by ID or UID
        foreach ([$column, 'uid:' . Entry::find()->id($column)->status(null)->one()->uid] as $id) {
            try {
                $this->save($reload(), $update(['sortOrder' => [$b]], $id));
                self::fail('Leaving a nested entry out of sortOrder should be rejected.');
            } catch (ToolCallException $exception) {
                self::assertStringContainsString("nemMatrix[$column].nemInner: `sortOrder` leaves out existing entries $a.", $exception->getMessage());
            }
        }

        $this->save($reload(), $update([
            'sortOrder' => [$b, 'new1'],
            'delete' => [$a],
            'entries' => [['nemBlock' => ['id' => 'new1', 'nemText' => 'C']]],
        ]));

        self::assertSame(['B', 'C'], $this->texts(Entry::find()->id($column)->status(null)->one(), 'nemInner'));
    }

    public function testSchemaDescribesDeleteForNestedMatrixFields(): void
    {
        $this->nestMatrixInBlocks();
        $schema = (new CustomFieldSchema())->forElement($this->owner());
        $inner = $schema['properties']['nemMatrix']['properties']['entries']['items']['properties']['nemBlock']['properties']['nemInner'];

        self::assertArrayHasKey('delete', $schema['properties']['nemMatrix']['properties']);
        self::assertArrayHasKey('delete', $inner['properties']);
    }

    public function testFieldsThatTakeBlocksFollowTheSameRules(): void
    {
        $field = new BlocksFieldStub(['name' => 'NEM Blocks', 'handle' => 'nemBlocks']);
        self::assertTrue(Craft::$app->getFields()->saveField($field));

        $layout = $this->owner()->getFieldLayout();
        $tab = $layout->getTabs()[0];
        $tab->setElements([...$tab->getElements(), new CustomField($field)]);
        self::assertTrue(Craft::$app->getFields()->saveLayout($layout));
        Craft::$app->getEntries()->refreshEntryTypes();
        GqlEntityRegistry::flush();

        $schema = new CustomFieldSchema();
        $blocks = [['nemBlock' => ['nemText' => 'First']], ['nemBlock' => ['nemText' => 'Second']]];
        $value = $schema->prepareValues($this->owner(), ['nemBlocks' => ['blocks' => $blocks]])['nemBlocks'];

        self::assertSame(['new:1', 'new:2'], $value['sortOrder']);

        try {
            $schema->prepareValues($this->owner(), ['nemBlocks' => ['sortOrder' => ['new:1'], 'blocks' => $blocks]]);
            self::fail('Leaving a new block out of sortOrder should be rejected.');
        } catch (ToolCallException $exception) {
            self::assertStringContainsString('nemBlocks: Add new:2 to `sortOrder`, which lists the blocks to keep in order', $exception->getMessage());
        }

        self::assertArrayHasKey('delete', $schema->forElement($this->owner())['properties']['nemBlocks']['properties']);
    }

    /**
     * Adds a Matrix field to the NEM block entry type, so blocks can hold blocks.
     */
    private function nestMatrixInBlocks(): void
    {
        $inner = new Matrix(['name' => 'NEM Inner', 'handle' => 'nemInner', 'propagationMethod' => PropagationMethod::None]);
        $inner->setEntryTypes([Craft::$app->getEntries()->getEntryTypeByHandle('nemBlock')]);
        self::assertTrue(Craft::$app->getFields()->saveField($inner));

        $layout = Craft::$app->getEntries()->getEntryTypeByHandle('nemBlock')->getFieldLayout();
        $tab = $layout->getTabs()[0];
        $tab->setElements([...$tab->getElements(), new CustomField($inner)]);
        self::assertTrue(Craft::$app->getFields()->saveLayout($layout));

        Craft::$app->getEntries()->refreshEntryTypes();
        GqlEntityRegistry::flush();
    }

    private function owner(): Entry
    {
        return new Entry([
            'sectionId' => 3000,
            'typeId' => 3000,
            'title' => 'MCP Matrix owner',
        ]);
    }

    private function save(Entry $owner, array $matrixValue): Entry
    {
        $owner->setFieldValues((new CustomFieldSchema())->prepareValues($owner, ['nemMatrix' => $matrixValue]));

        if (!Craft::$app->getElements()->saveElement($owner)) {
            throw new InvalidElementException($owner);
        }

        return $owner;
    }

    /** @return list<string|null> */
    private function texts(Entry $owner, string $handle = 'nemMatrix'): array
    {
        return array_map(
            static fn (Entry $entry): ?string => $entry->getFieldValue('nemText'),
            $this->entries($owner, $handle),
        );
    }

    /** @return list<int> */
    private function ids(Entry $owner, string $handle = 'nemMatrix'): array
    {
        return array_map(static fn (Entry $entry): int => $entry->id, $this->entries($owner, $handle));
    }

    /** @return list<Entry> */
    private function entries(Entry $owner, string $handle): array
    {
        return Entry::find()->ownerId($owner->id)->field($handle)->status(null)->orderBy(['elements_owners.sortOrder' => SORT_ASC])->all();
    }
}
