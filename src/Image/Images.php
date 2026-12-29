<?php

declare(strict_types=1);

namespace CraftCms\Cms\Image;

use CraftCms\Cms\Asset\Exceptions\MalformedImageException;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\ImagesConfig;
use CraftCms\Cms\Image\Data\ImageColors;
use CraftCms\Cms\Image\Data\ImageMetadata;
use CraftCms\Cms\Image\Data\ImageSample;
use CraftCms\Cms\Image\Enums\ExifOrientation;
use CraftCms\Cms\Image\Enums\ImageDriver;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\PHP;
use enshrined\svgSanitize\Sanitizer;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\Log;
use Imagick;
use Intervention\Image\Colors\ColorExtractor;
use Intervention\Image\Colors\Oklch\Channels\Lightness;
use Intervention\Image\Colors\Oklch\Colorspace as OklchColorspace;
use Intervention\Image\Colors\Rgb\Channels\Alpha;
use Intervention\Image\Colors\Rgb\Channels\Blue;
use Intervention\Image\Colors\Rgb\Channels\Green;
use Intervention\Image\Colors\Rgb\Channels\Red;
use Intervention\Image\Colors\Rgb\Colorspace as RgbColorspace;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Drivers\Vips\Driver as VipsDriver;
use Intervention\Image\Exceptions\MissingDependencyException;
use Intervention\Image\FileExtension;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ColorInterface;
use Intervention\Image\Interfaces\DriverInterface;
use Jcupitt\Vips\Image as VipsImage;
use Throwable;

use function CraftCms\Cms\maxPowerCaptain;

/**
 * @since 6.0.0
 */
#[Singleton]
class Images
{
    /** The longest side, in pixels, images are scaled down to before their colors are sampled. */
    private const int COLOR_SAMPLE_SIZE = 100;

    /** How many regions the color grid divides an image into along its longer side. */
    private const int COLOR_GRID_LONG_SIDE = 4;

    /** How many regions the color grid divides an image into along its shorter side. */
    private const int COLOR_GRID_SHORT_SIDE = 3;

    /** How many dominant colors are considered when passing over near-black and near-white ones. */
    private const int DOMINANT_COLOR_CANDIDATES = 5;

    /** Oklch lightness below which a dominant color counts as black. */
    private const float DOMINANT_COLOR_BLACK_LIGHTNESS = 0.2;

    /** Oklch lightness above which a dominant color counts as white. */
    private const float DOMINANT_COLOR_WHITE_LIGHTNESS = 0.95;

    /** @var string[] */
    private array $supportedImageFormats = ['jpg', 'jpeg', 'gif', 'png'];

    /** @var string[]|null */
    private ?array $additionalImageFormats = null;

    private ?DriverInterface $supportedFormatsDriver = null;

    private ImageDriver $driver;

    private ImageManager $manager;

    private ?string $imagickVersion = null;

    private ?bool $canRasterizeSvg = null;

    /** @var array<string, bool> */
    private array $encodingSupport = [];

    public function __construct()
    {
        $configuredDriver = strtolower(Cms::config()->images->driver);

        if ($configuredDriver !== ImagesConfig::DRIVER_AUTO) {
            $this->driver = ImageDriver::from($configuredDriver);
            $this->manager = $this->createManager($this->driver);
            $this->manager->driver->checkHealth();

            return;
        }

        foreach ([ImageDriver::Imagick, ImageDriver::Vips, ImageDriver::Gd] as $driver) {
            try {
                $manager = $this->createManager($driver);
                $manager->driver->checkHealth();
            } catch (Throwable) {
                continue;
            }

            $this->driver = $driver;
            $this->manager = $manager;

            return;
        }

        throw new MissingDependencyException('No supported image driver is available.');
    }

    /**
     * @param  string[]  $supportedImageFormats
     */
    public function setSupportedImageFormats(array $supportedImageFormats): void
    {
        $this->supportedImageFormats = $supportedImageFormats;
    }

    public function getIsGd(): bool
    {
        return $this->driver === ImageDriver::Gd;
    }

    public function getIsImagick(): bool
    {
        return $this->driver === ImageDriver::Imagick;
    }

    public function getIsVips(): bool
    {
        return $this->driver === ImageDriver::Vips;
    }

    public function getDriver(): ImageDriver
    {
        return $this->driver;
    }

    public function getManager(): ImageManager
    {
        return $this->manager;
    }

    public function getVersion(): string
    {
        return $this->manager->driver->version();
    }

