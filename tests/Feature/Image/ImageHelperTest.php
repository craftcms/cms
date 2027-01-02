<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Image\ImageHelper;
use CraftCms\Cms\Image\Images;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->service = app(Images::class);
    $this->fixturesPath = dirname(__DIR__, 2).'/_data/assets/files';
    $this->sandboxPath = storage_path('framework/testing/image-helper');

    File::ensureDirectoryExists($this->sandboxPath);
    File::cleanDirectory($this->sandboxPath);

    foreach ([
        'background.jpeg',
        'background.jpg',
        'broken-gif-signature.gif',
        'broken-jpg-structure.jpg',
        'broken-png-signature.png',
        'craft-logo.svg',
        'dirty-svg.svg',
        'empty-file.text',
        'example-avif.avif',
        'example-bmp-bottom-up.bmp',
        'example-bmp-core.bmp',
        'example-bmp.bmp',
        'example-gif.gif',
        'example-heic.heic',
        'example-heif.heif',
        'example-jxl-container.jxl',
        'example-jxl-div8.jxl',
        'example-jxl-ratio.jxl',
        'example-jxl.jxl',
        'example-tiff-big-endian.tif',
        'example-webp-alpha.webp',
        'example-webp-lossless.webp',
        'example-webp.webp',
        'gng.svg',
        'google.png',
        'ign.jpg',
        'invalid-ihdr.png',
        'no-dimension-svg.svg',
        'no-ihdr.png',
        'random.tif',
        'random.tiff',
    ] as $fixture) {
        copy($this->fixturesPath.'/'.$fixture, $this->sandboxPath.'/'.$fixture);
    }

    $this->service->setSupportedImageFormats(['jpg', 'jpeg', 'gif', 'png']);
});

afterEach(function (): void {
    $this->service->setSupportedImageFormats(['jpg', 'jpeg', 'gif', 'png']);
});

it('calculates missing dimensions', function (array $expected, float|int|null $targetWidth, float|int|null $targetHeight, float|int $sourceWidth, float|int $sourceHeight): void {
    expect(ImageHelper::calculateMissingDimension($targetWidth, $targetHeight, $sourceWidth, $sourceHeight))
        ->toBe($expected);
})->with([
    [[1, 1], 1, 1, 1, 1],
    [[10, 2], 10, 2, 4, 2],
    [[4, 2], 0, 2, 4, 2],
    [[2, 1], 2, 0, 4, 2],
    [[4, 2], 0, 0, 4.2891, 2.12321],
    [[28971, 14341], 28971.251, 0, 4.2891, 2.12321],
    [[2491030, 1233121], 0, 1233121.123213, 4.2891, 2.12321],
    [[12, 1233121], 12.12, 1233121.123213, 0, 4324],
    [[840, 484], 840, null, 1375, 793],
]);

it('calculates target dimensions', function (
    int $expectedWidth,
    int $expectedHeight,
    int $sourceWidth,
    int $sourceHeight,
    ?int $transformWidth,
    ?int $transformHeight,
    string $mode,
    bool $upscale,
): void {
    expect(ImageHelper::targetDimensions(
        $sourceWidth,
        $sourceHeight,
        $transformWidth,
        $transformHeight,
        $mode,
        $upscale
    ))->toBe([$expectedWidth, $expectedHeight]);
})->with([
    [200, 100, 600, 400, 200, 100, 'crop', true],
    [200, 100, 60, 40, 200, 100, 'crop', true],
    [200, 133, 60, 40, 200, null, 'crop', true],
    [150, 100, 60, 40, null, 100, 'crop', true],
    [60, 30, 60, 40, 200, 100, 'crop', false],
    [200, 100, 80, 40, 200, 100, 'crop', true],
    [80, 40, 80, 40, 200, 100, 'crop', false],
    [200, 100, 400, 600, 200, 100, 'crop', true],
    [200, 100, 40, 60, 200, 100, 'crop', true],
    [40, 20, 40, 60, 200, 100, 'crop', false],
    [1280, 720, 3600, 2400, 1280, 720, 'crop', false],
    [200, 100, 600, 400, 200, 100, 'stretch', true],
    [200, 100, 60, 40, 200, 100, 'stretch', true],
    [200, 133, 60, 40, 200, null, 'stretch', true],
    [150, 100, 60, 40, null, 100, 'stretch', true],
    [60, 30, 60, 40, 200, 100, 'stretch', false],
    [200, 100, 80, 40, 200, 100, 'stretch', true],
    [80, 40, 80, 40, 200, 100, 'stretch', false],
    [200, 100, 400, 600, 200, 100, 'stretch', true],
    [200, 100, 40, 60, 200, 100, 'stretch', true],
    [40, 20, 40, 60, 200, 100, 'stretch', false],
    [150, 100, 600, 400, 200, 100, 'fit', true],
    [150, 100, 60, 40, 200, 100, 'fit', true],
    [200, 133, 60, 40, 200, null, 'fit', true],
    [150, 100, 60, 40, null, 100, 'fit', true],
    [60, 40, 60, 40, 200, 100, 'fit', false],
    [200, 100, 80, 40, 200, 100, 'fit', true],
    [80, 40, 80, 40, 200, 100, 'fit', false],
    [67, 100, 400, 600, 200, 100, 'fit', true],
    [67, 100, 40, 60, 200, 100, 'fit', true],
    [40, 60, 40, 60, 200, 100, 'fit', false],
    [160, 240, 240, 360, 240, 240, 'fit', false],
    [240, 160, 360, 240, 240, 240, 'fit', false],
    [160, 240, 240, 360, 240, 240, 'fit', true],
    [240, 160, 360, 240, 240, 240, 'fit', true],
    [100, 200, 100, 200, 200, 400, 'fit', false],
    [300, 400, 300, 400, 400, 400, 'fit', false],
    [200, 400, 100, 200, 200, 400, 'fit', true],
    [200, 400, 400, 800, 200, 400, 'crop', true],
]);

