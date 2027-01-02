<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

it('shows a selected entry’s validation errors on its own editor, not the owner’s form', function (): void {
    actingAs(User::findOne());

    $body = Field::factory()->create(['name' => 'Body', 'handle' => 'body', 'type' => PlainText::class]);
    $picked = Entry::factory()
        ->forEntryType(EntryType::factory()->withField($body, required: true)->create())
        ->create();

    $picks = Field::factory()->create([
        'name' => 'Picks',
        'handle' => 'picks',
        'type' => Entries::class,
        'settings' => ['validateRelatedElements' => true],
    ]);
    $ownerModel = Entry::factory()->withFieldLayout(FieldLayout::factory()->forField($picks))->create();

    /** @var EntryElement $owner */
    $owner = entryQuery()->id($ownerModel->id)->one();
    $owner->setFieldValue('picks', [$picked->id]);
    Elements::saveElement($owner, runValidation: false);

    $ui = postJson(cp_url('actions/elements/update-field-layout'), [
        'elementId' => $owner->id,
        'siteId' => $owner->siteId,
        'prevalidate' => 1,
    ])->assertOk()->json('ui');

    // Not also `picks[0].body` in the form's global errors, where it reads like an error on the owner's own Body field.
    expect($ui['errors'])->toBe([[
        'path' => ['fields', 'picks'],
        'messages' => ['The selected entry contains validation errors, preventing this entry from being saved. Edit the entry to fix them.'],
    ]])
        ->and($ui['globalErrors'])->toBe([]);

    // The selector opens the entry's editor prevalidated, where the details show.
    $prevalidate = array_filter(
        Arr::dot($ui['nodes']),
        fn (string $key): bool => str_ends_with($key, '.control.props.prevalidate'),
        ARRAY_FILTER_USE_KEY,
    );
    expect(array_values($prevalidate))->toBe([true]);
});
