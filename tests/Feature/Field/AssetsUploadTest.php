<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\AssetUploadHandler;
use CraftCms\Cms\Asset\Conditions\AssetCondition;
use CraftCms\Cms\Asset\Conditions\FileTypeConditionRule;
use CraftCms\Cms\Asset\Elements\Asset as AssetElement;
use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Events\ElementDeleting;
use CraftCms\Cms\Element\Events\ElementPersisted;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Element\Events\ElementSearchIndexUpdating;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\Events\AssetsUploadedFilesLocating;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Filesystem\Data\UploadedFile;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile as HttpUploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

it('adds uploaded files to the assets already selected in the field', function (): void {
    actingAs(User::findOne());
    config()->set('filesystems.disks.temp-assets', ['driver' => 'local', 'root' => storage_path('framework/testing/temp-assets')]);
    config()->set('filesystems.disks.upload-destination', ['driver' => 'local', 'root' => storage_path('framework/testing/upload-destination')]);
    Storage::fake('temp-assets');
    Storage::fake('upload-destination');
    Cms::config()->assets->tempUploadDisk = 'temp-assets';

    $volume = Volume::factory()->create(['disk' => 'upload-destination']);
    $folder = VolumeFolder::factory()->create(['volumeId' => $volume->id, 'path' => '']);
    $existing = Asset::factory()->createElement(['volumeId' => $volume->id, 'folderId' => $folder->id]);
    $entry = Entry::factory()
        ->withField('images', Assets::class, settings: ['defaultUploadLocationSource' => "volume:$volume->uid"])
        ->createElementWithFields()->element;

    $path = tempnam(sys_get_temp_dir(), 'upload');
    file_put_contents($path, 'uploaded');
    Event::listen(AssetsUploadedFilesLocating::class, function (AssetsUploadedFilesLocating $event) use ($path): void {
        $event->files[] = ['filename' => 'uploaded.txt', 'mimeType' => 'text/plain', 'path' => $path, 'type' => 'file'];
    });

    $entry->setFieldValue('images', [$existing->id]);
    expect(Elements::saveElement($entry))->toBeTrue();

    $related = $entry::find()->id($entry->id)->one()->getFieldValue('images')->all();
    expect(array_column($related, 'id'))->toHaveCount(2)->toContain($existing->id)
        ->and(array_column($related, 'filename'))->toContain('uploaded.txt');
});

it('saves an element with a file uploaded in the request', function (): void {
    actingAs(User::findOne());
    config()->set('filesystems.disks.temp-assets', ['driver' => 'local', 'root' => storage_path('framework/testing/temp-assets')]);
    config()->set('filesystems.disks.upload-destination', ['driver' => 'local', 'root' => storage_path('framework/testing/upload-destination')]);
    Storage::fake('temp-assets');
    Storage::fake('upload-destination');
    Cms::config()->assets->tempUploadDisk = 'temp-assets';

    $volume = Volume::factory()->create(['disk' => 'upload-destination']);
    VolumeFolder::factory()->create(['volumeId' => $volume->id, 'path' => '']);
    $entry = Entry::factory()
        ->withField('images', Assets::class, settings: ['defaultUploadLocationSource' => "volume:$volume->uid"])
        ->createElementWithFields()->element;

    $path = tempnam(sys_get_temp_dir(), 'php');
    file_put_contents($path, 'uploaded');
    app()->instance('request', Request::create('/', 'POST', files: [
        'fields' => ['images' => [new HttpUploadedFile($path, 'notes.txt', 'text/plain', test: true)]],
    ]));

    // move_uploaded_file() only moves files from real HTTP uploads, so move it when the field saves it as an asset.
    Event::listen(ElementSaving::class, function (ElementSaving $event) use ($path): void {
        if ($event->element instanceof AssetElement && file_exists($path)) {
            rename($path, $event->element->tempFilePath);
        }
    });

    $entry->setFieldParamNamespace('fields');

    expect(Elements::saveElement($entry))->toBeTrue()
        ->and(array_column($entry::find()->id($entry->id)->one()->getFieldValue('images')->all(), 'filename'))->toBe(['notes.txt']);
});

