<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\conditions\rules;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\conditions\assets\FileSizeConditionRule;
use craft\helpers\Db;
use craft\test\TestCase;
use crafttests\fixtures\AssetFixture;

/**
 * Unit tests for FileSizeConditionRule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class FileSizeConditionRuleTest extends TestCase
{
    public function _fixtures(): array
    {
        return [
            'assets' => [
                'class' => AssetFixture::class,
            ],
        ];
    }

    #[DataProvider('matchDataProvider')]
    public function testQueryAndMatchElementAgree(string $unit, string $operator, string|array $value, string $maxValue, array $expected): void
    {
        /** @var FileSizeConditionRule $rule */
        $rule = Craft::$app->getConditions()->createConditionRule([
            'condition' => Asset::createCondition(),
            'class' => FileSizeConditionRule::class,
            'unit' => $unit,
            'operator' => $operator,
            'value' => $value,
            'maxValue' => $maxValue,
        ]);

        $assetId = Asset::find()->filename('shinybrad.png')->ids()[0];
        $queried = [];
        $copied = [];
        $matched = [];

        foreach (array_keys($expected) as $size) {
            Db::update(Table::ASSETS, ['size' => $size === 'null' ? null : $size], ['id' => $assetId]);

            $query = Asset::find()->id($assetId);
            $rule->modifyQuery($query);
            $queried[$size] = $query->exists();
            $copied[$size] = Craft::configure(Asset::find(), $query->getCriteria())->exists();
            $matched[$size] = $rule->matchElement(Asset::find()->id($assetId)->one());
        }

        self::assertSame($expected, $queried);
        self::assertSame($expected, $copied);
        self::assertSame($expected, $matched);
    }

    public static function matchDataProvider(): array
    {
        return [
            '= 2 MB' => ['MB', '=', '2', '', [1_499_999 => false, 1_500_000 => true, 2_499_999 => true, 2_500_000 => false, 'null' => false]],
            '!= 2 MB' => ['MB', '!=', '2', '', [1_499_999 => true, 1_500_000 => false, 2_499_999 => false, 2_500_000 => true, 'null' => false]],
            '< 2 MB' => ['MB', '<', '2', '', [1_499_999 => true, 1_500_000 => false, 2_499_999 => false, 2_500_000 => false, 'null' => false]],
            '<= 2 MB' => ['MB', '<=', '2', '', [1_499_999 => true, 1_500_000 => true, 2_499_999 => true, 2_500_000 => false, 'null' => false]],
            '> 2 MB' => ['MB', '>', '2', '', [1_499_999 => false, 1_500_000 => false, 2_499_999 => false, 2_500_000 => true, 'null' => false]],
            '>= 2 MB' => ['MB', '>=', '2', '', [1_499_999 => false, 1_500_000 => true, 2_499_999 => true, 2_500_000 => true, 'null' => false]],
            '< 1 KB' => ['KB', '<', '1', '', [0 => true, 499 => true, 500 => false, 'null' => false]],
            'between 2 and 3 MB' => ['MB', 'between', '2', '3', [1_499_999 => false, 1_500_000 => true, 3_499_999 => true, 3_500_000 => false, 'null' => false]],
            'between 2 MB and no max' => ['MB', 'between', '2', '', [1_499_999 => false, 1_500_000 => true, 9_000_000 => true, 'null' => false]],
            'between no min and 3 MB' => ['MB', 'between', '', '3', [1 => true, 3_499_999 => true, 3_500_000 => false, 'null' => false]],
            'in 1 KB or 3 KB' => ['KB', 'in', ['1', '3'], '', [499 => false, 500 => true, 1_499 => true, 1_500 => false, 2_499 => false, 2_500 => true, 3_499 => true, 3_500 => false, 'null' => false]],
            'not in 1 KB or 3 KB' => ['KB', 'ni', ['1', '3'], '', [499 => true, 500 => false, 1_499 => false, 1_500 => true, 2_499 => true, 2_500 => false, 3_499 => false, 3_500 => true, 'null' => false]],
            'empty KB' => ['KB', 'empty', '', '', [0 => false, 1_000 => false, 'null' => true]],
            'not empty KB' => ['KB', 'notempty', '', '', [0 => true, 1_000 => true, 'null' => false]],
            '= 1024 B' => ['B', '=', '1024', '', [1_023 => false, 1_024 => true, 1_025 => false, 'null' => false]],
            '<= 1024 B' => ['B', '<=', '1024', '', [1_024 => true, 1_025 => false, 'null' => false]],
            'between no min and 1024 B' => ['B', 'between', '', '1024', [1_024 => true, 1_025 => false, 'null' => false]],
            'in 1024 B or 2048 B' => ['B', 'in', ['1024', '2048'], '', [1_023 => false, 1_024 => true, 2_048 => true, 'null' => false]],
            'in 1024 B or a nonnumeric value' => ['B', 'in', ['1024 bytes', '2048'], '', [1_024 => false, 2_048 => true, 'null' => false]],
            'not in 1024 B or a nonnumeric value' => ['B', 'ni', ['1024 bytes', '2048'], '', [1_024 => true, 2_048 => false, 'null' => false]],
            'in only nonnumeric values' => ['KB', 'in', ['1 KB'], '', [500 => false, 1_000 => false, 'null' => false]],
            'not in only nonnumeric values' => ['KB', 'ni', ['1 KB'], '', [500 => true, 1_000 => true, 'null' => false]],
            'in 1.5 B or 2048 B' => ['B', 'in', ['1.5', '2048'], '', [1 => false, 2 => false, 2_048 => true, 'null' => false]],
            '= 1.5 KB' => ['KB', '=', '1.5', '', [999 => false, 1_000 => true, 1_999 => true, 2_000 => false, 'null' => false]],
            '= 2.007 KB' => ['KB', '=', '2.007', '', [1_506 => false, 1_507 => true, 2_506 => true, 2_507 => false, 'null' => false]],
            '> the largest integer B' => ['B', '>', (string)PHP_INT_MAX, '', [1 => false, PHP_INT_MAX => false, 'null' => false]],
            '<= more GB than an integer holds' => ['GB', '<=', '99999999999999', '', [1 => true, PHP_INT_MAX => true, 'null' => false]],
            '>= more GB than an integer holds' => ['GB', '>=', '99999999999999', '', [1 => false, PHP_INT_MAX => false, 'null' => false]],
            '>= 1e19 B' => ['B', '>=', '1e19', '', [1 => false, PHP_INT_MAX => false, 'null' => false]],
            'empty B' => ['B', 'empty', '', '', [0 => false, 1_024 => false, 'null' => true]],
            'not empty B' => ['B', 'notempty', '', '', [0 => true, 1_024 => true, 'null' => false]],
        ];
    }
}
