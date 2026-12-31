<?php

declare(strict_types=1);

use CraftCms\Yii2Adapter\Web\Request as LegacyRequest;
use Illuminate\Http\Request;

function legacyRequestFromProxy(): LegacyRequest
{
    app()->instance('request', Request::create('http://localhost/page', server: [
        'REMOTE_ADDR' => '10.0.0.1',
        'HTTP_X_FORWARDED_HOST' => 'forwarded.test',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.5',
        'HTTP_CLIENT_IP' => '203.0.113.6',
    ]));

    // Craft’s legacy request also reads the client IP from `Client-IP`
    return new LegacyRequest(['ipHeaders' => ['Client-IP', 'X-Forwarded-For']]);
}

afterEach(function(): void {
    Request::setTrustedProxies([], -1);
});

it('ignores proxy headers from clients that are not trusted proxies', function(): void {
    $request = legacyRequestFromProxy();

    expect($request->getHostInfo())->toBe('http://localhost')
        ->and($request->getAbsoluteUrl())->toBe('http://localhost/page')
        ->and($request->getIsSecureConnection())->toBeFalse()
        ->and($request->getUserIP())->not->toBeIn(['203.0.113.5', '203.0.113.6'])
        ->and($request->getHeaders()->has('X-Forwarded-Host'))->toBeFalse()
        ->and($request->getHeaders()->has('Client-IP'))->toBeFalse()
        ->and($request->getHeaders()->get('Host'))->toBe('localhost');
});

it('ignores host and port headers from untrusted clients when secureHeaders is narrowed', function(): void {
    app()->instance('request', Request::create('http://localhost/page', server: [
        'REMOTE_ADDR' => '10.0.0.1',
        'HTTP_X_FORWARDED_HOST' => 'forwarded.test',
        'HTTP_X_ORIGINAL_HOST' => 'original.test',
        'HTTP_X_FORWARDED_PORT' => '8443',
    ]));

    $request = new LegacyRequest(['secureHeaders' => ['X-Forwarded-For']]);

    expect($request->getHostInfo())->toBe('http://localhost')
        ->and($request->getAbsoluteUrl())->toBe('http://localhost/page')
        ->and($request->getHeaders()->has('X-Forwarded-Host'))->toBeFalse()
        ->and($request->getHeaders()->has('X-Original-Host'))->toBeFalse()
        ->and($request->getHeaders()->has('X-Forwarded-Port'))->toBeFalse();
});

it('accepts proxy headers from trusted proxies', function(): void {
    Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PROTO);

    $request = legacyRequestFromProxy();

    expect($request->getHostInfo())->toBe('https://forwarded.test')
        ->and($request->getIsSecureConnection())->toBeTrue()
        ->and($request->getUserIP())->toBe('203.0.113.6');
});
