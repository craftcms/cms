<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Conditions\RelationalFieldConditionRule;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Support\Facades\Elements;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $field = Field::factory()->create(['handle' => 'relatedEntries', 'type' => Entries::class]);
    app(Fields::class)->invalidateCaches();
    app(Fields::class)->refreshFields();

    $twiceLayout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $field->uid, 'handle' => 'firstEntries']),
        new CustomField(config: ['fieldUid' => $field->uid, 'handle' => 'secondEntries']),
    ])->create();
    $onceLayout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $field->uid, 'handle' => 'firstEntries']),
    ])->create();
    $otherHandlesLayout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $field->uid, 'handle' => 'thirdEntries']),
        new CustomField(config: ['fieldUid' => $field->uid, 'handle' => 'fourthEntries']),
    ])->create();

    $this->targetA = EntryModel::factory()->create()->id;
    $this->targetB = EntryModel::factory()->create()->id;

    $saveEntry = function (FieldLayout $layout, array $values): int {
        $entry = entryQuery()->id(EntryModel::factory()->withFieldLayout($layout)->create()->id)->one();
        $entry->setFieldValues($values);
        expect(Elements::saveElement($entry))->toBeTrue();

        return $entry->id;
    };

    $this->sourceIds = [
        $saveEntry($twiceLayout, ['firstEntries' => [$this->targetA], 'secondEntries' => [$this->targetB]]),
        $saveEntry($twiceLayout, ['firstEntries' => [$this->targetB], 'secondEntries' => []]),
        $saveEntry($twiceLayout, ['firstEntries' => [], 'secondEntries' => [$this->targetA, $this->targetB]]),
        $saveEntry($onceLayout, ['firstEntries' => [$this->targetA]]),
        $saveEntry($otherHandlesLayout, ['thirdEntries' => [$this->targetA, $this->targetB]]),
    ];

    // Relations saved before Craft 5.3 are only in the relations table
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $this->sourceIds[3])->update(['content' => null]);
});

test('relation field conditions check only the selected instance', function (string $operator, array $expected) {
    $field = entryQuery()->id($this->sourceIds[0])->one()->getFieldLayout()->getFieldByHandle('secondEntries');
    $condition = EntryElement::createCondition();
    $condition->setConditionRules([[
        'class' => RelationalFieldConditionRule::class,
        'fieldUid' => $field->uid,
        'layoutElementUid' => $field->layoutElement->uid,
        'operator' => $operator,
        'elementIds' => [$this->targetA],
    ]]);
    $query = entryQuery()->id(array_slice($this->sourceIds, 0, 3))->orderBy('elements.id');
    $condition->modifyQuery($query);

    expect($query->ids())->toBe(array_map(fn (int $i): int => $this->sourceIds[$i], $expected));
})->with([
    'relatedTo' => ['relatedTo', [2]],
    'empty' => ['empty', [1]],
    'notempty' => ['notempty', [0, 2]],
]);

test('relation field queries match targets only in the queried instance', function (string $handle, Closure $value, array $expected) {
    $ids = entryQuery()
        ->id($this->sourceIds)
        ->{$handle}($value($this->targetA, $this->targetB))
        ->orderBy('elements.id')
        ->ids();

    expect($ids)->toBe(array_map(fn (int $i): int => $this->sourceIds[$i], $expected));
})->with([
    'first, ID' => ['firstEntries', fn (int $a, int $b): array => [$b], [1]],
    'second, ID' => ['secondEntries', fn (int $a, int $b): array => [$a], [2]],
    'first, ID in a single-instance layout' => ['firstEntries', fn (int $a, int $b): array => [$a], [0, 3]],
    'first, any of' => ['firstEntries', fn (int $a, int $b): array => [$a, $b], [0, 1, 3]],
    'first, all of' => ['firstEntries', fn (int $a, int $b): array => ['and', $a, $b], []],
    'third, ID' => ['thirdEntries', fn (int $a, int $b): array => [$a], [4]],
    'second, all of' => ['secondEntries', fn (int $a, int $b): array => ['and', $a, $b], [2]],
    'first, element' => ['firstEntries', fn (int $a, int $b): array => [entryQuery()->id($b)->status(null)->one()], [1]],
    'second, element query' => ['secondEntries', fn (int $a, int $b): EntryQuery => entryQuery()->id($b)->status(null), [0, 2]],
    'first, unsaved element' => ['firstEntries', fn (int $a, int $b): array => [new EntryElement], []],
    'first, any of with an unsaved element' => ['firstEntries', fn (int $a, int $b): array => [$b, new EntryElement], [1]],
    'first, all of with an unsaved element' => ['firstEntries', fn (int $a, int $b): array => ['and', $b, new EntryElement], []],
]);