describe('uploads on a save that doesn’t finish', function (): void {
    beforeEach(function (): void {
        actingAs(User::findOne());
        config()->set('filesystems.disks.temp-assets', ['driver' => 'local', 'root' => storage_path('framework/testing/temp-assets')]);
        config()->set('filesystems.disks.upload-destination', ['driver' => 'local', 'root' => storage_path('framework/testing/upload-destination')]);
        Storage::fake('temp-assets');
        Storage::fake('upload-destination');
        Cms::config()->assets->tempUploadDisk = 'temp-assets';

        $this->volume = Volume::factory()->create(['disk' => 'upload-destination']);
        VolumeFolder::factory()->create(['volumeId' => $this->volume->id, 'path' => '']);
        $settings = ['defaultUploadLocationSource' => "volume:{$this->volume->uid}"];
        $this->entry = Entry::factory()
            ->withField('images', Assets::class, settings: $settings)
            ->withField('moreImages', Assets::class, settings: $settings)
            ->createElementWithFields()->element;

        $this->upload = function (array $filenames): void {
            Event::listen(AssetsUploadedFilesLocating::class, function (AssetsUploadedFilesLocating $event) use ($filenames): void {
                if ($event->element !== $this->entry) {
                    return;
                }

                foreach ($filenames[$event->field->handle] ?? [] as $filename) {
                    $path = tempnam(sys_get_temp_dir(), 'upload');
                    file_put_contents($path, $filename);
                    $event->files[] = ['filename' => $filename, 'mimeType' => 'text/plain', 'path' => $path, 'type' => 'file'];
                }
            });
        };
    });

    it('leaves no asset or file behind when the element fails validation', function (): void {
        ($this->upload)(['images' => ['uploaded.txt']]);
        $this->entry->title = '';

        expect(Elements::saveElement($this->entry))->toBeFalse()
            ->and($this->entry->errors()->has('title'))->toBeTrue()
            ->and($this->entry->getFieldValue('images')->ids())->toBe([])
            ->and(AssetElement::find()->volumeId($this->volume->id)->exists())->toBeFalse()
            ->and(Storage::disk('upload-destination')->allFiles())->toBe([])
            ->and(Storage::disk('temp-assets')->allFiles())->toBe([]);
    });

    it('keeps uploads when a draft fails validation, so it can be saved anyway', function (): void {
        $this->entry = app(Drafts::class)->createDraft($this->entry);
        ($this->upload)(['images' => ['uploaded.txt']]);
        $this->entry->title = '';
        $this->entry->ruleset->useScenario(ElementRules::SCENARIO_LIVE);

        expect(Elements::saveElement($this->entry))->toBeFalse();

        Event::forget(AssetsUploadedFilesLocating::class);
        $this->entry->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);

        expect(Elements::saveElement($this->entry, runValidation: false))->toBeTrue();

        $uploaded = AssetElement::find()->filename('uploaded.txt')->one();
        expect($uploaded)->not->toBeNull()
            ->and($this->entry::find()->id($this->entry->id)->drafts()->status(null)->one()->getFieldValue('images')->ids())->toBe([$uploaded->id])
            ->and($uploaded->getVolume()->sourceDisk()->exists($uploaded->getPath()))->toBeTrue();
    });

    it('removes earlier uploads when a later one throws', function (): void {
        ($this->upload)(['images' => ['uploaded.txt', 'broken.txt']]);
        Event::listen(ElementSaving::class, function (ElementSaving $event): void {
            if ($event->element instanceof AssetElement && $event->element->getFilename() === 'broken.txt') {
                throw new RuntimeException('Upload failed');
            }
        });

        expect(fn () => Elements::saveElement($this->entry))->toThrow(RuntimeException::class, 'Upload failed')
            ->and(AssetElement::find()->volumeId($this->volume->id)->exists())->toBeFalse()
            ->and(Storage::disk('upload-destination')->allFiles())->toBe([]);
    });

    it('removes other uploads when removing one throws', function (): void {
        ($this->upload)(['images' => ['uploaded.txt', 'second.txt'], 'moreImages' => ['more.txt']]);
        Event::listen(ElementDeleting::class, function (ElementDeleting $event): void {
            if ($event->element instanceof AssetElement && $event->element->getFilename() === 'uploaded.txt') {
                throw new RuntimeException('Delete failed');
            }
        });
        $this->entry->title = '';

        expect(Elements::saveElement($this->entry))->toBeFalse()
            ->and($this->entry->getFieldValue('images')->ids())->toBe([])
            ->and(AssetElement::find()->volumeId($this->volume->id)->filename('second.txt')->exists())->toBeFalse()
            ->and(Storage::disk('upload-destination')->exists('second.txt'))->toBeFalse()
            ->and(AssetElement::find()->volumeId($this->volume->id)->filename('more.txt')->exists())->toBeFalse()
            ->and(Storage::disk('upload-destination')->exists('more.txt'))->toBeFalse();
    });

    it('removes uploads when something throws after one is saved', function (): void {
        ($this->upload)(['images' => ['uploaded.txt']]);
        Event::listen(ElementSaved::class, function (ElementSaved $event): void {
            if ($event->element instanceof AssetElement && $event->element->getFilename() === 'uploaded.txt') {
                throw new RuntimeException('Listener failed');
            }
        });

        expect(fn () => Elements::saveElement($this->entry))->toThrow(RuntimeException::class, 'Listener failed')
            ->and(AssetElement::find()->volumeId($this->volume->id)->exists())->toBeFalse()
            ->and(Storage::disk('upload-destination')->allFiles())->toBe([]);
    });

    it('keeps uploads when an after-commit callback throws', function (): void {
        ($this->upload)(['images' => ['uploaded.txt']]);
        Event::listen(ElementPersisted::class, function (ElementPersisted $event): void {
            if ($event->element === $this->entry) {
                DB::afterCommit(fn () => throw new RuntimeException('Callback failed'));
            }
        });

        expect(fn () => Elements::saveElement($this->entry))->toThrow(RuntimeException::class, 'Callback failed');

        $uploaded = AssetElement::find()->volumeId($this->volume->id)->filename('uploaded.txt')->one();
        expect($uploaded)->not->toBeNull()
            ->and($this->entry::find()->id($this->entry->id)->one()->getFieldValue('images')->ids())->toBe([$uploaded->id])
            ->and(Storage::disk('upload-destination')->exists('uploaded.txt'))->toBeTrue();
    });

    it('removes uploaded files when an enclosing transaction is rolled back', function (): void {
        ($this->upload)(['images' => ['uploaded.txt']]);

        DB::beginTransaction();
        expect(Elements::saveElement($this->entry))->toBeTrue()
            ->and(Storage::disk('upload-destination')->exists('uploaded.txt'))->toBeTrue();
        DB::rollBack();

        expect(AssetElement::find()->volumeId($this->volume->id)->exists())->toBeFalse()
            ->and(Storage::disk('upload-destination')->allFiles())->toBe([]);
    });

    it('keeps uploads when something throws after the element is saved', function (): void {
        ($this->upload)(['images' => ['uploaded.txt']]);
        Event::listen(ElementSearchIndexUpdating::class, function (ElementSearchIndexUpdating $event): void {
            if ($event->element === $this->entry) {
                throw new RuntimeException('Indexing failed');
            }
        });

        expect(fn () => Elements::saveElement($this->entry))->toThrow(RuntimeException::class, 'Indexing failed');

        $uploaded = AssetElement::find()->volumeId($this->volume->id)->filename('uploaded.txt')->one();
        expect($uploaded)->not->toBeNull()
            ->and($this->entry::find()->id($this->entry->id)->one()->getFieldValue('images')->ids())->toBe([$uploaded->id])
            ->and(Storage::disk('upload-destination')->exists('uploaded.txt'))->toBeTrue();
    });
});

