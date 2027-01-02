<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\Passkeys\Passkeys;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\Auth\PasskeyController;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Sleep;

use function Pest\Laravel\postJson;

beforeEach(function (): void {
    Sleep::fake();
});

test('requestOptions returns passkey request options', function (): void {
    postJson(action([PasskeyController::class, 'requestOptions']))
        ->assertOk()
        ->assertJsonStructure(['options']);
});

test('login validates required fields', function (): void {
    postJson(action([PasskeyController::class, 'login']), [])
        ->assertJsonValidationErrors(['requestOptions', 'authResponse']);
});

test('login validates the auth response JSON shape', function (string $authResponse): void {
    postJson(action([PasskeyController::class, 'login']), [
        'requestOptions' => Json::encode(['challenge' => 'test']),
        'authResponse' => $authResponse,
    ])->assertJsonValidationErrors(['authResponse']);
})->with([
    'invalid JSON' => ['invalid'],
    'missing credential ID' => [Json::encode([])],
    'non-string credential ID' => [Json::encode(['id' => []])],
]);

test('login counts an invalid passkey once', function (): void {
    Cms::config()->security->maxInvalidLogins = 10;
    config()->set('auth.providers.users.model', UserModel::class);
    Auth::forgetGuards();

    $credentialId = 'invalid-credential-id';
    $user = UserModel::factory()->withPasskey($credentialId)->create();
    $passkeys = new class extends Passkeys
    {
        #[Override]
        public function verifyPasskey(
            CraftUser $user,
            string $requestOptions,
            string $response,
        ): false {
            return false;
        }
    };

    app()->singleton(Passkeys::class, fn () => $passkeys);

    $this->withSession([
        $passkeys->passkeyRequestOptionsParam => Json::encode(['challenge' => 'test']),
    ])->postJson(action([PasskeyController::class, 'login']), [
        'requestOptions' => Json::encode(['challenge' => 'test']),
        'authResponse' => Json::encode(['id' => $credentialId]),
    ])->assertStatus(400);

    expect(UserModel::findOrFail($user->id)->invalidLoginCount)->toBe(1);
});

test('login is limited to five attempts per minute', function (): void {
    foreach (range(1, 5) as $attempt) {
        postJson(action([PasskeyController::class, 'login']), [
            'requestOptions' => Json::encode(['challenge' => 'test']),
            'authResponse' => Json::encode(['id' => 'non-existent-credential-id']),
        ])->assertBadRequest();
    }

    postJson(action([PasskeyController::class, 'login']), [
        'requestOptions' => Json::encode(['challenge' => 'test']),
        'authResponse' => Json::encode(['id' => 'non-existent-credential-id']),
    ])->assertTooManyRequests();
});

test('login pads failures that do not identify a user with preventUserEnumeration', function (bool $hasRequestOptions): void {
    Cms::config()->security->preventUserEnumeration = true;
    $padding = fakeResponsePadding();
    $start = microtime(true);

    if ($hasRequestOptions) {
        $this->withSession([
            app(Passkeys::class)->passkeyRequestOptionsParam => Json::encode(['challenge' => 'test']),
        ]);
    }

    $this->withServerVariables(['REQUEST_TIME_FLOAT' => $start])
        ->postJson(action([PasskeyController::class, 'login']), [
            'requestOptions' => Json::encode(['challenge' => 'test']),
            'authResponse' => Json::encode(['id' => 'unknown-credential-id']),
        ])->assertStatus(400);

    // The fake sleep reads the clock after the padding does, so the total can pass 2 seconds by a few microseconds.
    expect($padding->respondedAt - $start)->toBeGreaterThanOrEqual(1.0)->toBeLessThanOrEqual(2.1);
})->with(['missing request options' => false, 'unknown credential' => true]);
