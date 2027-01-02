<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Database\Factories\UserFactory;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Http\Controllers\Users\SaveUserController;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;

// Each test gets its own photo directory: one shared between parallel test
// processes let two of them claim the same filename at once.
afterEach(function (): void {
    if (isset($this->photoRoot)) {
        File::deleteDirectory($this->photoRoot);
    }
});

it('succeeds when admin edits another user', function (): void {
    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement();

    actingAs($admin)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'firstName' => 'Updated',
        'lastName' => 'User',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($targetUser->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->firstName)->toBe('Updated');
    expect($updatedUser->lastName)->toBe('User');
});

it('clears existing user name fields', function (): void {
    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement([
        'firstName' => 'Existing',
        'lastName' => 'User',
    ]);

    actingAs($admin)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'firstName' => '',
        'lastName' => '',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($targetUser->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->firstName)->toBeNull();
    expect($updatedUser->lastName)->toBeNull();
});

it('fails when user without permission edits another user', function (): void {
    $regularUser = UserFactory::new()->createElement();
    $targetUser = UserFactory::new()->createElement();

    actingAs($regularUser)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'firstName' => 'Updated',
    ])->assertForbidden();
});

it('requires current password when admin changes another users email', function (): void {
    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement();

    actingAs($admin)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'email' => 'newemail@example.com',
        'password' => 'password',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($targetUser->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->email)->toBe('newemail@example.com');
});

it('does not require current password when admin changes another users password', function (): void {
    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement();
    $originalPassword = $targetUser->password;

    actingAs($admin)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'newPassword' => 'newPassword123!',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($targetUser->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->password)->not->toBe($originalPassword);
});

it('can edit another user with various fields', function (): void {
    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement([
        'passwordResetRequired' => false,
    ]);

    actingAs($admin)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'firstName' => 'Updated',
        'lastName' => 'User',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($targetUser->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->firstName)->toBe('Updated');
    expect($updatedUser->lastName)->toBe('User');
});

it('can change username of another user', function (): void {
    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement();

    actingAs($admin)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'username' => 'newusername',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($targetUser->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->username)->toBe('newusername');
});

it('rejects duplicate email when editing another user', function (): void {
    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement();
    $existingUser = UserFactory::new()->active()->createElement([
        'email' => 'existing@example.com',
    ]);

    actingAs($admin)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'email' => $existingUser->email,
    ])->assertSessionHasErrors(['email']);
});

it('properly handles email with leading/trailing spaces when editing another user', function (): void {
    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement();

    actingAs($admin)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'email' => '  trimmed@example.com  ',
        'password' => 'password',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($targetUser->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->email)->toBe('trimmed@example.com');
});

it('can upload a photo for another user', function (): void {
    // @TODO: Bulk ops cause issues
    if (DB::isMysql()) {
        $this->markTestSkipped('Bulk ops cause issues with MySQL');
    }

    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement();

    config()->set('filesystems.disks.test', [
        'driver' => 'local',
        'root' => $this->photoRoot = storage_path('framework/testing/user-photos/'.Str::uuid()),
        'url' => '/test',
    ]);

    $volume = Volume::factory()->create([
        'disk' => 'test',
        'hasUrls' => true,
    ]);

    ProjectConfig::set('users.photoVolumeUid', $volume->uid);

    actingAs($admin)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'photo' => UploadedFile::fake()->image('avatar.jpg'),
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($targetUser->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->getPhoto())->not->toBeNull();
});

it('returns proper error message on validation failure when editing another user', function (): void {
    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement();

    $response = actingAs($admin)->postJson(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'email' => 'invalid-email',
    ]);

    $response->assertBadRequest();

    $content = $response->json();
    expect($content)->toHaveKey('errors');
    expect($content['errors'])->toHaveKey('email');
});

it('returns proper response on success when editing another user', function (): void {
    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement();

    $response = actingAs($admin)->postJson(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'firstName' => 'Updated',
    ]);

    $response->assertOk();

    $content = $response->json();
    expect($content)->toHaveKey('modelId');
    expect($content)->toHaveKey('user');
    expect($content['message'])->toBe('User saved.');
});

it('does not set affiliated site when editing another user', function (): void {
    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement();

    actingAs($admin)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'firstName' => 'Updated',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($targetUser->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->affiliatedSiteId)->toBeNull();
});

