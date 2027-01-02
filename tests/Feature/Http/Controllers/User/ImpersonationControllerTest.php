<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Http\Routing\ActionRoute;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Actions\GetImpersonationUrlAction;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertGuest;
use function Pest\Laravel\get;

it('impersonates the user and redirects to the control panel via an impersonation URL', function (): void {
    $admin = User::find()->admin()->one();
    $target = UserModel::factory()->withPermissions(['accessCp'])->create(['admin' => false]);

    actingAs($admin);
    $url = app(GetImpersonationUrlAction::class)(User::find()->id($target->id)->one());

    get($url)->assertRedirect(Url::cpUrl('dashboard'));

    expect(auth()->id())->toBe($target->id);
});

it('impersonates via a URL made from the control panel', function (): void {
    $admin = User::find()->admin()->one();
    $target = UserModel::factory()->withPermissions(['accessCp'])->create(['admin' => false]);

    actingAs($admin);
    request()->attributes->set('isCpRequest', true);
    $url = app(GetImpersonationUrlAction::class)(User::find()->id($target->id)->one());
    request()->attributes->remove('isCpRequest');

    get($url)->assertRedirect(Url::cpUrl('dashboard'));

    expect(auth()->id())->toBe($target->id);
});

it('only impersonates with a token created for impersonating', function (string $path): void {
    $admin = User::find()->admin()->one();
    $user = UserModel::factory()->withPermissions(['accessCp'])->create(['admin' => false]);
    $token = app(RouteTokens::class)->createPreviewToken([
        ActionRoute::uriForSegments(['preview', 'preview'], false), [
            'elementType' => Entry::class,
            'canonicalId' => EntryModel::factory()->create()->id,
            'siteId' => Site::firstOrFail()->id,
            'userId' => $user->id,
        ],
    ]);
    $tokenParam = Cms::config()->routing->tokenParam;

    get("$path{$admin->id}&prevUserId={$admin->id}&$tokenParam=$token")->assertBadRequest();

    assertGuest();
})->with([
    'action path' => fn () => ActionRoute::uriForSegments(['users', 'impersonate-with-token'], false).'?userId=',
    'action param' => '/?action=users/impersonate-with-token&userId=',
]);

it('impersonates the user the token was created for, whatever the request body says', function (): void {
    $admin = User::find()->admin()->one();
    $target = UserModel::factory()->withPermissions(['accessCp'])->create(['admin' => false]);

    actingAs($admin);
    $url = app(GetImpersonationUrlAction::class)(User::find()->id($target->id)->one());
    auth()->logout();

    $this->json('GET', $url, ['userId' => $admin->id, 'prevUserId' => $admin->id]);

    expect(auth()->id())->toBe($target->id);
});
