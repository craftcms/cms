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
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\test\TestCase;
use crafttests\fixtures\AssetFixture;
use crafttests\fixtures\SitesFixture;
use UnitTester;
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
    protected UnitTester $tester;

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

    /**
     * Field handles that collide with one of the query’s own properties (e.g. `where`) shouldn’t be
     * treated as criteria attributes, or internal query state gets exposed as though it were field criteria.
     */
    public function testCriteriaAttributesSkipQueryPropertyCollisions(): void
    {
        $query = Entry::find();
        $query->attachBehavior('customFields', new CollidingCustomFieldBehavior());

        $attributes = $query->criteriaAttributes();

        self::assertNotContains('where', $attributes);
        self::assertContains('myFieldHandle', $attributes);
    }

    /**
     * @see testCriteriaAttributesSkipQueryPropertyCollisions()
     */
    public function testGetCriteriaDoesntLeakQueryState(): void
    {
        $query = Entry::find();
        $query->attachBehavior('customFields', new CollidingCustomFieldBehavior());
        $query->andWhere(['elements.id' => [1, 2, 3]]);

        self::assertArrayNotHasKey('where', $query->getCriteria());
    }

    /**
     * @return array
     */
    public function testUniquePreferSites(): void
    {
        $db = Craft::$app->getDb();
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $assetIds = Asset::find()
            ->site('*')
            ->unique()
            ->filename(['shinybrad.png', 'shinybrad2.png'])
            ->orderBy(['elements.id' => SORT_ASC])
            ->ids();
        self::assertCount(2, $assetIds);
        [$assetA, $assetB] = $assetIds;
        self::assertEqualsCanonicalizing(
            Craft::$app->getSites()->getAllSiteIds(),
            Asset::find()->id($assetB)->site('*')->select('elements_sites.siteId')->column(),
        );

        // Asset B: missing from site 1001, and its site 1000 row won't match the title
        // filter below, so the only rows left are for the primary site and site 1002
        $db->createCommand()->delete(Table::ELEMENTS_SITES, ['elementId' => $assetB, 'siteId' => 1001])->execute();
        $db->createCommand()->update(Table::ELEMENTS_SITES, ['title' => 'Excluded'], ['elementId' => $assetB, 'siteId' => 1000])->execute();
        $fallbackSiteId = (int)(new Query())
            ->select('siteId')
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $assetB, 'siteId' => [$primarySiteId, 1002]])
            ->orderBy(['id' => SORT_ASC])
            ->scalar();

        $query = fn (): \craft\elements\db\AssetQuery => Asset::find()
            ->id($assetIds)
            ->site('*')
            ->unique()
            ->preferSites([1001, 'testSite1'])
            ->orderBy(['elements.id' => SORT_ASC])
            ->title('not Excluded');

        $sitesById = fn (array $assets): array => array_map(fn (Asset $asset): array => [$asset->id, $asset->siteId], $assets);

        self::assertSame([[$assetA, 1001], [$assetB, $fallbackSiteId]], $sitesById($query()->all()));
        self::assertSame(2, (int)$query()->count());
        // limit and offset apply to unique elements, after each one's site is chosen
        self::assertSame([[$assetA, 1001]], $sitesById($query()->limit(1)->all()));
        self::assertSame([[$assetB, $fallbackSiteId]], $sitesById($query()->offset(1)->limit(1)->all()));
        // without the title filter, asset B's site 1000 row is preferred again
        self::assertSame([[$assetA, 1001], [$assetB, 1000]], $sitesById($query()->title(null)->all()));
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
