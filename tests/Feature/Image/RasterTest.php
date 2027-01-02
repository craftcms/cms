<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Exceptions\ImageException;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Image\Enums\ImageDriver;
use CraftCms\Cms\Image\ImageHelper;
use CraftCms\Cms\Image\Images;
use CraftCms\Cms\Image\Raster;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->fixturesPath = dirname(__DIR__, 2).'/_data/assets/files';
    $this->sandboxPath = storage_path('framework/testing/raster');

    File::ensureDirectoryExists($this->sandboxPath);
    File::cleanDirectory($this->sandboxPath);

    foreach (['google.png', 'craft-logo.svg', 'example-gif.gif', 'example-webp-alpha.webp'] as $fixture) {
        copy($this->fixturesPath.'/'.$fixture, $this->sandboxPath.'/'.$fixture);
    }
});

it('loads raster images with dimensions and extension', function (): void {
    $path = $this->sandboxPath.'/google.png';
    $image = (new Raster)->loadImage($path);
    [$width, $height] = getimagesize($path);

    expect($image->getWidth())->toBe($width)
        ->and($image->getHeight())->toBe($height)
        ->and($image->getExtension())->toBe('png');
});

it('resizes and saves raster images', function (): void {
    $targetPath = $this->sandboxPath.'/resized.png';
    $image = (new Raster)
        ->loadImage($this->sandboxPath.'/google.png')
        ->resize(40, 30);

    expect($image->saveAs($targetPath))->toBeTrue()
        ->and(File::exists($targetPath))->toBeTrue();

    [$width, $height] = getimagesize($targetPath);

    expect($width)->toBe(40)
        ->and($height)->toBe(30);
});

it('saves PNGs with the highest compression level when optimizing file sizes', function (ImageDriver $driver): void {
    if (! extension_loaded($driver->value)) {
        $this->markTestSkipped("The {$driver->value} extension is not loaded.");
    }

    Cms::config()->images->driver = $driver->value;
    Cms::config()->images->optimizeFilesize = true;
    app()->forgetInstance(Images::class);

    $targetPath = $this->sandboxPath.'/optimized.png';
    (new Raster)->loadImage($this->sandboxPath.'/google.png')->saveAs($targetPath);

    // The FLEVEL bits of the zlib header are 3 for compression levels 7-9
    $png = file_get_contents($targetPath);
    expect(ord($png[strpos($png, 'IDAT') + 5]) >> 6)->toBe(3);
})->with([ImageDriver::Gd, ImageDriver::Imagick]);

it('crops raster images', function (): void {
    $image = (new Raster)
        ->loadImage($this->sandboxPath.'/google.png')
        ->crop(0, 25, 0, 10);

    expect($image->getWidth())->toBe(25)
        ->and($image->getHeight())->toBe(10);
});

it('loads raster images from svg when imagick is available', function (): void {
    if (! app(Images::class)->getCanRasterizeSvg()) {
        $this->markTestSkipped('Raster SVG loading is not supported by the active image driver.');
    }

    $svg = file_get_contents($this->sandboxPath.'/craft-logo.svg');
    $targetPath = $this->sandboxPath.'/from-svg.png';
    $image = (new Raster)->loadFromSVG($svg);

    expect($image->getExtension())->toBe('png')
        ->and($image->saveAs($targetPath))->toBeTrue()
        ->and(File::exists($targetPath))->toBeTrue();
});

it('throws when loading a missing raster image', function (): void {
    expect(fn () => (new Raster)->loadImage($this->sandboxPath.'/missing.png'))
        ->toThrow(ImageException::class);
});

it('detects transparent and opaque images', function (): void {
    expect((new Raster)->loadImage($this->sandboxPath.'/example-webp-alpha.webp')->getIsTransparent())->toBeTrue()
        ->and((new Raster)->loadImage($this->sandboxPath.'/google.png')->getIsTransparent())->toBeFalse();
});

