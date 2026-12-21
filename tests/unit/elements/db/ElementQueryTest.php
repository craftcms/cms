<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\elements\db;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Query;
use craft\elements\Entry;
use craft\test\TestCase;
use yii\base\NotSupportedException;
use yii\db\Expression;

/**
 * Unit tests for ElementQuery
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.6.11
 */
class ElementQueryTest extends TestCase
{
    #[DataProvider('relatedToDataProvider')]
    public function testAndRelatedTo(array|false $expected, mixed $relatedToParam, mixed $andRelatedToParam): void
    {
        if ($expected === false) {
            self::expectException(NotSupportedException::class);
        }

        $query = Entry::find()
            ->relatedTo($relatedToParam)
            ->andRelatedTo($andRelatedToParam);

        self::assertEquals($expected, $query->relatedTo);
    }

    #[DataProvider('normalizeOrderByDataProvider')]
    public function testNormalizeOrderBy(array $expected, mixed $columns): void
    {
        $query = Entry::find();
        self::assertSame($expected, $this->invokeMethod($query, 'normalizeOrderBy', [$columns]));
    }

    public function testScoreOrderUsesIntegerPositions(): void
    {
        $query = Entry::find()->orderBy('score');
        $query->query = new Query();
        $query->subQuery = new Query();
        $this->setInaccessibleProperty($query, '_searchResults', array_fill_keys(
            array_map(fn (int $i): string => sprintf('%s-1', $i + 100), range(0, 11)),
            1,
        ));

        $this->invokeMethod($query, '_applyOrderByParams', [Craft::$app->getDb()]);

        $expression = $query->query->orderBy['score'];
        self::assertInstanceOf(Expression::class, $expression);
        self::assertStringContainsString(' THEN 0 WHEN ', $expression->expression);
        self::assertStringContainsString(' THEN 11 ELSE 12 END', $expression->expression);
        self::assertCount(24, $expression->params);
        foreach ($expression->params as $name => $value) {
            self::assertMatchesRegularExpression('/^:(elementId|siteId)_/', $name);
        }
    }

    public static function relatedToDataProvider(): array
    {
        return [
            [false, ['or', ['targetElement' => 1], ['targetElement' => 2]], 3],
            [['or', 1, 2], null, ['or', 1, 2]],
            [['and', ['field' => null, 'sourceSite' => null, 'element' => ['or', 1]], ['field' => null, 'sourceSite' => null, 'element' => ['or', 1, 2]]], ['or', 1], [1, 2]],
        ];
    }

    public static function normalizeOrderByDataProvider(): array
    {
        return [
            [['score' => SORT_DESC], 'score'],
            [['score' => SORT_DESC], ' score '],
            [['score' => SORT_ASC], 'score asc'],
            [['score' => SORT_ASC], ' score asc '],
            [['foo' => SORT_ASC, 'score' => SORT_DESC, 'bar' => SORT_ASC], 'foo, score, bar'],
            [['foo' => SORT_DESC, 'score' => SORT_ASC, 'bar' => SORT_DESC], 'foo desc, score asc, bar desc'],
        ];
    }
}
