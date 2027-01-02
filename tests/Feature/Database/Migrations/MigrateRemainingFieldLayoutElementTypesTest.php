<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\Template;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\DB;

function runMigrateRemainingFieldLayoutElementTypes(): void
{
    (require dirname(__DIR__, 4).'/src/Database/Migrations/2027_01_02_000000_migrate_remaining_field_layout_element_types.php')->up();
}

it('updates Craft 5 layout element types in a Content Block field’s settings', function (): void {
    $summary = Fields::createField(['type' => PlainText::class, 'name' => 'Summary', 'handle' => 'summary']);
    Fields::saveField($summary);

    $details = Fields::createField([
        'type' => ContentBlock::class,
        'name' => 'Details',
        'handle' => 'details',
        'settings' => [
            'fieldLayouts' => [
                Str::uuid()->toString() => [
                    'tabs' => [
                        [
                            'uid' => Str::uuid()->toString(),
                            'name' => 'Content',
                            'elements' => [
                                ['uid' => Str::uuid()->toString(), 'type' => CustomField::class, 'fieldUid' => $summary->uid],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ]);
    Fields::saveField($details);

    $settings = Json::decode(DB::table(Table::FIELDS)->where('id', $details->id)->value('settings'));
    $layoutUid = array_key_first($settings['fieldLayouts']);
    $settings['fieldLayouts'][$layoutUid]['tabs'][0]['elements'][0]['type'] = 'craft\\fieldlayoutelements\\CustomField';
    DB::table(Table::FIELDS)->where('id', $details->id)->update(['settings' => Json::encode($settings)]);
    Fields::refreshFields();
    expect(Fields::getFieldById($details->id)->getFieldLayout()->getCustomFields())->toBe([]);

    runMigrateRemainingFieldLayoutElementTypes();

    $settings = Json::decode(DB::table(Table::FIELDS)->where('id', $details->id)->value('settings'));
    $field = Fields::getFieldById($details->id);

    expect($settings['fieldLayouts'][$layoutUid]['tabs'][0]['elements'][0]['type'])->toBe(CustomField::class)
        ->and($field)->toBeInstanceOf(ContentBlock::class)
        ->and(array_map(fn ($field) => $field->handle, $field->getFieldLayout()->getCustomFields()))
        ->toBe(['summary']);
});

it('updates Craft 5 Template layout elements in field layouts and project config', function (): void {
    $layoutConfig = [
        'tabs' => [
            [
                'uid' => Str::uuid()->toString(),
                'name' => 'Content',
                'elements' => [
                    ['uid' => Str::uuid()->toString(), 'type' => 'craft\\fieldlayoutelements\\Template', 'template' => '_help', 'templateMode' => 'site'],
                    ['uid' => Str::uuid()->toString(), 'type' => 'CraftCms\\Yii2Adapter\\FieldLayout\\LayoutElements\\Template', 'template' => '_resaved', 'templateMode' => 'site'],
                ],
            ],
        ],
    ];

    $layoutUid = Str::uuid()->toString();
    $layoutId = DB::table(Table::FIELDLAYOUTS)->insertGetId([
        'type' => Entry::class,
        'config' => Json::encode($layoutConfig),
        'uid' => $layoutUid,
        'dateCreated' => now(),
        'dateUpdated' => now(),
    ]);

    $projectConfig = app(ProjectConfig::class);
    $path = ProjectConfig::PATH_ENTRY_TYPES.'.'.Str::uuid()->toString().".fieldLayouts.$layoutUid";
    $projectConfig->muteEvents = true;
    $projectConfig->set($path, $layoutConfig);
    $projectConfig->muteEvents = false;

    runMigrateRemainingFieldLayoutElementTypes();

    $elements = Fields::getLayoutById($layoutId)->getTabs()[0]->getElements();

    expect(array_column(Json::decode(DB::table(Table::FIELDLAYOUTS)->where('id', $layoutId)->value('config'))['tabs'][0]['elements'], 'type'))
        ->toBe([Template::class, Template::class])
        ->and(array_column($projectConfig->get("$path.tabs.0.elements"), 'type'))->toBe([Template::class, Template::class])
        ->and($elements)->each->toBeInstanceOf(Template::class)
        ->and(array_map(fn (Template $element) => $element->template, $elements))->toBe(['_help', '_resaved']);
});
