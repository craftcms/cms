<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\Impersonation;
use CraftCms\Cms\Auth\Models\WebAuthn;
use CraftCms\Cms\Http\Controllers\Auth\PasskeyController;
use CraftCms\Cms\Http\Controllers\Users\PasskeysController;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Session;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
    Session::passwordConfirmed();
});

function cborByteString(string $bytes): string
{
    $length = strlen($bytes);

    return match (true) {
        $length < 24 => chr(0x40 + $length),
        $length < 256 => "\x58".chr($length),
        default => "\x59".pack('n', $length),
    }.$bytes;
}

/**
 * Returns the CBOR-encoded COSE EC2 public key for a P-256 key pair.
 */
function cosePublicKey(OpenSSLAsymmetricKey $key): string
{
    $details = openssl_pkey_get_details($key);
    $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
    $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

    return "\xA5\x01\x02\x03\x26\x20\x01\x21\x58\x20".$x."\x22\x58\x20".$y;
}

/**
 * Runs a registration ceremony as `$user`, as an authenticator holding `$key` under `$credentialId` would perform it.
 *
 * @return TestResponse<Response>
 */
function registerPasskey(User $user, string $credentialId, OpenSSLAsymmetricKey $key): TestResponse
{
    Session::flush();
    actingAs($user);
    Session::passwordConfirmed();

    $options = Json::decode(postJson(action([PasskeysController::class, 'creationOptions']))->assertOk()->json('options'));
    $host = request()->host();
    $clientData = Json::encode([
        'type' => 'webauthn.create',
        'challenge' => $options['challenge'],
        'origin' => "https://$host",
        'crossOrigin' => false,
    ]);
    // The RP ID hash, the user present, user verified and attested credential data flags, the signature counter,
    // the AAGUID, then the credential ID and public key
    $authenticatorData = hash('sha256', $host, true)."\x45".pack('N', 0).str_repeat("\0", 16)
        .pack('n', strlen($credentialId)).$credentialId.cosePublicKey($key);
    $attestationObject = "\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData".cborByteString($authenticatorData);

    return postJson(action([PasskeysController::class, 'verifyCreation']), [
        'credentials' => Json::encode([
            'id' => Base64UrlSafe::encodeUnpadded($credentialId),
            'rawId' => Base64UrlSafe::encodeUnpadded($credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
                'attestationObject' => Base64UrlSafe::encodeUnpadded($attestationObject),
            ],
        ]),
        'credentialName' => 'Test Passkey',
    ]);
}

/**
 * Signs in with an authenticator holding `$key` under `$credentialId`, registered for `$authenticatorUser`.
 *
 * @return TestResponse<Response>
 */
function signInWithPasskey(string $credentialId, OpenSSLAsymmetricKey $key, User $authenticatorUser): TestResponse
{
    $requestOptions = postJson(action([PasskeyController::class, 'requestOptions']))->assertOk()->json('options');
    $host = request()->host();
    $clientData = Json::encode([
        'type' => 'webauthn.get',
        'challenge' => Json::decode($requestOptions)['challenge'],
        'origin' => "https://$host",
        'crossOrigin' => false,
    ]);
    $authenticatorData = hash('sha256', $host, true)."\x05".pack('N', 1);
    openssl_sign($authenticatorData.hash('sha256', $clientData, true), $signature, $key, OPENSSL_ALGO_SHA256);

    return postJson(action([PasskeyController::class, 'login']), [
        'requestOptions' => $requestOptions,
        'authResponse' => Json::encode([
            'id' => Base64UrlSafe::encodeUnpadded($credentialId),
            'rawId' => Base64UrlSafe::encodeUnpadded($credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded($authenticatorData),
                'signature' => Base64UrlSafe::encodeUnpadded($signature),
                'userHandle' => Base64UrlSafe::encodeUnpadded(Base64UrlSafe::encodeUnpadded($authenticatorUser->uid)),
            ],
        ]),
    ]);
}

it('requires login for index', function (): void {
    auth()->logout();

    get(action([PasskeysController::class, 'index']))
        ->assertRedirect();
});

