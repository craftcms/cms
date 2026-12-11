<?php

namespace myprojecttests;

use FunctionalTester;

class ExampleFunctionalCest
{
    public function testCraftEdition(FunctionalTester $I): void
    {
        $I->amOnPage('?p=/');
        $I->seeResponseCodeIs(200);
    }
}
