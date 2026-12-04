<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\functional;

use Craft;
use craft\elements\Entry;
use craft\elements\User;
use FunctionalTester;

/**
 * Tests the `preview/create-token` action.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class PreviewCest
{
    private string $token;

    public function _before(FunctionalTester $I): void
    {
        $I->amLoggedInAs(User::find()->admin()->one());
        Craft::$app->getSession()->authorize('previewElement:1');
        $this->token = Craft::$app->getSecurity()->generateRandomString();
        $I->stopFollowingRedirects();
    }

    public function testRedirectToPreviewUrl(FunctionalTester $I): void
    {
        $redirect = "https://headless.test/preview?uri=foo&token=$this->token";
        $this->createToken($I, $this->hashToken(), $redirect);
        $I->seeResponseCodeIs(302);
        $I->assertSame($redirect, Craft::$app->getResponse()->getHeaders()->get('location'));
    }

    public function testRedirectWithoutTokenIsRejected(FunctionalTester $I): void
    {
        $this->createToken($I, null, 'https://example.test/away');
        $I->seeResponseCodeIs(400);
        $this->createToken($I, $this->hashToken(), 'https://example.test/away');
        $I->seeResponseCodeIs(400);
    }

    private function hashToken(): string
    {
        return Craft::$app->getSecurity()->hashData($this->token);
    }

    private function createToken(FunctionalTester $I, ?string $previewToken, ?string $redirect): void
    {
        $cpTrigger = Craft::$app->getConfig()->getGeneral()->cpTrigger;
        $I->amOnPage("/$cpTrigger/actions/preview/create-token?" . http_build_query(array_filter([
            'elementType' => Entry::class,
            'canonicalId' => 1,
            'siteId' => 1,
            'previewToken' => $previewToken,
            'redirect' => $redirect,
        ])));
    }
}