it('holds uploads from the field control to the field’s selection condition', function (): void {
    actingAs(User::findOne());
    config()->set('filesystems.disks.upload-destination', ['driver' => 'local', 'root' => storage_path('framework/testing/upload-destination')]);
    Storage::fake('upload-destination');

    $volume = Volume::factory()->create(['disk' => 'upload-destination']);
    VolumeFolder::factory()->create(['volumeId' => $volume->id, 'path' => '']);
    $entry = Entry::factory()
        ->withField('images', Assets::class, settings: [
            'defaultUploadLocationSource' => "volume:$volume->uid",
            'selectionCondition' => [
                'class' => AssetCondition::class,
                'elementType' => AssetElement::class,
                'conditionRules' => [['class' => FileTypeConditionRule::class, 'operator' => 'in', 'values' => ['image']]],
            ],
        ])
        ->createElementWithFields()->element;
    $field = $entry->getFieldLayout()->getFieldByHandle('images');

    $params = $field->uiControl(new FieldContext(['fields', 'images'], element: $entry))->props()['uploadParams'];
    Storage::disk('upload-destination')->put('staged/notes.txt', 'notes');
    $result = app(AssetUploadHandler::class)->store($params, new UploadedFile(Storage::disk('upload-destination'), 'staged/notes.txt', 'notes.txt'));

    expect($result->status)->toBe(400)
        ->and(AssetElement::find()->volumeId($volume->id)->filename('notes.txt')->exists())->toBeFalse()
        ->and($params)->toBe(['fieldId' => $field->id, 'elementId' => $entry->id, 'siteId' => $entry->siteId]);
});