it('preserves PNG channel count', function (): void {
    if (! extension_loaded('imagick')) {
        $this->markTestSkipped('Only Imagick preserves PNG channel counts; GD always writes RGBA.');
    }

    $sourcePath = $this->sandboxPath.'/google.png';
    $targetPath = $this->sandboxPath.'/channels.png';

    (new Raster)->loadImage($sourcePath)->resize(40, 40)->saveAs($targetPath);

    expect(ImageHelper::pngImageInfo($targetPath)['channels'])
        ->toBe(ImageHelper::pngImageInfo($sourcePath)['channels']);
});

it('keeps the fill color and bit depth when letterboxing an indexed PNG with Imagick', function (): void {
    if (! extension_loaded('imagick')) {
        $this->markTestSkipped('Imagick is required to test its PNG output.');
    }

    if (! extension_loaded('gd')) {
        $this->markTestSkipped('GD is required to create the indexed PNG fixture.');
    }

    $sourcePath = $this->sandboxPath.'/indexed.png';
    $targetPath = $this->sandboxPath.'/letterbox.png';
    $source = imagecreatetruecolor(800, 450);
    imagefill($source, 0, 0, imagecolorallocate($source, 229, 66, 43));
    imagefilledellipse($source, 400, 225, 300, 300, imagecolorallocate($source, 255, 255, 255));
    imagetruecolortopalette($source, false, 256);
    for ($x = 0; $x < 16; $x++) {
        imagesetpixel($source, $x, 449, imagecolorallocate($source, 0, 0, $x * 16));
    }
    imagepng($source, $sourcePath);

    Cms::config()->images->driver = ImageDriver::Imagick->value;
    app()->forgetInstance(Images::class);

    (new Raster)->loadImage($sourcePath)->scaleToFitAndFill(220, 220, '#ff0000')->saveAs($targetPath);

    $target = new Imagick($targetPath);
    expect(getimagesize($sourcePath)['bits'])->toBe(8)
        ->and($target->getImagePixelColor(110, 0)->getColor())->toMatchArray(['r' => 255, 'g' => 0, 'b' => 0, 'a' => 1])
        ->and(getimagesize($targetPath)['bits'])->toBe(8);
});

it('rotates by fractional degrees with Imagick', function (): void {
    if (! extension_loaded('imagick')) {
        $this->markTestSkipped('Imagick is required.');
    }

    $path = $this->sandboxPath.'/wide.png';
    imagepng(imagecreatetruecolor(1000, 100), $path);

    Cms::config()->images->driver = ImageDriver::Imagick->value;
    app()->forgetInstance(Images::class);

    $image = (new Raster)->loadImage($path)->rotate(7.5);

    // A 1000×100 image turned 7.5° has a bounding box 1000·sin 7.5° + 100·cos 7.5° ≈ 229.7px tall (221.1px at 7°),
    // which Imagick pads by a few pixels.
    expect($image->getHeight())->toBeGreaterThanOrEqual(229)->toBeLessThanOrEqual(234);
});

it('keeps 16-bit sample precision when letterboxing a PNG with Imagick', function (): void {
    if (! extension_loaded('imagick') || Imagick::getQuantumDepth()['quantumDepthLong'] < 16) {
        $this->markTestSkipped('Imagick with at least 16-bit precision is required.');
    }

    $sourcePath = $this->sandboxPath.'/source-16-bit.png';
    $targetPath = $this->sandboxPath.'/letterbox-16-bit.png';
    $source = new Imagick;
    $source->readImageBlob("P3\n3 1\n65535\n12345 32768 54321 15555 22222 11111 44444 55555 6666\n");
    $source->setOption('png:bit-depth', '16');
    $source->writeImage('png:'.$sourcePath);

    Cms::config()->images->driver = ImageDriver::Imagick->value;
    app()->forgetInstance(Images::class);

    (new Raster)->loadImage($sourcePath)->scaleToFitAndFill(3, 3, '#ff0000', upscale: false)->saveAs($targetPath);

    $target = new Imagick($targetPath);
    expect(getimagesize($sourcePath)['bits'])->toBe(16)
        ->and(getimagesize($targetPath)['bits'])->toBe(16)
        ->and($target->exportImagePixels(0, 1, 3, 1, 'RGB', Imagick::PIXEL_SHORT))
        ->toBe([12345, 32768, 54321, 15555, 22222, 11111, 44444, 55555, 6666]);
});

