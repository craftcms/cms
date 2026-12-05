<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\helpers;

use Craft;
use craft\elements\Asset;
use craft\fs\Local;
use craft\fs\Temp;
use craft\helpers\Assets;
use craft\services\Assets as AssetsService;
use craft\test\TestCase;
use crafttests\fixtures\AssetFixture;
use UnitTester;
use yii\base\Exception;
use yii\base\InvalidArgumentException;
use yii\base\InvalidConfigException;

/**
 * Class AssetsHelper.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class AssetsHelperTest extends TestCase
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    /**
     * @dataProvider generateUrlDataProvider
     * @param string $expected
     * @param array $params
     * @throws InvalidConfigException
     */
    public function testGenerateUrl(string $expected, array $params): void
    {
        $this->tester->haveFixtures([
            'assets' => AssetFixture::class,
        ]);

        $assetQuery = Asset::find();

        foreach ($params as $key => $value) {
            $assetQuery->$key = $value;
        }

        /** @var Asset|null $asset */
        $asset = $assetQuery->one();

        self::assertSame($expected, Assets::generateUrl($asset));
    }

    /**
     * @throws Exception
     */
    public function testTempFilePath(): void
    {
        $tempPath = Assets::tempFilePath();
        self::assertStringContainsString('' . DIRECTORY_SEPARATOR . '_craft' . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'temp', $tempPath);
        $tempPath = Assets::tempFilePath('test');
        self::assertStringContainsString('.test', $tempPath);
    }

    /**
     * @dataProvider prepareAssetNameDataProvider
     * @param string $expected
     * @param string $name
     * @param bool $isFilename
     * @param bool $preventPluginModifications
     */
    public function testPrepareAssetName(string $expected, string $name, bool $isFilename, bool $preventPluginModifications): void
    {
        self::assertSame($expected, Assets::prepareAssetName($name, $isFilename, $preventPluginModifications));
    }

    /**
     *
     */
    public function testPrepareAssetNameAsciiRemove(): void
    {
        Craft::$app->getConfig()->getGeneral()->convertFilenamesToAscii = true;
        self::assertSame('tesSSt.text', Assets::prepareAssetName('tes§t.text'));
    }

    /**
     *
     */
    public function testConfigSeparator(): void
    {
        Craft::$app->getConfig()->getGeneral()->filenameWordSeparator = '||';
        self::assertSame('te||st.notafile', Assets::prepareAssetName('te st.notafile'));

        Craft::$app->getConfig()->getGeneral()->filenameWordSeparator = false;
        self::assertSame('t est.notafile', Assets::prepareAssetName('t est.notafile'));
    }

    /**
     * @dataProvider filename2TitleDataProvider
     * @param string $expected
     * @param string $filename
     */
    public function testFilename2Title(string $expected, string $filename): void
    {
        self::assertSame($expected, Assets::filename2Title($filename));
    }

    /**
     * @dataProvider getFileKindLabelDataProvider
     * @param string $expected
     * @param string $kind
     */
    public function testGetFileKindLabel(string $expected, string $kind): void
    {
        self::assertSame($expected, Assets::getFileKindLabel($kind));
    }

    /**
     * @dataProvider getFileKindByExtensionDataProvider
     * @param string $expected
     * @param string $file
     */
    public function testGetFileKindByExtension(string $expected, string $file): void
    {
        self::assertSame($expected, Assets::getFileKindByExtension($file));
    }

    /**
     * @dataProvider parseFileLocationDataProvider
     * @param array $expected
     * @param string $location
     * @throws \Exception
     */
    public function testParseFileLocation(array $expected, string $location): void
    {
        self::assertSame($expected, Assets::parseFileLocation($location));
    }

    /**
     *
     */
    public function testParseFileLocationException(): void
    {
        $this->tester->expectThrowable(InvalidArgumentException::class, function(): void {
            Assets::parseFileLocation('!@#$%^&*()_');
        });
        $this->tester->expectThrowable(InvalidArgumentException::class, function(): void {
            Assets::parseFileLocation('');
        });
        $this->tester->expectThrowable(InvalidArgumentException::class, function(): void {
            Assets::parseFileLocation('{folder:string}.');
        });
    }

    /**
     *
     */
    public function testMaxUploadSize(): void
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $originalMaxUploadFileSize = $generalConfig->maxUploadFileSize;
        $generalConfig->maxUploadFileSize = 1;

        try {
            self::assertSame(1, Assets::getMaxUploadSize());
        } finally {
            $generalConfig->maxUploadFileSize = $originalMaxUploadFileSize;
        }
    }

    public function testTempUploadFsCanBeReplacedViaContainer(): void
    {
        // Hosts such as Craft Cloud map craft\fs\Temp to shared storage that doesn't extend it
        Craft::$container->set(Temp::class, ['class' => Local::class, 'path' => sys_get_temp_dir() . '/craft-temp-upload-fs-test']);
        Craft::$app->set('assets', AssetsService::class);

        try {
            $fs = Craft::$app->getAssets()->getTempAssetUploadFs();
            self::assertInstanceOf(Local::class, $fs);
            self::assertNotInstanceOf(Temp::class, $fs);
            self::assertTrue(Assets::isTempUploadFs($fs));
            self::assertTrue(Assets::isTempUploadFs(Craft::$app->getVolumes()->getTemporaryVolume()->getFs()));
            self::assertFalse(Assets::isTempUploadFs(new Local(['path' => sys_get_temp_dir()])));
        } finally {
            Craft::$container->clear(Temp::class);
            Craft::$app->set('assets', AssetsService::class);
        }
    }

    /**
     * @dataProvider parseSrcsetSizeDataProvider
     * @param array|false $expected
     * @param mixed $size
     */
    public function testParseSrcsetSize(array|false $expected, mixed $size): void
    {
        if (is_array($expected)) {
            self::assertSame($expected, Assets::parseSrcsetSize($size));
        } else {
            $this->tester->expectThrowable(InvalidArgumentException::class, function() use ($size): void {
                Assets::parseSrcsetSize($size);
            });
        }
    }

    /**
     * @return array
     */
    public static function generateUrlDataProvider(): array
    {
        return [
            ['https://cdn.test.craftcms.test/test%20volume%201/shinybrad.png', ['volumeId' => '1000', 'filename' => 'shinybrad.png']],
            ['https://cdn.test.craftcms.test/test-subpath/test%20volume%204/shinybrad2.png', ['volumeId' => '1003', 'filename' => 'shinybrad2.png']],
        ];
    }

    /**
     * @return array
     */
    public static function prepareAssetNameDataProvider(): array
    {
        return [
            ['name', 'name', true, false],
            ['NAME', 'NAME', true, false],

            ['name', 'name.', true, false],

            ['te-@st.notaf ile', 'te !@#$%^&*()st.notaf ile', true, false],
            ['te-@st.notaf ile', 'te !@#$%^&*()st.notaf ile', true, true],
            ['', '', false, false],
            ['-', '', true, false],

            // Make sure the filenames are getting cut down to 255 chars
            [str_repeat('o', 251) . '.jpg', str_repeat('o', 252) . '.jpg', true, false],
        ];
    }

    /**
     * @return array
     */
    public static function filename2TitleDataProvider(): array
    {
        return [
            ['Filename', 'filename'],
            ['File name is with chars', 'file.name_is-with chars'],
            ['File name is with chars', 'file.name_is-with chars!@#$%^&*()'],
            ['Long' . str_repeat(' long', 50), str_repeat('long-', 60)],
            ['É' . str_repeat('é', 254), str_repeat('é', 300)],
        ];
    }

    /**
     * @return array
     */
    public static function getFileKindLabelDataProvider(): array
    {
        return [
            ['Access', 'access'],
            ['Audio', 'audio'],
            ['Text', 'text'],
            ['PHP', 'php'],
            ['unknown', 'Raaa'],
        ];
    }

    /**
     * @return array
     */
    public static function parseFileLocationDataProvider(): array
    {
        return [
            [[2, '.'], '{folder:2}.'],
            [[2, '.!@#$%^&*()'], '{folder:2}.!@#$%^&*()'],
        ];
    }

    /**
     * @return array
     */
    public static function parseSrcsetSizeDataProvider(): array
    {
        return [
            [[100.0, 'w'], 100],
            [[100.0, 'w'], '100w'],
            [[100.0, 'w'], '100W'],
            [[2.0, 'x'], '2x'],
            [[2.0, 'x'], '2X'],
            [false, '2xo'],
        ];
    }

    /**
     * @return array
     */
    public static function getFileKindByExtensionDataProvider(): array
    {
        return [
            ['unknown', 'html'],
            ['access', 'file.accdb'],
        ];
    }
}