it('rejects files uploaded with the element without saving them as assets', function (array $settings, string $filename, string $error): void {
    actingAs(User::findOne());
    config()->set('filesystems.disks.temp-assets', ['driver' => 'local', 'root' => storage_path('framework/testing/temp-assets')]);
    config()->set('filesystems.disks.upload-destination', ['driver' => 'local', 'root' => storage_path('framework/testing/upload-destination')]);
    Storage::fake('temp-assets');
    Storage::fake('upload-destination');
    Cms::config()->assets->tempUploadDisk = 'temp-assets';
    Cms::config()->assets->maxUploadFileSize = 10;

    $volume = Volume::factory()->create(['disk' => 'upload-destination']);
    VolumeFolder::factory()->create(['volumeId' => $volume->id, 'path' => '']);
    $entry = Entry::factory()
        ->withField('images', Assets::class, settings: ['defaultUploadLocationSource' => "volume:$volume->uid", ...$settings])
        ->createElementWithFields()->element;

    $path = tempnam(sys_get_temp_dir(), 'upload');
    file_put_contents($path, $filename === 'large.txt' ? 'more than ten bytes' : 'small');
    Event::listen(AssetsUploadedFilesLocating::class, function (AssetsUploadedFilesLocating $event) use ($path, $filename): void {
        $event->files[] = ['filename' => $filename, 'mimeType' => 'text/plain', 'path' => $path, 'type' => 'file'];
    });

    $entry->setFieldValue('images', []);

    expect(Elements::saveElement($entry))->toBeFalse()
        ->and($entry->errors()->get('images'))->toBe([$error])
        ->and(AssetElement::find()->volumeId($volume->id)->exists())->toBeFalse();
})->with([
    'not an allowed file type' => [
        ['selectionCondition' => [
            'class' => AssetCondition::class,
            'elementType' => AssetElement::class,
            'conditionRules' => [['class' => FileTypeConditionRule::class, 'operator' => 'in', 'values' => ['image']]],
        ]],
        'notes.txt',
        '“notes.txt” is not allowed in this field.',
    ],
    'too large' => [[], 'large.txt', '“large.txt” is too large.'],
]);
