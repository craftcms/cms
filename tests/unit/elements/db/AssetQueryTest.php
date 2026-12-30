<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\elements\db;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Table;
use craft\elements\Asset;
use craft\helpers\Db;
use craft\test\TestCase;
use crafttests\fixtures\AssetFixture;
use crafttests\fixtures\SitesFixture;

/**
 * Unit tests for AssetQuery.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class AssetQueryTest extends TestCase
{
    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
            'assets' => [
                'class' => AssetFixture::class,
            ],
        ];
    }

    public function testUniqueFullTextSearchAcrossSites(): void
    {
        $db = Craft::$app->getDb();
        if (!$db->getIsMysql() || $db->getIsMaria()) {
            $this->markTestSkipped('Requires MySQL full-text search.');
        }

        $db->createCommand("SET SESSION optimizer_switch = 'semijoin=off,materialization=off'")->execute();
        $query = Asset::find()->site('*')->status(null)->search('shinybrad')->unique();
        self::assertEqualsCanonicalizing(['shinybrad.png', 'shinybrad2.png'], $query->select('assets.filename')->column());
    }

    #[DataProvider('folderPathDataProvider')]
    public function testFolderPath(string $name, string $param): void
    {
        $asset = Asset::find()->filename('shinybrad.png')->one();
        Db::update(Table::VOLUMEFOLDERS, ['path' => "$name/"], ['id' => $asset->folderId]);

        self::assertSame(
            Asset::find()->folderId($asset->folderId)->orderBy('elements.id')->ids(),
            Asset::find()->folderPath($param)->orderBy('elements.id')->ids(),
        );
        self::assertSame(
            Asset::find()->folderId($asset->folderId)->orderBy('elements.id')->ids(),
            Asset::find()->folderPath(Db::escapeParam($param))->orderBy('elements.id')->ids(),
        );
    }

    public static function folderPathDataProvider(): array
    {
        return [
            ['foo', 'foo'],
            ['foo', 'foo/'],
            ['or', 'or'],
            ['or jazz', 'or jazz'],
            ['not', 'not'],
        ];
    }

    #[DataProvider('nestedSizeDataProvider')]
    public function testNestedSize(array $size, array $expected): void
    {
        $assetId = Asset::find()->filename('shinybrad.png')->ids()[0];
        $actual = [];

        foreach (array_keys($expected) as $bytes) {
            Db::update(Table::ASSETS, ['size' => $bytes], ['id' => $assetId]);
            $actual[$bytes] = Asset::find()->id($assetId)->size($size)->exists();
        }

        self::assertSame($expected, $actual);
    }

    public static function nestedSizeDataProvider(): array
    {
        return [
            'or of ranges' => [['or', ['and', '>= 500', '< 1500'], ['and', '>= 2500', '< 3500']], [499 => false, 500 => true, 1_500 => false, 2_500 => true, 3_500 => false]],
            'implicit or of ranges' => [[['and', '>= 500', '< 1500'], ['and', '>= 2500', '< 3500']], [499 => false, 500 => true, 1_500 => false, 2_500 => true, 3_500 => false]],
            'and of exclusions' => [['and', ['or', '< 500', '>= 1500'], ['or', '< 2500', '>= 3500']], [499 => true, 500 => false, 1_500 => true, 2_500 => false, 3_500 => true]],
            'not of ranges' => [['not', ['and', '>= 500', '< 1500'], ['and', '>= 2500', '< 3500']], [499 => true, 500 => false, 1_500 => true, 2_500 => false, 3_500 => true]],
        ];
    }
}
