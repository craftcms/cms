<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migrations\BaseEntryTypeMergeMigration;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;

it('moves the outgoing entry type’s entries to the persisting entry type’s field layout', function () {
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