it('determines manipulatable extensions', function (bool $expected, string $extension): void {
    expect(ImageHelper::canManipulateAsImage($extension))->toBe($expected);
})->with([
    [true, 'jpg'],
    [true, 'jpeg'],
    [true, 'gif'],
    [true, 'png'],
    [true, 'bmp'],
    [true, 'svg'],
    [true, 'SVG'],
    [false, '.SVG'],
    [false, 'stuffsvg'],
    [false, 'pdf'],
    [false, 'json'],
    [false, 'html'],
    [false, 'htm'],
]);

it('returns expected web safe formats', function (): void {
    expect(ImageHelper::webSafeFormats())->toBe(['jpg', 'jpeg', 'gif', 'png', 'svg', 'webp', 'avif'])
        ->and(ImageHelper::isWebSafe('svg'))->toBeTrue()
        ->and(ImageHelper::isWebSafe('SVG'))->toBeTrue()
        ->and(ImageHelper::isWebSafe('pdf'))->toBeFalse();
});

it('reads png image metadata', function (array|false $expected, string $file): void {
    $path = $file === '' ? '' : $this->sandboxPath.'/'.$file;

    expect(ImageHelper::pngImageInfo($path))->toBe($expected);
})->with(fn () => [
    [[
        'width' => 200,
        'height' => 200,
        'bit-depth' => 8,
        'color' => 2,
        'compression' => 0,
        'filter' => 0,
        'interface' => 0,
        'color-type' => 'Truecolour',
        'channels' => 3,
    ], 'google.png'],
    [false, 'no-ihdr.png'],
    [false, 'invalid-ihdr.png'],
    [false, ''],
    [false, 'ign.jpg'],
]);

it('determines if files can contain exif data', function (bool $expected, string $path): void {
    expect(ImageHelper::canHaveExifData($this->sandboxPath.'/'.$path))->toBe($expected);
})->with(fn () => [
    [true, 'background.jpg'],
    [true, 'background.jpeg'],
    [true, 'random.tiff'],
    [false, 'random.tif'],
    [false, 'empty-file.text'],
    [false, 'google.png'],
]);

it('returns image sizes from file paths', function (array $expected, string $path, bool $skipIfGd): void {
    if ($skipIfGd && $this->service->getIsGd()) {
        $this->markTestSkipped('Need Imagick to test this image format in this environment.');
    }

    expect(ImageHelper::imageSize($this->sandboxPath.'/'.$path))->toBe($expected);
})->with(fn () => [
    [[960, 640], 'background.jpg', false],
    [[200, 200], 'google.png', false],
    [[1728, 2376], 'random.tiff', true],
    [[100, 100], 'gng.svg', false],
]);

it('returns [0,0] for image size when file is invalid', function (): void {
    expect(ImageHelper::imageSize($this->sandboxPath.'/does-not-exist.jpg'))->toBe([0, 0]);
});

