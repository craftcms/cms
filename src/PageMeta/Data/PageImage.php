<?php

declare(strict_types=1);

namespace CraftCms\Cms\PageMeta\Data;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Exceptions\AssetTransformException;
use CraftCms\Cms\Filesystem\Exceptions\FilesystemException;
use CraftCms\Cms\Shared\Exceptions\NotSupportedException;
use CraftCms\Cms\Support\Url;

/**
 * An image with an absolute URL that describes a page, for its JSON-LD or social sharing tags.
 *
 * @since 6.0.0
 */
readonly class PageImage
{
    public function __construct(
        public string $url,
        public ?int $width = null,
        public ?int $height = null,
        public ?string $alt = null,
        public ?string $mimeType = null,
        public ?Asset $asset = null,
    ) {}

    /**
     * Returns the image for an asset, optionally transformed.
     *
     * Files the transformer can’t handle, such as SVGs, keep their original URL. It returns `null` when the asset’s
     * volume has no public URLs, or when the transform fails, such as for a missing file.
     *
     * @param  mixed  $transform  A transform handle, an array of transform settings, or an `ImageTransform`
     */
    public static function fromAsset(Asset $asset, #[\SensitiveParameter] mixed $transform = null): ?self
    {
        $url = $asset->getUrl() ?: null;

        // Transforms of an asset without a public URL are served with a token that grants anyone access to the file
        if ($url === null) {
            return null;
        }

        if ($transform !== null) {
            try {
                $result = $asset->transform($transform);

                return self::make($asset, $result->url, $result->width, $result->height, $result->mimeType);
            } catch (NotSupportedException) {
                // Use the original file
            } catch (AssetTransformException|FilesystemException $exception) {
                report($exception);

                return null;
            }
        }

        return self::make($asset, $url, $asset->getWidth(), $asset->getHeight(), $asset->getMimeType());
    }

    private static function make(Asset $asset, string $url, ?int $width, ?int $height, ?string $mimeType): self
    {
        return new self(
            // Consumers need absolute URLs, and volumes can have root-relative ones
            url: Url::absoluteUrl($url, $asset->getSite()->getBaseUrl()),
            width: $width,
            height: $height,
            alt: $asset->alt ?: null,
            mimeType: $mimeType,
            asset: $asset,
        );
    }
}
