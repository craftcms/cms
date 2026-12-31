<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Models\Field as FieldModel;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutElement;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\LayoutGroup;
use CraftCms\Cms\FieldLayout\LayoutElements\LayoutGroupEnd;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Ui\UiContext;
use Illuminate\Support\Facades\DB;

it('only offers layout groups, and only groups their fields, while it’s installed', function () {
    $experiments = app(Experiments::class);
    $offered = fn (): bool => array_any(
        FieldLayout::make(Entry::class)->getAvailableUiElements(),
        fn (FieldLayoutElement $element): bool => $element instanceof LayoutGroup,
    );
    $group = LayoutGroup::make('Dates');
    $group->uid = 'group';
    $node = fn () => $group->uiNode(new FieldLayoutElementContext(null, new UiContext));

    expect($experiments->isInstalled('layoutGroups'))->toBeTrue()
        ->and($offered())->toBeTrue()
        ->and($node())->not->toBeNull();

    $experiments->uninstall('layoutGroups');

    try {
        expect($offered())->toBeFalse()
            ->and($node())->toBeNull();
    } finally {
        $experiments->install('layoutGroups');
    }
});

it('takes layout groups out of every field layout when it’s uninstalled, leaving their fields where they were', function () {
    $group = ['type' => LayoutGroup::class, 'uid' => 'group'];
    $end = ['type' => LayoutGroupEnd::class, 'uid' => 'end'];
    $field = fn (string $uid): array => ['type' => CustomField::class, 'uid' => $uid];
    $grouped = [$field('a'), $group, $field('b'), $field('c'), $end, $field('d')];
    $ungrouped = [$field('a'), $field('b'), $field('c'), $field('d')];
    $plain = [$field('e'), $field('f')];

    $projectConfig = app(ProjectConfig::class);
    $projectConfig->muteEvents = true;

    try {
        $projectConfig->set('entryTypes.test-type.fieldLayouts.test-layout.tabs', [
            ['name' => 'Content', 'uid' => 'tab-1', 'elements' => $grouped],
            ['name' => 'More', 'uid' => 'tab-2', 'elements' => $plain],
        ]);
        // Content Block fields keep their layout in their settings, which are packed
        $projectConfig->set('fields.test-block', [
            'type' => ContentBlock::class,
            'settings' => ProjectConfigHelper::packAssociativeArrays([
                'fieldLayouts' => ['block-layout' => ['tabs' => [['name' => 'Content', 'uid' => 'tab-3', 'elements' => $grouped]]]],
            ]),
        ]);
        // Not in a layout, so left as it is
        $projectConfig->set('plugins.test-plugin.settings', ['note' => $group]);
        // The stored layout, with groups in more than one tab
        $layoutId = DB::table(Table::FIELDLAYOUTS)->insertGetId([
            'type' => Entry::class,
            'config' => Json::encode(['tabs' => [['name' => 'Content', 'elements' => $grouped], ['name' => 'More', 'elements' => [...$plain, $group, $end]]]]),
            'dateCreated' => now(),
            'dateUpdated' => now(),
            'uid' => 'test-layout',
        ]);

        // The stored Content Block field
        $blockField = FieldModel::factory()->create([
            'type' => ContentBlock::class,
            'settings' => ['fieldLayouts' => ['block-layout' => ['tabs' => [['name' => 'Content', 'elements' => $grouped]]]]],
        ]);
        // As it is where admin changes aren't allowed, which `--force` uninstalls anyway
        $projectConfig->readOnly = true;

        (require dirname(__DIR__, 3).'/src/Experiment/Migrations/LayoutGroups/2026_12_31_000000_remove_layout_groups_on_uninstall.php')->down();

        expect($projectConfig->readOnly)->toBeTrue();
        $blockSettings = ProjectConfigHelper::unpackAssociativeArrays($projectConfig->get('fields.test-block.settings'));
        $storedTabs = Json::decode(DB::table(Table::FIELDLAYOUTS)->where('id', $layoutId)->value('config'))['tabs'];
        $storedBlockSettings = Json::decode(DB::table(Table::FIELDS)->where('id', $blockField->getKey())->value('settings'));

        expect($projectConfig->get('entryTypes.test-type.fieldLayouts.test-layout.tabs.0.elements'))->toBe($ungrouped)
            ->and($projectConfig->get('entryTypes.test-type.fieldLayouts.test-layout.tabs.1.elements'))->toBe($plain)
            ->and($blockSettings['fieldLayouts']['block-layout']['tabs'][0]['elements'])->toBe($ungrouped)
            ->and($projectConfig->get('plugins.test-plugin.settings'))->toBe(['note' => $group])
            // Postgres can reorder the keys of stored JSON
            ->and(array_column($storedTabs, 'elements'))->toEqual([$ungrouped, $plain])
            ->and($storedBlockSettings['fieldLayouts']['block-layout']['tabs'][0]['elements'])->toEqual($ungrouped);
    } finally {
        $projectConfig->muteEvents = false;
        $projectConfig->readOnly = false;
    }
});