it('parses svg sizes from markup', function (array $expected, string $svg): void {
    expect(ImageHelper::parseSvgSize($svg))->toBe($expected);
})->with(fn () => [
    [[140, 41], (string) file_get_contents(dirname(__DIR__, 2).'/_data/assets/files/craft-logo.svg')],
    [[100, 100], (string) file_get_contents(dirname(__DIR__, 2).'/_data/assets/files/gng.svg')],
    [[100, 100], (string) file_get_contents(dirname(__DIR__, 2).'/_data/assets/files/no-dimension-svg.svg')],
    [[100, 100], (string) file_get_contents(dirname(__DIR__, 2).'/_data/assets/files/google.png')],
    // Only one dimension and no viewBox: the image is square
    [[800, 800], '<svg xmlns="http://www.w3.org/2000/svg" height="800"></svg>'],
    [[400, 400], '<svg xmlns="http://www.w3.org/2000/svg" width="400"></svg>'],
    [[1, 1], '<svg xmlns="http://www.w3.org/2000/svg" width="0.5"></svg>'],
    [[100, 50], '<svg xmlns="http://www.w3.org/2000/svg" height="800" viewBox="0 0 100 50"></svg>'],
]);

it('returns image dimensions from supported stream signatures', function (array|false $expected, string $file): void {
    $stream = fopen($this->sandboxPath.'/'.$file, 'rb');

    try {
        expect(ImageHelper::imageSizeByStream($stream))->toBe($expected);
    } finally {
        fclose($stream);
    }
})->with(fn () => [
    [[32, 24], 'example-gif.gif'],
    [[960, 640], 'background.jpg'],
    [[200, 200], 'google.png'],
    [[33, 21], 'example-bmp.bmp'],
    [[40, 30], 'example-bmp-bottom-up.bmp'],
    [[5, 3], 'example-bmp-core.bmp'],
    [[320, 240], 'example-webp.webp'],
    [[640, 480], 'example-webp-lossless.webp'],
    [[800, 600], 'example-webp-alpha.webp'],
    [[572, 428], 'example-heic.heic'],
    [[128, 72], 'example-heif.heif'],
    [[640, 480], 'example-avif.avif'],
    [[333, 217], 'example-jxl.jxl'],
    [[333, 217], 'example-jxl-container.jxl'],
    [[640, 480], 'example-jxl-ratio.jxl'],
    [[128, 72], 'example-jxl-div8.jxl'],
    [[1728, 2376], 'random.tif'],
    [[37, 19], 'example-tiff-big-endian.tif'],
    [false, 'craft-logo.svg'],
]);

it('reads a TIFF’s dimensions from a stream that can’t seek', function (): void {
    // The IFD is at the end of the file, so the stream is read forward to it
    $process = proc_open(
        [PHP_BINARY, '-r', 'readfile($argv[1]);', $this->sandboxPath.'/random.tif'],
        [1 => ['pipe', 'w']],
        $pipes,
    );

    try {
        expect(stream_get_meta_data($pipes[1])['seekable'])->toBeFalse()
            ->and(ImageHelper::imageSizeByStream($pipes[1]))->toBe([1728, 2376]);
    } finally {
        fclose($pipes[1]);
        proc_close($process);
    }
});

it('reads a TIFF’s dimensions from a stream that starts with other data', function (): void {
    $stream = fopen('php://memory', 'r+b');
    fwrite($stream, 'prefix'.file_get_contents($this->sandboxPath.'/random.tif'));
    fseek($stream, 6);

    expect(ImageHelper::imageSizeByStream($stream))->toBe([1728, 2376]);
});

it('returns TIFF dimensions stored as LONG values', function (): void {
    $stream = fopen('php://memory', 'r+b');
    fwrite($stream, "MM\x00\x2A".pack('Nn', 8, 2).pack('nnNN', 256, 4, 1, 70000).pack('nnNN', 257, 4, 1, 3));
    rewind($stream);

    expect(ImageHelper::imageSizeByStream($stream))->toBe([70000, 3]);
});

it('doesn’t read TIFF dimensions it can’t trust from a stream', function (string $data): void {
    $stream = fopen('php://memory', 'r+b');
    fwrite($stream, $data);
    rewind($stream);

    expect(ImageHelper::imageSizeByStream($stream))->toBeFalse();
})->with([
    'an ImageWidth with two values, whose value field holds an offset' => ["MM\x00\x2A".pack('Nn', 8, 2).pack('nnNN', 256, 4, 2, 70000).pack('nnNN', 257, 4, 1, 3)],
    'a width too big to store' => ["MM\x00\x2A".pack('Nn', 8, 2).pack('nnNN', 256, 4, 1, 0x80000000).pack('nnNN', 257, 4, 1, 3)],
    'BigTIFF, with a directory that would otherwise be readable' => ["II\x2B\x00".pack('Vv', 8, 2).pack('vvVV', 256, 4, 1, 640).pack('vvVV', 257, 4, 1, 480)],
]);

