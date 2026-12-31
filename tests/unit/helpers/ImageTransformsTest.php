<?php

namespace crafttests\unit\helpers;

use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;
use Craft;
use craft\elements\Asset;
use craft\errors\ImageTransformException;
use craft\fs\Local;
use craft\helpers\ArrayHelper;
use craft\helpers\FileHelper;
use craft\helpers\ImageTransforms;
use craft\image\Raster;
use craft\models\ImageTransform;
use craft\models\Volume;
use craft\test\mockclasses\fs\MockNonLocalFs;
use ReflectionProperty;
use stdClass;
use yii\base\InvalidArgumentException;

class ImageTransformsTest extends Unit
{
    protected \UnitTester $tester;

    public array $fullTransform = [
        'id' => 123,
        'name' => 'Test Transform',
        'transformer' => ImageTransform::DEFAULT_TRANSFORMER,
        'handle' => 'testTransform',
        'width' => 100,
        'height' => 200,
        'format' => 'jpg',
        'mode' => 'fit',
        'position' => 'center-center',
        'fill' => '#ff0000',
        'quality' => 95,
        'interlace' => 'line',
        'upscale' => true,
    ];

    public function testCreateTransformFromStringInvalid(): void
    {
        $this->tester->expectThrowable(ImageTransformException::class, function (): void {
            ImageTransforms::createTransformFromString('some_invalid_string');
        });
    }

    /**
     * @throws ImageTransformException
     */
    #[DataProvider('createTransformsFromStringProvider')]
    public function testCreateTransformFromString(array $expected, string $string): void
    {
        $transform = ImageTransforms::createTransformFromString($string);

        foreach ($expected as $property => $value) {
            self::assertSame($transform->{$property}, $value);
        }
    }

    public static function createTransformsFromStringProvider(): array
    {
        return [
            'happy path' => [
                [
                    'width' => 1280,
                    'height' => 600,
                    'mode' => 'crop',
                    'position' => 'center-center',
                ],
                '_1280x600_crop_center-center',
            ],
            'with quality' => [
                [
                    'quality' => 95,
                ],
                '_1280x600_crop_center-center_95',
            ],
            'with interlace' => [
                [
                    'interlace' => 'line',
                ],
                '_1280x600_crop_center-center_95_line',
            ],
            'with fill' => [
                [
                    'fill' => '#ff0000',
                ],
                '_1280x600_crop_center-center_95_line_ff0000',
            ],
            'invalid fill' => [
                [
                    'fill' => null,
                ],
                '_1280x600_crop_center-center_95_line_invalidFill',
            ],
            'transparent fill' => [
                [
                    'fill' => 'transparent',
                ],
                '_1280x600_crop_center-center_95_line_transparent',
            ],
            'upscale' => [
                [
                    'upscale' => false,
                ],
                '_1280x600_crop_center-center_95_line_ns',
            ],
            'upscale with fill' => [
                [
                    'fill' => '#ff0000',
                    'upscale' => false,
                ],
                '_1280x600_crop_center-center_95_line_ff0000_ns',
            ],
        ];
    }

    #[DataProvider('normalizeTransformProvider')]
    public function testNormalizeTransform(?array $expected, bool|string|stdClass|array $input): void
    {
        $transform = ImageTransforms::normalizeTransform($input);

        if ($expected === null) {
            self::assertSame($expected, $transform);
        } else {
            self::assertInstanceOf(ImageTransform::class, $transform);

            foreach ($expected as $property => $value) {
                self::assertSame($transform->$property, $value);
            }
        }
    }

