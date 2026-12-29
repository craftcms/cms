<?php

declare(strict_types=1);

use craft\web\Request;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request as IlluminateRequest;

afterEach(function(): void {
    IlluminateRequest::setTrustedProxies([], -1);
    TrustProxies::flushState();
});

/**
 * Returns the legacy request’s user IP for a request from 10.0.0.1, after Laravel’s trusted proxies middleware runs.
 */
function legacyUserIp(array $headers, int $filterOptions = 0): ?string
{
    $server = ['REMOTE_ADDR' => '10.0.0.1'];
    foreach ($headers as $name => $value) {
        $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $httpRequest = IlluminateRequest::create('http://localhost/', server: $server);
    app(TrustProxies::class)->handle($httpRequest, fn(): null => null);
    app()->instance('request', $httpRequest);

    return new Request()->getUserIP($filterOptions);
}

it('ignores client IP headers from untrusted connections', function(string $header): void {
    expect(legacyUserIp([$header => '203.0.113.5']))->toBe('10.0.0.1');
})->with([
    'Client-IP',
    'X-Forwarded-For',
    'X-Forwarded',
    'X-Cluster-Client-IP',
    'Forwarded-For',
    'Forwarded',
]);

it('ignores the legacy trustedHosts default', function(): void {
    app()->instance('request', IlluminateRequest::create('http://localhost/', server: [
        'REMOTE_ADDR' => '10.0.0.1',
        'HTTP_CLIENT_IP' => '203.0.113.5',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.5',
    ]));

    expect(new Request(['trustedHosts' => ['any']])->getUserIP())->toBe('10.0.0.1');
});

it('reads X-Forwarded-For from trusted proxies', function(): void {
    TrustProxies::at('10.0.0.1');

    expect(legacyUserIp(['X-Forwarded-For' => '203.0.113.5']))->toBe('203.0.113.5')
        // addresses the client added before the proxy’s are ignored
        ->and(legacyUserIp(['X-Forwarded-For' => '198.51.100.1, 203.0.113.5']))->toBe('203.0.113.5')
        // other headers still aren’t read
        ->and(legacyUserIp(['Client-IP' => '203.0.113.5']))->toBe('10.0.0.1');
});

it('honors the legacy trustedHosts setting through Laravel’s trusted proxies', function(): void {
    craft\config\GeneralConfig::create()->trustedHosts(['10.0.0.1']);

    expect(legacyUserIp(['X-Forwarded-For' => '203.0.113.5']))->toBe('203.0.113.5')
        ->and(legacyUserIp(['Client-IP' => '203.0.113.5']))->toBe('10.0.0.1');
});

it('applies filter options', function(): void {
    TrustProxies::at('10.0.0.1');

    expect(legacyUserIp(['X-Forwarded-For' => '203.0.113.5'], FILTER_FLAG_IPV4))->toBe('203.0.113.5')
        ->and(legacyUserIp(['X-Forwarded-For' => '203.0.113.5'], FILTER_FLAG_IPV6))->toBeNull();
});
