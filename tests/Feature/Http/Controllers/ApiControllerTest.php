<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\ApiController;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Cache;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
});

test('headers returns JSON response with API headers', function (): void {
    get(action([ApiController::class, 'headers']))
        ->assertOk()
        ->assertHeader('content-type', 'application/json');
});

test('processResponseHeaders validates the headers field', function (array $payload): void {
    postJson(action([ApiController::class, 'processResponseHeaders']), $payload)
        ->assertJsonValidationErrors(['headers']);
})->with([
    'missing' => [[]],
    'not an array' => [['headers' => 'not-an-array']],
    'empty array' => [['headers' => []]],
]);

test('processResponseHeaders applies the Craft response headers', function (): void {
    expect(Cache::has('licensedDomain'))->toBeFalse();

    postJson(action([ApiController::class, 'processResponseHeaders']), [
        'headers' => [
            'X-Craft-License-Domain' => 'foo.cloud',
        ],
    ])
        ->assertOk()
        ->assertJsonPath('Accept', 'application/json');

    expect(Cache::get('licensedDomain'))->toBe('foo.cloud');
});

test('processResponseHeaders only applies licensing headers for admins', function (bool $admin, bool $expectAllowTrials): void {
    $user = $admin ? UserModel::factory()->admin()->createElement() : UserModel::factory()->createElement();
    UserPermissions::saveUserPermissions($user->id, ['accessCp']);
    actingAs($user);
    // Tests run as a console app, which caches the trial info under the control panel's host
    Cms::config()->routing->baseCpUrl = 'https://cms.example.com/';

    postJson(action([ApiController::class, 'processResponseHeaders']), [
        'headers' => [
            'X-Craft-Allow-Trials' => '1',
            'X-Craft-License-Domain' => 'example.com',
        ],
    ])->assertOk();

    expect(Cache::has('editionTestableDomain@cms.example.com'))->toBe($expectAllowTrials)
        ->and(Cache::get('licensedDomain'))->toBe('example.com');
})->with([
    'admin' => [true, true],
    'non-admin' => [false, false],
]);

test('requires a user who can access the control panel', function (string $action): void {
    auth()->logout();

    postJson(action([ApiController::class, $action]), [
        'headers' => ['X-Craft-License-Domain' => 'example.com'],
    ])->assertUnauthorized();

    actingAs(UserModel::factory()->createElement());

    postJson(action([ApiController::class, $action]), [
        'headers' => ['X-Craft-License-Domain' => 'example.com'],
    ])->assertForbidden();

    expect(Cache::has('licensedDomain'))->toBeFalse();
})->with(['headers', 'processResponseHeaders']);

test('processResponseHeaders does not apply headers on a GET request', function (): void {
    $user = UserModel::factory()->admin()->createElement();
    UserPermissions::saveUserPermissions($user->id, ['accessCp']);
    actingAs($user);
    // Tests run as a console app, which caches the trial info under the control panel's host
    Cms::config()->routing->baseCpUrl = 'https://cms.example.com/';

    getJson(action([ApiController::class, 'processResponseHeaders']).'?'.http_build_query([
        'headers' => [
            'X-Craft-Allow-Trials' => '1',
            'X-Craft-License-Domain' => 'example.com',
        ],
    ]))->assertClientError();

    expect(Cache::has('editionTestableDomain@cms.example.com'))->toBeFalse()
        ->and(Cache::has('licensedDomain'))->toBeFalse();
});
