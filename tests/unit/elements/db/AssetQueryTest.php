<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\elements\db;

use Codeception\Attribute\DataProvider;
use craft\db\Table;
use craft\elements\Asset;
use craft\helpers\Db;
use craft\test\TestCase;
use crafttests\fixtures\AssetFixture;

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
            'assets' => [
                'class' => AssetFixture::class,
            ],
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
