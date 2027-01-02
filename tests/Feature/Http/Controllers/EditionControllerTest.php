<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\Controllers\EditionController;
use CraftCms\Cms\License\License;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
});

test('requires authentication', function (): void {
    Auth::logout();

    postJson(action([EditionController::class, 'tryEdition']), [
        'edition' => 'pro',
    ])->assertUnauthorized();

    postJson(action([EditionController::class, 'switchToLicensedEdition']))
        ->assertUnauthorized();
});

test('tryEdition validates required edition', function (): void {
    postJson(action([EditionController::class, 'tryEdition']), [])
        ->assertJsonValidationErrors(['edition']);
});

test('tryEdition rejects invalid edition', function (): void {
    postJson(action([EditionController::class, 'tryEdition']), [
        'edition' => 'invalid-edition',
    ])->assertBadRequest();
});

test('tryEdition sets the edition', function (): void {
    $originalEdition = Edition::get();

    postJson(action([EditionController::class, 'tryEdition']), [
        'edition' => 'pro',
    ])->assertOk();

    expect(Edition::get()->handle())->toBe('pro');

    Edition::set($originalEdition);
});

test('tryEdition allows downgrading edition', function (): void {
    Edition::set(Edition::Pro);

    postJson(action([EditionController::class, 'tryEdition']), [
        'edition' => 'solo',
    ])->assertOk();

    expect(Edition::get()->handle())->toBe('solo');

    Edition::set(Edition::Solo);
});

test('switchToLicensedEdition returns success even when edition is correct', function (): void {
    Edition::set(Edition::Solo);

    postJson(action([EditionController::class, 'switchToLicensedEdition']))
        ->assertOk();

    expect(Edition::get())->toBe(Edition::Solo);
});

test('switchToLicensedEdition switches to licensed edition when wrong', function (): void {
    Edition::set(Edition::Pro);
    Cache::put(License::CACHE_KEY_LICENSE_INFO, ['craft' => ['edition' => 'solo']]);
    Cache::put('editionTestableDomain@localhost', false);

    postJson(action([EditionController::class, 'switchToLicensedEdition']))
        ->assertOk();

    expect(Edition::get())->toBe(Edition::Solo);
});
