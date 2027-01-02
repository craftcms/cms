<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Models\Address as AddressModel;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Events\ElementLifecycleDeleted;
use CraftCms\Cms\Element\Events\ElementLifecycleDeleting;
use CraftCms\Cms\Element\Models\Element as ElementModel;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

it('reports when no matching elements are found', function (): void {
    $this->artisan('craft:elements:delete-all-of-type', ['type' => Entry::class])
        ->expectsOutputToContain('No entries found.')
        ->assertSuccessful();
});

it('supports a dry run without deleting rows', function (): void {
    $entry = EntryModel::factory()->createElement();

    insertSearchIndexRow($entry->id);

    $this->artisan('craft:elements/delete-all-of-type', ['type' => Entry::class, '--dry-run' => true])
        ->expectsOutputToContain('[DRY RUN] 1 entry deleted.')
        ->assertSuccessful();

    expect(ElementModel::withTrashed()->find($entry->id))->not()->toBeNull();
    expect(searchIndexExistsFor($entry->id))->toBeTrue();
});

it('prompts for a type when the argument is missing', function (): void {
    $entry = EntryModel::factory()->createElement();

    $this->artisan('craft:elements:delete-all-of-type --dry-run')
        ->expectsQuestion('Select an element type', 'Entries (CraftCms\\Cms\\Entry\\Elements\\Entry)')
        ->expectsOutputToContain('[DRY RUN] 1 entry deleted.')
        ->assertSuccessful();

    expect(ElementModel::withTrashed()->find($entry->id))->not()->toBeNull();
});

it('deletes matching elements through the element deletion lifecycle, along with their nested elements', function (): void {
    $user = UserModel::factory()->createElement();
    $address = AddressModel::factory()->withOwnedElement($user, 1)->createElement();

    insertSearchIndexRow($user->id);

    $deleting = [];
    $deleted = [];
    Event::listen(ElementLifecycleDeleting::class, function (ElementLifecycleDeleting $event) use (&$deleting): void {
        $deleting[] = $event->element->id;
    });
    Event::listen(ElementLifecycleDeleted::class, function (ElementLifecycleDeleted $event) use (&$deleted): void {
        $deleted[] = $event->element->id;
    });

    $this->artisan('craft:elements:delete-all-of-type', ['type' => User::class, '--no-interaction' => true])
        ->assertSuccessful();

    expect(ElementModel::withTrashed()->find($user->id))->toBeNull()
        ->and(ElementModel::withTrashed()->find($address->id))->toBeNull()
        ->and(searchIndexExistsFor($user->id))->toBeFalse()
        ->and($deleting)->toContain($user->id)
        ->and($deleted)->toContain($user->id, $address->id);
});

it('deletes rows of element types whose class no longer exists directly', function (): void {
    $type = 'Plugin\\Missing\\Widget';
    $elementId = DB::table(Table::ELEMENTS)->insertGetId([
        'type' => $type,
        'enabled' => true,
        'archived' => false,
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => Str::uuid()->toString(),
    ]);

    insertSearchIndexRow($elementId);

    $this->artisan('craft:elements:delete-all-of-type', ['type' => $type, '--no-interaction' => true])
        ->expectsOutputToContain('1 `Plugin\\Missing\\Widget` element deleted.')
        ->assertSuccessful();

    expect(DB::table(Table::ELEMENTS)->where('id', $elementId)->exists())->toBeFalse()
        ->and(searchIndexExistsFor($elementId))->toBeFalse();
});

it('deletes archived elements and elements whose element type row is missing', function (): void {
    $archivedUser = UserModel::factory()->createElement();
    DB::table(Table::ELEMENTS)->where('id', $archivedUser->id)->update(['archived' => true]);

    $partialId = DB::table(Table::ELEMENTS)->insertGetId([
        'type' => User::class,
        'enabled' => true,
        'archived' => false,
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => Str::uuid()->toString(),
    ]);

    $deleted = [];
    Event::listen(ElementLifecycleDeleted::class, function (ElementLifecycleDeleted $event) use (&$deleted): void {
        $deleted[] = $event->element->id;
    });

    $this->artisan('craft:elements:delete-all-of-type', ['type' => User::class, '--no-interaction' => true])
        ->assertSuccessful();

    expect(DB::table(Table::ELEMENTS)->where('id', $archivedUser->id)->exists())->toBeFalse()
        ->and($deleted)->toContain($archivedUser->id)
        ->and(DB::table(Table::ELEMENTS)->where('id', $partialId)->exists())->toBeFalse();
});

