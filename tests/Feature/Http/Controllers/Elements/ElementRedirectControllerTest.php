<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes as EntryTypesFacade;
use CraftCms\Cms\Support\Facades\Fields as FieldsFacade;
use CraftCms\Cms\User\Elements\User;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    actingAs(User::findOne());

    $this->edition = Edition::get();
    $this->tempAssetUploadDisk = Cms::config()->assets->tempUploadDisk;
    $this->entryType = EntryType::factory()->create();
    $this->section = Section::factory()->withEntryTypes($this->entryType)->create([
        'handle' => 'news',
    ]);
});

afterEach(function (): void {
    Edition::set($this->edition);
    Cms::config()->assets->tempUploadDisk = $this->tempAssetUploadDisk;
});

it('returns redirect responses returned by the element request for id routes', function (): void {
    $entry = EntryModel::factory()
        ->forSection($this->section)
        ->forEntryType($this->entryType)
        ->createElement([
            'title' => 'Canonical Title',
            'slug' => 'canonical-title',
        ]);

    get(cp_url("edit/$entry->id-$entry->slug")."?draftId=999999&siteId=$entry->siteId")
        ->assertRedirect($entry->getCpEditUrl());
});

it('returns redirect responses returned by the element request for uuid routes', function (): void {
    $entry = EntryModel::factory()
        ->forSection($this->section)
        ->forEntryType($this->entryType)
        ->createElement([
            'title' => 'Canonical Title',
            'slug' => 'canonical-title',
        ]);

    get(cp_url("edit/$entry->uid")."?draftId=999999&siteId=$entry->siteId")
        ->assertRedirect($entry->getCpEditUrl());
});

it('redirects to non-standard control panel edit urls', function (): void {
    $entry = EntryModel::factory()
        ->forSection($this->section)
        ->forEntryType($this->entryType)
        ->createElement([
            'title' => 'Canonical Title',
            'slug' => 'canonical-title',
        ]);

    get(cp_url("edit/$entry->id-$entry->slug"))
        ->assertRedirect($entry->getCpEditUrl());
});

it('returns not found when the element does not exist', function (string $path): void {
    get(cp_url($path))->assertNotFound();
})->with([
    'id' => 'edit/999999',
    'uid' => 'edit/00000000-0000-0000-0000-000000000000',
]);

it('returns not found when the element has no control panel edit url', function (): void {
    config()->set('filesystems.disks.element-redirect-temp-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/element-redirect-controller/temp-disk'),
    ]);
    Cms::config()->assets->tempUploadDisk = 'element-redirect-temp-disk';

    $volume = Volume::factory()->create(['disk' => 'element-redirect-temp-disk']);
    $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'temp-file.jpg',
        'uploaderId' => auth()->id(),
    ]);

    get(cp_url("edit/$asset->id-test"))->assertNotFound();
});

it('renders the entry editor for standard control panel edit urls', function (): void {
    $innerField = Field::factory()->create([
        'name' => 'Inner Text',
        'handle' => 'innerText',
        'type' => PlainText::class,
    ]);

    $matrixEntryType = EntryType::factory()
        ->withField($innerField)
        ->create([
            'name' => 'Matrix Block',
            'handle' => 'matrixBlock',
            'hasTitleField' => true,
        ]);

    $matrixField = Field::factory()->create([
        'name' => 'Matrix Field',
        'handle' => 'matrixField',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$matrixEntryType->id]],
    ]);

    $ownerType = EntryType::factory()
        ->withField($matrixField)
        ->create([
            'name' => 'Owner',
            'handle' => 'owner',
            'hasTitleField' => true,
        ]);

    $section = Section::factory()
        ->withEntryTypes($ownerType)
        ->create([
            'handle' => 'owners',
        ]);

    $owner = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->createElement([
            'title' => 'Owner Entry',
            'slug' => 'owner-entry',
        ]);

    EntryTypesFacade::refreshEntryTypes();
    FieldsFacade::invalidateCaches();
    FieldsFacade::refreshFields();

    $matrixField = FieldsFacade::getFieldById($matrixField->id);
    /** @var Entry $owner */
    $owner = Entry::find()->id($owner->id)->status(null)->one();

    $blockUid = fake()->uuid();
    $owner->setFieldValueFromRequest('matrixField', [
        'entries' => [
            "uid:$blockUid" => [
                'type' => $matrixEntryType->handle,
                'title' => 'Inline Block',
                'enabled' => true,
                'fields' => [
                    'innerText' => 'Inline block content',
                ],
            ],
        ],
        'sortOrder' => [$blockUid],
    ]);

    expect(Elements::saveElement($owner))->toBeTrue();

    /** @var Entry $entry */
    $entry = Entry::find()
        ->fieldId($matrixField->id)
        ->ownerId($owner->id)
        ->siteId($owner->siteId)
        ->status(null)
        ->one();

    expect($entry->getCpEditUrl())->toStartWith(cp_url('edit'));

    get(cp_url("edit/$entry->id-$entry->slug"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('elements/Edit')
            ->where('title', 'Inline Block')
            ->where('saveUrl', fn (string $url): bool => str_contains($url, 'elements/save'))
        );
});