it('saves the posted affiliated site on a multi-site install', function (): void {
    $secondSite = Site::factory()->create();
    Sites::refreshSites();
    $primarySiteId = Sites::getPrimarySite()->id;

    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement();
    DB::table(Table::USERS)->where('id', $targetUser->id)->update(['affiliatedSiteId' => $secondSite->id]);

    actingAs($admin)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'affiliatedSiteId' => (string) $primarySiteId,
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(DB::table(Table::USERS)->where('id', $targetUser->id)->value('affiliatedSiteId'))->toBe($primarySiteId);
});

it('saves and clears a user affiliated with a deleted site', function (): void {
    $deletedSite = Site::factory()->create();
    DB::table(Table::SITES)->where('id', $deletedSite->id)->update(['dateDeleted' => now()]);
    Sites::refreshSites();

    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement();
    DB::table(Table::USERS)->where('id', $targetUser->id)->update(['affiliatedSiteId' => $deletedSite->id]);

    actingAs($admin)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'firstName' => 'Updated',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(User::find()->id($targetUser->id)->one()->firstName)->toBe('Updated');
    expect(DB::table(Table::USERS)->where('id', $targetUser->id)->value('affiliatedSiteId'))->toBe($deletedSite->id);

    actingAs($admin)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'affiliatedSiteId' => '',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(DB::table(Table::USERS)->where('id', $targetUser->id)->value('affiliatedSiteId'))->toBeNull();
});

it('rejects an invalid affiliated site', function (Closure $affiliatedSiteId): void {
    $secondSite = Site::factory()->create();
    Sites::refreshSites();

    $admin = UserFactory::new()->admin()->createElement();
    $targetUser = UserFactory::new()->createElement();
    DB::table(Table::USERS)->where('id', $targetUser->id)->update(['affiliatedSiteId' => $secondSite->id]);

    actingAs($admin)->postJson(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'affiliatedSiteId' => $affiliatedSiteId(),
    ])
        ->assertBadRequest()
        ->assertJsonValidationErrors('affiliatedSiteId');

    expect(DB::table(Table::USERS)->where('id', $targetUser->id)->value('affiliatedSiteId'))->toBe($secondSite->id);
})->with([
    'unknown site' => fn () => (string) (DB::table(Table::SITES)->max('id') + 100),
    'zero' => fn () => '0',
    'non-numeric' => fn () => 'not-a-site',
    'numeric prefix' => fn () => Sites::getPrimarySite()->id.'invalid',
]);

it('only lets admins change another admin’s email and password reset requirement', function (bool $editorIsAdmin, bool $targetIsAdmin, bool $expectChanged): void {
    $editor = UserFactory::new()
        ->admin($editorIsAdmin)
        ->withPermissions(['accessCp', 'viewUsers', 'editUsers', 'administrateUsers'])
        ->createElement();
    $targetUser = UserFactory::new()->admin($targetIsAdmin)->createElement();
    $originalEmail = $targetUser->email;

    actingAs($editor)->post(action(SaveUserController::class), [
        'userId' => $targetUser->id,
        'email' => 'changed@example.com',
        'passwordResetRequired' => '1',
        'password' => 'password',
    ])->assertRedirect();

    $updatedUser = User::find()->id($targetUser->id)->status(null)->addSelect('passwordResetRequired')->first();
    expect($updatedUser->email)->toBe($expectChanged ? 'changed@example.com' : $originalEmail);
    expect($updatedUser->passwordResetRequired)->toBe($expectChanged);
})->with([
    'non-admin editing a non-admin' => [false, false, true],
    'non-admin editing an admin' => [false, true, false],
    'admin editing an admin' => [true, true, true],
]);

it('does not let a non-admin change an admin’s email through request attributes', function (): void {
    $editor = UserFactory::new()
        ->withPermissions(['accessCp', 'viewUsers', 'editUsers', 'administrateUsers'])
        ->createElement();
    $admin = UserFactory::new()->admin()->createElement();
    $nonAdmin = UserFactory::new()->createElement();
    $originalEmail = $admin->email;

    actingAs($editor);
    Session::passwordConfirmed();

    $admin->setAttributesFromRequest(['email' => 'changed@example.com']);
    $nonAdmin->setAttributesFromRequest(['email' => 'changed@example.com']);

    expect($admin->email)->toBe($originalEmail);
    expect($nonAdmin->email)->toBe('changed@example.com');
});
