<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migrations\BaseEntryTypeMergeMigration;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;

/** @param array<string, mixed> $content */
function createSingleWithContent(EntryTypeModel $entryType, array $content): EntryModel
{
    $entry = EntryModel::factory()
        ->forSection(Section::factory()->create(['type' => SectionType::Single]))
        ->forEntryType($entryType)
        ->create();

    DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $entry->id)
        ->update(['content' => Json::encode($content)]);

    return $entry;
}

/** @return array<string, mixed> */
function singleContent(EntryModel $entry): array
{
    return Json::decode(DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->value('content'));
}

it('moves the outgoing entry type’s entries to the persisting entry type’s field layout', function (): void {
    $result = EntryModel::factory()
        ->withField('summary', PlainText::class, value: 'Hello')
        ->createElementWithFields();
    $entry = $result->element;
    $draft = app(Drafts::class)->createDraft($entry, User::findOne()->id);
    $outgoingType = $entry->getType();
    $outgoingType->handle = 'outgoing';
    expect(EntryTypes::saveEntryType($outgoingType))->toBeTrue();

    $persistingTypeModel = EntryTypeModel::factory()->withField($result->field('summary'))->create();
    EntryTypes::refreshEntryTypes();
    $persistingType = EntryTypes::getEntryTypeById($persistingTypeModel->id);
    $persistingLayout = $persistingType->getFieldLayout();
    $persistingField = $persistingLayout->getCustomFields()[0];

    $migration = new class extends BaseEntryTypeMergeMigration {};
    $migration->persistingEntryTypeUid = $persistingType->uid;
    $migration->outgoingEntryTypeUid = $outgoingType->uid;
    $migration->layoutElementUidMap = [
        $outgoingType->getFieldLayout()->getCustomFields()[0]->layoutElement->uid => $persistingField->layoutElement->uid,
    ];

    EntryTypes::deleteEntryType($outgoingType);

    expect(DB::table(Table::ENTRYTYPES)->where('id', $outgoingType->id)->whereNull('dateDeleted')->exists())->toBeFalse()
        ->and(DB::table(Table::FIELDLAYOUTS)->where('id', $outgoingType->fieldLayoutId)->whereNull('dateDeleted')->exists())->toBeFalse();

    $migration->silent()->up();

    expect(DB::table(Table::ELEMENTS)->whereIn('id', [$entry->id, $draft->id])->pluck('fieldLayoutId')->all())
        ->toBe([$persistingLayout->id, $persistingLayout->id])
        ->and(Fields::countElementsWithValues($persistingLayout, [$persistingField]))->toBe(1);
});

it('only remaps the content of the persisting entry type’s singles', function (): void {
    $persistingEntryType = EntryTypeModel::factory()->create();
    $outgoingEntryType = EntryTypeModel::factory()->create();
    $otherEntryType = EntryTypeModel::factory()->create();
    $outgoingUid = Str::uuid()->toString();
    $persistingUid = Str::uuid()->toString();

    $persistingSingle = createSingleWithContent($persistingEntryType, [$outgoingUid => 'moved']);
    $otherSingle = createSingleWithContent($otherEntryType, [$outgoingUid => 'unrelated']);

    $migration = new class extends BaseEntryTypeMergeMigration {};
    $migration->persistingEntryTypeUid = $persistingEntryType->uid;
    $migration->outgoingEntryTypeUid = $outgoingEntryType->uid;
    $migration->layoutElementUidMap = [$outgoingUid => $persistingUid];
    $migration->silent();
    $migration->up();

    expect(singleContent($persistingSingle))->toBe([$persistingUid => 'moved'])
        ->and(singleContent($otherSingle))->toBe([$outgoingUid => 'unrelated']);
});
