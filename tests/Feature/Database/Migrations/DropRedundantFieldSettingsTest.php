<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Conditions\EntryCondition;
use CraftCms\Cms\Entry\Conditions\ViewableConditionRule;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Json;
use Illuminate\Support\Facades\DB;

it('keeps the rest of a packed selection condition when it adds a rule to it', function (): void {
    $field = Fields::createField(['type' => Entries::class, 'name' => 'Related', 'handle' => 'related']);
    Fields::saveField($field);

    $slugRule = [
        'class' => 'craft\\elements\\conditions\\SlugConditionRule',
        'uid' => '4a1c33a6-0d4a-4b4c-8a34-6a3c0c3c8f10',
        'operator' => '=',
        'value' => 'foo',
    ];

    // Craft 5 stored the field’s settings this way, with associative arrays packed in project config.
    $settings = [
        'sources' => '*',
        'showUnpermittedEntries' => false,
        'selectionCondition' => [
            'elementType' => 'craft\\elements\\Entry',
            'fieldContext' => 'global',
            'forQuery' => false,
            'class' => 'craft\\elements\\conditions\\entries\\EntryCondition',
            'conditionRules' => [$slugRule],
        ],
    ];

    $projectConfig = app(ProjectConfig::class);
    $path = ProjectConfig::PATH_FIELDS.".$field->uid.settings";
    $projectConfig->muteEvents = true;
    $projectConfig->set($path, ProjectConfigHelper::packAssociativeArrays($settings));
    $projectConfig->muteEvents = false;
    DB::table(Table::FIELDS)->where('id', $field->id)->update(['settings' => Json::encode($settings)]);

    (require dirname(__DIR__, 4).'/src/Database/Migrations/2026_09_10_231959_drop_redundant_field_settings.php')->up();

    $expectedSelectionCondition = [
        'elementType' => 'craft\\elements\\Entry',
        'fieldContext' => 'global',
        'forQuery' => false,
        'class' => EntryCondition::class,
        'conditionRules' => [
            'operator' => 'and',
            'rules' => [
                $slugRule,
                ['class' => ViewableConditionRule::class, 'value' => true],
            ],
        ],
    ];

    foreach ([
        ProjectConfigHelper::unpackAssociativeArrays($projectConfig->get($path)),
        Json::decode(DB::table(Table::FIELDS)->where('id', $field->id)->value('settings')),
    ] as $migrated) {
        unset($migrated['selectionCondition']['conditionRules']['rules'][1]['uid']);

        expect($migrated)->toEqual([
            'sources' => '*',
            'selectionCondition' => $expectedSelectionCondition,
        ])->and($migrated['selectionCondition']['conditionRules']['rules'])->toBe($expectedSelectionCondition['conditionRules']['rules']);
    }
});
