<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Middleware\RunQueue;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Support\Facades\Template;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->queue = Mockery::mock(Queue::class);
    $this->progressService = Mockery::mock(JobProgress::class);
    $this->middleware = new RunQueue($this->queue, $this->progressService);
    $this->generalConfig = Cms::config();
    $this->templatesPath = sys_get_temp_dir().'/craft-run-queue-test-'.uniqid();
});

afterEach(function () {
    File::deleteDirectory($this->templatesPath);
});

it('does not inject script when queue.runAutomatically is disabled', function () {
    $this->generalConfig->queue->runAutomatically(false);

    $request = Request::create('/');
    $response = new Response('<html><body>Test</body></html>');
    $response->headers->set('Content-Type', 'text/html');

    $result = $this->middleware->handle($request, fn () => $response);

    expect($result->getContent())->not->toContain('<script');
});

it('does not inject script for ajax requests', function () {
    $this->generalConfig->queue->runAutomatically(true);

    $request = Request::create('/');
    $request->headers->set('X-Requested-With', 'XMLHttpRequest');

    $response = new Response('<html><body>Test</body></html>');
    $response->headers->set('Content-Type', 'text/html');

    $result = $this->middleware->handle($request, fn () => $response);

    expect($result->getContent())->not->toContain('<script');
});

it('does not inject script for non-HTML responses', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(false);
    $this->queue->allows('size')->andReturn(1);

    $request = Request::create('/');
    $response = new Response('{"data": "json"}');
    $response->headers->set('Content-Type', 'application/json');

    $result = $this->middleware->handle($request, fn () => $response);

    expect($result->getContent())->not->toContain('<script');
});

it('does not inject script when jobs are already running', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(true);

    $request = Request::create('/');
    $response = new Response('<html><body>Test</body></html>');
    $response->headers->set('Content-Type', 'text/html');

    $result = $this->middleware->handle($request, fn () => $response);

    expect($result->getContent())->not->toContain('<script');
});

it('does not inject script when queue is empty', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(false);
    $this->queue->allows('size')->andReturn(0);

    $request = Request::create('/');
    $response = new Response('<html><body>Test</body></html>');
    $response->headers->set('Content-Type', 'text/html');

    $result = $this->middleware->handle($request, fn () => $response);

    expect($result->getContent())->not->toContain('<script');
});

it('injects queue runner script for HTML responses with waiting jobs', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(false);
    $this->queue->allows('size')->andReturn(5);

    $request = Request::create('/');
    $response = new Response('<html><body>Test</body></html>');
    $response->headers->set('Content-Type', 'text/html');

    $result = $this->middleware->handle($request, fn () => $response);

    expect($result->getContent())
        ->toContain('<script')
        ->toContain('XMLHttpRequest')
        ->toContain('queue\\/run'); // Slashes are escaped in JSON
});

it('injects queue runner script when earlier jobs failed or are waiting', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $progress = app(JobProgress::class);
    $progress->failed('failed-job', 'Failed job', 'Boom');
    $progress->queued('pending-job', 'Pending job');
    $this->queue->allows('size')->andReturn(1);
    $middleware = new RunQueue($this->queue, $progress);

    $response = new Response('<html><body>Test</body></html>');
    $response->headers->set('Content-Type', 'text/html');

    expect($middleware->handle(Request::create('/'), fn () => $response)->getContent())->toContain('<script');
});

it('injects script before closing body tag', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(false);
    $this->queue->allows('size')->andReturn(1);

    $request = Request::create('/');
    $response = new Response('<html><body><p>Content</p></body></html>');
    $response->headers->set('Content-Type', 'text/html');

    $result = $this->middleware->handle($request, fn () => $response);

    $content = $result->getContent();
    $scriptPos = strpos((string) $content, '<script');
    $bodyClosePos = strpos((string) $content, '</body>');

    expect($scriptPos)->toBeLessThan($bodyClosePos);
});

it('appends script if no closing body tag exists', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(false);
    $this->queue->allows('size')->andReturn(1);

    $request = Request::create('/');
    $response = new Response('<html><div>Content</div></html>');
    $response->headers->set('Content-Type', 'text/html');

    $result = $this->middleware->handle($request, fn () => $response);

    expect($result->getContent())
        ->toContain('<script')
        ->toEndWith('</script>');
});

it('handles xhtml content type', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(false);
    $this->queue->allows('size')->andReturn(1);

    $request = Request::create('/');
    $response = new Response('<html><body>Test</body></html>');
    $response->headers->set('Content-Type', 'application/xhtml+xml');

    $result = $this->middleware->handle($request, fn () => $response);

    expect($result->getContent())->toContain('<script');
});

