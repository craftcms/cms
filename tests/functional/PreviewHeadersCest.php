<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\functional;

use Codeception\Example;
use Craft;
use FunctionalTester;

/**
 * Tests the cache and robots headers sent for front-end requests with preview params.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
class PreviewHeadersCest
{
    /**
     * @dataProvider previewParamDataProvider
     */
    public function testValidPreviewParamIsNotCached(FunctionalTester $I, Example $example)
    {
        $value = Craft::$app->getSecurity()->hashData('preview');
        $I->amOnPage("/?{$example['param']}=" . urlencode($value));
        $I->assertSame('no-cache, no-store, must-revalidate', $I->grabResponseHeader('Cache-Control'));
        $I->assertSame('none', $I->grabResponseHeader('X-Robots-Tag'));
    }

    /**
     * @dataProvider previewParamDataProvider
     */
    public function testInvalidPreviewParamIsCacheable(FunctionalTester $I, Example $example)
    {
        $I->amOnPage("/?{$example['param']}=junk");
        $I->assertStringNotContainsString('no-cache', (string)$I->grabResponseHeader('Cache-Control'));
        $I->assertSame('none', $I->grabResponseHeader('X-Robots-Tag'));
    }

    protected function previewParamDataProvider(): array
    {
        return [
            ['param' => 'x-craft-preview'],
            ['param' => 'x-craft-live-preview'],
        ];
    }
}
