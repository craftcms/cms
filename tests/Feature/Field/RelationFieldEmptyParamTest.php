<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Support\Facades\Elements;

test('empty params check each placement of a relation field used twice in a layout', function (): void {
    $field = Field::factory()->create(['handle' => 'relatedEntries', 'type' => Entries::class]);
    app(Fields::class)->invalidateCaches();
    app(Fields::class)->refreshFields();

    $twiceLayout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $field->uid]),
        new CustomField(config: ['fieldUid' => $field->uid, 'handle' => 'otherEntries']),
    ])->create();
    $onceLayout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $field->uid]),
    ])->create();
    $target = EntryModel::factory()->create()->id;

    $saveEntry = function (FieldLayout $layout, array $values): int {
        $entry = entryQuery()->id(EntryModel::factory()->withFieldLayout($layout)->create()->id)->one();
        foreach ($values as $handle => $value) {
            $entry->setFieldValue($handle, $value);
        }
        expect(Elements::saveElement($entry))->toBeTrue();

        return $entry->id;
    };

    $missing = $saveEntry($twiceLayout, []);
    $empty = $saveEntry($twiceLayout, ['relatedEntries' => [], 'otherEntries' => []]);
    $first = $saveEntry($twiceLayout, ['relatedEntries' => [$target], 'otherEntries' => []]);
    $second = $saveEntry($twiceLayout, ['relatedEntries' => [], 'otherEntries' => [$target]]);
    $onceEmpty = $saveEntry($onceLayout, []);
    $onceFilled = $saveEntry($onceLayout, ['relatedEntries' => [$target]]);

    $ids = fn (string $handle, string $value) => entryQuery()
        ->id([$missing, $empty, $first, $second, $onceEmpty, $onceFilled])
        ->{$handle}($value)
        ->orderBy('elements.id')
        ->ids();

    expect($ids('relatedEntries', ':empty:'))->toBe([$missing, $empty, $second, $onceEmpty])
        ->and($ids('relatedEntries', ':notempty:'))->toBe([$first, $onceFilled])
        ->and($ids('otherEntries', ':empty:'))->toBe([$missing, $empty, $first, $onceEmpty, $onceFilled])
        ->and($ids('otherEntries', ':notempty:'))->toBe([$second]);
});

test('empty params combined with related element IDs match either condition', function (): void {
    $field = Field::factory()->create(['handle' => 'relatedEntries', 'type' => Entries::class]);
    app(Fields::class)->invalidateCaches();
    app(Fields::class)->refreshFields();

    $layout = FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $field->uid]),
    ])->create();
    $target = EntryModel::factory()->create()->id;
    $otherTarget = EntryModel::factory()->create()->id;

    $saveEntry = function (array $relatedIds) use ($layout): int {
        $entry = entryQuery()->id(EntryModel::factory()->withFieldLayout($layout)->create()->id)->one();
        $entry->setFieldValue('relatedEntries', $relatedIds);
        expect(Elements::saveElement($entry))->toBeTrue();

        return $entry->id;
    };

    $empty = $saveEntry([]);
    $relatedToTarget = $saveEntry([$target]);
    $relatedToOther = $saveEntry([$otherTarget]);

    $ids = fn (array $value) => entryQuery()
        ->id([$empty, $relatedToTarget, $relatedToOther])
        ->relatedEntries($value)
        ->orderBy('elements.id')
        ->ids();

    expect($ids([':empty:', $target]))->toBe([$empty, $relatedToTarget])
        ->and($ids([':notempty:', $target]))->toBe([$relatedToTarget, $relatedToOther]);
});