it('does not inject script for error responses', function () {
    $this->generalConfig->queue->runAutomatically(true);

    $request = Request::create('/');
    $response = new Response('<html><body>Error</body></html>', 500);
    $response->headers->set('Content-Type', 'text/html');

    $result = $this->middleware->handle($request, fn () => $response);

    expect($result->getContent())->not->toContain('<script');
});

it('updates an existing Content-Length header', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(false);
    $this->queue->allows('size')->andReturn(1);

    $response = new Response('<html><body>Test</body></html>');
    $response->headers->set('Content-Type', 'text/html');
    $response->headers->set('Content-Length', (string) strlen((string) $response->getContent()));

    $result = $this->middleware->handle(Request::create('/'), fn () => $response);

    expect($result->getContent())->toContain('<script')
        ->and($result->headers->get('Content-Length'))->toBe((string) strlen((string) $result->getContent()));
});

it('does not inject script into responses without a body', function (string $method, int $status) {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(false);
    $this->queue->allows('size')->andReturn(1);

    $response = new Response('<html><body>Test</body></html>', $status);
    $response->headers->set('Content-Type', 'text/html');

    $result = $this->middleware->handle(Request::create('/', $method), fn () => $response);

    expect($result->getContent())->not->toContain('<script');
})->with([
    'HEAD' => ['HEAD', 200],
    '204' => ['GET', 204],
    '205' => ['GET', 205],
]);

it('injects the script once when it runs twice', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->expects('hasReservedJobs')->once()->andReturn(false);
    $this->queue->expects('size')->once()->andReturn(1);

    $response = new Response('<html><body>Test</body></html>');
    $response->headers->set('Content-Type', 'text/html');

    $this->middleware->handle(Request::create('/'), fn () => $response);
    $result = $this->middleware->handle(Request::create('/'), fn () => $response);

    expect(substr_count((string) $result->getContent(), '<script'))->toBe(1);
});

it('injects the script into pages that mention the queue URL', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(false);
    $this->queue->allows('size')->andReturn(1);

    $url = Json::encode(\CraftCms\Cms\action_url('queue/run'));
    $response = new Response("<html><body><script>var config = {$url};</script></body></html>");
    $response->headers->set('Content-Type', 'text/html');

    $result = $this->middleware->handle(Request::create('/'), fn () => $response);

    expect(substr_count((string) $result->getContent(), '<script'))->toBe(2);
});

it('injects the script into pages that mention its marker', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(false);
    $this->queue->allows('size')->andReturn(1);

    $response = new Response('<html><body><code>data-craft-queue-runner</code></body></html>');
    $response->headers->set('Content-Type', 'text/html');

    $result = $this->middleware->handle(Request::create('/'), fn () => $response);

    expect($result->getContent())->toContain('<script');
});

it('leaves responses alone that a template turns into JSON', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(false);
    $this->queue->allows('size')->andReturn(1);
    $this->app->instance(Queue::class, $this->queue);
    $this->app->instance(JobProgress::class, $this->progressService);
    File::ensureDirectoryExists($this->templatesPath);
    File::put($this->templatesPath.'/feed.twig', '{% header "Content-Type: application/json" %}{"ok": true}');
    Aliases::set('@templates', $this->templatesPath);
    TemplateMode::set(TemplateMode::Site);
    Route::middleware(['web', 'craft', 'craft.web'])->get('feed', fn () => Template::renderPageTemplate('feed'));

    $this->get('/feed')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertContent('{"ok": true}');
});

it('injects queue runner script into pages that template routing renders', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(false);
    $this->queue->allows('size')->andReturn(1);
    $this->app->instance(Queue::class, $this->queue);
    $this->app->instance(JobProgress::class, $this->progressService);
    File::ensureDirectoryExists($this->templatesPath);
    File::put($this->templatesPath.'/page.twig', '<html><body>Page</body></html>');
    Aliases::set('@templates', $this->templatesPath);
    TemplateMode::set(TemplateMode::Site);

    $this->get('/page')
        ->assertOk()
        ->assertSee('<script', false)
        ->assertSee('queue\\/run', false);
});

it('injects queue runner script on routes without the craft middleware group', function () {
    $this->generalConfig->queue->runAutomatically(true);
    $this->progressService->allows('hasReservedJobs')->andReturn(false);
    $this->queue->allows('size')->andReturn(1);
    $this->app->instance(Queue::class, $this->queue);
    $this->app->instance(JobProgress::class, $this->progressService);
    Route::middleware(RunQueue::class)->get('standalone', fn () => new Response('<html><body>Page</body></html>'));

    $this->get('/standalone')
        ->assertOk()
        ->assertSee('<script', false);
});
