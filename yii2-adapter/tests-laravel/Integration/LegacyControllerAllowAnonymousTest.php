<?php

declare(strict_types=1);

use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Override;
use yii\base\Module;

uses(DatabaseTestCase::class);

beforeEach(function (): void {
    Craft::$app->setModule('test-plugin', [
        'class' => Module::class,
        'controllerMap' => [
            'late-bool' => LateBoolAllowAnonymousTestController::class,
        ],
    ]);
});

// A bool assigned to $allowAnonymous after init() works like the bool would have from the start
// (https://github.com/craftcms/cms/issues/21977)
it('allows guests when allowAnonymous is set to true after init()', function (): void {
    LateBoolAllowAnonymousTestController::$allowAnonymousAfterInit = true;
    $this->get('/actions/test-plugin/late-bool/foo')->assertOk()->assertSee('ran foo');
});

it('forbids guests when allowAnonymous is set to false after init()', function (): void {
    LateBoolAllowAnonymousTestController::$allowAnonymousAfterInit = false;
    $this->get('/actions/test-plugin/late-bool/foo')->assertForbidden();
});

class LateBoolAllowAnonymousTestController extends \craft\web\Controller
{
    public static bool $allowAnonymousAfterInit;
    #[Override]
    protected array|bool|int $allowAnonymous = ['foo'];

    public function beforeAction($action): bool
    {
        $this->allowAnonymous = self::$allowAnonymousAfterInit;
        return parent::beforeAction($action);
    }

    public function actionFoo(): string
    {
        return 'ran foo';
    }
}
