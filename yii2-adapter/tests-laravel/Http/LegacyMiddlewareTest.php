<?php

use craft\helpers\App as CraftApp;
use CraftCms\Cms\Http\Middleware\HandleTemplateRequest;
use CraftCms\Yii2Adapter\Http\HandleYiiSiteRouteFallback;
use CraftCms\Yii2Adapter\Http\LegacyMiddleware;
use CraftCms\Yii2Adapter\Http\NormalizeLegacyPath;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use yii\base\Application;

it('treats legacy web requests as HTTP under the CLI SAPI', function() {
    $request = Craft::createObject(CraftApp::webRequestConfig());

    expect($request->getIsConsoleRequest())->toBeFalse();
});

it('can restore empty strings', function() {
    $_POST = [
        'foo' => '',
    ];

    $request = Request::create(
        uri: '/',
        method: 'POST',
        parameters: [
            'foo' => '',
        ]
    );

    expect($request->get('foo'))->toBe('');

    (new ConvertEmptyStringsToNull())
        ->handle($request, function() {
        });

    expect($request->get('foo'))->toBeNull();

    try {
        app(LegacyMiddleware::class)->handle($request, function() {
        });
    } catch (Throwable) {
        // We don't care about exceptions
    }

    expect($request->get('foo'))->toBe('');
});

it('can restore nested empty strings', function() {
    $_POST = [
        'foo' => [
            'bar' => [
                'baz' => '',
            ],
        ],
    ];

    $request = Request::create(
        uri: '/',
        method: 'POST',
        parameters: [
            'foo' => [
                'bar' => [
                    'baz' => '',
                ],
            ],
        ],
    );

    expect($request->get('foo')['bar']['baz'])->toBe('');

    (new ConvertEmptyStringsToNull())->handle($request, function() {
    });

    expect($request->get('foo')['bar']['baz'])->toBeNull();

    try {
        app(LegacyMiddleware::class)->handle($request, function() {
        });
    } catch (Throwable) {
        // We don't care about exceptions
    }

    expect($request->get('foo')['bar']['baz'])->toBe('');
});

it('normalizes legacy path parameters without re-entering the application', function() {
    $request = Request::create('/index.php?p=legacy/path&site=en', 'POST', [
        'foo' => 'bar',
    ]);

    $normalized = app(NormalizeLegacyPath::class)->handle($request, fn(Request $request): Request => $request);

    expect($normalized->path())->toBe('legacy/path')
        ->and($normalized->query('site'))->toBe('en')
        ->and($normalized->query('p'))->toBeNull()
        ->and($normalized->input('foo'))->toBe('bar')
        ->and(request())->toBe($normalized);
});

it('ignores a path parameter in the body of GET and HEAD requests', function(string $method) {
    $request = Request::create('/index.php', $method, server: ['CONTENT_TYPE' => 'application/json'], content: '{"p":"legacy/path"}');

    $normalized = app(NormalizeLegacyPath::class)->handle($request, fn(Request $request): Request => $request);

    expect($request->input('p'))->toBe('legacy/path')
        ->and($normalized)->toBe($request)
        ->and($normalized->path())->toBe('index.php');
})->with(['GET', 'HEAD']);

it('runs Yii site routes before the public template fallback', function() {
    $middleware = app(Router::class)->getMiddlewareGroups()['craft.web'];
    $templateFallback = array_search(HandleTemplateRequest::class, $middleware, true);
    $yiiFallback = array_search(HandleYiiSiteRouteFallback::class, $middleware, true);

    expect($templateFallback)->toBeInt()
        ->and($yiiFallback)->toBeInt()
        ->and($yiiFallback)->toBeGreaterThan($templateFallback);
});

it('triggers after request callbacks when Laravel terminates a request', function() {
    $called = false;

    Craft::$app->on(Application::EVENT_AFTER_REQUEST, function() use (&$called) {
        $called = true;
    });

    app()->terminate();

    expect($called)->toBeTrue();
});

it('does not trigger after request callbacks twice after a legacy request', function() {
    $calls = 0;

    Craft::$app->on(Application::EVENT_AFTER_REQUEST, function() use (&$calls) {
        $calls++;
    });

    Craft::$app->state = Application::STATE_AFTER_REQUEST;
    Craft::$app->trigger(Application::EVENT_AFTER_REQUEST);
    app()->terminate();

    expect($calls)->toBe(1);
});

it('triggers after request callbacks after each queued job', function() {
    $calls = [];

    Craft::$app->onAfterRequest(function() use (&$calls) {
        $calls[] = 'first';
    });
    Event::dispatch(new JobAttempted('database', Mockery::mock(Job::class)));

    Craft::$app->onAfterRequest(function() use (&$calls) {
        $calls[] = 'second';
    });

    expect($calls)->toBe(['first']);

    Event::dispatch(new JobAttempted('database', Mockery::mock(Job::class)));

    expect($calls)->toBe(['first', 'second']);
});

it('fires the after request event once a worker ends, not after each job', function() {
    $calls = 0;

    Craft::$app->on(Application::EVENT_AFTER_REQUEST, function() use (&$calls) {
        $calls++;
    });
    Event::dispatch(new JobAttempted('database', Mockery::mock(Job::class)));
    Event::dispatch(new JobAttempted('database', Mockery::mock(Job::class)));

    expect($calls)->toBe(0);

    app()->terminate();

    expect($calls)->toBe(1);
});

it('leaves after request callbacks to the request when a job runs synchronously', function() {
    $called = false;

    Craft::$app->onAfterRequest(function() use (&$called) {
        $called = true;
    });
    Event::dispatch(new JobAttempted('sync', Mockery::mock(Job::class)));

    expect($called)->toBeFalse();

    app()->terminate();

    expect($called)->toBeTrue();
});