    public function normalizeTransformProvider(): array
    {
        return [
            'list width' => [['width' => null, 'height' => 200], ['width' => [100], 'height' => 200]],
            'list quality' => [['quality' => null, 'width' => 200], ['quality' => [90], 'width' => 200]],
            'false' => [null, false],
            'empty string' => [null, ''],
            'true' => [null, true],
            'object' => [
                $this->fullTransform,
                (object)$this->fullTransform,
            ],
            'array' => [
                $this->fullTransform,
                $this->fullTransform,
            ],
            'non-numeric width' => [
                ArrayHelper::merge($this->fullTransform, ['width' => null]),
                ArrayHelper::merge($this->fullTransform, ['width' => 'not a number']),
            ],
            'non-numeric height' => [
                ArrayHelper::merge($this->fullTransform, ['height' => null]),
                ArrayHelper::merge($this->fullTransform, ['height' => 'not a number']),
            ],
            'invalid fill' => [
                [
                    'fill' => null,
                ],
                ArrayHelper::merge($this->fullTransform, ['fill' => 'invalidFill']),
            ],
            'transparent fill' => [
                [
                    'fill' => 'transparent',
                ],
                ArrayHelper::merge($this->fullTransform, ['fill' => 'transparent']),
            ],
            'webp format' => [
                [
                    'format' => 'webp',
                ],
                ArrayHelper::merge($this->fullTransform, ['format' => 'webp']),
            ],
            'uppercase format' => [
                [
                    'format' => 'PNG',
                ],
                ArrayHelper::merge($this->fullTransform, ['format' => 'PNG']),
            ],
            'executable format' => [
                [
                    'format' => null,
                ],
                ArrayHelper::merge($this->fullTransform, ['format' => 'php']),
            ],
            'double extension format' => [
                [
                    'format' => null,
                ],
                ArrayHelper::merge($this->fullTransform, ['format' => 'png.php']),
            ],
            'path segment format' => [
                [
                    'format' => null,
                ],
                ArrayHelper::merge($this->fullTransform, ['format' => 'jpg/../x']),
            ],
            'imagemagick coder format' => [
                [
                    'format' => null,
                ],
                ArrayHelper::merge($this->fullTransform, ['format' => 'msl']),
            ],
            'non-string format' => [
                [
                    'format' => null,
                ],
                ArrayHelper::merge($this->fullTransform, ['format' => ['php']]),
            ],
            'empty array format' => [
                [
                    'format' => null,
                ],
                ArrayHelper::merge($this->fullTransform, ['format' => []]),
            ],
            'zero string format' => [
                [
                    'format' => null,
                ],
                ArrayHelper::merge($this->fullTransform, ['format' => '0']),
            ],
            'invalid format on extended transform' => [
                [
                    'format' => null,
                    'width' => $this->fullTransform['width'],
                ],
                ArrayHelper::merge($this->fullTransform, [
                    'format' => 'phtml',
                    'transform' => [
                        'width' => '300',
                        'format' => 'png',
                    ],
                ]),
            ],
            'extended transform' => [
                [
                    'id' => null,
                    'name' => null,
                    'width' => $this->fullTransform['width'],
                    'height' => $this->fullTransform['height'],
                ],
                ArrayHelper::merge($this->fullTransform, [
                    'transform' => [
                        'id' => '200',
                        'name' => 'Base Transform',
                        'width' => '300',
                        'height' => '400',
                    ],
                ]),
            ],
            'valid string' => [
                [
                    'width' => 1280,
                    'height' => 600,
                    'mode' => 'crop',
                    'position' => 'center-center',
                ],
                '_1280x600_crop_center-center',
            ],
        ];
    }

    #[DataProvider('normalizeTransformInvalidClassProvider')]
    public function testNormalizeTransformInvalidClass(array $input): void
    {
        $this->tester->expectThrowable(InvalidArgumentException::class, function () use ($input): void {
            ImageTransforms::normalizeTransform($input);
        });
    }

    public static function normalizeTransformInvalidClassProvider(): array
    {
        return [
            'class' => [['class' => stdClass::class, 'width' => 100]],
            'null class' => [['class' => null, 'width' => 100]],
            '__class' => [['__class' => stdClass::class, 'width' => 100]],
            'null class with __class' => [['class' => null, '__class' => stdClass::class, 'width' => 100]],
            'nested transform with __class' => [['width' => 100, 'transform' => ['class' => null, '__class' => stdClass::class]]],
        ];
    }

    /**
     * Transforms built without normalizeTransform(), such as ones restored from a stored transform index,
     * must not be saved with a format outside the allowed list.
     */
    #[DataProvider('generateTransformInvalidFormatProvider')]
    public function testGenerateTransformInvalidFormat(string $format): void
    {
        $asset = new Asset();
        $asset->setFilename('test-image.jpg');
        $transform = new ImageTransform(['width' => 50, 'format' => $format]);

        $this->tester->expectThrowable(ImageTransformException::class, function () use ($asset, $transform): void {
            ImageTransforms::generateTransform($asset, $transform);
        });
    }

    public static function generateTransformInvalidFormatProvider(): array
    {
        return [
            'php' => ['php'],
            'uppercase php' => ['PHP'],
            'double extension' => ['png.php'],
            'path segment' => ['jpg/../x'],
            'imagemagick coder' => ['msl'],
        ];
    }

