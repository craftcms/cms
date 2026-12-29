<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\helpers;

use Codeception\Attribute\DataProvider;
use craft\helpers\Assets;
use craft\test\TestCase;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cms;
use crafttests\fixtures\AssetFixture;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use UnitTester;
use yii\base\Exception;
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
    protected UnitTester $tester;

    /**
     * @throws InvalidConfigException
     */
    #[DataProvider('generateUrlDataProvider')]
    public function testGenerateUrl(string $expected, array $params): void
    {
        $this->tester->haveFixtures([
            'assets' => AssetFixture::class,
        ]);

        DB::connection()->getPdo()->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

        $assetQuery = Asset::find();

        foreach ($params as $key => $value) {
            $assetQuery->{$key} = $value;
        }

        $asset = $assetQuery->firstOrFail();

        $this->assertSame($expected, Assets::generateUrl($asset));
    }

    /**
     * @throws Exception
     */
    public function testTempFilePath(): void
    {
        $tempPath = Assets::tempFilePath();
        $this->assertStringContainsString('' . DIRECTORY_SEPARATOR . '_craft' . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'temp', $tempPath);
        $tempPath = Assets::tempFilePath('test');
        $this->assertStringContainsString('.test', $tempPath);
    }

    #[DataProvider('prepareAssetNameDataProvider')]
    public function testPrepareAssetName(string $expected, string $name, bool $isFilename, bool $preventPluginModifications): void
    {
        $this->assertSame($expected, Assets::prepareAssetName($name, $isFilename, $preventPluginModifications));
    }

    public function testPrepareAssetNameAsciiRemove(): void
    {
        Cms::config()->assets->convertFilenamesToAscii = true;
        $this->assertSame('tesSSt.text', Assets::prepareAssetName('tes§t.text'));
    }

    public function testConfigSeparator(): void
    {
        Cms::config()->assets->filenameWordSeparator = '||';
        $this->assertSame('te||st.notafile', Assets::prepareAssetName('te st.notafile'));

        Cms::config()->assets->filenameWordSeparator = false;
        $this->assertSame('t est.notafile', Assets::prepareAssetName('t est.notafile'));
    }

    #[DataProvider('filename2TitleDataProvider')]
    public function testFilename2Title(string $expected, string $filename): void
    {
        $this->assertSame($expected, Assets::filename2Title($filename));
    }

    #[DataProvider('getFileKindLabelDataProvider')]
    public function testGetFileKindLabel(string $expected, string $kind): void
    {
        $this->assertSame($expected, Assets::getFileKindLabel($kind));
    }

    #[DataProvider('getFileKindByExtensionDataProvider')]
    public function testGetFileKindByExtension(string $expected, string $file): void
    {
        $this->assertSame($expected, Assets::getFileKindByExtension($file));
    }

    /**
     * @throws \Exception
     */
    #[DataProvider('parseFileLocationDataProvider')]
    public function testParseFileLocation(array $expected, string $location): void
    {
        $this->assertSame($expected, Assets::parseFileLocation($location));
    }

    public function testParseFileLocationException(): void
    {
        $this->tester->expectThrowable(InvalidArgumentException::class, function (): void {
            Assets::parseFileLocation('!@#$%^&*()_');
        });
        $this->tester->expectThrowable(InvalidArgumentException::class, function (): void {
            Assets::parseFileLocation('');
        });
        $this->tester->expectThrowable(InvalidArgumentException::class, function (): void {
            Assets::parseFileLocation('{folder:string}.');
        });
    }

    public function testMaxUploadSize(): void
    {
        Cms::config()->assets->maxUploadFileSize = 1;
        $this->assertSame(1, Assets::getMaxUploadSize());
    }

    #[DataProvider('parseSrcsetSizeDataProvider')]
    public function testParseSrcsetSize(array|false $expected, mixed $size): void
    {
        if (is_array($expected)) {
            $this->assertSame($expected, Assets::parseSrcsetSize($size));
        } else {
            $this->tester->expectThrowable(InvalidArgumentException::class, function () use ($size): void {
                Assets::parseSrcsetSize($size);
            });
        }
    }

    public static function generateUrlDataProvider(): array
    {
        return [
            ['https://cdn.test.craftcms.test/test%20volume%201/shinybrad.png', ['volumeId' => '1000', 'filename' => 'shinybrad.png']],
            ['https://cdn.test.craftcms.test/test-subpath/test%20volume%204/shinybrad2.png', ['volumeId' => '1003', 'filename' => 'shinybrad2.png']],
        ];
    }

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

    public static function parseFileLocationDataProvider(): array
    {
        return [
            [[2, '.'], '{folder:2}.'],
            [[2, '.!@#$%^&*()'], '{folder:2}.!@#$%^&*()'],
        ];
    }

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

    public static function getFileKindByExtensionDataProvider(): array
    {
        return [
            ['unknown', 'html'],
            ['access', 'file.accdb'],
        ];
    }
}