    /**
     * @return string[]
     */
    public function getSupportedImageFormats(): array
    {
        if ($this->additionalImageFormats === null || $this->supportedFormatsDriver !== $this->manager->driver) {
            $additionalFormats = array_filter(
                FileExtension::cases(),
                fn (FileExtension $extension): bool => ! in_array($extension->format(), [Format::JPEG, Format::GIF, Format::PNG], true)
                    && $this->canDecodeFormat($extension),
            );
            $this->additionalImageFormats = array_map(fn (FileExtension $extension) => $extension->value, $additionalFormats);
            $this->supportedFormatsDriver = $this->manager->driver;
        }

        return array_values(array_unique([
            ...$this->supportedImageFormats,
            ...$this->additionalImageFormats,
        ]));
    }

    /**
     * @throws Exception if the Imagick extension isn’t installed
     */
    public function getImageMagickApiVersion(): string
    {
        if (isset($this->imagickVersion)) {
            return $this->imagickVersion;
        }

        if (! extension_loaded('imagick')) {
            throw new Exception('The Imagick extension isn’t loaded.');
        }

        $versionString = Imagick::getVersion()['versionString'];
        [$this->imagickVersion] = sscanf($versionString, 'ImageMagick %s %04d-%02d-%02d %s %s');

        return $this->imagickVersion;
    }

    public function getCanUseImagick(): bool
    {
        try {
            $manager = $this->createManager(ImageDriver::Imagick);
            $manager->driver->checkHealth();
        } catch (Throwable) {
            return false;
        }

        return $manager->driver->supports(Format::JPEG);
    }

    public function getSupportsWebP(): bool
    {
        return $this->supportsFormat(Format::WEBP);
    }

    public function getSupportsAvif(): bool
    {
        return $this->supportsFormat(Format::AVIF);
    }

    public function getSupportsHeic(): bool
    {
        return $this->supportsFormat(Format::HEIC);
    }

    public function getCanRasterizeSvg(): bool
    {
        if ($this->canRasterizeSvg !== null) {
            return $this->canRasterizeSvg;
        }

        try {
            $this->manager->decodeBinary('<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><rect width="1" height="1"/></svg>');
        } catch (Throwable) {
            return $this->canRasterizeSvg = false;
        }

        return $this->canRasterizeSvg = true;
    }

    public function supportsFormat(string|Format|FileExtension $format): bool
    {
        try {
            $format = Format::create($format);
            if (isset($this->encodingSupport[$format->name])) {
                return $this->encodingSupport[$format->name];
            }

            $encoded = $this->manager->createImage(1, 1)->encode($format->encoder());

            return $this->encodingSupport[$format->name] = $encoded->size() > 0;
        } catch (Throwable) {
            return false;
        }
    }

    public function canDecodeFormat(string|Format|FileExtension $format): bool
    {
        try {
            return $this->manager->driver->supports($format);
        } catch (Throwable) {
            return false;
        }
    }

    private function createManager(ImageDriver $driver): ImageManager
    {
        if ($driver === ImageDriver::Vips && ! class_exists(VipsDriver::class)) {
            throw new MissingDependencyException('The intervention/image-driver-vips package must be installed to use the Vips image driver.');
        }

        $driverClass = match ($driver) {
            ImageDriver::Gd => GdDriver::class,
            ImageDriver::Imagick => ImagickDriver::class,
            ImageDriver::Vips => VipsDriver::class,
        };

        return new ImageManager(
            $driverClass,
            autoOrientation: false,
            decodeAnimation: true,
            backgroundColor: 'ffffff',
            strip: false,
        );
    }

    public function loadImage(string $path, bool $rasterize = false, int $svgSize = 1000): Image
    {
        if (File::isSvg($path)) {
            $image = new Svg;
            $image->loadImage($path);

            if ($rasterize) {
                $image->scaleToFit($svgSize, $svgSize);
                $svgString = $image->getSvgString();
                $image = new Raster;
                $image->loadFromSVG($svgString);
            }
        } else {
            $image = new Raster;
            $image->loadImage($path);
        }

        return $image;
    }

    /**
     * Samples an image’s colors: its dominant color, and a grid of the average
     * colors of its regions, which is enough to paint a blurred placeholder of it.
     *
     * The image is scaled down first, since the colors of a thumbnail are
     * representative and every pixel of one can be sampled quickly. Its
     * dominant colors are then clustered by Intervention, and near-black and
     * near-white ones are passed over in favor of the most dominant other
     * color, if there is one — a photo on a white backdrop is about what's in
     * front of it.
     *
     * The grid is 4×3 regions for landscape and square images and 3×4 for
     * portrait ones, averaged in linear light (see {@see ColorGrid::average()}).
     * Both are empty if the image can’t be read.
     *
     * @see sample()
     */
    public function colors(string $filePath): ImageColors
    {
        return $this->sample($filePath)->colors;
    }