it('throws for non-resource stream input', function (): void {
    expect(fn () => ImageHelper::imageSizeByStream(1))->toThrow(TypeError::class);
});

it('uses the primary item property for ISO BMFF images', function (): void {
    $stream = isoBmffTestStream([[10, 10], [640, 480]], [2]);

    try {
        expect(ImageHelper::imageSizeByStream($stream))->toBe([640, 480]);
    } finally {
        fclose($stream);
    }
});

it('rejects ambiguous ISO BMFF properties', function (): void {
    $stream = isoBmffTestStream([[10, 10], [640, 480]]);

    try {
        expect(ImageHelper::imageSizeByStream($stream))->toBeFalse();
    } finally {
        fclose($stream);
    }
});

it('returns empty dimensions for malformed stream structures', function (string $file): void {
    $stream = fopen($this->sandboxPath.'/'.$file, 'rb');

    try {
        expect(ImageHelper::imageSizeByStream($stream))->toBe([]);
    } finally {
        fclose($stream);
    }
})->with(fn () => [
    'broken-jpg-structure.jpg',
    'broken-gif-signature.gif',
    'broken-png-signature.png',
    'invalid-ihdr.png',
]);

it('cleans images by path when image is manipulatable', function (): void {
    $path = $this->sandboxPath.'/dirty-svg.svg';
    $original = Cms::config()->assets->sanitizeSvgUploads;
    Cms::config()->assets->sanitizeSvgUploads = true;

    try {
        ImageHelper::cleanImageByPath($path);

        $contents = (string) file_get_contents($path);

        expect($contents)->not->toContain('<script>')
            ->and($contents)->not->toContain('<this>');
    } finally {
        Cms::config()->assets->sanitizeSvgUploads = $original;
    }
});

it('cleans exif data from imagick images under both config modes', function (): void {
    if (! extension_loaded('imagick')) {
        $this->markTestSkipped('Need ext-imagick to test EXIF cleanup helper.');
    }

    $path = $this->sandboxPath.'/google.png';
    $originalPreserveExif = Cms::config()->images->preserveExifData;

    try {
        $imagick = new Imagick($path);

        Cms::config()->images->preserveExifData = false;
        ImageHelper::cleanExifDataFromImagickImage($imagick);
        expect($imagick->getImageWidth())->toBeGreaterThan(0);

        Cms::config()->images->preserveExifData = true;
        ImageHelper::cleanExifDataFromImagickImage($imagick);
        expect($imagick->getImageHeight())->toBeGreaterThan(0);
    } finally {
        Cms::config()->images->preserveExifData = $originalPreserveExif;
    }
});

/**
 * @param  array<array{int,int}>  $propertyDimensions
 * @param  int[]  $primaryPropertyIndices
 * @return resource
 */
function isoBmffTestStream(array $propertyDimensions, array $primaryPropertyIndices = [])
{
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, isoBmffTestData($propertyDimensions, $primaryPropertyIndices));
    rewind($stream);

    return $stream;
}

/**
 * @param  array<array{int,int}>  $propertyDimensions
 * @param  int[]  $primaryPropertyIndices
 */
function isoBmffTestData(array $propertyDimensions, array $primaryPropertyIndices): string
{
    $ipco = '';
    foreach ($propertyDimensions as $dimensions) {
        $ipco .= isoBmffBox('ispe', "\x00\x00\x00\x00".pack('N2', $dimensions[0], $dimensions[1]));
    }

    $iprp = isoBmffBox('ipco', $ipco);
    if ($primaryPropertyIndices !== []) {
        $iprp .= isoBmffFullBox('ipma', pack('NnC', 1, 1, count($primaryPropertyIndices)).implode('', array_map(chr(...), $primaryPropertyIndices)));
    }

    return isoBmffBox('ftyp', 'avif'.pack('N', 0).'avif').
        isoBmffFullBox('meta',
            isoBmffFullBox('pitm', pack('n', 1)).
            isoBmffBox('iprp', $iprp)
        );
}

function isoBmffFullBox(string $type, string $content): string
{
    return isoBmffBox($type, "\x00\x00\x00\x00".$content);
}

function isoBmffBox(string $type, string $content): string
{
    return pack('N', strlen($content) + 8).$type.$content;
}