test('index', function (): void {
    get(action([PasskeysController::class, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('users/Passkeys')
            ->has('passkeys'));
});

describe('creationOptions', function (): void {
    it('requires login', function (): void {
        auth()->logout();

        postJson(action([PasskeysController::class, 'creationOptions']))
            ->assertUnauthorized();
    });

    it('requires password confirmation', function (): void {
        Session::forget('auth.password_confirmed_at');

        postJson(action([PasskeysController::class, 'creationOptions']))
            ->assertStatus(423);
    });

    it('returns WebAuthn options with required fields', function (): void {
        $response = postJson(action([PasskeysController::class, 'creationOptions']))
            ->assertOk()
            ->json();

        $options = Json::decode($response['options']);

        expect($options)->toBeArray();
        expect($options)->toHaveKeys(['challenge', 'rp', 'user']);
    });
});

describe('verifyCreation', function (): void {
    it('requires login', function (): void {
        auth()->logout();

        postJson(action([PasskeysController::class, 'verifyCreation']))
            ->assertUnauthorized();
    });

    it('requires password confirmation', function (): void {
        Session::forget('auth.password_confirmed_at');

        postJson(action([PasskeysController::class, 'verifyCreation']))
            ->assertStatus(423);
    });

    it('validates credentials parameter is required', function (): void {
        postJson(action([PasskeysController::class, 'verifyCreation']), [])
            ->assertJsonValidationErrorFor('credentials');
    });

    it('returns failure for invalid credentials', function (): void {
        postJson(action([PasskeysController::class, 'verifyCreation']), [
            'credentials' => json_encode(['invalid' => 'data']),
            'credentialName' => 'Test Passkey',
        ])->assertBadRequest()
            ->assertJson(['message' => 'Passkey creation failed.']);
    });

    it('rejects a credential ID that is already registered to another user', function (): void {
        $victim = UserModel::factory()->active()->withPermissions(['accessCp'])->createElement();
        $attacker = UserModel::factory()->active()->withPermissions(['accessCp'])->createElement();
        $victimKey = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $attackerKey = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $credentialId = random_bytes(16);

        registerPasskey($victim, $credentialId, $victimKey)->assertOk();
        registerPasskey($attacker, $credentialId, $attackerKey)
            ->assertBadRequest()
            ->assertJson(['message' => 'Passkey creation failed.']);

        expect(WebAuthn::where('credentialId', Base64UrlSafe::encodeUnpadded($credentialId))->pluck('userId')->all())
            ->toBe([$victim->id]);

        auth()->logout();
        signInWithPasskey($credentialId, $attackerKey, $attacker)->assertBadRequest();
        expect(auth()->check())->toBeFalse();

        signInWithPasskey($credentialId, $victimKey, $victim)->assertOk();
        expect(auth()->id())->toBe($victim->id);
    });
});

describe('delete', function (): void {
    it('requires login', function (): void {
        auth()->logout();

        postJson(action([PasskeysController::class, 'delete']))
            ->assertUnauthorized();
    });

    it('requires password confirmation', function (): void {
        Session::forget('auth.password_confirmed_at');
        $passkey = WebAuthn::factory()->create(['userId' => User::findOne()->id]);

        postJson(action([PasskeysController::class, 'delete']), [
            'uid' => $passkey->uid,
        ])->assertStatus(423);

        expect(WebAuthn::whereKey($passkey->id)->exists())->toBeTrue();
    });

    it('validates uid parameter is required', function (): void {
        postJson(action([PasskeysController::class, 'delete']), [])
            ->assertJsonValidationErrorFor('uid');
    });

    it('deletes the current user’s passkey', function (): void {
        $passkey = WebAuthn::factory()->create(['userId' => User::findOne()->id]);
        $otherPasskey = WebAuthn::factory()->create();

        postJson(action([PasskeysController::class, 'delete']), [
            'uid' => $passkey->uid,
        ])
            ->assertOk()
            ->assertJson(['message' => t('Passkey deleted.')]);

        expect(WebAuthn::whereKey($passkey->id)->exists())->toBeFalse()
            ->and(WebAuthn::whereKey($otherPasskey->id)->exists())->toBeTrue();
    });

    it('does not delete another user’s passkey', function (): void {
        $otherPasskey = WebAuthn::factory()->create();

        postJson(action([PasskeysController::class, 'delete']), [
            'uid' => $otherPasskey->uid,
        ])->assertOk();

        expect(WebAuthn::whereKey($otherPasskey->id)->exists())->toBeTrue();
    });
});

describe('while impersonating', function (): void {
    beforeEach(function (): void {
        $this->target = UserModel::factory()->withPermissions(['accessCp'])->create(['admin' => false]);
        actingAs(User::findOne(['id' => $this->target->id]));
        Session::passwordConfirmed();
    });

    it('refuses creation options', function (): void {
        app(Impersonation::class)->setImpersonatorId(User::find()->admin()->one()->id);

        postJson(action([PasskeysController::class, 'creationOptions']))
            ->assertForbidden();
    });

    it('refuses to verify a new passkey', function (): void {
        app(Impersonation::class)->setImpersonatorId(User::find()->admin()->one()->id);

        postJson(action([PasskeysController::class, 'verifyCreation']), [
            'credentials' => Json::encode(['invalid' => 'data']),
        ])->assertForbidden();

        expect(WebAuthn::where('userId', $this->target->id)->exists())->toBeFalse();
    });

    it('still refuses after the impersonator loses impersonateUsers', function (): void {
        // The impersonator no longer has any permissions, but the session is still signed in as the target
        $formerImpersonator = UserModel::factory()->create(['admin' => false]);
        app(Impersonation::class)->setImpersonatorId($formerImpersonator->id);
        expect(app(Impersonation::class)->isImpersonating())->toBeFalse();

        postJson(action([PasskeysController::class, 'creationOptions']))
            ->assertForbidden();
        postJson(action([PasskeysController::class, 'verifyCreation']), [
            'credentials' => json_encode(['invalid' => 'data']),
        ])->assertForbidden();
    });
});