    /**
     * Samples an image’s colors, as {@see colors()} does, along with how light
     * each of its regions is (see {@see ColorGrid::luminance()}) and a
     * fingerprint for finding copies of it (see {@see ImageHash}), all from the
     * same scaled-down copy of it.
     *
     * The colors are empty, and the hash is `null`, if the image can’t be read.
     */
    public function sample(string $filePath): ImageSample
    {
        if (File::isSvg($filePath) && ! $this->getCanRasterizeSvg()) {
            return new ImageSample;
        }

        try {
            $image = $this->loadImage($filePath, rasterize: true, svgSize: self::COLOR_SAMPLE_SIZE);
            $intervention = $image instanceof Raster ? $image->getInterventionImage() : null;

            if (! $intervention) {
                return new ImageSample;
            }

            $intervention->scaleDown(self::COLOR_SAMPLE_SIZE, self::COLOR_SAMPLE_SIZE);
            $dominantPalette = new ColorExtractor($intervention)->dominant(self::DOMINANT_COLOR_CANDIDATES);
            $candidates = iterator_to_array($dominantPalette, false);

            [$columns, $rows] = $intervention->width() >= $intervention->height()
                ? [self::COLOR_GRID_LONG_SIDE, self::COLOR_GRID_SHORT_SIDE]
                : [self::COLOR_GRID_SHORT_SIDE, self::COLOR_GRID_LONG_SIDE];

            $width = $intervention->width();
            $height = $intervention->height();
            $pixels = [];
            // Some ImageMagick builds report stray alpha values for images that don’t have an alpha channel, such as JPEGs
            $native = $intervention->core()->native();
            $opaque = $native instanceof Imagick && ! $native->getImageAlphaChannel();

            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $color = $intervention->colorAt($x, $y)->toColorspace(RgbColorspace::class);
                    $pixels[] = [
                        (int) $color->channel(Red::class)->value(),
                        (int) $color->channel(Green::class)->value(),
                        (int) $color->channel(Blue::class)->value(),
                        $opaque ? 1.0 : $color->channel(Alpha::class)->value() / 255,
                    ];
                }
            }