    public function testImageTransformFormatValidation(): void
    {
        $transform = new ImageTransform(['format' => 'webp']);
        $transform->validate(['format']);
        self::assertFalse($transform->hasErrors('format'));

        $transform = new ImageTransform(['format' => 'PNG']);
        $transform->validate(['format']);
        self::assertFalse($transform->hasErrors('format'));
        self::assertSame('png', $transform->format);

        $transform = new ImageTransform(['format' => 'php']);
        $transform->validate(['format']);
        self::assertTrue($transform->hasErrors('format'));
    }

    /**
     * Unsupported modes and interlace values are generated as `crop` and `none`, matching the folder
     * that getTransformString() puts them in.
     */
    public function testGenerateTransformUnsupportedModeAndInterlace(): void
    {
        $volume = new Volume();
        $volume->setFs(new Local(['path' => dirname(__DIR__, 2) . '/_data/assets/files']));

        $asset = new Asset();
        $asset->folderPath = '';
        $asset->kind = Asset::KIND_IMAGE;
        $asset->setFilename('background.jpg');
        (new ReflectionProperty(Asset::class, '_volume'))->setValue($asset, $volume);

        $render = function (array $config) use ($asset): string {
            $path = ImageTransforms::generateTransform($asset, new ImageTransform([
                'width' => 100,
                'height' => 100,
                'quality' => 90,
                ...$config,
            ]));
            try {
                /** @var Raster $image */
                $image = Craft::$app->getImages()->loadImage($path);
                $png = $image->getImagineImage()->get('png');
            } finally {
                FileHelper::unlink($path);
            }

            // Drop the chunks that record when the PNG was written (tIME, and text chunks such as
            // date:create), so images rendered in different seconds compare equal.
            $result = substr($png, 0, 8);
            for ($offset = 8; $offset < strlen($png); $offset += $length + 12) {
                $length = unpack('N', $png, $offset)[1];
                if (!in_array(substr($png, $offset + 4, 4), ['tIME', 'tEXt', 'zTXt', 'iTXt'], true)) {
                    $result .= substr($png, $offset, $length + 12);
                }
            }
            return $result;
        };

        $centerCrop = $render(['mode' => 'crop']);

        // An unsupported mode crops around the focal point, like `crop`
        $asset->setFocalPoint(['x' => 0.05, 'y' => 0.5]);
        $focalCrop = $render(['mode' => 'crop']);
        self::assertNotSame($centerCrop, $focalCrop);
        self::assertSame($focalCrop, $render(['mode' => 'crop/../../x']));

        // An unsupported interlace value renders without interlacing, rather than failing
        self::assertSame($focalCrop, $render(['mode' => 'crop', 'interlace' => '../../x']));
    }

    #[DataProvider('getTransformStringProvider')]
    public function testGetTransformString(string $expected, array $input): void
    {
        $transform = new ImageTransform($input);
        self::assertSame($expected, ImageTransforms::getTransformString($transform));
    }

    public function getTransformStringProvider(): array
    {
        return [
            'basic transform' => [
                '_1200x900_crop_center-center_none_ns',
                [
                    'width' => 1200,
                    'height' => 900,
                    'upscale' => false,
                ],
            ],
            'no width' => [
                '_AUTOx900_crop_center-center_none',
                [
                    'width' => null,
                    'height' => 900,
                    'upscale' => true,
                ],
            ],
            'no height' => [
                '_1200xAUTO_crop_center-center_none',
                [
                    'width' => 1200,
                    'height' => null,
                ],
            ],
            'upscale' => [
                '_1200xAUTO_crop_center-center_none',
                [
                    'width' => 1200,
                    'height' => null,
                    'upscale' => true,
                ],
            ],
            'no upscale' => [
                '_1200xAUTO_crop_center-center_none_ns',
                [
                    'width' => 1200,
                    'height' => null,
                    'upscale' => false,
                ],
            ],
            'with handle' => [
                '_' . $this->fullTransform['handle'],
                $this->fullTransform,
            ],
            'full transform' => [
                '_100x200_fit_center-center_95_line_ff0000_ns',
                ArrayHelper::merge($this->fullTransform, ['handle' => null, 'upscale' => false]),
            ],
            'transparent fill' => [
                '_100x200_fit_center-center_95_line_transparent_ns',
                ArrayHelper::merge($this->fullTransform, ['fill' => 'transparent', 'handle' => null, 'upscale' => false]),
            ],
            'other valid mode and interlace' => [
                '_100x200_letterbox_top-left_partition',
                ['width' => 100, 'height' => 200, 'mode' => 'letterbox', 'position' => 'top-left', 'interlace' => 'partition', 'upscale' => true],
            ],
            'path segments in mode' => [
                '_100x200_crop_center-center_line',
                ['width' => 100, 'height' => 200, 'mode' => 'crop/../../x', 'interlace' => 'line', 'upscale' => true],
            ],
            'path segments in interlace' => [
                '_100x200_fit_center-center_none',
                ['width' => 100, 'height' => 200, 'mode' => 'fit', 'interlace' => '../../x', 'upscale' => true],
            ],
            'unknown mode and interlace' => [
                '_100x200_crop_center-center_none_ns',
                ['width' => 100, 'height' => 200, 'mode' => 'Fit', 'interlace' => 'LINE', 'upscale' => false],
            ],
        ];
    }

