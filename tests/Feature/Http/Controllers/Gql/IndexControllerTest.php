<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\Gql\IndexController;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Auth;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    actingAs(User::findOne());
});

it('requires authentication for the graphql cp index', function (): void {
    Auth::logout();

    get(cp_url('graphql'))->assertRedirect();
});

it('requires admin access for the graphql cp index', function (): void {
    CraftCms\Cms\User\Models\User::first()->update(['admin' => false]);
    UserPermissions::saveUserPermissions(CraftCms\Cms\User\Models\User::first()->id, ['accessCp']);
    actingAs(User::findOne());

    get(cp_url('graphql'))->assertForbidden();
});

it('redirects the graphql cp index to tokens', function (bool $allowAdminChanges): void {
    Cms::config()->allowAdminChanges = $allowAdminChanges;

    get(action(IndexController::class))
        ->assertRedirect(Url::cpUrl('graphql/tokens'));
})->with([
    'admin changes allowed' => [true],
    'admin changes disabled' => [false],
]);
