<?php

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Http\Controllers\Users\UnlockController;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
});

it('requires login', function (): void {
    auth()->logout();

    postJson(action(UnlockController::class))->assertUnauthorized();
});

test('it unlocks a user', function (): void {
    DB::table(Table::USERS)->update(['locked' => true]);

    expect((bool) DB::table(Table::USERS)->first()->locked)->toBeTrue();

    postJson(action(UnlockController::class), [
        'userId' => auth()->id(),
    ])->assertOk();

    expect((bool) DB::table(Table::USERS)->first()->locked)->toBeFalse();
});

it('requires moderateUsers permission', function (): void {
    Gate::before(function ($user, $ability): ?false {
        if ($ability === 'moderateUsers') {
            return false;
        }

        return null;
    });

    postJson(action(UnlockController::class), [
        'userId' => auth()->id(),
    ])->assertForbidden();
});