    #[DataProvider('parseTransformStringDataProvider')]
    public function testParseTransformString(array $config): void
    {
        $transform = new ImageTransform($config);
        $str = ImageTransforms::getTransformString($transform);
        self::assertSame($config, ImageTransforms::parseTransformString($str));
    }

    public static function parseTransformStringDataProvider(): array
    {
        return [
            [
                [
                    'width' => 100,
                    'height' => 200,
                    'mode' => 'fit',
                    'position' => 'top-left',
                    'quality' => 70,
                    'interlace' => 'partition',
                    'fill' => null,
                    'upscale' => true,
                ],
            ],
            [
                [
                    'width' => 100,
                    'height' => null,
                    'mode' => 'crop',
                    'position' => 'bottom-right',
                    'quality' => null,
                    'interlace' => 'none',
                    'fill' => null,
                    'upscale' => false,
                ],
            ],
            [
                [
                    'width' => 100,
                    'height' => 200,
                    'mode' => 'fit',
                    'position' => 'top-left',
                    'quality' => 70,
                    'interlace' => 'partition',
                    'fill' => 'transparent',
                    'upscale' => true,
                ],
            ],
            [
                [
                    'width' => 100,
                    'height' => 200,
                    'mode' => 'fit',
                    'position' => 'top-left',
                    'quality' => 70,
                    'interlace' => 'partition',
                    'fill' => '#f00',
                    'upscale' => false,
                ],
            ],
            [
                [
                    'width' => 100,
                    'height' => 200,
                    'mode' => 'fit',
                    'position' => 'top-left',
                    'quality' => 70,
                    'interlace' => 'partition',
                    'fill' => '#ff0000',
                    'upscale' => true,
                ],
            ],
        ];
    }

    /**
     * Covers #19328: getLocalImageSource() only re-downloaded a non-local fs’s cached source file
     * when it was missing or 0 bytes, never when the remote object itself had changed. That left
     * transforms rendering from stale bytes after an asset was replaced on a filesystem such as S3
     * or GCS, if the local cache had already been seeded before the replacement was detected.
     */
    public function testGetLocalImageSourceReDownloadsWhenRemoteFileChanges(): void
    {
        $remoteRoot = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . 'mock-non-local-fs-' . uniqid('', true);
        FileHelper::createDirectory($remoteRoot);
        $remoteFilename = 'test-image.jpg';
        $remotePath = $remoteRoot . DIRECTORY_SEPARATOR . $remoteFilename;
        file_put_contents($remotePath, 'original bytes');
        touch($remotePath, time() - 100);

        $fs = new MockNonLocalFs([
            'handle' => 'mockNonLocalFs',
            'name' => 'Mock Non-Local Fs',
            'path' => $remoteRoot,
        ]);
        $volume = new Volume();
        $volume->setFs($fs);

        $asset = new Asset();
        $asset->id = PHP_INT_MAX - 1;
        $asset->folderPath = '';
        $asset->setFilename($remoteFilename);
        (new ReflectionProperty(Asset::class, '_volume'))->setValue($asset, $volume);

        try {
            // First read: nothing cached yet, so it should download the original bytes.
            $sourcePath = ImageTransforms::getLocalImageSource($asset);
            self::assertSame('original bytes', file_get_contents($sourcePath));

            // Change the remote file's content (and mtime) without going through Craft, simulating
            // a "replace file" on a non-local fs while a local cached copy already exists.
            file_put_contents($remotePath, 'updated bytes');
            touch($remotePath, time() + 100);

            // Second read: the cached copy is still present and non-empty, but it's now stale
            // relative to the remote object, so it must be re-downloaded.
            $sourcePath = ImageTransforms::getLocalImageSource($asset);
            self::assertSame('updated bytes', file_get_contents($sourcePath));
        } finally {
            FileHelper::removeDirectory($remoteRoot);
            FileHelper::deleteQueuedFiles();
        }
    }

