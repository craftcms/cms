<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Middleware\AuthenticateStatefulRequest;
use CraftCms\Cms\User\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;

beforeEach(function (): void {
    // Laravel skips CSRF verification in the testing environment.
    $this->app->instance('env', 'local');
    Cms::config()->security->statefulDomains = ['spa.example.com'];

    // A plugin API whose clients send tokens, so it skips CSRF verification
    Route::middleware(['craft', 'craft.web', AuthenticateStatefulRequest::class])
        ->withoutMiddleware(PreventRequestForgery::class)
        ->any('stateful-api', fn (Request $request) => [
            'stateful' => $request->attributes->get(AuthenticateStatefulRequest::ATTRIBUTE) === true,
        ]);

    $this->withSession(['_token' => 'csrf']);
});

afterEach(function (): void {
    Cms::config()->security->statefulDomains = [];
});

it('runs requests from stateful domains with the session', function (string $method, array $headers): void {
    actingAs(User::findOrFail(User::factory()->createElement(['admin' => false])->id));

    call($method, 'stateful-api', server: ['HTTP_ORIGIN' => 'https://spa.example.com', ...$headers])
        ->assertOk()
        ->assertJson(['stateful' => true]);
})->with([
    'POST with a CSRF token' => ['POST', ['HTTP_X_CSRF_TOKEN' => 'csrf']],
    'GET without a CSRF token' => ['GET', []],
]);

it('verifies the CSRF token of requests that run with the session', function (): void {
    actingAs(User::findOrFail(User::factory()->createElement(['admin' => false])->id));

    call('POST', 'stateful-api', server: ['HTTP_ORIGIN' => 'https://spa.example.com', 'HTTP_X_CSRF_TOKEN' => 'wrong'])
        ->assertStatus(419);
});

it('leaves other requests to the route', function (bool $signedIn, array $headers): void {
    if ($signedIn) {
        actingAs(User::findOrFail(User::factory()->createElement(['admin' => false])->id));
    }

    call('POST', 'stateful-api', server: $headers)
        ->assertOk()
        ->assertJson(['stateful' => false]);
})->with([
    'bearer token from a stateful domain' => [true, ['HTTP_ORIGIN' => 'https://spa.example.com', 'HTTP_AUTHORIZATION' => 'Bearer token']],
    'guest without a CSRF token' => [false, ['HTTP_ORIGIN' => 'https://spa.example.com']],
    'other domain' => [true, ['HTTP_ORIGIN' => 'https://evil.example.com']],
]);
