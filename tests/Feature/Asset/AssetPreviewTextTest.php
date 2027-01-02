<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\AssetUploadHandler;
use CraftCms\Cms\Asset\Data\AssetIngest;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Folders;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Filesystem\Data\UploadedFile;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User as UserElement;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    foreach (['preview-text-source', 'preview-text-volume'] as $disk) {
        config()->set("filesystems.disks.$disk", [
            'driver' => 'local',
            'root' => storage_path("framework/testing/$disk"),
        ]);
    }
    Storage::fake('preview-text-source');
    Storage::fake('preview-text-volume');

    $volume = Volume::factory()->create(['disk' => 'preview-text-volume']);
    $folderModel = VolumeFolderModel::factory()->create([
        'volumeId' => $volume->id,
        'path' => '',
    ]);
    $folder = app(Folders::class)->getFolderById($folderModel->id);

    $this->source = function (string $filename, string $contents): UploadedFile {
        Storage::disk('preview-text-source')->put($filename, $contents);

        return new UploadedFile(Storage::disk('preview-text-source'), $filename, $filename);
    };
    $this->upload = function (string $filename, string $contents) use ($folder): Asset {
        $result = app(AssetUploadHandler::class)->ingest(new AssetIngest(
            source: ($this->source)($filename, $contents),
            filename: $filename,
            mimeType: 'application/octet-stream',
            folder: $folder,
            sanitizeOnUpload: false,
        ));

        return Asset::findOne($result->asset->id);
    };
});

it('stores the start of an uploaded text file as its preview text', function (): void {
    $asset = ($this->upload)('notes.md', "# Notes\r\n\r\nSome text.");

    expect(AssetModel::find($asset->id)->previewText)->toBe("# Notes\n\nSome text.");
});

it('doesn’t store preview text for other files', function (): void {
    $asset = ($this->upload)('archive.zip', 'zip bytes');

    expect(AssetModel::find($asset->id)->previewText)->toBeNull();
});

it('drops the preview text when a text file is replaced with another kind of file', function (): void {
    actingAs(UserElement::findOne());
    $asset = ($this->upload)('notes.txt', 'Some text.');

    app(AssetUploadHandler::class)->replace($asset->id, ($this->source)('archive.zip', 'zip bytes'));

    expect(AssetModel::find($asset->id)->previewText)->toBeNull();
});

it('shows a text file’s preview text in its edit page preview, but not its thumbnails', function (): void {
    actingAs(UserElement::findOne());
    $asset = ($this->upload)('notes.txt', 'Some text.');

    expect($asset->getPreviewHtml())->toContain('>Some text.</div>')->not->toContain('>TXT</text>')
        ->and($asset->getThumbHtml(120))->not->toContain('Some text.');
});

it('keeps an asset’s preview text when it’s saved without a new file', function (): void {
    $asset = ($this->upload)('notes.txt', 'Some text.');
    $asset->title = 'Renamed';

    Elements::saveElement($asset);

    expect(AssetModel::find($asset->id)->previewText)->toBe('Some text.');
});

it('isn’t loaded by asset queries', function (): void {
    $asset = ($this->upload)('notes.txt', 'Some text.');

    expect($asset->previewText)->toBeNull();
});

it('shows the file icon in the edit page preview of a text file with nothing to show', function (): void {
    actingAs(UserElement::findOne());
    $asset = ($this->upload)('blank.txt', "  \n");

    expect($asset->getPreviewHtml())->toContain('>TXT</text>')->not->toContain('<foreignObject');
});
