<?php

/** @noinspection PhpParamsInspection */

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\helpers;

use Codeception\Attribute\DataProvider;
use Codeception\Stub;
use Craft;
use craft\helpers\Image;
use craft\test\TestCase;
use Exception;
use TypeError;
use UnitTester;
use yii\log\Logger;

/**
 * Class ImageHelperTest.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class ImageHelperTest extends TestCase
{
    protected UnitTester $tester;

    public function testConstants(): void
    {
        self::assertSame(3, Image::EXIF_IFD0_ROTATE_180);
        self::assertSame(6, Image::EXIF_IFD0_ROTATE_90);
        self::assertSame(8, Image::EXIF_IFD0_ROTATE_270);
    }

    /**
     * @param int[] $expected
     */
    #[DataProvider('calculateMissingDimensionDataProvider')]
    public function testCalculateMissingDimension(array $expected, float|int|null $targetWidth, float|int|null $targetHeight, float|int $sourceWidth, float|int $sourceHeight): void
    {
        self::assertSame($expected, Image::calculateMissingDimension($targetWidth, $targetHeight, $sourceWidth, $sourceHeight));
    }

    #[DataProvider('targetDimensionsDataProvider')]
    public function testTargetDimensions(
        int $expectedWidth,
        int $expectedHeight,
        int $sourceWidth,
        int $sourceHeight,
        ?int $transformWidth,
        ?int $transformHeight,
        string $mode,
        bool $upscale,
    ): void {
        self::assertSame([$expectedWidth, $expectedHeight], Image::targetDimensions(
            $sourceWidth,
            $sourceHeight,
            $transformWidth,
            $transformHeight,
            $mode,
            $upscale
        ));
    }

    public static function targetDimensionsDataProvider(): array
    {
        return [
            'crop1' => [200, 100, 600, 400, 200, 100, 'crop', true],
            'crop2' => [200, 100, 60, 40, 200, 100, 'crop', true],
            'crop3' => [200, 133, 60, 40, 200, null, 'crop', true],
            'crop4' => [150, 100, 60, 40, null, 100, 'crop', true],
            'crop5' => [60, 30, 60, 40, 200, 100, 'crop', false],
            'crop6' => [200, 100, 80, 40, 200, 100, 'crop', true],
            'crop7' => [80, 40, 80, 40, 200, 100, 'crop', false],
            'crop8' => [200, 100, 400, 600, 200, 100, 'crop', true],
            'crop9' => [200, 100, 40, 60, 200, 100, 'crop', true],
            'crop10' => [40, 20, 40, 60, 200, 100, 'crop', false],

            // https://github.com/craftcms/cms/issues/11837#issuecomment-1249186697
            'crop11' => [1280, 720, 3600, 2400, 1280, 720, 'crop', false],

            'stretch1' => [200, 100, 600, 400, 200, 100, 'stretch', true],
            'stretch2' => [200, 100, 60, 40, 200, 100, 'stretch', true],
            'stretch3' => [200, 133, 60, 40, 200, null, 'stretch', true],
            'stretch4' => [150, 100, 60, 40, null, 100, 'stretch', true],
            'stretch5' => [60, 30, 60, 40, 200, 100, 'stretch', false],
            'stretch6' => [200, 100, 80, 40, 200, 100, 'stretch', true],
            'stretch7' => [80, 40, 80, 40, 200, 100, 'stretch', false],
            'stretch8' => [200, 100, 400, 600, 200, 100, 'stretch', true],
            'stretch9' => [200, 100, 40, 60, 200, 100, 'stretch', true],
            'stretch10' => [40, 20, 40, 60, 200, 100, 'stretch', false],

            'fit1' => [150, 100, 600, 400, 200, 100, 'fit', true],
            'fit2' => [150, 100, 60, 40, 200, 100, 'fit', true],
            'fit3' => [200, 133, 60, 40, 200, null, 'fit', true],
            'fit4' => [150, 100, 60, 40, null, 100, 'fit', true],
            'fit5' => [60, 40, 60, 40, 200, 100, 'fit', false],
            'fit6' => [200, 100, 80, 40, 200, 100, 'fit', true],
            'fit7' => [80, 40, 80, 40, 200, 100, 'fit', false],
            'fit8' => [67, 100, 400, 600, 200, 100, 'fit', true],
            'fit9' => [67, 100, 40, 60, 200, 100, 'fit', true],
            'fit10' => [40, 60, 40, 60, 200, 100, 'fit', false],

            // https://github.com/craftcms/cms/issues/12023
            'fit11' => [160, 240, 240, 360, 240, 240, 'fit', false],
            'fit12' => [240, 160, 360, 240, 240, 240, 'fit', false],
            'fit13' => [160, 240, 240, 360, 240, 240, 'fit', true],
            'fit14' => [240, 160, 360, 240, 240, 240, 'fit', true],

            'fill no upscale' => [100, 200, 100, 200, 200, 400, 'fit', false],
            'fill differing ratios' => [300, 400, 300, 400, 400, 400, 'fit', false],
            'fill with upscale' => [200, 400, 100, 200, 200, 400, 'fit', true],

            'crop with fill' => [200, 400, 400, 800, 200, 400, 'crop', true],
        ];
    }

    #[DataProvider('canManipulateAsImageDataProvider')]
    public function testCanManipulateAsImage(bool $expected, string $extension): void
    {
        self::assertSame($expected, Image::canManipulateAsImage($extension));
    }

    public function testWebSafeFormats(): void
    {
        self::assertSame(['jpg', 'jpeg', 'gif', 'png', 'svg', 'webp', 'avif'], Image::webSafeFormats());
    }

    #[DataProvider('pngImageInfoDataProvider')]
    public function testPngImageInfo(array|false $expected, string $file): void
    {
        self::assertSame($expected, Image::pngImageInfo($file));
    }

    #[DataProvider('canHaveExitDataProvider')]
    public function testCanHaveExifData(bool $expected, string $filePath): void
    {
        self::assertSame($expected, Image::canHaveExifData($filePath));
    }

    #[DataProvider('imageSizeDataProvider')]
    public function testImageSize(array $expected, string $filePath, bool $skipIfGd): void
    {
        if ($skipIfGd && Craft::$app->getImages()->getIsGd()) {
            $this->markTestSkipped('Need Imagick to test this function.');
        }

        self::assertSame($expected, Image::imageSize($filePath));
    }

    #[DataProvider('parseSvgSizeProvider')]
    public function testParseSvgSize(array $expected, string $svg): void
    {
        self::assertSame($expected, Image::parseSvgSize($svg));
    }

    /**
     * @param resource $stream
     */
    #[DataProvider('imageSizeByStreamDataProvider')]
    public function testImageSizeByStream(array|false $expected, $stream): void
    {
        self::assertSame($expected, Image::imageSizeByStream($stream));
    }

    public function testImageSizeByStreamReadsTiffFromNonSeekableStream(): void
    {
        // The IFD is at the end of the file, so the pipe is read forward to it
        $process = proc_open(
            [PHP_BINARY, '-r', 'readfile($argv[1]);', dirname(__DIR__, 2) . '/_data/assets/files/random.tif'],
            [1 => ['pipe', 'w']],
            $pipes,
        );

        try {
            self::assertFalse(stream_get_meta_data($pipes[1])['seekable']);
            self::assertSame([1728, 2376], Image::imageSizeByStream($pipes[1]));
        } finally {
            fclose($pipes[1]);
            proc_close($process);
        }
    }

    public function testImageSizeByStreamReadsTiffAfterOtherData(): void
    {
        $stream = self::_memoryStream('prefix' . file_get_contents(dirname(__DIR__, 2) . '/_data/assets/files/random.tif'));
        fseek($stream, 6);

        self::assertSame([1728, 2376], Image::imageSizeByStream($stream));
    }

    public function testImageSizeByStreamUsesPrimaryIsoBmffProperty(): void
    {
        self::assertSame([640, 480], Image::imageSizeByStream(self::_isoBmffTestStream(
            [[10, 10], [640, 480]],
            [2]
        )));
    }

    public function testImageSizeByStreamRejectsAmbiguousIsoBmffProperties(): void
    {
        self::assertFalse(Image::imageSizeByStream(self::_isoBmffTestStream(
            [[10, 10], [640, 480]]
        )));
    }

    public function testAltTextByStream(): void
    {
        $iptc = "Photoshop 3.0\x008BIM\x04\x04\0\0" . pack('N', 12) . "\x1C\x02\x78" . pack('n', 7) . 'Caption';
        $iptc = "\xFF\xED" . pack('n', strlen($iptc) + 2) . $iptc;
        $xmp = static fn (string $description): string => "\xFF\xE1" . pack('n', 31 + strlen($description)) . "http://ns.adobe.com/xap/1.0/\0" . $description;
        $withoutAlt = $xmp('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:creator>Someone</dc:creator></rdf:Description></rdf:RDF></x:xmpmeta>');
        $withAlt = $xmp('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:description>Description</dc:description></rdf:Description></rdf:RDF></x:xmpmeta>');
        $filler = "\xFF\xE2" . pack('n', 65000) . str_repeat("\0", 64998);
        $stream = static function (string $contents) {
            $stream = fopen('php://memory', 'r+');
            fwrite($stream, $contents);
            rewind($stream);
            return $stream;
        };

        // XMP without alt text falls back to the IPTC caption
        self::assertSame('Caption', Image::altTextByStream($stream("\xFF\xD8$withoutAlt$iptc\xFF\xDA")));
        // So does an empty XMP packet
        self::assertSame('Caption', Image::altTextByStream($stream("\xFF\xD8" . $xmp(" \n") . "$iptc\xFF\xDA")));
        // Fill bytes before a marker are skipped
        self::assertSame('Description', Image::altTextByStream($stream("\xFF\xD8\xFF\xFF\xFF$withAlt\xFF\xDA")));
        // Metadata after the image data or past the read limit is ignored
        self::assertNull(Image::altTextByStream($stream("\xFF\xD8\xFF\xDA\0\x02$withAlt")));
        self::assertNull(Image::altTextByStream($stream("\xFF\xD8" . str_repeat($filler, 9) . "$withAlt\xFF\xDA")));
        self::assertSame('Description', Image::altTextByStream($stream("\xFF\xD8" . str_repeat($filler, 8) . "$withAlt\xFF\xDA")));
        self::assertNull(Image::altTextByStream(fopen(dirname(__FILE__, 3) . '/_data/assets/files/google.png', 'rb')));
    }

    public function testNoResourceImageByStreamExceptions(): void
    {
        $this->tester->expectThrowable(TypeError::class, function (): void {
            /** @phpstan-ignore-next-line */
            Image::imageSizeByStream(1);
        });
    }

    /**
     * @param resource $input
     * @throws Exception
     */
    #[DataProvider('exceptionTriggeringImageByStreamDataProvider')]
    public function testImageByStreamException(string $errorLogMessage, $input): void
    {
        Craft::setLogger(
            Stub::make(Logger::class, [
                'log' => function ($message) use ($errorLogMessage): void {
                    self::assertContains($message, [$errorLogMessage, 'Roll back transaction']);
                },
            ])
        );

        $result = Image::imageSizeByStream($input);
        self::assertSame([], $result);
    }

    public static function imageSizeByStreamDataProvider(): array
    {
        $dirnameFile3 = dirname(__FILE__, 3);

        return [
            [[400, 300], fopen($dirnameFile3 . '/_data/assets/files/example-gif.gif', 'rb')],
            [[960, 640], fopen($dirnameFile3 . '/_data/assets/files/background.jpg', 'rb')],
            [[200, 200], fopen($dirnameFile3 . '/_data/assets/files/google.png', 'rb')],
            [[33, 21], fopen($dirnameFile3 . '/_data/assets/files/example-bmp.bmp', 'rb')],
            [[40, 30], fopen($dirnameFile3 . '/_data/assets/files/example-bmp-bottom-up.bmp', 'rb')],
            [[5, 3], fopen($dirnameFile3 . '/_data/assets/files/example-bmp-core.bmp', 'rb')],
            [[320, 240], fopen($dirnameFile3 . '/_data/assets/files/example-webp.webp', 'rb')],
            [[640, 480], fopen($dirnameFile3 . '/_data/assets/files/example-webp-lossless.webp', 'rb')],
            [[800, 600], fopen($dirnameFile3 . '/_data/assets/files/example-webp-alpha.webp', 'rb')],
            [[572, 428], fopen($dirnameFile3 . '/_data/assets/files/example-heic.heic', 'rb')],
            [[128, 72], fopen($dirnameFile3 . '/_data/assets/files/example-heif.heif', 'rb')],
            [[640, 480], fopen($dirnameFile3 . '/_data/assets/files/example-avif.avif', 'rb')],
            [[333, 217], fopen($dirnameFile3 . '/_data/assets/files/example-jxl.jxl', 'rb')],
            [[333, 217], fopen($dirnameFile3 . '/_data/assets/files/example-jxl-container.jxl', 'rb')],
            [[640, 480], fopen($dirnameFile3 . '/_data/assets/files/example-jxl-ratio.jxl', 'rb')],
            [[128, 72], fopen($dirnameFile3 . '/_data/assets/files/example-jxl-div8.jxl', 'rb')],
            [[1728, 2376], fopen($dirnameFile3 . '/_data/assets/files/random.tif', 'rb')],
            [[37, 19], fopen($dirnameFile3 . '/_data/assets/files/example-tiff-big-endian.tif', 'rb')],
            // LONG ImageWidth and ImageLength values
            [[70000, 3], self::_memoryStream("MM\x00\x2A" . pack('Nn', 8, 2) . pack('nnNN', 256, 4, 1, 70000) . pack('nnNN', 257, 4, 1, 3))],
            // An ImageWidth with two values, whose value field holds an offset
            [false, self::_memoryStream("MM\x00\x2A" . pack('Nn', 8, 2) . pack('nnNN', 256, 4, 2, 70000) . pack('nnNN', 257, 4, 1, 3))],
            // A width too big to store
            [false, self::_memoryStream("MM\x00\x2A" . pack('Nn', 8, 2) . pack('nnNN', 256, 4, 1, 0x80000000) . pack('nnNN', 257, 4, 1, 3))],
            // BigTIFF, with a directory that would otherwise be readable
            [false, self::_memoryStream("II\x2B\x00" . pack('Vv', 8, 2) . pack('vvVV', 256, 4, 1, 640) . pack('vvVV', 257, 4, 1, 480))],
            [false, fopen($dirnameFile3 . '/_data/assets/files/craft-logo.svg', 'rb')],
        ];
    }

    /**
     * @return resource
     */
    private static function _memoryStream(string $data)
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $data);
        rewind($stream);

        return $stream;
    }

    /**
     * @param array<array{int,int}> $propertyDimensions
     * @param int[] $primaryPropertyIndices
     * @return resource
     */
    private static function _isoBmffTestStream(array $propertyDimensions, array $primaryPropertyIndices = [])
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, self::_isoBmffTestData($propertyDimensions, $primaryPropertyIndices));
        rewind($stream);

        return $stream;
    }

    /**
     * @param array<array{int,int}> $propertyDimensions
     * @param int[] $primaryPropertyIndices
     */
    private static function _isoBmffTestData(array $propertyDimensions, array $primaryPropertyIndices): string
    {
        $ipco = '';
        foreach ($propertyDimensions as $dimensions) {
            $ipco .= self::_isoBmffBox('ispe', "\x00\x00\x00\x00" . pack('N2', $dimensions[0], $dimensions[1]));
        }

        $iprp = self::_isoBmffBox('ipco', $ipco);
        if ($primaryPropertyIndices !== []) {
            $iprp .= self::_isoBmffFullBox('ipma', pack('NnC', 1, 1, count($primaryPropertyIndices)) . implode('', array_map(chr(...), $primaryPropertyIndices)));
        }

        return self::_isoBmffBox('ftyp', 'avif' . pack('N', 0) . 'avif') .
            self::_isoBmffFullBox('meta',
                self::_isoBmffFullBox('pitm', pack('n', 1)) .
                self::_isoBmffBox('iprp', $iprp)
            );
    }

    private static function _isoBmffFullBox(string $type, string $content): string
    {
        return self::_isoBmffBox($type, "\x00\x00\x00\x00" . $content);
    }

    private static function _isoBmffBox(string $type, string $content): string
    {
        return pack('N', strlen($content) + 8) . $type . $content;
    }

    public static function exceptionTriggeringImageByStreamDataProvider(): array
    {
        $dirnameFile3 = dirname(__FILE__, 3);

        return [
            ['Unrecognized JPG file structure.', fopen($dirnameFile3 . '/_data/assets/files/broken-jpg-structure.jpg', 'rb')],
            ['Unrecognized image signature.', fopen($dirnameFile3 . '/_data/assets/files/broken-gif-signature.gif', 'rb')],
            ['Unrecognized image signature.', fopen($dirnameFile3 . '/_data/assets/files/broken-png-signature.png', 'rb')],
            ['Unrecognized PNG file structure.', fopen($dirnameFile3 . '/_data/assets/files/invalid-ihdr.png', 'rb')],
        ];
    }

    public static function parseSvgSizeProvider(): array
    {
        return [
            [[140, 41], file_get_contents(dirname(__FILE__, 3) . '/_data/assets/files/craft-logo.svg')],
            [[100, 100], file_get_contents(dirname(__FILE__, 3) . '/_data/assets/files/gng.svg')],

            // This svg is same as craft-logo but we removed viewbox="" and height=""/width="" so it returns 100 100 instead of 140 41
            [[100, 100], file_get_contents(dirname(__FILE__, 3) . '/_data/assets/files/no-dimension-svg.svg')],
            [[100, 100], file_get_contents(dirname(__FILE__, 3) . '/_data/assets/files/google.png')],

            // Only one dimension and no viewBox: the image is square
            [[800, 800], '<svg xmlns="http://www.w3.org/2000/svg" height="800"></svg>'],
            [[400, 400], '<svg xmlns="http://www.w3.org/2000/svg" width="400"></svg>'],
            [[1, 1], '<svg xmlns="http://www.w3.org/2000/svg" width="0.5"></svg>'],
            [[100, 50], '<svg xmlns="http://www.w3.org/2000/svg" height="800" viewBox="0 0 100 50"></svg>'],
        ];
    }

    public static function imageSizeDataProvider(): array
    {
        return [
            [[960, 640], dirname(__FILE__, 3) . '/_data/assets/files/background.jpg', false],
            [[200, 200], dirname(__FILE__, 3) . '/_data/assets/files/google.png', false],
            [[1728, 2376], dirname(__FILE__, 3) . '/_data/assets/files/random.tiff', true],
            [[100, 100], dirname(__FILE__, 3) . '/_data/assets/files/gng.svg', false],
        ];
    }

    public static function canHaveExitDataProvider(): array
    {
        return [
            [true, dirname(__FILE__, 3) . '/_data/assets/files/background.jpg'],
            [true, dirname(__FILE__, 3) . '/_data/assets/files/background.jpeg'],
            [true, dirname(__FILE__, 3) . '/_data/assets/files/random.tiff'],

            [false, dirname(__FILE__, 3) . '/_data/assets/files/random.tif'],
            [false, dirname(__FILE__, 3) . '/_data/assets/files/empty-file.text'],
            [false, dirname(__FILE__, 3) . '/_data/assets/files/google.png'],
        ];
    }

    /**
     * @todo Test empty unpack() function and invalid IHDR chunks and INVALID color value. See coverage for more.
     */
    public static function pngImageInfoDataProvider(): array
    {
        return [
            [
                [
                    'width' => 200,
                    'height' => 200,
                    'bit-depth' => 8,
                    'color' => 2,
                    'compression' => 0,
                    'filter' => 0,
                    'interface' => 0,
                    'color-type' => 'Truecolour',
                    'channels' => 3,
                ], dirname(__FILE__, 3) . '/_data/assets/files/google.png',
            ],
            [false, dirname(__FILE__, 3) . '/_data/assets/files/no-ihdr.png'],
            [false, dirname(__FILE__, 3) . '/_data/assets/files/invalid-ihdr.png'],
            [false, ''],
            [false, dirname(__FILE__, 3) . '/_data/assets/files/ign.jpg'],
        ];
    }

    public static function calculateMissingDimensionDataProvider(): array
    {
        return [
            [[1, 1], 1, 1, 1, 1],
            [[10, 2], 10, 2, 4, 2],
            [[4, 2], 0, 2, 4, 2],
            [[2, 1], 2, 0, 4, 2],
            [[4, 2], 0, 0, 4.2891, 2.12321],
            [[28971, 14341], 28971.251, 0, 4.2891, 2.12321],
            [[2491030, 1233121], 0, 1233121.123213, 4.2891, 2.12321],
            [[12, 1233121], 12.12, 1233121.123213, 0, 4324],
            // https://github.com/craftcms/cms/issues/16622
            [[840, 484], 840, null, 1375, 793],
        ];
    }

    public static function canManipulateAsImageDataProvider(): array
    {
        return [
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
        ];
    }
}
