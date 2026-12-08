<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\functional;

use Craft;
use craft\elements\User;
use FunctionalTester;

/**
 * Tests that template routes only get their variables from the route, not the query string.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class TemplateRouteVariablesCest
{
    /**
     * @param FunctionalTester $I
     */
    public function testSiteTemplatePathStillRenders(FunctionalTester $I)
    {
        $I->amOnPage('/route-variables');
        $I->seeResponseCodeIs(200);
        $I->seeInSource('name=unset|');
    }

    /**
     * @param FunctionalTester $I
     */
    public function testQueryStringCannotSetSiteTemplateVariables(FunctionalTester $I)
    {
        $I->amOnPage('/route-variables?' . http_build_query([
            'variables' => [
                'name' => 'injected-name',
                'siteUrl' => 'https://injected.test/',
            ],
        ]));
        $I->seeResponseCodeIs(200);
        $I->seeInSource('name=unset|');
        $I->dontSeeInSource('injected-name');
        $I->dontSeeInSource('https://injected.test/');
    }

    /**
     * @param FunctionalTester $I
     */
    public function testQueryStringCannotSetCpTemplateVariables(FunctionalTester $I)
    {
        $I->amLoggedInAs(User::find()->admin()->one());
        $cpTrigger = Craft::$app->getConfig()->getGeneral()->cpTrigger;

        $I->amOnPage("/$cpTrigger/settings?" . http_build_query([
            'variables' => ['sidebar' => 'injected-sidebar-marker'],
        ]));
        $I->seeResponseCodeIs(200);
        $I->dontSeeInSource('injected-sidebar-marker');
    }
}
