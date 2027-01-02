<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\SessionAuth;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Deprecator\Deprecator;
use CraftCms\Cms\Deprecator\Models\DeprecationError;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Http\Controllers\PreviewController;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Octane;
use Laravel\Octane\Testing\Fakes\FakeClient;
use Laravel\Octane\Testing\Fakes\FakeWorker;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

/**
 * Serves the requests one after another from a single Octane worker booted with the test's application.
 *
 * @param  list<Request>  $requests
 * @return list<Response>
 */
function serveFromOctaneWorker(array $requests): array
{
    $factory = new class(app()) extends ApplicationFactory
    {
        public function __construct(private readonly Application $app) {}

        /**
         * @param  array<string, mixed>  $initialInstances
         */
        public function createApplication(array $initialInstances = []): Application
        {
            foreach ($initialInstances as $abstract => $instance) {
                $this->app->instance($abstract, $instance);
            }

            return $this->app;
        }
    };

    $worker = new FakeWorker($factory, $client = new FakeClient($requests));
    $worker->boot();

    try {
        $worker->run();
    } finally {
        // Octane leaves services pointing at the last request's flushed sandbox until the next request replaces it.
        $event = new RequestReceived(app(), app(), app('request'));

        foreach (Octane::prepareApplicationForNextOperation() as $listener) {
            app($listener)->handle($event);
        }
    }

    expect($client->errors)->toBe([]);

    return $client->responses;
}

it('does not show a previewed draft to later requests', function (): void {
    $entry = Entry::factory()->create();

    actingAs(User::find()->one());
    SessionAuth::authorize("previewElement:$entry->id");

    $token = postJson(action([PreviewController::class, 'createToken']), [
        'elementType' => EntryElement::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $entry->id,
    ])->json('token');

    Route::get('/octane-preview', fn () => Elements::getElementById($entry->id, EntryElement::class)?->previewing
        ? 'previewing'
        : 'live');

    $responses = serveFromOctaneWorker([
        Request::create("/octane-preview?token=$token"),
        Request::create('/octane-preview'),
    ]);

    expect($responses[0]->getContent())->toBe('previewing')
        ->and($responses[1]->getContent())->toBe('live');
});

it('does not give later requests the previous site’s CRAFT_SITE env vars', function (): void {
    Site::factory()->create(['handle' => 'secondSite']);

    $siteEnvVars = fn () => Env::get('CRAFT_SITE', 'none').' '.Env::get('CRAFT_SITE_UPPER', 'none');
    $cpUrl = '/'.Cms::config()->routing->cpTrigger.'/octane-site-env';
    Route::get('/octane-site-env', $siteEnvVars);
    Route::get($cpUrl, $siteEnvVars);

    $responses = serveFromOctaneWorker([
        Request::create('/octane-site-env', server: ['HTTP_X_CRAFT_SITE' => 'secondSite']),
        Request::create($cpUrl),
    ]);

    expect($responses[0]->getContent())->toBe('secondSite SECOND_SITE')
        ->and($responses[1]->getContent())->toBe('none none');
});

it('includes the legacy asset bundles on every control panel page', function (): void {
    $loginUrl = '/'.Cms::config()->routing->cpTrigger.'/login';

    $responses = serveFromOctaneWorker([
        Request::create($loginUrl),
        Request::create($loginUrl),
    ]);

    foreach ($responses as $response) {
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toContain('Craft.registeredAssetBundles');
    }
});

it('drops cache headers set before an exception on every request', function (): void {
    Route::middleware(['web', 'craft'])->get('/octane-error', function (): void {
        ResponseHeaders::setCache(3600);
        ResponseHeaders::add('X-Test', 'value');

        abort(500);
    });

    $responses = serveFromOctaneWorker([
        Request::create('/octane-error'),
        Request::create('/octane-error'),
    ]);

    foreach ($responses as $response) {
        expect($response->getStatusCode())->toBe(500)
            ->and($response->headers->has('X-Test'))->toBeFalse()
            ->and($response->headers->hasCacheControlDirective('public'))->toBeFalse();
    }
});

it('gives later requests the worker’s starting memory limit', function (): void {
    $startingMemoryLimit = ini_get('memory_limit');

    Route::get('/octane-raise-memory-limit', function (): string|false {
        ini_set('memory_limit', '5000M');

        return ini_get('memory_limit');
    });
    Route::get('/octane-memory-limit', fn () => ini_get('memory_limit'));

    $responses = serveFromOctaneWorker([
        Request::create('/octane-raise-memory-limit'),
        Request::create('/octane-memory-limit'),
    ]);

    expect($responses[0]->getContent())->toBe('5000M')
        ->and($responses[1]->getContent())->toBe($startingMemoryLimit);
});

it('stores the deprecation warnings each request logs', function (): void {
    Deprecator::$logTarget = 'db';
    Deprecator::$throwExceptions = false;

    Route::get('/octane-deprecation', function (): string {
        trigger_deprecation('twig/twig', '3.0', 'Octane deprecation warning.');

        return 'ok';
    });

    serveFromOctaneWorker([
        Request::create('/octane-deprecation'),
    ]);

    expect(DeprecationError::query()->where('message', 'Since twig/twig 3.0: Octane deprecation warning.')->exists())->toBeTrue();
});
