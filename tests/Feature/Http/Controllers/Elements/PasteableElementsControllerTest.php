<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Http\Controllers\Elements\PasteableElementsController;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\User\Elements\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());

    $this->pasteable = fn (array $payload) => postJson(action(PasteableElementsController::class), [
        'context' => ElementSources::CONTEXT_FIELD,
        ...$payload,
    ])->assertOk()->json('elements');

    $this->entryIn = (fn (Section $section, EntryType $entryType, string $title): Entry => EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => $title]));
});

it('requires authentication', function (): void {
    auth()->logout();

    postJson(action(PasteableElementsController::class))->assertUnauthorized();
});

it('returns the copied entries a field’s sources list, in the order they were copied', function (): void {
    $allowed = Section::factory()->withEntryTypes($entryType = EntryType::factory()->create())->create();
    $other = Section::factory()->withEntryTypes($otherType = EntryType::factory()->create())->create();
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();

    $first = ($this->entryIn)($allowed, $entryType, 'First');
    $second = ($this->entryIn)($allowed, $entryType, 'Second');
    $elsewhere = ($this->entryIn)($other, $otherType, 'Elsewhere');

    $elements = ($this->pasteable)([
        'elementType' => Entry::class,
        'sources' => ["section:$allowed->uid"],
        'elementIds' => [$second->id, $elsewhere->id, $first->id],
    ]);

    expect(collect($elements)->map(fn (array $element) => [$element['id'], $element['label']])->all())
        ->toBe([[$second->id, 'Second'], [$first->id, 'First']]);
});

it('leaves out saved drafts', function (): void {
    $section = Section::factory()->withEntryTypes($entryType = EntryType::factory()->create())->create();
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();

    $entry = ($this->entryIn)($section, $entryType, 'Canonical');
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), name: 'Working draft');

    $elements = ($this->pasteable)([
        'elementType' => Entry::class,
        'elementIds' => [$draft->id, $entry->id],
    ]);

    expect(collect($elements)->pluck('id')->all())->toBe([$entry->id]);
});

it('holds copied elements to the field’s criteria', function (): void {
    $section = Section::factory()->withEntryTypes($entryType = EntryType::factory()->create())->create();
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();

    $excluded = ($this->entryIn)($section, $entryType, 'Excluded');
    $kept = ($this->entryIn)($section, $entryType, 'Kept');

    $elements = ($this->pasteable)([
        'elementType' => Entry::class,
        'criteria' => ['id' => ['not', $excluded->id]],
        'elementIds' => [$excluded->id, $kept->id],
    ]);

    expect(collect($elements)->pluck('id')->all())->toBe([$kept->id]);
});

it('shows the user’s unsaved changes', function (): void {
    $section = Section::factory()->withEntryTypes($entryType = EntryType::factory()->create())->create();
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();

    $entry = ($this->entryIn)($section, $entryType, 'Canonical');
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), provisional: true);
    $draft->title = 'Unsaved';
    Elements::saveElement($draft);

    $elements = ($this->pasteable)([
        'elementType' => Entry::class,
        'elementIds' => [$entry->id],
    ]);

    expect($elements[0])->toMatchArray(['id' => $entry->id, 'label' => 'Unsaved', 'edited' => true]);
});

it('finds assets in a volume’s subfolders, which the selector can open', function (): void {
    config()->set('filesystems.disks.test-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/pasteable-elements-test/test-disk'),
    ]);

    $volume = Volumes::getVolumeById(Volume::factory()->create(['disk' => 'test-disk'])->id);
    $folder = Folders::ensureFolderByFullPathAndVolume('nested/deeper', $volume);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'nested.txt',
        'kind' => 'text',
    ]);

    $paste = fn (array $payload) => collect(($this->pasteable)([
        'elementType' => Asset::class,
        'elementIds' => [$asset->id],
        ...$payload,
    ]))->pluck('id')->all();
    $nested = Folders::findFolder(['volumeId' => $volume->id, 'path' => 'nested/']);

    expect($paste(['sources' => ["volume:$volume->uid"]]))->toBe([$asset->id])
        ->and($paste(['sources' => ["volume:$volume->uid/folder:$nested->uid"]]))->toBe([$asset->id])
        ->and($paste(['sources' => ["volume:$volume->uid"], 'showFolders' => false]))->toBe([]);
});
