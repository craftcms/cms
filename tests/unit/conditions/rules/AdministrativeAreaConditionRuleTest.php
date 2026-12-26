<?php

declare(strict_types=1);

namespace crafttests\unit\conditions\rules;

use craft\elements\conditions\addresses\AdministrativeAreaConditionRule;
use craft\test\TestCase;

class AdministrativeAreaConditionRuleTest extends TestCase
{
    public function testBlankCountryKeepsCustomAreas(): void
    {
        $rule = new AdministrativeAreaConditionRule(['countryCode' => '', 'values' => ['Custom region']]);
        self::assertStringContainsString('Custom region', $rule->getHtml());
    }
}
