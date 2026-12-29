<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

declare(strict_types=1);

namespace crafttests\unit\controllers;

use Craft;
use craft\controllers\AssetsController;
use craft\test\TestCase;
use CraftCms\Cms\Asset\Elements\Asset;
use crafttests\fixtures\AssetFixture;
use Illuminate\Http\Request as HttpRequest;
use UnitTester;
use yii\web\MethodNotAllowedHttpException;

/**
 * Unit tests for the legacy AssetsController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 6.0.0
 */
class AssetsControllerTest extends TestCase
{
    protected UnitTester $tester;

    private mixed $originalRequest = null;

    public function _fixtures(): array
    {
        return [
            'assets' => [
                'class' => AssetFixture::class,
            ],
        ];
    }

    public function testSaveAssetRejectsGetRequests(): void
    {
        $asset = Asset::find()->filename('shinybrad.png')->one();
        $originalTitle = $asset->title;

        $httpRequest = new HttpRequest();
        $httpRequest->setMethod('GET');
        app()->instance('request', $httpRequest);

        $request = Craft::$app->getRequest();
        $request->setQueryParams([
            'assetId' => $asset->id,
            'title' => 'Changed by GET',
        ]);
        $request->setBodyParams([]);

        $controller = new AssetsController('assets', Craft::$app);

        try {
            $controller->actionSaveAsset();
            $this->fail('assets/save-asset accepted a GET request.');
        } catch (MethodNotAllowedHttpException) {
        }

        $this->assertSame($originalTitle, Asset::find()->id($asset->id)->one()->title);
    }

    protected function _before(): void
    {
        parent::_before();

        $this->originalRequest = app('request');
    }

    protected function _after(): void
    {
        app()->instance('request', $this->originalRequest);

        parent::_after();
    }
}