    /**
     * Covers #21373: getLocalImageSource() deleted every in-progress temp download for the same file name,
     * including other processes’ downloads. And with `maxCachedCloudImageSize` set to `0`, every process
     * shared one cached copy and deleted it after its request, even while other processes were using it.
     */
    public function testGetLocalImageSourceLeavesOtherProcessesFilesAlone(): void
    {
        $remoteRoot = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . 'mock-non-local-fs-' . uniqid('', true);
        FileHelper::createDirectory($remoteRoot);
        $remoteFilename = 'test-image.jpg';
        file_put_contents($remoteRoot . DIRECTORY_SEPARATOR . $remoteFilename, 'remote bytes');

        $fs = new MockNonLocalFs([
            'handle' => 'mockNonLocalFs',
            'name' => 'Mock Non-Local Fs',
            'path' => $remoteRoot,
        ]);
        $volume = new Volume();
        $volume->setFs($fs);

        $asset = new Asset();
        $asset->id = 2147483000;
        $asset->folderPath = '';
        $asset->setFilename($remoteFilename);
        (new ReflectionProperty(Asset::class, '_volume'))->setValue($asset, $volume);

        $tempPath = Craft::$app->getPath()->getTempPath();

        // Another process is in the middle of downloading the same asset,
        $otherDownload = $tempPath . DIRECTORY_SEPARATOR . uniqid('test-image.delimiter.', true) . '.jpg';
        file_put_contents($otherDownload, 'partial bytes');
        // and another one is using the shared cached copy.
        $sharedPath = $asset->getImageTransformSourcePath();
        file_put_contents($sharedPath, 'shared bytes');

        try {
            $sourcePath = ImageTransforms::getLocalImageSource($asset);
            self::assertNotSame($sharedPath, $sourcePath);
            self::assertSame('remote bytes', file_get_contents($sourcePath));

            // Later calls in the same request reuse this process’s copy
            self::assertSame($sourcePath, ImageTransforms::getLocalImageSource($asset));
            self::assertSame('partial bytes', file_get_contents($otherDownload));
            self::assertSame('shared bytes', file_get_contents($sharedPath));

            // until the asset’s transform data is deleted, such as when its file is replaced
            Craft::$app->getImageTransforms()->deleteAllTransformData($asset);
            $newSourcePath = ImageTransforms::getLocalImageSource($asset);
            self::assertNotSame($sourcePath, $newSourcePath);

            FileHelper::deleteQueuedFiles();
            self::assertFileDoesNotExist($sourcePath);
            self::assertFileDoesNotExist($newSourcePath);
        } finally {
            FileHelper::removeDirectory($remoteRoot);
            FileHelper::unlink($otherDownload);
            FileHelper::unlink($sharedPath);
        }
    }

    /**
     * Covers #21373: storeLocalSource() rewrote the destination in place, truncating it under other processes
     * that had it open, which crashed ImageMagick with SIGBUS. It should replace the file in one step instead.
     */
    public function testStoreLocalSourceReplacesDestinationAtomically(): void
    {
        $dir = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . 'store-local-source-' . uniqid('', true);
        FileHelper::createDirectory($dir);
        $source = $dir . DIRECTORY_SEPARATOR . 'source.jpg';
        $destination = $dir . DIRECTORY_SEPARATOR . 'destination.jpg';
        file_put_contents($source, 'new bytes');
        file_put_contents($destination, 'old bytes');

        try {
            // Another process has the current destination open
            $handle = fopen($destination, 'rb');

            ImageTransforms::storeLocalSource($source, $destination);

            self::assertSame('old bytes', stream_get_contents($handle));
            fclose($handle);
            self::assertSame('new bytes', file_get_contents($destination));
            $files = array_map(basename(...), FileHelper::findFiles($dir));
            sort($files);
            self::assertSame(['destination.jpg', 'source.jpg'], $files);
        } finally {
            FileHelper::removeDirectory($dir);
        }
    }
}
