<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\conditions\rules;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\Address;
use craft\elements\conditions\addresses\AdministrativeAreaConditionRule;
use craft\elements\User;
use craft\test\TestCase;

/**
 * Unit tests for AdministrativeAreaConditionRule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
class AdministrativeAreaConditionRuleTest extends TestCase
{
    public function testLegacyGbCountyNames(): void
    {
        /** @var AdministrativeAreaConditionRule $rule */
        $rule = Craft::$app->getConditions()->createConditionRule([
            'class' => AdministrativeAreaConditionRule::class,
            'condition' => Address::createCondition(),
            'operator' => 'in',
            'values' => ['Surrey', 'Durham, County', 'Custom'],
            'countryCode' => 'GB',
        ]);
        self::assertSame(['SRY', 'DUR', 'Custom'], $rule->getValues());
        self::assertTrue($rule->matchElement(new Address(['countryCode' => 'GB', 'administrativeArea' => 'SRY'])));
        // selected codes keep their labels
        self::assertStringContainsString('>Surrey<', $rule->getHtml());

        // other countries' values are left alone
        /** @var AdministrativeAreaConditionRule $rule */
        $rule = Craft::$app->getConditions()->createConditionRule([
            'class' => AdministrativeAreaConditionRule::class,
            'condition' => Address::createCondition(),
            'values' => ['Surrey'],
            'countryCode' => 'US',
        ]);
        self::assertSame(['Surrey'], $rule->getValues());
    }

    public function testBlankCountryKeepsCustomAreas(): void
    {
        $rule = new AdministrativeAreaConditionRule(['countryCode' => '', 'values' => ['Custom region']]);
        self::assertStringContainsString('Custom region', $rule->getHtml());
    }

    #[DataProvider('oregonDataProvider')]
    public function testOregon(array $expected, string $operator, array $values): void
    {
        $user = User::find()->one();
        $ids = [];
        foreach (['CA', 'OR', 'WA'] as $administrativeArea) {
            $address = new Address([
                'owner' => $user,
                'title' => $administrativeArea,
                'countryCode' => 'US',
                'administrativeArea' => $administrativeArea,
            ]);
            self::assertTrue(Craft::$app->getElements()->saveElement($address));
            $ids[] = $address->id;
        }

        $rule = new AdministrativeAreaConditionRule(['operator' => $operator, 'values' => $values]);
        $query = Address::find()->id($ids)->orderBy('addresses.administrativeArea');
        $addresses = $query->collect();
        $rule->modifyQuery($query);

        self::assertSame($expected, $query->collect()->pluck('administrativeArea')->all());
        self::assertSame($expected, $addresses->filter($rule->matchElement(...))->pluck('administrativeArea')->values()->all());
    }

    public static function oregonDataProvider(): array
    {
        return [
            'only value' => [['OR'], 'in', ['OR']],
            'first value' => [['CA', 'OR'], 'in', ['OR', 'CA']],
            'last value' => [['CA', 'OR'], 'in', ['CA', 'OR']],
            'negated' => [['CA', 'WA'], 'ni', ['OR']],
        ];
    }
}
