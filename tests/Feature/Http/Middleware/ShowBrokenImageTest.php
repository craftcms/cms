<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Middleware\ShowBrokenImage;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->middleware = app(ShowBrokenImage::class);
    $this->imagePath = storage_path('framework/testing/broken-image-test.svg');

    File::ensureDirectoryExists(dirname($this->imagePath));
    File::put($this->imagePath, '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

    Cms::config()->images->brokenPath = '@tests/broken-image-test.svg';
    Aliases::set('@tests', dirname($this->imagePath));
});

afterEach(function (): void {
    File::delete($this->imagePath);
});

it('passes through non-response values', function (): void {
    $request = Request::create('/missing');

    $result = $this->middleware->handle($request, fn () => 'not-a-response');

    expect($result)->toBe('not-a-response');
});

it('passes through non-404 responses', function (): void {
    $request = Request::create('/existing');

    $response = $this->middleware->handle($request, fn () => new Response('ok', 200));

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getContent())->toBe('ok');
});

it('passes through 404 responses when no broken image path is configured', function (): void {
    Cms::config()->images->brokenPath = null;
    $request = Request::create('/missing');
    $request->headers->set('Accept', 'image/svg+xml');

    $response = $this->middleware->handle($request, fn () => new Response('missing', 404));

    expect($response->getStatusCode())->toBe(404)
        ->and($response->getContent())->toBe('missing');
});

it('passes through 404 responses when the request does not want an image', function (): void {
    $request = Request::create('/missing');
    $request->headers->set('Accept', 'text/html');

    $response = $this->middleware->handle($request, fn () => new Response('missing', 404));

    expect($response->getStatusCode())->toBe(404)
        ->and($response->getContent())->toBe('missing');
});

it('returns the configured broken image for image 404 requests', function (): void {
    $request = Request::create('/missing');
    $request->headers->set('Accept', 'image/svg+xml');

    $response = $this->middleware->handle($request, fn () => new Response('missing', 404));

    expect($response->getStatusCode())->toBe(404)
        ->and($response->headers->get('Content-Type'))->toContain('image/svg+xml')
        ->and($response->getContent())->toBe(File::get($this->imagePath));
});

it('throws when the configured broken image path is invalid', function (): void {
    Cms::config()->images->brokenPath = '@tests/does-not-exist.svg';

    $request = Request::create('/missing');
    $request->headers->set('Accept', 'image/svg+xml');

    $this->middleware->handle($request, fn () => new Response('missing', 404));
})->throws(RuntimeException::class, 'Invalid broken image path: @tests/does-not-exist.svg');
