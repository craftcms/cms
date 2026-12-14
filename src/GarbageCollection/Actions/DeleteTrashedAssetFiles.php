<?php

declare(strict_types=1);

namespace CraftCms\Cms\GarbageCollection\Actions;

use CraftCms\Cms\Config\AssetsConfig;
use CraftCms\Cms\Database\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\StorageAttributes;

/**
 * Deletes files on the trashed asset disk whose assets have been hard-deleted or restored.
 *
 * Files are named after their asset’s ID, so any file whose ID doesn’t belong to an asset that’s still holding its file
 * there is left over. Files modified within the last day are left alone, because trashing an asset writes its file here
 * before the asset’s row is committed.
 *
 * @see AssetsConfig::$trashDisk
 * @since 6.0.0
 */
class DeleteTrashedAssetFiles extends GarbageCollectionAction
{
    public function __invoke(): void
    {
        $diskName = $this->generalConfig->assets->getTrashDisk();

        if ($diskName === null) {
            return;
        }

        $this->components->task('deleting leftover trashed asset files', function () use ($diskName): void {
            $disk = Storage::disk($diskName);
            $cutoff = now()->subDay()->getTimestamp();

            collect($disk->listContents('', false)->filter(fn (StorageAttributes $item): bool => $item->isFile())->toArray())
                ->filter(fn (StorageAttributes $file): bool => ($file->lastModified() ?? $disk->lastModified($file->path())) < $cutoff)
                ->mapWithKeys(fn (StorageAttributes $file): array => preg_match('/^(\d+)(\.[^\/]*)?$/', $file->path(), $match)
                    ? [$file->path() => (int) $match[1]]
                    : [])
                ->chunk($this->garbageCollection::CHUNK_SIZE)
                ->each(function ($chunk) use ($disk): void {
                    $trashedIds = DB::table(Table::ASSETS)
                        ->whereIn('id', $chunk->values()->all())
                        ->where('trashedFileExists', true)
                        ->pluck('id')
                        ->flip();

                    $leftovers = $chunk->reject(fn (int $id) => $trashedIds->has($id))->keys()->all();

                    if ($leftovers !== []) {
                        $disk->delete($leftovers);
                    }
                });
        });
    }
}
