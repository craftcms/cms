<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Auth\Enums\AuthError;
use CraftCms\Cms\Auth\Events\UserAuthenticating;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->auth = app(AuthMethods::class);
});

test('authenticate with valid password', function (): void {
    $user = UserModel::factory()->createElement();

    $result = $this->auth->authenticate($user, ['password' => 'password']);

    expect($result)->toBeTrue();
    expect($this->auth->authError)->toBeNull();
});

test('authenticate with invalid password', function (): void {
    $user = UserModel::factory()->createElement();

    $result = $this->auth->authenticate($user, ['password' => 'wrongpassword']);

    expect($result)->toBeFalse();
    expect($this->auth->authError)->toBe(AuthError::InvalidCredentials);
});

test('authenticate with missing password', function (): void {
    $user = UserModel::factory()->createElement();

    $result = $this->auth->authenticate($user, ['password' => null]);

    expect($result)->toBeFalse();
    expect($this->auth->authError)->toBe(AuthError::InvalidCredentials);
});

test('authenticate with user without password', function (): void {
    $user = UserModel::factory()->active()->createElement([
        'password' => null,
    ]);

    $result = $this->auth->authenticate($user, ['password' => 'password']);

    expect($result)->toBeFalse();
    expect($this->auth->authError)->toBe(AuthError::InvalidCredentials);
});

test('authenticate rejects unavailable Eloquent users', function (array $elementAttributes): void {
    $user = UserModel::factory()->create();
    $user->element->update($elementAttributes);

    $result = $this->auth->authenticate($user, ['password' => 'password']);

    expect($result)->toBeFalse();
    expect($this->auth->authError)->toBe(AuthError::InvalidCredentials);
})->with([
    'disabled' => [['enabled' => false]],
    'archived' => [['archived' => true]],
]);

test('authenticate without CP access', function (): void {
    Edition::set(Edition::Pro);

    $user = UserModel::factory()->createElement([
        'admin' => false,
    ]);

    Cms::config()->routing->cpTrigger = '/';

    $result = $this->auth->authenticate($user, ['password' => 'password']);

    expect($result)->toBeFalse();
    expect($this->auth->authError)->toBe(AuthError::NoCpAccess);
});

test('authenticate without maintenance access', function (bool $isCpRequest, AuthError $expectedError): void {
    Edition::set(Edition::Pro);

    $user = UserModel::factory()->createElement([
        'admin' => false,
    ]);

    if ($isCpRequest) {
        UserPermissions::saveUserPermissions($user->id, ['accessCp']);
        Cms::config()->routing->cpTrigger = '/';
    }

    app()->maintenanceMode()->activate([]);
    $result = $this->auth->authenticate($user, ['password' => 'password']);

    expect($result)->toBeFalse();
    expect($this->auth->authError)->toBe($expectedError);
})->with([
    'control panel' => [true, AuthError::NoCpOfflineAccess],
    'site' => [false, AuthError::NoSiteOfflineAccess],
]);

test('authenticating event can block auth', function (): void {
    $user = UserModel::factory()->createElement();

    Event::listen(UserAuthenticating::class, function (UserAuthenticating $event): void {
        $event->authError = AuthError::InvalidCredentials;
    });

    $result = $this->auth->authenticate($user, ['password' => 'password']);

    expect($result)->toBeFalse();
    expect($this->auth->authError)->toBe(AuthError::InvalidCredentials);
});

test('authenticating event can skip password check', function (): void {
    $user = UserModel::factory()->createElement();

    Event::listen(UserAuthenticating::class, function (UserAuthenticating $event) use ($user): void {
        $event->performAuthentication = $event->user?->id !== $user->id;
    });

    $result = $this->auth->authenticate($user, ['password' => 'wrongpassword']);

    expect($result)->toBeTrue();
});
