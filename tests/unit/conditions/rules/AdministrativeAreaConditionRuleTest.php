<?php

declare(strict_types=1);

namespace crafttests\unit\conditions\rules;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\Address;
use craft\elements\conditions\addresses\AdministrativeAreaConditionRule;
use craft\elements\User;
use craft\test\TestCase;

class AdministrativeAreaConditionRuleTest extends TestCase
{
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
