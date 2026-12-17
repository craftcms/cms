<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset\Data;

use Illuminate\Contracts\Support\Arrayable;
use Spatie\TypeScriptTransformer\Attributes\Optional;

/**
 * @implements Arrayable<string, mixed>
 *
 * @since 6.0.0
 */
#[Optional]
class UploadResult implements Arrayable
{
    public private(set) ?int $assetId;

    public private(set) string $filename;

    public private(set) ?string $url;

    public private(set) string $conflict;

    public private(set) ?int $conflictingAssetId;

    public private(set) ?string $suggestedFilename;

    public private(set) ?string $conflictingAssetUrl;

    public private(set) string $formattedSize;

    public private(set) string $formattedSizeInBytes;

    public private(set) string $formattedDateUpdated;

    public private(set) ?string $dimensions;

    public private(set) int $updatedTimestamp;

    public private(set) ?string $resultingUrl;

    public private(set) string $message;

    public private(set) string $modelName;

    /** @var class-string */
    public private(set) string $modelClass;

    /** @var array<string, mixed> */
    public private(set) array $model;

    /** @var array<string, list<string>> */
    public private(set) array $errors;

    /**
     * Images the uploaded one looks like a copy of, which the uploader can view, with the details to compare them by.
     *
     * @var list<array{id: int, title: string, url: string, chipHtml: string, thumbUrl: string|null, alt: string|null, luminance: list<list<list<float>|null>>|null, filename: string, width: int|null, height: int|null, size: int|null, extension: string, location: string, dateCreated: string|null, uploader: string|null}>
     */
    public private(set) array $duplicates;

    /**
     * How light the uploaded image's regions are, as its `analysis.colors.luminance`, when it's known.
     *
     * @var list<list<list<float>|null>>|null
     */
    public private(set) ?array $luminance;

    /** @param array<string, mixed> $data */
    public function __construct(array $data, public private(set) int $status = 200)
    {
        foreach ($data as $name => $value) {
            $this->{$name} = $value;
        }
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $data = get_object_vars($this);
        unset($data['status']);

        return $data;
    }

    public function toArray(): array
    {
        return ['data' => $this->payload(), 'status' => $this->status];
    }
}
