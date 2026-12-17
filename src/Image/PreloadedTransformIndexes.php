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

    public function clear(): void
    {
        $this->rows = [];
    }

    private function key(?int $assetId, ?string $transformString, ?string $format): string
    {
        return $assetId.':'.$transformString.($format === null ? '' : ':'.$format);
    }
}
