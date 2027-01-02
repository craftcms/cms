<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Middleware\RequireCpRequest;
use Illuminate\Http\Request;
use Pest\Mixins\Expectation;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->middleware = app(RequireCpRequest::class);
});

it('passes through for CP request', function () {
    $request = Request::create('/'.Cms::config()->routing->cpTrigger.'/dashboard');

    $result = $this->middleware->handle($request, fn (): string => 'passed');

    expect($result)->toBe('passed');
});

it('aborts 401 for non-CP request', function () {
    $request = Request::create('/site-page');

    expect(fn () => $this->middleware->handle($request, fn (): string => 'passed'))
        ->toThrow(fn (HttpException $e): Expectation => expect($e->getStatusCode())->toBe(401));
});

it('passes through for CP root request', function () {
    $request = Request::create('/'.Cms::config()->routing->cpTrigger);

    $result = $this->middleware->handle($request, fn (): string => 'passed');

    expect($result)->toBe('passed');
});
