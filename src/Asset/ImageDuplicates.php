<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Image\ColorGrid;
use CraftCms\Cms\Image\ImageHash;
use CraftCms\Cms\Support\Json;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Finds images that look like copies of each other, by their difference hashes.
 *
 * Each image’s hash is indexed in four 16-bit bands. Hashes that differ in up to three bits always share a band, and
 * ones that differ in a few more usually do, so images that share one are checked for how close their whole hashes
 * are. That keeps finding copies fast in large libraries.
 *
 * @see ImageHash
 * @since 6.0.0
 */
#[Singleton]
class ImageDuplicates
{
    /**
     * How many bits images’ hashes can differ in for them to count as copies. Resized, recompressed, and re-encoded
     * copies usually differ in up to four or so; cropped ones don’t count.
     */
    public const int MAX_DISTANCE = 5;

    /**
     * How far apart two images’ average colors can be, in any region and any channel from 0 to 255, including opacity,
     * for them to still look like copies. Recompressed and resized copies stay within a few; a recolored or inverted one doesn’t.
     */
    public const int MAX_COLOR_DIFFERENCE = 32;

    private const int BANDS = 4;

    /**
     * Indexes an asset’s hash, or removes it from the index if it has none.
     */
    public function index(int $assetId, ?string $hash): void
    {
        DB::table(Table::IMAGEHASHES)->where('assetId', $assetId)->delete();

        if (! ImageHash::isHash($hash)) {
            return;
        }

        DB::table(Table::IMAGEHASHES)->insert(array_map(
            static fn (int $band, string $value): array => ['assetId' => $assetId, 'band' => $band, 'value' => $value],
            array_keys(self::bands($hash)),
            self::bands($hash),
        ));
    }

    /**
     * Returns the images in an asset’s volume that look like copies of it, closest first.
     *
     * @param  int|null  $volumeId  The volume to look in instead, such as the one a temporary upload will be moved to
     * @return list<Asset>
     */
    public function find(Asset $asset, int $limit = 5, ?int $volumeId = null): array
    {
        $hash = $asset->analysis?->hash;
        $volumeId ??= $asset->volumeId;

        // Temporary uploads with nowhere to go have no volume to look in
        return $hash !== null && $volumeId !== null ? $this->findByHash($hash, $limit, $asset->id, $volumeId) : [];
    }

    /**
     * Returns the images that look like copies of the image a hash was found for, closest first.
     *
     * @param  int|null  $excludeId  An asset to leave out, such as the one the hash is for
     * @param  int|null  $volumeId  The volume to look in, or `null` for all of them
     * @return list<Asset>
     */
    public function findByHash(string $hash, int $limit = 5, ?int $excludeId = null, ?int $volumeId = null): array
    {
        if (! ImageHash::isHash($hash)) {
            return [];
        }

        $candidates = DB::table(Table::IMAGEHASHES, 'imagehashes')
            ->join(Table::ASSETS.' as assets', 'assets.id', '=', 'imagehashes.assetId')
            ->where(function (Builder $query) use ($hash): void {
                foreach (self::bands($hash) as $band => $value) {
                    $query->orWhere(fn (Builder $query) => $query->where('imagehashes.band', $band)->where('imagehashes.value', $value));
                }
            })
            ->when($excludeId !== null, fn ($query) => $query->where('imagehashes.assetId', '!=', $excludeId))
            ->when($volumeId !== null, fn ($query) => $query->where('assets.volumeId', $volumeId))
            // Keyed by asset ID, so assets that share several bands are only checked once
            ->pluck('assets.analysis', 'imagehashes.assetId');

        $distances = [];

        foreach ($candidates as $assetId => $analysis) {
            $candidateHash = Json::decode((string) $analysis)['hash'] ?? null;

            if (ImageHash::isHash($candidateHash) && ($distance = ImageHash::distance($hash, $candidateHash)) <= self::MAX_DISTANCE) {
                $distances[$assetId] = $distance;
            }
        }

        if ($distances === []) {
            return [];
        }

        asort($distances);
        $assets = Asset::find()
            ->id(array_keys($distances))
            ->status(null)
            ->indexBy('id')
            ->all();

        return array_slice(array_values(array_filter(array_map(
            static fn (int $assetId): ?Asset => $assets[$assetId] ?? null,
            array_keys($distances),
        ))), 0, $limit);
    }

    /**
     * Returns whether image B doesn’t look like a copy of image A, or `null` when that isn’t known.
     *
     * Their hashes must be as close as {@see find()} requires, and their regions’ average colors close too: a hash only
     * follows where an image gets lighter or darker, so an inverted or recolored copy can share it. It isn’t known when
     * either image has no hash, or no colors to check once their hashes match.
     */
    public function looksDifferent(Asset $a, Asset $b): ?bool
    {
        $hashA = $a->analysis?->hash;
        $hashB = $b->analysis?->hash;

        if (! ImageHash::isHash($hashA) || ! ImageHash::isHash($hashB)) {
            return null;
        }

        if (ImageHash::distance($hashA, $hashB) > self::MAX_DISTANCE) {
            return true;
        }

        $gridA = $a->analysis?->colors->grid ?? [];
        $gridB = $b->analysis?->colors->grid ?? [];

        if ($gridA === [] || $gridB === []) {
            return null;
        }

        // Grids are shaped by orientation, so a landscape image doesn’t look like a copy of a portrait one
        if (array_map(count(...), $gridA) !== array_map(count(...), $gridB)) {
            return true;
        }

        foreach ($gridA as $row => $cells) {
            foreach ($cells as $column => $hex) {
                [$redA, $greenA, $blueA, $alphaA] = ColorGrid::parse($hex);
                [$redB, $greenB, $blueB, $alphaB] = ColorGrid::parse($gridB[$row][$column]);
                $channelsA = [$redA, $greenA, $blueA, $alphaA * 255];
                $channelsB = [$redB, $greenB, $blueB, $alphaB * 255];

                foreach ($channelsA as $channel => $valueA) {
                    if (abs($valueA - $channelsB[$channel]) > self::MAX_COLOR_DIFFERENCE) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, string> The hash’s bands of four hexadecimal digits, by their position
     */
    private static function bands(string $hash): array
    {
        return str_split($hash, intdiv(16, self::BANDS));
    }
}
