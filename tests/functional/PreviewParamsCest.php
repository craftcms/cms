<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\functional;

use Craft;
use FunctionalTester;

/**
 * Tests redirects for preview params without a token.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class PreviewParamsCest
{
    public function _before(FunctionalTester $I): void
    {
        $I->stopFollowingRedirects();
    }

    public function testRedirectRemovesOnlyPreviewParams(FunctionalTester $I): void
    {
        $I->amOnPage('/some-page?name=Hello%20World&x-craft-preview=foo&tags[]=a%2Bb&x-craft-live-preview[]=bar&signature=a.b%2Fc');
        $I->seeResponseCodeIs(301);
        $I->assertSame(
            '/some-page?name=Hello%20World&tags[]=a%2Bb&signature=a.b%2Fc',
            Craft::$app->getResponse()->getHeaders()->get('location'),
        );
    }

    public function testRedirectKeepsEmptySegments(FunctionalTester $I): void
    {
        $I->amOnPage('/some-page?name=Hello%20World&&signature=a.b%2Fc&x-craft-preview=1&');
        $I->seeResponseCodeIs(301);
        $I->assertSame(
            '/some-page?name=Hello%20World&&signature=a.b%2Fc&',
            Craft::$app->getResponse()->getHeaders()->get('location'),
        );
    }

    /**
     * Names that PHP reads as a preview param are removed, so the redirect can't point back to itself.
     */
    public function testRedirectRemovesParamsPhpNormalizes(FunctionalTester $I): void
    {
        foreach (['%20x-craft-preview=1', 'x-craft-live-preview%00suffix=1', 'x-craft-preview[a]=1'] as $param) {
            $I->amOnPage("/some-page?foo=bar&$param");
            $I->seeResponseCodeIs(301);
            $I->assertSame('/some-page?foo=bar', Craft::$app->getResponse()->getHeaders()->get('location'));
        }
    }

    public function testRedirectWithoutOtherParams(FunctionalTester $I): void
    {
        $I->amOnPage('/some-page?x-craft-live-preview=foo');
        $I->seeResponseCodeIs(301);
        $I->assertSame('/some-page', Craft::$app->getResponse()->getHeaders()->get('location'));
    }
}
