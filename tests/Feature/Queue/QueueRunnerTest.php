<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Middleware\RunQueue;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Support\Facades\Template;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

use function CraftCms\Cms\cp_url;

beforeEach(function () {
    Cms::config()->queue->runAutomatically(true);
    $this->queue = $this->mock(Queue::class);
    $this->queue->allows('size')->andReturn(1)->byDefault();
    Route::middleware(['craft', 'craft.web'])->get('page', fn (): string => '<html><body>Page</body></html>');
});

it('injects one script before the closing body tag when jobs are waiting', function () {
    $progress = app(JobProgress::class);
    $progress->failed('failed-job', 'Failed job', 'Boom');
    $progress->queued('pending-job', 'Pending job');

    $response = $this->get('/page')->assertOk()
        ->assertSeeInOrder(['Page', '<script', 'XMLHttpRequest', 'queue\\/run', '</script>', '</body>'], false);

    expect(substr_count($response->getContent(), 'queue\\/run'))->toBe(1);
});

it('does not inject the script when automatic running is disabled', function () {
    Cms::config()->queue->runAutomatically(false);
    $this->get('/page')->assertOk()->assertDontSee('<script', false);
});

it('does not inject the script when jobs are running', function () {
    app(JobProgress::class)->processing('running-job');
    $this->get('/page')->assertOk()->assertDontSee('<script', false);
});

it('does not inject the script when the queue is empty', function () {
    $this->queue->allows('size')->andReturn(0);
    $this->get('/page')->assertOk()->assertDontSee('<script', false);
});

it('keeps the page when the queue check fails', function () {
    $this->queue->allows('size')->andThrow(new RuntimeException('Queue unavailable'));
    $this->get('/page')->assertOk()->assertContent('<html><body>Page</body></html>');
});

it('leaves responses alone whose body a header describes', function (string $header, string $value) {
    Route::middleware(['craft', 'craft.web'])->get('described', fn (): ResponseFactory|Response => response('<p>Hi</p>', 200, ['Content-Type' => 'text/html', $header => $value]));
    $this->get('/described')->assertOk()->assertContent('<p>Hi</p>');
})->with([
    'ETag' => ['ETag', '"abc"'],
    'Content-Encoding' => ['Content-Encoding', 'gzip'],
]);

it('leaves Ajax responses alone', function () {
    $this->get('/page', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertDontSee('<script', false);
});

it('leaves errors and bodyless responses alone', function (string $method, int $status) {
    Route::middleware(['craft', 'craft.web'])->get('status', fn (): ResponseFactory|Response => response('', $status, ['Content-Type' => 'text/html']));

    $this->call($method, '/status')->assertStatus($status)->assertContent('');
})->with([
    'HEAD' => ['HEAD', 200],
    '204' => ['GET', 204],
    '205' => ['GET', 205],
    'error' => ['GET', 500],
]);

it('appends the script to XHTML fragments and updates Content-Length', function () {
    Route::middleware(['craft', 'craft.web'])->get('fragment', fn (): ResponseFactory|Response => response('<p>Hi</p>', 200, [
        'Content-Type' => 'Application/XHTML+XML; charset=UTF-8',
        'Content-Length' => '9',
    ]));

    $response = $this->get('/fragment')->assertOk()->assertSee('queue\\/run', false);
    expect($response->getContent())->toEndWith('</script>');
    $response->assertHeader('Content-Length', (string) strlen($response->getContent()));
});

it('does not treat a parameter mentioning HTML as the media type', function () {
    Route::middleware(['craft', 'craft.web'])->get('text', fn (): ResponseFactory|Response => response('Plain', 200, ['Content-Type' => 'text/plain; example="text/html"']));
    $this->get('/text')->assertOk()->assertContent('Plain');
});

describe('templates', function () {
    beforeEach(function () {
        $this->originalTemplatesPath = Aliases::getAll()['@templates'] ?? null;
        $this->templatesPath = sys_get_temp_dir().'/craft-run-queue-test-'.uniqid();
        File::ensureDirectoryExists($this->templatesPath);
        Aliases::set('@templates', $this->templatesPath);
        TemplateMode::set(TemplateMode::Site);
    });

    afterEach(function () {
        File::deleteDirectory($this->templatesPath);
        $this->originalTemplatesPath === null
            ? Aliases::remove('@templates')
            : Aliases::set('@templates', $this->originalTemplatesPath);
    });

    it('leaves responses alone that a template turns into JSON', function () {
        File::put($this->templatesPath.'/feed.twig', '{% header "Content-Type: application/json" %}{"ok": true}');
        Route::middleware(['craft', 'craft.web'])->get('feed', fn () => Template::renderPageTemplate('feed'));

        $this->get('/feed')->assertOk()->assertHeader('Content-Type', 'application/json')->assertContent('{"ok": true}');
    });

    it('injects the script into pages that template routing renders', function () {
        File::put($this->templatesPath.'/fallback.twig', '<html><body>Page</body></html>');
        $this->get('/fallback')->assertOk()->assertSee('queue\\/run', false);
    });
});

it('uses the route matched after a token rewrites the request', function () {
    $token = app(RouteTokens::class)->createToken('page');
    $this->get('/original?'.Cms::config()->routing->tokenParam.'='.$token)->assertOk()->assertSee('queue\\/run', false);
});

it('runs the queue on the control panel login page', function () {
    $this->get(cp_url(CpAuthPath::Login->value))->assertOk()->assertSee('queue\\/run', false);
});

it('leaves unrelated Laravel routes alone', function () {
    Route::middleware('web')->get('app', fn (): string => 'App');
    $this->get('/app')->assertOk()->assertContent('App');
});

it('honors routes that exclude queue middleware', function (string $middleware) {
    Route::middleware(['craft', 'craft.web'])->get('excluded', fn (): string => 'Excluded')->withoutMiddleware($middleware);
    $this->get('/excluded')->assertOk()->assertContent('Excluded');
})->with([RunQueue::class, 'craft.web']);

it('lets a site route opt out of queue injection', function () {
    Route::middleware(['craft', 'craft.web'])->get('opt-out', fn (): string => 'Page')->metadata(['craft.runQueue' => false]);
    $this->get('/opt-out')->assertOk()->assertContent('Page');
});

it('still supports routes that explicitly use the middleware', function () {
    Route::middleware(RunQueue::class)->get('standalone', fn (): string => 'Standalone');
    $this->get('/standalone')->assertOk()->assertSee('queue\\/run', false);
});