it('continues past canceled deletions and fails', function (): void {
    $keptUser = UserModel::factory()->createElement();
    $deletedUser = UserModel::factory()->createElement();

    Event::listen(ElementLifecycleDeleting::class, function (ElementLifecycleDeleting $event) use ($keptUser): void {
        if ($event->element->id === $keptUser->id) {
            $event->isValid = false;
        }
    });

    $this->artisan('craft:elements:delete-all-of-type', ['type' => User::class, '--no-interaction' => true])
        ->assertFailed();

    expect(DB::table(Table::ELEMENTS)->where('id', $keptUser->id)->exists())->toBeTrue()
        ->and(DB::table(Table::ELEMENTS)->where('id', $deletedUser->id)->exists())->toBeFalse();
});

it('deletes drafts before their canonical elements', function (): void {
    $entry = EntryModel::factory()->createElement();
    $draft = app(Drafts::class)->createDraft($entry, User::findOne()->id, 'Draft');

    $deleted = [];
    Event::listen(ElementLifecycleDeleted::class, function (ElementLifecycleDeleted $event) use (&$deleted): void {
        $deleted[] = $event->element->id;
    });

    $this->artisan('craft:elements:delete-all-of-type', ['type' => Entry::class, '--no-interaction' => true])
        ->assertSuccessful();

    expect(DB::table(Table::ELEMENTS)->where('id', $entry->id)->exists())->toBeFalse()
        ->and($deleted)->toContain($draft->id, $entry->id);
});

it('keeps canonical elements whose drafts could not be deleted', function (): void {
    $entry = EntryModel::factory()->createElement();
    $draft = app(Drafts::class)->createDraft($entry, User::findOne()->id, 'Draft');

    Event::listen(ElementLifecycleDeleting::class, function (ElementLifecycleDeleting $event) use ($draft): void {
        if ($event->element->id === $draft->id) {
            $event->isValid = false;
        }
    });

    $this->artisan('craft:elements:delete-all-of-type', ['type' => Entry::class, '--no-interaction' => true])
        ->assertFailed();

    expect(DB::table(Table::ELEMENTS)->where('id', $draft->id)->exists())->toBeTrue()
        ->and(DB::table(Table::ELEMENTS)->where('id', $entry->id)->exists())->toBeTrue();
});

it('excludes single section entries from bulk deletion', function (): void {
    $channelSection = Section::factory()->create([
        'type' => SectionType::Channel,
    ]);
    $singleSection = Section::factory()->create([
        'type' => SectionType::Single,
    ]);

    $channelEntry = EntryModel::factory()->forSection($channelSection)->createElement();
    $singleEntry = EntryModel::factory()->forSection($singleSection)->createElement();

    insertSearchIndexRow($channelEntry->id);
    insertSearchIndexRow($singleEntry->id);

    $this->artisan('craft:elements:delete-all-of-type', ['type' => Entry::class])
        ->expectsConfirmation('Continue?', 'yes')
        ->expectsOutputToContain('1 entry deleted.')
        ->assertSuccessful();

    expect(ElementModel::withTrashed()->find($channelEntry->id))->toBeNull();
    expect(searchIndexExistsFor($channelEntry->id))->toBeFalse();
    expect(ElementModel::withTrashed()->find($singleEntry->id))->not()->toBeNull();
    expect(searchIndexExistsFor($singleEntry->id))->toBeTrue();
});

function insertSearchIndexRow(int $elementId): void
{
    $row = [
        'elementId' => $elementId,
        'attribute' => 'title',
        'fieldId' => 0,
        'siteId' => Sites::getCurrentSite()->id,
        'keywords' => 'keywords',
    ];

    if (DB::connection()->isPgsql()) {
        $row['keywords_vector'] = 'keywords';
    }

    DB::table(Table::SEARCHINDEX)->insert($row);
}

function searchIndexExistsFor(int $elementId): bool
{
    return DB::table(Table::SEARCHINDEX)
        ->where('elementId', $elementId)
        ->exists();
}
