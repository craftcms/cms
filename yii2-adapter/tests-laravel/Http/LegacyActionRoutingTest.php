<?php

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Middleware\HandleActionRequest;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateRoots;
use CraftCms\Yii2Adapter\Http\CaptureOriginalActionRequestUri;
use Illuminate\Http\Request as IlluminateRequest;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\File;
use yii\base\Module;
use yii\web\Controller;

it('routes plugin default controller action shorthand', function(): void {
    Craft::$app->setModule('test-plugin', [
        'class' => Module::class,
        'controllerMap' => [
            'default' => TestPluginDefaultController::class,
        ],
    ]);

    $response = Craft::$app->runAction('test-plugin/ping');

    expect($response->data)->toBe('pong');
});

it('accepts null responses from plugin default controller action shorthand', function(): void {
    Craft::$app->setModule('test-plugin', [
        'class' => Module::class,
        'controllerMap' => [
            'default' => TestPluginDefaultController::class,
        ],
    ]);

    $response = Craft::$app->runAction('test-plugin/null');

    expect($response)->toBeNull();
});

it('ignores the X-Rewrite-Url header', function(): void {
    $request = IlluminateRequest::create('/foo/bar', 'GET', server: [
        'HTTP_X_REWRITE_URL' => '/actions/users/session-info',
    ]);
    app()->instance('request', $request);

    $yiiRequest = Craft::createObject(\craft\helpers\App::webRequestConfig());

    expect($yiiRequest->getUrl())->toBe('/foo/bar')
        ->and($yiiRequest->getFullPath())->toBe('foo/bar')
        ->and($yiiRequest->getIsActionRequest())->toBeFalse();
});

it('ignores an action param in the body of GET and HEAD requests', function(string $method, string $contentType, string $content): void {
    $request = IlluminateRequest::create('/foo/bar', $method, server: ['CONTENT_TYPE' => $contentType], content: $content);
    app()->instance('request', $request);

    $yiiRequest = Craft::createObject(\craft\helpers\App::webRequestConfig());

    expect($yiiRequest->getBodyParam('action'))->toBe('users/session-info')
        ->and($yiiRequest->getIsActionRequest())->toBeFalse();
})->with(['GET', 'HEAD'])->with([
    'JSON:API' => ['application/vnd.api+json', '{"action":"users/session-info"}'],
    'plain text' => ['text/plain', 'action=users/session-info'],
]);

it('preserves the original URI for legacy action param requests', function(): void {
    $request = IlluminateRequest::create('/contact?site=en', 'POST', [
        'action' => 'test-plugin/fail',
        'foo' => 'bar',
    ]);

    app()->instance('request', $request);

    app(CaptureOriginalActionRequestUri::class)->handle($request, function(IlluminateRequest $request): void {
        app(HandleActionRequest::class)->handle($request, function(IlluminateRequest $request): void {
            expect($request->getRequestUri())->toBe('/actions/test-plugin/fail')
                ->and($request->attributes->get(CaptureOriginalActionRequestUri::ORIGINAL_ACTION_REQUEST_URI))->toBe('/contact?site=en');

            app()->instance('request', $request);

            $yiiRequest = Craft::createObject(\craft\helpers\App::webRequestConfig());

            expect($yiiRequest->getFullPath())->toBe('contact')
                ->and($yiiRequest->getIsActionRequest())->toBeTrue()
                ->and($yiiRequest->getActionSegments())->toBe(['test-plugin', 'fail']);
        });
    });
});

it('does not override the URI for direct legacy action route requests', function(): void {
    $request = IlluminateRequest::create('/actions/test-plugin/fail', 'POST', [
        'foo' => 'bar',
    ]);

    app(CaptureOriginalActionRequestUri::class)->handle($request, function(IlluminateRequest $request): void {
        expect($request->getRequestUri())->toBe('/actions/test-plugin/fail')
            ->and($request->attributes->has(CaptureOriginalActionRequestUri::ORIGINAL_ACTION_REQUEST_URI))->toBeFalse();
    });
});

it('starts the session for legacy control panel actions', function(): void {
    $router = app(Router::class);
    $route = $router->getRoutes()->getByName('craft.cp.legacy.action');

    expect($router->gatherRouteMiddleware($route))
        ->toContain(StartSession::class);
});

it('renders template routes from legacy url rules', function(): void {
    $templateRoot = sys_get_temp_dir() . '/craft-legacy-template-route-test-' . uniqid();

    File::ensureDirectoryExists($templateRoot);
    File::put($templateRoot . '/_index.twig', 'Example template route');

    app(TemplateRoots::class)->register(TemplateMode::Cp, 'example-plugin', $templateRoot);

    TemplateMode::set(TemplateMode::Cp);
    app()->instance('request', IlluminateRequest::create('/' . Cms::config()->routing->cpTrigger . '/example-plugin'));

    try {
        $response = Craft::$app->runAction('templates/render', [
            'template' => 'example-plugin/_index',
        ]);

        expect($response->getIlluminateResponse()->getContent())->toBe('Example template route');
    } finally {
        File::deleteDirectory($templateRoot);
    }
});

class TestPluginDefaultController extends Controller
{
    #[Override]
    public $enableCsrfValidation = false;

    public function actionPing(): string
    {
        return 'pong';
    }

    public function actionNull(): null
    {
        return null;
    }
}