it('preserves animated GIF frames and timing', function (): void {
    if (! extension_loaded('imagick')) {
        $this->markTestSkipped('Imagick is required to inspect animation metadata.');
    }

    $sourcePath = $this->sandboxPath.'/example-gif.gif';
    $targetPath = $this->sandboxPath.'/animated.gif';

    (new Raster)->loadImage($sourcePath)->resize(16, 12)->saveAs($targetPath);

    $source = new Imagick($sourcePath);
    $target = new Imagick($targetPath);
    $sourceDelays = [];
    $targetDelays = [];

    foreach ($source as $frame) {
        $sourceDelays[] = $frame->getImageDelay();
    }
    foreach ($target as $frame) {
        $targetDelays[] = $frame->getImageDelay();
    }

    expect($source->getNumberImages())->toBe(3)
        ->and($source->getImageIterations())->toBe(3)
        ->and($sourceDelays)->toBe([7, 13, 23]);

    expect($target->getNumberImages())->toBe($source->getNumberImages())
        ->and($target->getImageIterations())->toBe($source->getImageIterations())
        ->and($targetDelays)->toBe($sourceDelays)
        ->and($target->getImagePage())->toMatchArray(['width' => 16, 'height' => 12]);
});

it('accounts for rotation in text bounds', function (): void {
    $image = (new Raster)->loadImage($this->sandboxPath.'/google.png');
    $image->setFontProperties(dirname(__DIR__, 2).'/_data/fonts/Craft.ttf', 20, '#000000');

    $unrotated = $image->getTextBox('A');
    $rotated = $image->getTextBox('A', 90);

    expect($rotated['width'])->toBe($unrotated['height'])
        ->and($rotated['height'])->toBe($unrotated['width']);
});

it('saves supported transform formats', function (string $format): void {
    if (! app(Images::class)->supportsFormat($format)) {
        $this->markTestSkipped("The active image driver does not support $format.");
    }

    $targetPath = $this->sandboxPath.'/converted.'.$format;

    expect((new Raster)
        ->loadImage($this->sandboxPath.'/google.png')
        ->resize(40, 40)
        ->saveAs($targetPath))->toBeTrue()
        ->and(File::exists($targetPath))->toBeTrue()
        ->and(File::size($targetPath))->toBeGreaterThan(0);
})->with([
    'jpeg' => ['jpg'],
    'gif' => ['gif'],
    'png' => ['png'],
    'webp' => ['webp'],
    'avif' => ['avif'],
    'bmp' => ['bmp'],
    'heic' => ['heic'],
    'ico' => ['ico'],
    'jpeg 2000' => ['jp2'],
    'jpeg xl' => ['jxl'],
    'tiff' => ['tiff'],
]);

it('keeps PNGs compressed when cleaning them with GD', function (): void {
    if (! extension_loaded('imagick')) {
        $this->markTestSkipped('Imagick is needed to create the 16-bit PNG.');
    }

    // GD saves 16-bit PNGs as 8-bit, so its output is smaller than the original at every compression level.
    $path = $this->sandboxPath.'/noisy-16-bit.png';
    $source = new Imagick;
    $source->newPseudoImage(300, 200, 'gradient:red-blue');
    $source->setImageDepth(16);
    $source->addNoiseImage(Imagick::NOISE_UNIFORM);
    $source->setOption('png:bit-depth', '16');
    $source->writeImage('png:'.$path);

    $original = Cms::config()->images->driver;
    Cms::config()->images->driver = ImageDriver::Gd->value;
    app()->forgetInstance(Images::class);

    try {
        app(Images::class)->cleanImage($path);
    } finally {
        Cms::config()->images->driver = $original;
        app()->forgetInstance(Images::class);
    }

    // Uncompressed 8-bit RGBA pixel data alone would be 300 × 200 × 4 bytes.
    expect(File::size($path))->toBeLessThan(300 * 200 * 4 / 2);
});