            $grid = ColorGrid::average($pixels, $width, $height, $columns, $rows);
            $luminance = ColorGrid::luminance($pixels, $width, $height, $columns, $rows);
            $hash = ImageHash::dhash($pixels, $width, $height);
        } catch (Throwable $e) {
            Log::info("Couldn’t sample the colors of $filePath: {$e->getMessage()}");

            return new ImageSample;
        }

        $dominant = Arr::first($candidates, fn (ColorInterface $color): bool => ! $this->isNearBlackOrWhite($color)) ?? $candidates[0] ?? null;

        // How many of the sampled pixels each color stands for, combining colors that come out as the same hex code
        $counts = [];

        foreach ($candidates as $candidate) {
            $hex = $this->hex($candidate);
            $counts[$hex] = ($counts[$hex] ?? 0) + $dominantPalette->colorCount($candidate);
        }

        $total = array_sum($counts);

        return new ImageSample(
            colors: new ImageColors(
                dominant: $dominant ? $this->hex($dominant) : null,
                grid: $grid,
                palette: array_keys($counts),
                luminance: $luminance,
                weights: $total > 0 ? array_values(array_map(fn (int $count): float => round($count / $total, 3), $counts)) : [],
            ),
            hash: $hash,
        );
    }

    /**
     * Returns the metadata embedded in an image file, such as who made it and when, from its XMP, IPTC, and EXIF data.
     *
     * Uploads are read before they’re cleaned, which strips metadata unless the `images.preserveExifData` config setting is
     * enabled.
     */
    public function metadata(string $filePath): ImageMetadata
    {
        return new ImageMetadataReader($this->getIsImagick())->read($filePath);
    }

    private function hex(ColorInterface $color): string
    {
        return $color->toColorspace(RgbColorspace::class)->toHex(prefix: true);
    }

    private function isNearBlackOrWhite(ColorInterface $color): bool
    {
        $lightness = $color->toColorspace(OklchColorspace::class)->channel(Lightness::class)->value();

        return $lightness < self::DOMINANT_COLOR_BLACK_LIGHTNESS || $lightness > self::DOMINANT_COLOR_WHITE_LIGHTNESS;
    }

    public function checkMemoryForImage(string $filePath, bool $toTheMax = false): bool
    {
        if (File::isSvg($filePath)) {
            return true;
        }

        if (! function_exists('memory_get_usage')) {
            return false;
        }

        if ($toTheMax) {
            maxPowerCaptain();
        }

        if (! filesize($filePath)) {
            return true;
        }

        $imageInfo = getimagesize($filePath);

        if (! is_array($imageInfo)) {
            Log::info('Could not determine image information for '.$filePath);

            return true;
        }

        $bits = $imageInfo['bits'] ?? 8;
        $channels = $imageInfo['channels'] ?? 4;
        $memoryNeeded = round(($imageInfo[0] * $imageInfo[1] * $bits * $channels / 8 + 65536) * 1.7);

        $memoryLimit = PHP::sizeToBytes(ini_get('memory_limit'));

        if ($memoryLimit == -1 || memory_get_usage() + $memoryNeeded < $memoryLimit) {
            return true;
        }

        if (! $toTheMax) {
            return $this->checkMemoryForImage($filePath, true);
        }

        return false;
    }

    /**
     * @throws MalformedImageException if $filePath is a malformed SVG image
     */
    public function cleanImage(string $filePath): void
    {
        $cleanedByRotation = false;
        $cleanedByStripping = false;

        if (File::isSvg($filePath)) {
            if (! Cms::config()->assets->sanitizeSvgUploads) {
                return;
            }

            $sanitizer = new Sanitizer;
            $sanitizer->setAllowedAttrs(new SvgAllowedAttributes);
            $svgContents = file_get_contents($filePath);
            $svgContents = $sanitizer->sanitize($svgContents);

            if (! $svgContents) {
                throw new MalformedImageException('There was a problem sanitizing the SVG file contents, likely due to malformed XML.');
            }

            file_put_contents($filePath, $svgContents);

            return;
        }

        if (File::isGif($filePath) && ! Cms::config()->images->transformGifs) {
            return;
        }

        $config = Cms::config()->images;

        try {
            if ($config->rotateOnUploadByExifData) {
                $cleanedByRotation = $this->rotateImageByExifData($filePath);
            }

            // Keep the orientation if Craft isn't rotating the image and EXIF data should be preserved,
            // so browsers or image services can apply it
            if ($config->rotateOnUploadByExifData || ! $config->preserveExifData) {
                $cleanedByStripping = $this->stripOrientationFromExifData($filePath);
            }
        } catch (Throwable $e) {
            Log::error('Tried to rotate or strip EXIF data from image and failed: '.$e->getMessage(), [__METHOD__]);
        }

        if ($cleanedByRotation || $cleanedByStripping) {
            return;
        }

        $image = $this->loadImage($filePath);

        // Imagick images lose their orientation when they’re loaded, so restore it if it’s being kept
        $native = $image instanceof Raster ? $image->getInterventionImage()?->core()->native() : null;
        if ($native instanceof Imagick && $native->getImageOrientation() === Imagick::ORIENTATION_UNDEFINED) {
            $orientation = ExifOrientation::tryFrom((int) $image->getInterventionImage()->core()->meta()->get('originalImageOrientation', 0));
            if ($orientation !== null) {
                $native->setImageOrientation($orientation->value);
            }
        }

        $image->saveAs($filePath, true);
    }

    public function rotateImageByExifData(string $filePath): bool
    {
        if (! ImageHelper::canHaveExifData($filePath)) {
            return false;
        }

        $orientation = ExifOrientation::tryFrom((int) ($this->getExifData($filePath)['ifd0.Orientation'] ?? 0));
        if ($orientation === null) {
            return false;
        }

        if ($orientation === ExifOrientation::Rotate0) {
            return false;
        }

        $image = $this->loadImage($filePath);
        if (! $image instanceof Raster) {
            return false;
        }

        return $image->orient()->saveAs($filePath, true);
    }

    /** @return array<string,mixed>|null */
    public function getExifData(string $filePath): ?array
    {
        if (! ImageHelper::canHaveExifData($filePath)) {
            return null;
        }

        $image = new Raster;

        return $image->getExifMetadata($filePath);
    }

    public function stripOrientationFromExifData(string $filePath): bool
    {
        if (! ImageHelper::canHaveExifData($filePath)) {
            return false;
        }

        if ($this->getIsImagick()) {
            $image = new Imagick($filePath);
            $image->setImageOrientation(Imagick::ORIENTATION_UNDEFINED);
            ImageHelper::cleanExifDataFromImagickImage($image);
            $image->writeImages($filePath, true);

            return true;
        }

        $image = $this->loadImage($filePath);
        if (! $image instanceof Raster) {
            return false;
        }

        $native = $image->getInterventionImage()->core()->native();
        if ($native instanceof VipsImage && $native->getType('orientation') !== 0) {
            $native->remove('orientation');
        }

        $image->saveAs($filePath, true);

        return true;
    }
}
