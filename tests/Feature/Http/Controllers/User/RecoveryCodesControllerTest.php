<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Auth\Methods\RecoveryCodes;
use CraftCms\Cms\Auth\Models\RecoveryCodes as RecoveryCodesModel;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Http\Controllers\Users\RecoveryCodesController;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
    Session::passwordConfirmed();
});

describe('generate', function (): void {
    it('requires login', function (): void {
        auth()->logout();

        postJson(action([RecoveryCodesController::class, 'generate']))
            ->assertUnauthorized();
    });

    it('requires password confirmation', function (): void {
        Session::forget('auth.password_confirmed_at');

        postJson(action([RecoveryCodesController::class, 'generate']))
            ->assertStatus(423);
    });

    it('returns success message with codes array', function (): void {
        postJson(action([RecoveryCodesController::class, 'generate']))
            ->assertOk()
            ->assertJson(['message' => 'Recovery codes generated.'])
            ->assertJsonStructure(['codes']);
    });

    it('generates 10 recovery codes', function (): void {
        $response = postJson(action([RecoveryCodesController::class, 'generate']))
            ->assertOk()
            ->json();

        expect($response['codes'])->toBeArray();
        expect($response['codes'])->toHaveCount(10);
    });

    it('generates unique codes', function (): void {
        $response = postJson(action([RecoveryCodesController::class, 'generate']))
            ->assertOk()
            ->json();

        $codes = $response['codes'];
        $uniqueCodes = array_unique($codes);

        expect($codes)->toHaveCount(count($uniqueCodes));
    });

    it('encrypts recovery codes at rest', function (): void {
        $user = User::findOne();
        $codes = postJson(action([RecoveryCodesController::class, 'generate']))
            ->assertOk()
            ->json('codes');

        $storedCodes = DB::table(Table::RECOVERYCODES)
            ->where('userId', $user->id)
            ->value('recoveryCodes');

        expect($storedCodes)->not->toContain($codes[0])
            ->and(RecoveryCodesModel::where('userId', $user->id)->first()->recoveryCodes)->toBe($codes);
    });
});

describe('download', function (): void {
    it('requires login', function (): void {
        auth()->logout();

        postJson(action([RecoveryCodesController::class, 'download']))
            ->assertUnauthorized();
    });

    it('requires password confirmation', function (): void {
        Session::forget('auth.password_confirmed_at');

        postJson(action([RecoveryCodesController::class, 'download']))
            ->assertStatus(423);
    });

    it('returns 400 when no recovery codes exist', function (): void {
        postJson(action([RecoveryCodesController::class, 'download']))->assertBadRequest();
    });

    it('file contains correct headers', function (): void {
        $auth = app(AuthMethods::class);
        $recoveryCodes = $auth->getMethod(RecoveryCodes::class);
        $recoveryCodes->generateRecoveryCodes();

        $response = postJson(action([RecoveryCodesController::class, 'download']))
            ->assertOk();

        expect($response->headers->get('Content-Type'))->toStartWith('text/plain');
        expect($response->headers->get('Content-Disposition'))->toContain('attachment');
        expect($response->headers->get('Content-Disposition'))->toContain('.txt');
    });

    it('file contains the site, account, instructions and every recovery code', function (): void {
        $codes = app(AuthMethods::class)->getMethod(RecoveryCodes::class)->generateRecoveryCodes();
        $user = User::findOne();

        $content = postJson(action([RecoveryCodesController::class, 'download']))
            ->assertOk()
            ->getContent();

        expect($content)
            ->toContain('Recovery Codes for '.Cms::systemName())
            ->toContain('Website:   '.Sites::getPrimarySite()->getBaseUrl())
            ->toContain("Account:   $user->username ($user->email)")
            ->toContain('Generated: ')
            ->toContain('backup form of verification')
            ->toContain('Each code can only be used once');

        foreach (array_filter($codes) as $code) {
            expect($content)->toContain("- $code\n");
        }
    });
});
