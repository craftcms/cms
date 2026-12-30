<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\conditions\rules;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\conditions\ElementCondition;
use craft\elements\conditions\LanguageConditionRule;
use craft\elements\Entry;
use craft\models\Site;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;

/**
 * Unit tests for LanguageConditionRule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class LanguageConditionRuleTest extends TestCase
{
    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
        ];
    }

    #[DataProvider('unusedLanguageDataProvider')]
    public function testUnusedLanguageMatchesNothing(string $operator, callable $values): void
    {
        $entry = Entry::find()->status(null)->one();
        self::assertNotNull($entry);

        /** @var ElementCondition $condition */
        $condition = Craft::$app->getConditions()->createCondition([
            'class' => ElementCondition::class,
            'elementType' => Entry::class,
            'conditionRules' => [
                [
                    'class' => LanguageConditionRule::class,
                    'operator' => $operator,
                    'values' => $values(),
                ],
            ],
        ]);
        self::assertCount(1, $condition->getConditionRules());

        $query = Entry::find()->status(null);
        $condition->modifyQuery($query);

        self::assertSame(0, (int)$query->count());
        self::assertFalse($condition->matchElement($entry));
    }

    #[DataProvider('operatorDataProvider')]
    public function testNoLanguagesFiltersNothing(string $operator): void
    {
        $entry = Entry::find()->status(null)->one();
        self::assertNotNull($entry);

        /** @var ElementCondition $condition */
        $condition = Craft::$app->getConditions()->createCondition([
            'class' => ElementCondition::class,
            'elementType' => Entry::class,
            'conditionRules' => [
                [
                    'class' => LanguageConditionRule::class,
                    'operator' => $operator,
                    'values' => [],
                ],
            ],
        ]);
        self::assertCount(1, $condition->getConditionRules());

        $query = Entry::find()->status(null);
        $condition->modifyQuery($query);

        self::assertGreaterThan(0, (int)$query->count());
        self::assertSame((int)Entry::find()->status(null)->count(), (int)$query->count());
        self::assertTrue($condition->matchElement($entry));
    }

    /**
     * The language code for Odia is also a query operator.
     */
    public function testOdia(): void
    {
        $site = Craft::$app->getSites()->getPrimarySite();
        $language = $site->getLanguage(false);
        $site->setLanguage('or');

        try {
            $query = Entry::find();
            (new LanguageConditionRule(['operator' => 'in', 'values' => ['or']]))->modifyQuery($query);
            self::assertSame([$site->id], $query->siteId);

            $query = Entry::find();
            (new LanguageConditionRule(['operator' => 'ni', 'values' => ['or']]))->modifyQuery($query);
            self::assertNotContains($site->id, $query->siteId);
        } finally {
            $site->setLanguage($language);
        }
    }

    public static function operatorDataProvider(): array
    {
        return [
            'in' => ['in'],
            'not in' => ['ni'],
        ];
    }

    public static function unusedLanguageDataProvider(): array
    {
        return [
            'unused language' => ['in', fn (): array => ['xx-XX']],
            'excluding every site language' => ['ni', fn (): array => array_values(array_unique(array_map(
                fn (Site $site) => $site->language,
                Craft::$app->getSites()->getAllSites(),
            )))],
        ];
    }
}
