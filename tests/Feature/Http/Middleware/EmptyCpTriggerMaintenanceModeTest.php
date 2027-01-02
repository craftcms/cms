<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\CachedState;

use function Pest\Laravel\get;

beforeAll(function (): void {
    CachedState::$cachedRoutes = null;
    putenv('CRAFT_CP_TRIGGER=');
});

afterAll(function (): void {
    putenv('CRAFT_CP_TRIGGER');
    CachedState::$cachedRoutes = null;
});

test('public shared actions are blocked during maintenance mode', function (): void {
    auth()->logout();
    enableGql();
    app()->maintenanceMode()->activate([]);

    get('/graphql?query=%7B__typename%7D')
        ->assertServiceUnavailable();
});
