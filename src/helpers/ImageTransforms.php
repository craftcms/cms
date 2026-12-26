<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\helpers;

use Craft;
use craft\base\Image as BaseImage;
use craft\base\LocalFsInterface;
use craft\elements\Asset;
use craft\errors\AssetException;
use craft\errors\AssetOperationException;
use craft\errors\FsException;
use craft\errors\FsObjectNotFoundException;
use craft\errors\ImageException;
use craft\errors\ImageTransformException;
use craft\image\Raster;
use craft\models\ImageTransform;
use craft\validators\ColorValidator;
use Imagine\Image\Format;
use Throwable;
use yii\base\InvalidArgumentException;

/**
 * Image Transforms helper.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class ImageTransforms
{
    /**
     * @var string The pattern to use for matching against a transform string.
     */
    public const TRANSFORM_STRING_PATTERN = '/_(?P<width>\d+|AUTO)x(?P<height>\d+|AUTO)_(?P<mode>[a-z]+)(?:_(?P<position>[a-z\-]+))?(?:_(?P<quality>\d+))?(?:_(?P<interlace>[a-z]+))?(?:_(?P<fill>[0-9a-f]{6}|transparent))?(?:_(?P<upscale>ns))?/i';

    /**
     * @var string[] Local copies of non-local image sources downloaded during this request, indexed by asset ID,
     * used when `maxCachedCloudImageSize` is `0`
     * @see getLocalImageSource()
     */
    private static array $_uncachedSources = [];

    /**
     * Create an AssetImageTransform model from a string.
     */
    public static function createTransformFromString(string $transformString): ImageTransform
    {
        if (!preg_match(self::TRANSFORM_STRING_PATTERN, $transformString, $matches)) {
            throw new ImageTransformException('Cannot create a transform from string: ' . $transformString);
        }

        if ($matches['width'] == 'AUTO') {
            unset($matches['width']);
        }
        if ($matches['height'] == 'AUTO') {
            unset($matches['height']);
        }

        if (empty($matches['quality'])) {
            unset($matches['quality']);
        }

        if (!empty($matches['fill'])) {
            $fill = ColorValidator::normalizeColor($matches['fill']);
        }

        return Craft::createObject([
            'class' => ImageTransform::class,
            'width' => $matches['width'] ?? null,
            'height' => $matches['height'] ?? null,
            'mode' => $matches['mode'],
            'position' => $matches['position'] ?? 'center-center',
            'quality' => $matches['quality'] ?? null,
            'interlace' => $matches['interlace'] ?? 'none',
            'fill' => $fill ?? null,
            'upscale' => ($matches['upscale'] ?? null) !== 'ns',
            'transformer' => ImageTransform::DEFAULT_TRANSFORMER,
        ]);
    }

    /**
     * Returns the formats that image transforms can be saved as.
     *
     * @return string[]
     * @since 5.12.6
     */
    public static function allowedFormats(): array
    {
        return ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'heic', 'ico', 'jp2', 'jxl', 'tiff', 'svg'];
    }

    /**
     * Detect the auto web-safe format for the Asset. Returns null, if the Asset is not an image.
     *
     * @throws AssetOperationException If attempting to detect an image format for a non-image.
     */
    public static function detectTransformFormat(Asset $asset): string
    {
        $ext = strtolower($asset->getExtension());
        if (Image::isWebSafe($ext)) {
            return $ext;
        }

        if ($asset->kind !== Asset::KIND_IMAGE) {
            throw new AssetOperationException(Craft::t('app', 'Tried to detect the appropriate image format for a non-image!'));
        }

        return 'jpg';
    }

    /**
     * Extend a transform by taking an existing transform and overriding its parameters.
     */
    public static function extendTransform(ImageTransform $transform, array $parameters): ImageTransform
    {
        if ($parameters !== []) {
            // Don't change the same transform
            $transform = clone $transform;

            $attributes = $transform->attributes();

            $nullables = [
                'id',
                'name',
                'handle',
                'uid',
                'parameterChangeTime',
            ];

            foreach ($parameters as $name => $value) {
                if (in_array($name, $attributes, true)) {
                    $transform->$name = $value;
                }
            }

            foreach ($nullables as $name) {
                $transform->$name = null;
            }
        }

        return $transform;
    }

    /**
     * Get a local image source to use for transforms.
     *
     * @throws FsObjectNotFoundException If the file cannot be found.
     */
    public static function getLocalImageSource(Asset $asset): string
    {
        $volume = $asset->getVolume();
        $imageSourcePath = $asset->getImageTransformSourcePath();

        try {
            $fs = $volume->getFs();
            if (!$fs instanceof LocalFsInterface) {
                // This is a non-local fs
                $cacheSource = Craft::$app->getConfig()->getGeneral()->maxCachedCloudImageSize > 0;

                if (!$cacheSource) {
                    // Without the shared cache, each process works from its own download, which it deletes after
                    // the request. That way one process can't delete a file that another one is about to read.
                    $imageSourcePath = self::$_uncachedSources[$asset->id] ?? '';
                }

                $remoteDateModified = null;
                if (is_file($imageSourcePath) && filesize($imageSourcePath) !== 0) {
                    try {
                        $remoteDateModified = $fs->getDateModified($asset->getPath());
                    } catch (Throwable) {
                        // Can't tell whether the cache is still fresh; assume it is rather than
                        // re-downloading on every request just because the fs is being flaky.
                    }
                }

                // Stale if the remote object has been modified more recently than our local copy.
                $sourceIsStale = $remoteDateModified !== null && filemtime($imageSourcePath) < $remoteDateModified;

                if (!is_file($imageSourcePath) || filesize($imageSourcePath) === 0 || $sourceIsStale) {
                    $prefix = pathinfo($asset->getFilename(), PATHINFO_FILENAME) . '.delimiter.';
                    $extension = $asset->getExtension();
                    $tempFilename = uniqid($prefix, true) . '.' . $extension;
                    $tempPath = Craft::$app->getPath()->getTempPath();
                    $tempFilePath = $tempPath . DIRECTORY_SEPARATOR . $tempFilename;

                    try {
                        Assets::downloadFile($volume, $asset->getPath(), $tempFilePath);

                        if (!is_file($tempFilePath) || filesize($tempFilePath) === 0) {
                            throw new FsException(Craft::t('app', 'Tried to download the source file for image “{file}”, but it was 0 bytes long.', [
                                'file' => $asset->getFilename(),
                            ]));
                        }

                        if ($cacheSource) {
                            // we've downloaded the file, now store it
                            self::storeLocalSource($tempFilePath, $imageSourcePath);
                        } else {
                            // Use the download itself for the rest of the request
                            $imageSourcePath = self::$_uncachedSources[$asset->id] = $tempFilePath;
                            FileHelper::deleteFileAfterRequest($tempFilePath);
                        }
                    } finally {
                        // Only clean up this process’s own download; other processes may be working on the same asset.
                        if ($tempFilePath !== $imageSourcePath && is_file($tempFilePath) && !FileHelper::unlink($tempFilePath)) {
                            Craft::warning("Unable to delete the file \"$tempFilePath\".", __METHOD__);
                        }
                    }
                }
            }
        } catch (AssetException) {
            // Make sure we throw a new exception
            $imageSourcePath = false;
        }

        if (!is_file($imageSourcePath)) {
            throw new FsObjectNotFoundException("The file \"{$asset->getFilename()}\" does not exist.");
        }

        return $imageSourcePath;
    }

    /**
     * Stops using the local copy of an asset’s image source that was downloaded earlier in the request, so the next
     * call to [[getLocalImageSource()]] downloads it again. The copy is still deleted after the request.
     *
     * @internal
     */
    public static function forgetLocalImageSource(Asset $asset): void
    {
        unset(self::$_uncachedSources[$asset->id]);
    }

    /**
     * Get the transform string for a given asset image transform.
     *
     * @param bool $ignoreHandle whether the transform handle should be ignored
     */
    public static function getTransformString(ImageTransform $transform, bool $ignoreHandle = false): string
    {
        if (!$ignoreHandle && !empty($transform->handle)) {
            return '_' . $transform->handle;
        }

        // The transform string is used as a folder name, so only allow known values
        $mode = self::normalizeMode($transform->mode);
        $position = preg_match('/^(top|center|bottom)-(left|center|right)$/', $transform->position)
            ? $transform->position
            : 'center-center';
        $interlace = self::normalizeInterlace($transform->interlace);

        return '_' . ($transform->width ?: 'AUTO') . 'x' . ($transform->height ?: 'AUTO') .
            "_$mode" .
            "_$position" .
            ($transform->quality ? '_' . $transform->quality : '') .
            "_$interlace" .
            ($transform->fill ? '_' . ltrim($transform->fill, '#') : '') .
            ($transform->upscale ? '' : '_ns');
    }

    /**
     * @since 4.4.0
     */
    public static function parseTransformString(string $str): array
    {
        if (!preg_match('/^_?(?P<width>\d+|AUTO)x(?P<height>\d+|AUTO)_(?P<mode>[a-z]+)_(?P<position>[a-z\-]+)(?:_(?P<quality>\d+))?_(?P<interlace>[a-z]+)(?:_(?P<fill>transparent|[0-9a-f]{3}|[0-9a-f]{6}))?(?:_(?P<upscale>ns))?$/', $str, $match)) {
            throw new InvalidArgumentException("Invalid transform string: $str");
        }

        $upscale = $match['upscale'] ?? null;
        return [
            'width' => $match['width'] !== 'AUTO' ? (int)$match['width'] : null,
            'height' => $match['height'] !== 'AUTO' ? (int)$match['height'] : null,
            'mode' => $match['mode'],
            'position' => $match['position'],
            'quality' => $match['quality'] ? (int)$match['quality'] : null,
            'interlace' => $match['interlace'],
            'fill' => ($match['fill'] ?? null) ? sprintf('%s%s', $match['fill'] !== 'transparent' ? '#' : '', $match['fill']) : null,
            'upscale' => $upscale !== 'ns',
        ];
    }

    /**
     * Normalize a transform from handle or a set of properties to an ImageTransform.
     *
     * @throws ImageTransformException if $transform is an invalid transform handle
     */
    public static function normalizeTransform(mixed $transform): ?ImageTransform
    {
        if (!$transform) {
            return null;
        }

        if ($transform instanceof ImageTransform) {
            return $transform;
        }

        if (is_object($transform)) {
            $transform = ArrayHelper::toArray($transform);
        }

        if (is_array($transform)) {
            $transform = Component::cleanseConfig($transform);

            if (array_key_exists('class', $transform) || array_key_exists('__class', $transform)) {
                throw new InvalidArgumentException('Invalid transform config.');
            }

            if (!empty($transform['width']) && !is_numeric($transform['width'])) {
                Craft::warning("Invalid transform width: {$transform['width']}", __METHOD__);
                $transform['width'] = null;
            }

            if (!empty($transform['height']) && !is_numeric($transform['height'])) {
                Craft::warning("Invalid transform height: {$transform['height']}", __METHOD__);
                $transform['height'] = null;
            }

            if (!empty($transform['fill'])) {
                $normalizedValue = ColorValidator::normalizeColor($transform['fill']);
                if ((new ColorValidator())->validate($normalizedValue)) {
                    $transform['fill'] = $normalizedValue;
                } else {
                    Craft::warning("Invalid transform fill: {$transform['fill']}", __METHOD__);
                    $transform['fill'] = null;
                }
            }

            if (
                isset($transform['format']) &&
                $transform['format'] !== '' &&
                (!is_string($transform['format']) || !in_array(strtolower($transform['format']), static::allowedFormats(), true))
            ) {
                Craft::warning('Invalid transform format: ' . (is_string($transform['format']) ? $transform['format'] : gettype($transform['format'])), __METHOD__);
                $transform['format'] = null;
            }

            if (array_key_exists('transform', $transform)) {
                $baseTransform = self::normalizeTransform(ArrayHelper::remove($transform, 'transform'));
                return self::extendTransform($baseTransform, $transform);
            }

            return Craft::createObject([
                ...$transform,
                'class' => ImageTransform::class,
            ]);
        }

        if (is_string($transform)) {
            if (preg_match(self::TRANSFORM_STRING_PATTERN, $transform)) {
                return self::createTransformFromString($transform);
            }

            $transform = StringHelper::removeLeft($transform, '_');
            if (($transformModel = Craft::$app->getImageTransforms()->getTransformByHandle($transform)) === null) {
                throw new ImageTransformException(Craft::t('app', 'Invalid transform handle: {handle}', ['handle' => $transform]));
            }

            return $transformModel;
        }

        return null;
    }

    /**
     * Store a local image copy to a destination path.
     *
     * The destination is replaced in a single step, so other processes reading it at the same time see either the
     * old file or the new one in full.
     *
     * @throws ImageException
     * @throws FsException if the stored copy can’t be moved to the destination
     */
    public static function storeLocalSource(string $source, string $destination = ''): void
    {
        if (!$destination) {
            $destination = $source;
        }

        $maxCachedImageSize = Craft::$app->getConfig()->getGeneral()->maxCachedCloudImageSize;
        $resize = $maxCachedImageSize > 0 && Image::canManipulateAsImage(pathinfo($source, PATHINFO_EXTENSION));

        if (!$resize && $source === $destination) {
            return;
        }

        // Write to a unique file beside the destination, then rename it over the destination. Writing the destination
        // in place could truncate a file that another process has open or memory-mapped (which crashes ImageMagick
        // with SIGBUS), or let it read a partial file.
        $extension = pathinfo($destination, PATHINFO_EXTENSION);
        $stagedPath = sprintf('%s%s%s%s',
            pathinfo($destination, PATHINFO_DIRNAME),
            DIRECTORY_SEPARATOR,
            uniqid(pathinfo($destination, PATHINFO_FILENAME) . '.staged.', true),
            $extension !== '' ? ".$extension" : '',
        );

        try {
            if ($resize) {
                $image = Craft::$app->getImages()->loadImage($source);

                if ($image instanceof Raster) {
                    $image->setQuality(100);
                }

                $image->scaleToFit($maxCachedImageSize, $maxCachedImageSize, false)->saveAs($stagedPath);
            } elseif (!copy($source, $stagedPath)) {
                throw new FsException("Unable to copy \"$source\" to \"$stagedPath\".");
            }

            if (!@rename($stagedPath, $destination)) {
                throw new FsException("Unable to move \"$stagedPath\" to \"$destination\".");
            }
        } finally {
            if (is_file($stagedPath) && !FileHelper::unlink($stagedPath)) {
                Craft::warning("Unable to delete the file \"$stagedPath\".", __METHOD__);
            }
        }
    }

    /**
     * Generates an image transform for an asset.
     *
     * @param Asset $asset The asset
     * @param ImageTransform $transform The image transform
     * @param callable|null $heartbeat A callback that should be called while the transform is being generated
     * @param BaseImage|null $image The image object loaded for the transform
     * @param-out BaseImage $image The image object loaded for the transform
     * @return string The temp path that the transform was saved to
     * @throws ImageTransformException if the transform couldn’t be generated.
     */
    public static function generateTransform(
        Asset $asset,
        ImageTransform $transform,
        ?callable $heartbeat = null,
        ?BaseImage &$image = null,
    ): string {
        $ext = strtolower($asset->getExtension());
        if (!Image::canManipulateAsImage($ext)) {
            throw new ImageTransformException("Transforming .$ext files is not supported.");
        }

        if ($transform->format && !in_array(strtolower($transform->format), static::allowedFormats(), true)) {
            throw new ImageTransformException("The `$transform->format` format is not a valid transform format.");
        }

        $format = $transform->format ?: static::detectTransformFormat($asset);
        $imagesService = Craft::$app->getImages();

        $supported = match ($format) {
            Format::ID_BMP => $imagesService->getSupportsBmp(),
            Format::ID_WEBP => $imagesService->getSupportsWebP(),
            Format::ID_AVIF => $imagesService->getSupportsAvif(),
            Format::ID_HEIC => $imagesService->getSupportsHeic(),
            Format::ID_JXL => $imagesService->getSupportsJxl(),
            default => true,
        };

        if (!$supported) {
            throw new ImageTransformException("The `$format` format is not supported on this server.");
        }

        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $imageSource = static::getLocalImageSource($asset);

        if ($ext === 'svg' && $format !== 'svg') {
            $size = max($transform->width, $transform->height) ?? 1000;
            $image = $imagesService->loadImage($imageSource, true, $size);
        } else {
            $image = $imagesService->loadImage($imageSource);
        }

        if ($image instanceof Raster) {
            $image->setQuality($transform->quality ?: $generalConfig->defaultImageQuality);
            $image->setHeartbeatCallback($heartbeat);
        }

        $mode = self::normalizeMode($transform->mode);

        if ($asset->getHasFocalPoint() && $mode === 'crop') {
            $position = $asset->getFocalPoint();
        } elseif (preg_match('/^(top|center|bottom)-(left|center|right)$/', $transform->position)) {
            $position = $transform->position;
        } else {
            $position = 'center-center';
        }

        $scaleIfSmaller = $transform->upscale ?? Craft::$app->getConfig()->getGeneral()->upscaleImages;

        switch ($mode) {
            case 'letterbox':
                if ($image instanceof Raster) {
                    $image->scaleToFitAndFill(
                        $transform->width,
                        $transform->height,
                        $transform->fill,
                        $position,
                        $scaleIfSmaller
                    );
                } else {
                    Craft::warning("Cannot add fill to non-raster images");
                    $image->scaleToFit($transform->width, $transform->height, $scaleIfSmaller);
                }
                break;
            case 'fit':
                $image->scaleToFit($transform->width, $transform->height, $scaleIfSmaller);
                break;
            case 'stretch':
                $image->resize($transform->width, $transform->height);
                break;
            default:
                $image->scaleAndCrop($transform->width, $transform->height, $scaleIfSmaller, $position);
        }

        if ($image instanceof Raster) {
            $image->setInterlace(self::normalizeInterlace($transform->interlace));
        }

        // Save it!

        // It's important that the temp filename has the target file extension, as craft\image\Raster::saveAs() uses it
        // to determine the options that should be passed to Imagine\Image\ManipulatorInterface::save().
        $tempFilename = FileHelper::uniqueName(sprintf('%s.%s', $asset->getFilename(false), $format));
        $tempPath = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . $tempFilename;
        $image->saveAs($tempPath);
        clearstatcache(true, $tempPath);

        return $tempPath;
    }

    /**
     * Returns the given transform mode if it’s supported, or `crop` otherwise.
     */
    private static function normalizeMode(string $mode): string
    {
        return isset(ImageTransform::modes()[$mode]) ? $mode : 'crop';
    }

    /**
     * Returns the given interlace mode if it’s supported, or `none` otherwise.
     */
    private static function normalizeInterlace(string $interlace): string
    {
        return in_array($interlace, ['none', 'line', 'plane', 'partition'], true) ? $interlace : 'none';
    }
}
