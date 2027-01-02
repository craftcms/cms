<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset as AssetElement;
use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\User\Models\User;
use Illuminate\Support\Facades\File;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(User::first());

    $this->root = storage_path('framework/testing/browser-assets');
    $this->uploads = storage_path('framework/testing/browser-uploads');
    File::deleteDirectory($this->root);
    File::ensureDirectoryExists($this->root);
    File::ensureDirectoryExists($this->uploads);
    config()->set('filesystems.disks.browser-assets', ['driver' => 'local', 'root' => $this->root]);

    $this->volume = Volume::factory()->create(['name' => 'Photos', 'handle' => 'photos', 'disk' => 'browser-assets']);
    $this->folder = VolumeFolder::factory()->create(['volumeId' => $this->volume->id, 'parentId' => null, 'name' => 'Photos', 'path' => '']);
    Volumes::reset();
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
    File::deleteDirectory($this->uploads);
});

it('uploads a file', function (): void {
    File::put($file = "$this->uploads/field-notes.txt", 'Hello from the browser');

    visitCp('assets/photos')
        ->attach('input[name="assets-upload"]', $file)
        ->assertVisible('#main tbody >> role=link[name="Field notes"]');

    $asset = AssetElement::find()->volume('photos')->filename('field-notes.txt')->one();

    expect($asset)->not->toBeNull()
        ->and(file_get_contents("$this->root/field-notes.txt"))->toBe('Hello from the browser');
});

it('renames an asset', function (): void {
    File::put("$this->root/field-notes.txt", 'Hello');
    $asset = Asset::factory()->createElement([
        'volumeId' => $this->volume->id,
        'folderId' => $this->folder->id,
        'filename' => 'field-notes.txt',
        'kind' => 'text',
    ]);
    $asset->title = 'Field notes';
    Elements::saveElement($asset);

    visitCp('assets/photos')
        ->click('#main tbody >> role=link[name="Field notes"]')
        ->assertValue('input[name="newFilename"]', 'field-notes.txt')
        ->type('input[name="newFilename"]', 'trip-notes.txt')
        ->click('#main >> role=button[name="Save"]')
        ->assertVisible('#main tbody >> role=link[name="Field notes"]')
        ->assertSeeIn('#main tbody', 'trip-notes.txt');

    expect(AssetElement::find()->id($asset->id)->one()->filename)->toBe('trip-notes.txt')
        ->and(File::exists("$this->root/trip-notes.txt"))->toBeTrue()
        ->and(File::exists("$this->root/field-notes.txt"))->toBeFalse();
});

describe('browser history', function (): void {
    beforeEach(function (): void {
        $animals = VolumeFolder::factory()->create(['volumeId' => $this->volume->id, 'parentId' => $this->folder->id, 'name' => 'Animals', 'path' => 'Animals/']);
        VolumeFolder::factory()->create(['volumeId' => $this->volume->id, 'parentId' => $animals->id, 'name' => 'Cats', 'path' => 'Animals/Cats/']);
        VolumeFolder::factory()->create(['volumeId' => $this->volume->id, 'parentId' => $this->folder->id, 'name' => 'Plants', 'path' => 'Plants/']);
    });

    it('moves between folders and the volume root with Back and Forward', function (): void {
        $page = visitCp('assets/photos')
            ->click('#main tbody >> role=link[name="Animals"]')
            ->assertVisible('#main tbody >> role=link[name="Cats"]')
            ->click('#main tbody >> role=link[name="Cats"]')
            ->assertSeeIn('.folder-breadcrumbs [aria-current="page"]', 'Cats')
            ->assertPathIs(cpPath('assets/photos/Animals/Cats'));

        $page->back()
            ->assertSeeIn('.folder-breadcrumbs [aria-current="page"]', 'Animals')
            ->assertVisible('#main tbody >> role=link[name="Cats"]')
            ->assertPathIs(cpPath('assets/photos/Animals'));

        $page->back()
            ->assertSeeIn('.folder-breadcrumbs [aria-current="page"]', 'Photos')
            ->assertVisible('#main tbody >> role=link[name="Plants"]')
            ->assertPathIs(cpPath('assets/photos'));

        $page->forward()
            ->assertSeeIn('.folder-breadcrumbs [aria-current="page"]', 'Animals')
            ->assertPathIs(cpPath('assets/photos/Animals'));

        $page->forward()
            ->assertSeeIn('.folder-breadcrumbs [aria-current="page"]', 'Cats')
            ->assertPathIs(cpPath('assets/photos/Animals/Cats'));
    });

    it('adds a history entry for each breadcrumb', function (): void {
        $page = visitCp('assets/photos/Animals/Cats')
            ->assertSeeIn('.folder-breadcrumbs [aria-current="page"]', 'Cats')
            ->click('.folder-breadcrumbs craft-breadcrumb-item:has-text("Animals")')
            ->assertSeeIn('.folder-breadcrumbs [aria-current="page"]', 'Animals')
            ->assertPathIs(cpPath('assets/photos/Animals'));

        $page->back()
            ->assertSeeIn('.folder-breadcrumbs [aria-current="page"]', 'Cats')
            ->assertPathIs(cpPath('assets/photos/Animals/Cats'));
    });

    it('keeps the thumbs view when going back to the volume root', function (): void {
        $thumbs = '#main craft-button[value="thumbs"]';

        $page = visitCp('assets/photos')
            ->click($thumbs)
            ->assertAttribute($thumbs, 'aria-pressed', 'true')
            ->assertQueryStringHas('viewMode', 'thumbs')
            ->click('#main >> role=link[name="Animals"]')
            ->assertSeeIn('.folder-breadcrumbs [aria-current="page"]', 'Animals');

        $page->back()
            ->assertSeeIn('.folder-breadcrumbs [aria-current="page"]', 'Photos')
            ->assertVisible('#main >> role=link[name="Plants"]')
            ->assertAttribute($thumbs, 'aria-pressed', 'true')
            ->assertMissing('#main table')
            ->assertQueryStringHas('viewMode', 'thumbs');
    });
});

describe('with the workbench content', function (): void {
    beforeEach(fn () => seedWorkbenchContent());

    it('renders the asset pages', function (string $path, string $heading): void {
        assertCpPageRenders($path, $heading);
    })->with([
        'images volume' => ['assets/images', 'Images'],
        'asset' => [fn () => cpEditPath(AssetElement::find()->volume('images')->one()), 'Showcase image'],
    ]);
});
