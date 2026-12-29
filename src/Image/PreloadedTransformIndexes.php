<?php

declare(strict_types=1);

namespace CraftCms\Cms\Image;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Image\Data\ImageTransformIndex;
use DateTimeInterface;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Date;

/**
 * Transform drivers and the service that invalidates their indexes can use different ImageTransformer instances.
 *
 * @internal
 *
 * @since 6.0.0
 */
#[Scoped]
class PreloadedTransformIndexes
{
    /** @var array<string, array<string, mixed>> */
    private array $rows = [];

    /**
     * IDs of the assets whose generated transform indexes have been loaded. Indexes that are forgotten afterward
     * aren't loaded again.
     *
     * @var array<int, true>
     */
    private array $assetsWithLoadedIndexes = [];

    /** @param array<string, mixed> $row */
    public function put(ImageTransformIndex $index, array $row): void
    {
        $this->rows[$this->key($index->assetId, $index->transformString, $index->format)] = [
            ...$row,
            'dateIndexed' => $index->dateIndexed,
            'dateCreated' => $index->dateCreated,
            'dateUpdated' => $index->dateUpdated,
        ];
    }

    public function get(?int $assetId, string $transformString, ?string $format): ?ImageTransformIndex
    {
        $row = $this->rows[$this->key($assetId, $transformString, $format)] ?? null;
        if ($row === null) {
            return null;
        }

        foreach (['dateIndexed', 'dateCreated', 'dateUpdated'] as $attribute) {
            if ($row[$attribute] instanceof DateTimeInterface) {
                $timeZone ??= Cms::timezone();
                $row[$attribute] = Date::instance($row[$attribute])->setTimezone($timeZone);
            }
        }

        return new ImageTransformIndex($row);
    }

    public function forget(ImageTransformIndex $index): void
    {
        unset($this->rows[$this->key($index->assetId, $index->transformString, $index->format)]);
    }

    public function hasLoadedGeneratedIndexes(int $assetId): bool
    {
        return isset($this->assetsWithLoadedIndexes[$assetId]);
    }

    /**
     * Records that all of the assets’ generated transform indexes have been put.
     *
     * @param  int[]  $assetIds
     */
    public function markGeneratedIndexesLoaded(array $assetIds): void
    {
        foreach ($assetIds as $assetId) {
            $this->assetsWithLoadedIndexes[$assetId] = true;
        }
    }

    public function clear(): void
    {
        $this->rows = [];
        $this->assetsWithLoadedIndexes = [];
    }

    private function key(?int $assetId, ?string $transformString, ?string $format): string
    {
        return $assetId.':'.$transformString.($format === null ? '' : ':'.$format);
    }
}
