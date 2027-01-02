<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Exceptions\ImageException;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\GarbageCollection\Actions\HardDeleteElements;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Events\UserActivated;
use CraftCms\Cms\User\Events\UserActivating;
use CraftCms\Cms\User\Events\UserDeactivated;
use CraftCms\Cms\User\Events\UserLocked;
use CraftCms\Cms\User\Events\UserSuspended;
use CraftCms\Cms\User\Events\UserUnlocked;
use CraftCms\Cms\User\Events\UserUnsuspended;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Models\UserGroup;
use CraftCms\Cms\User\Notifications\ActivationNotification;
use CraftCms\Cms\User\Users;
use Illuminate\Auth\Access\Gate as LaravelGate;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification as LaravelNotification;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;

use function CraftCms\Cms\currentUserElement;
use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->users = app(Users::class);

    Edition::set(Edition::Team);
});

test('ensureUserByEmail', function (): void {
    $email = fake()->email();

    expect(UserModel::where('email', $email)->exists())->toBeFalse();

    $this->users->ensureUserByEmail($email);

    expect(UserModel::where('email', $email)->exists())->toBeTrue();

    expect($this->users->getUserByUsernameOrEmail($email))->toBeInstanceOf(User::class);
});

test('ensureUserByEmail returns an existing user for an exact address', function (): void {
    $user = UserModel::factory()->createElement([
        'id' => null,
        'active' => true,
        'email' => 'active@user.com',
    ]);

    expect($this->users->ensureUserByEmail('active@user.com')->id)->toBe($user->id)
        ->and($this->users->ensureUserByEmail(' active@user.com ')->id)->toBe($user->id);
});

test('ensureUserByEmail rejects query param patterns', function (string $email): void {
    UserModel::factory()->createElement([
        'id' => null,
        'active' => true,
        'email' => 'active@user.com',
    ]);
    UserModel::factory()->createElement([
        'id' => null,
        'active' => false,
        'pending' => false,
        'email' => 'inactive@user.com',
    ]);

    expect(fn () => $this->users->ensureUserByEmail($email))->toThrow(InvalidArgumentException::class);
})->with([
    '*',
    'active*',
    ':notempty:',
    'not',
    'and',
    'or',
    'or :notempty:',
    'and not active@user.com',
    'not active@user.com',
    'not active@user.com,inactive@user.com',
    'active@user.com,inactive@user.com',
]);

test('ensureUserByEmail treats wildcards in a valid address literally', function (): void {
    $active = UserModel::factory()->createElement([
        'id' => null,
        'active' => true,
        'email' => 'active@user.com',
    ]);

    $user = $this->users->ensureUserByEmail('*@user.com');

    expect($user->id)->not->toBe($active->id)
        ->and($user->email)->toBe('*@user.com')
        ->and($this->users->ensureUserByEmail('*@user.com')->id)->toBe($user->id);
});

test('ensureUserByEmail keeps escaped characters in a quoted address', function (): void {
    $existing = UserModel::factory()->createElement([
        'id' => null,
        'active' => true,
        'email' => '"a*b"@user.com',
    ]);

    $user = $this->users->ensureUserByEmail('"a\*b"@user.com');

    expect($user->id)->not->toBe($existing->id)
        ->and($user->email)->toBe('"a\*b"@user.com')
        ->and($this->users->ensureUserByEmail('"a\*b"@user.com')->id)->toBe($user->id)
        ->and($this->users->ensureUserByEmail('"A*B"@user.com')->id)->toBe($existing->id);
});

test('retrieval', function (): void {
    $user = UserModel::factory()->pending()->createElement();

    expect($this->users->getUserById($user->id))->toBeInstanceOf(User::class);
    expect($this->users->getUserByUid($user->uid))->toBeInstanceOf(User::class);
    expect($this->users->getUserByUsernameOrEmail($user->email))->toBeInstanceOf(User::class);
    expect($this->users->getUserByUsernameOrEmail($user->username))->toBeInstanceOf(User::class);
});

test('getUserByUserNameOrEmail gets active users first', function (): void {
    $inactive = UserModel::factory()->createElement([
        'id' => null,
        'active' => false,
        'pending' => false,
        'username' => 'john',
        'email' => 'john@example.com',
    ]);

    $active = UserModel::factory()->createElement([
        'id' => null,
        'active' => true,
        'pending' => false,
        'username' => 'john',
        'email' => 'john@example.com',
    ]);

    expect($this->users->getUserByUsernameOrEmail('john')->id)->toBe($active->id);
});

test('getUserByUserNameOrEmail gets pending users first', function (): void {
    $nonPending = UserModel::factory()->create([
        'active' => false,
        'pending' => false,
        'username' => 'john',
        'email' => 'john@example.com',
    ]);

    $pending = UserModel::factory()->create([
        'id' => null,
        'active' => false,
        'pending' => true,
        'username' => 'john',
        'email' => 'john@example.com',
    ]);

    expect($this->users->getUserByUsernameOrEmail('john')->id)->toBe($pending->id);
});

test('userPreferences', function (): void {
    $user = UserModel::factory()->pending()->createElement();

    expect($this->users->getUserPreferences($user->id))->toBeEmpty();

    $this->users->saveUserPreferences($user, ['foo' => 'bar']);

    expect($this->users->getUserPreferences($user->id))->toBe(['foo' => 'bar']);
    expect($this->users->getUserPreference($user->id, 'foo'))->toBe('bar');
});

test('getActivationUrl', function (): void {
    $user = UserModel::factory()->pending()->createElement();

    expect($this->users->getActivationUrl($user))->toBeUrl();
});

test('getEmailVerifyUrl', function (): void {
    $user = UserModel::factory()->pending()->createElement();

    expect($this->users->getEmailVerifyUrl($user))->toBeUrl();
});

test('getPasswordResetUrl', function (): void {
    $user = UserModel::factory()->pending()->createElement();

    expect($this->users->getPasswordResetUrl($user))->toBeUrl();
});

test('getPasswordResetUrl links console requests to the control panel for users with control panel access', function (): void {
    Edition::set(Edition::Pro);
    $setPasswordPath = Cms::config()->routing->getSetPasswordPath();

    expect($this->users->getPasswordResetUrl(UserModel::factory()->createElement()))
        ->toContain("/$setPasswordPath?code=")
        ->not->toContain('/admin/')
        ->and($this->users->getPasswordResetUrl(UserModel::factory()->admin()->createElement()))
        ->toContain('/admin/set-password?code=');
});

test('removeCredentials', function (): void {
    $userElement = UserModel::factory()->createElement();

    $user = UserModel::findOrFail($userElement->id);
    $user->update([
        'active' => true,
        'pending' => true,
        'password' => Hash::make('password'),
    ]);

    expect($user->active)->toBeTrue();
    expect($user->pending)->toBeTrue();
    expect($user->password)->not()->toBeNull();

    $this->users->removeCredentials($userElement);

    $user = UserModel::findOrFail($userElement->id);

    expect($user->active)->toBeFalse();
    expect($user->pending)->toBeFalse();
    expect($user->password)->toBeNull();
});

test('saveUserPhoto rejects non image filenames', function (): void {
    $user = UserModel::factory()->pending()->createElement();

    $this->users->saveUserPhoto(
        storage_path('framework/testing/avatar.gif'),
        $user,
        'avatar.js',
        'image/gif',
    );
})->throws(ImageException::class, 'User photo must be an image that Craft can manipulate.');

describe('user photos', function (): void {
    beforeEach(function (): void {
        foreach (['user-photo-volume', 'user-photo-trash'] as $disk) {
            config()->set("filesystems.disks.$disk", [
                'driver' => 'local',
                'root' => storage_path("framework/testing/$disk"),
            ]);
        }
        $this->volumeDisk = Storage::fake('user-photo-volume');
        $this->trashDisk = Storage::fake('user-photo-trash');
        $volume = Volume::factory()->create(['disk' => 'user-photo-volume']);
        ProjectConfig::set('users.photoVolumeUid', $volume->uid);

        $this->user = UserModel::factory()->createElement();
        $tempFile = AssetsHelper::tempFilePath('jpg');
        file_put_contents($tempFile, UploadedFile::fake()->image('avatar.jpg')->getContent());
        $this->users->saveUserPhoto($tempFile, $this->user);
        $this->photo = $this->user->getPhoto();
        $this->volumeDisk->assertExists($this->photo->getPath());

        $this->findPhoto = fn (?bool $trashed = false) => Asset::find()->id($this->photo->id)->status(null)->trashed($trashed)->one();
        $this->findTrashedUser = fn () => User::find()->id($this->user->id)->status(null)->trashed()->one();
    });

    afterEach(function (): void {
        Cms::config()->assets->trashDisk(null);
    });

    it('keeps the photo while the user is trashed, without a trash disk', function (): void {
        Elements::deleteElement($this->user);

        expect(($this->findPhoto)())->not->toBeNull();
        $this->volumeDisk->assertExists($this->photo->getPath());

        expect(Elements::restoreElement(($this->findTrashedUser)()))->toBeTrue()
            ->and(User::findOne($this->user->id)->getPhoto()?->id)->toBe($this->photo->id);
    });

    it('trashes the photo with the user and restores it with them, with a trash disk', function (): void {
        Cms::config()->assets->trashDisk('user-photo-trash');

        Elements::deleteElement($this->user);

        expect(($this->findPhoto)())->toBeNull()
            ->and(($this->findPhoto)(true))->not->toBeNull();
        $this->volumeDisk->assertMissing($this->photo->getPath());
        $this->trashDisk->assertExists("{$this->photo->id}.jpg");

        $trashedUser = ($this->findTrashedUser)();
        expect($trashedUser->getPhoto())->toBeNull()
            ->and(Elements::restoreElement($trashedUser))->toBeTrue()
            ->and($trashedUser->getPhoto()?->id)->toBe($this->photo->id)
            ->and(User::findOne($this->user->id)->getPhoto()?->id)->toBe($this->photo->id);
        $this->volumeDisk->assertExists($this->photo->getPath());
    });

    it('doesn’t restore a photo that was deleted before the user', function (): void {
        Cms::config()->assets->trashDisk('user-photo-trash');

        Elements::deleteElement($this->photo);
        Elements::deleteElement(User::findOne($this->user->id));

        expect(Elements::restoreElement(($this->findTrashedUser)()))->toBeTrue()
            ->and(($this->findPhoto)())->toBeNull()
            ->and(($this->findPhoto)(true))->not->toBeNull();
    });

    it('hard-deletes the photo with the user', function (bool $trashDisk, bool $trashFirst): void {
        if ($trashDisk) {
            Cms::config()->assets->trashDisk('user-photo-trash');
        }

        if ($trashFirst) {
            Elements::deleteElement($this->user);
            Elements::deleteElement(($this->findTrashedUser)(), true);
        } else {
            Elements::deleteElement($this->user, true);
        }

        expect(($this->findPhoto)(null))->toBeNull();
        $this->volumeDisk->assertMissing($this->photo->getPath());
        expect($this->trashDisk->allFiles())->toBe([]);
    })->with([
        'without a trash disk' => [false, false],
        'trashed user, without a trash disk' => [false, true],
        'trashed user, with a trash disk' => [true, true],
    ]);

    it('deletes the photo when garbage collection purges the user', function (bool $trashDisk): void {
        if ($trashDisk) {
            Cms::config()->assets->trashDisk('user-photo-trash');
        }

        Elements::deleteElement($this->user);
        DB::table(Table::ELEMENTS)
            ->where('id', $this->user->id)
            ->update(['dateDeleted' => now()->subSeconds(Cms::config()->garbageCollection->softDeleteDuration + 1)]);

        app(HardDeleteElements::class)();

        expect(($this->findTrashedUser)())->toBeNull()
            ->and(($this->findPhoto)(null))->toBeNull();
        $this->volumeDisk->assertMissing($this->photo->getPath());
        expect($this->trashDisk->allFiles())->toBe([]);
    })->with([
        'without a trash disk' => [false],
        'with a trash disk' => [true],
    ]);
});

test('user activation', function (): void {
    $user = UserModel::factory()->pending()->createElement();

    expect($user->getStatus())->toBe(User::STATUS_PENDING);

    $this->users->activateUser($user);

    expect($user->active)->toBeTrue()->and($user->pending)->toBeFalse();

    $user = $this->users->getUserById($user->id);

    expect($user->getStatus())->toBe(User::STATUS_ACTIVE);
});

test('unverify updates the supplied user and is repeatable', function (): void {
    $user = UserModel::factory()->active()->createElement(['unverifiedEmail' => null]);

    $this->users->unverifyEmailForUser($user);
    $this->users->unverifyEmailForUser($user);

    expect($user->unverifiedEmail)->toBe($user->email)
        ->and(UserModel::findOrFail($user->id)->unverifiedEmail)->toBe($user->email);
});

test('account transitions do not publish failed writes', function (string $method, bool $throws): void {
    $user = UserModel::factory()->locked()->pending()->createElement([
        'active' => false,
        'suspended' => $method === 'unsuspendUser',
        'unverifiedEmail' => in_array($method, ['activateUser', 'verifyEmailForUser'], true) ? 'verified@example.test' : null,
    ]);
    $attributes = ['active', 'pending', 'locked', 'suspended', 'unverifiedEmail', 'email', 'username', 'invalidLoginCount', 'lastLoginDate', 'lastInvalidLoginDate'];
    $original = UserModel::findOrFail($user->id)->only($attributes);
    Event::fake([UserActivated::class, UserDeactivated::class, UserSuspended::class, UserUnsuspended::class, UserUnlocked::class, UserLocked::class]);
    Event::listen('eloquent.saving: '.UserModel::class, fn () => $throws ? throw new RuntimeException('Write failed') : false);

    expect(fn () => $this->users->{$method}($user))->toThrow($throws ? RuntimeException::class : InvalidElementException::class);

    foreach ($attributes as $attribute) {
        expect($user->{$attribute})->toBe($original[$attribute]);
    }
    expect(UserModel::findOrFail($user->id)->only($attributes))->toBe($original);
    if (! $throws) {
        expect($user->errors()->isNotEmpty())->toBeTrue();
    }
    Event::assertNothingDispatched();
})->with(['activateUser', 'deactivateUser', 'unlockUser', 'suspendUser', 'unsuspendUser', 'verifyEmailForUser', 'unverifyEmailForUser', 'handleValidLogin', 'handleInvalidLogin', 'setVerificationCodeOnUser'])
    ->with(['save false' => false, 'exception' => true]);

test('invalid account transitions preserve flags and validation feedback', function (string $method): void {
    $user = UserModel::factory()->createElement(['active' => false, 'pending' => false]);
    $user->email = ' invalid ';
    Password::shouldReceive('broker')->never();
    Event::fake([UserActivated::class]);

    expect(fn () => $this->users->{$method}($user))->toThrow(InvalidElementException::class);

    expect($user->active)->toBeFalse()->and($user->pending)->toBeFalse()
        ->and($user->email)->toBe('invalid')->and($user->errors()->has('email'))->toBeTrue()
        ->and(UserModel::findOrFail($user->id)->pending)->toBeFalse();
    Event::assertNothingDispatched();
})->with(['activateUser', 'setVerificationCodeOnUser']);

test('user activation email as username with an unverified email', function (string $method): void {
    $user = UserModel::factory()->pending()->createElement(['unverifiedEmail' => 'verified@example.test']);

    // Set useEmailAsUsername to true and add an unverified email.
    Cms::config()->users->useEmailAsUsername = true;

    Elements::saveElement($user);

    Event::listen(UserActivated::class, function ($event) use ($user): void {
        expect($event->user)->toBe($user)->and($user->active)->toBeTrue()
            ->and($user->email)->toBe('verified@example.test');
    });
    $this->users->{$method}($user);

    expect($user->getStatus())->toBe(User::STATUS_ACTIVE);
    expect($user->username)->toBe($user->email);
    expect(UserModel::findOrFail($user->id)->email)->toBe($user->email)
        ->and($user->unverifiedEmail)->toBeNull();
})->with(['activateUser', 'verifyEmailForUser']);

test('user activation email as username with no unverified email', function (): void {
    $user = UserModel::factory()->pending()->createElement();

    // Run the same test as above but without an unverified email.
    Cms::config()->users->useEmailAsUsername = true;

    // Remove the unverifiedEmail property from the user record - meaning no username will be set.
    $user->unverifiedEmail = null;

    $this->users->activateUser($user);

    $user = $this->users->getUserById($user->id);

    expect($user->getStatus())->toBe(User::STATUS_ACTIVE);
    expect($user->username)->not()->toBe($user->email);
});

test('standalone verification remains saved when activation is cancelled', function (): void {
    $user = UserModel::factory()->pending()->createElement(['active' => false, 'unverifiedEmail' => 'verified@example.test']);
    Event::fake([UserActivated::class]);
    Event::listen(UserActivating::class, fn ($event) => $event->isValid = false);

    expect(fn () => $this->users->verifyEmailForUser($user))->toThrow(InvalidElementException::class);

    expect($user->email)->toBe('verified@example.test')->and($user->unverifiedEmail)->toBeNull()
        ->and($user->active)->toBeFalse()->and($user->pending)->toBeTrue()
        ->and(UserModel::findOrFail($user->id)->email)->toBe($user->email);
    Event::assertNothingDispatched();
});

test('unlock', function (): void {
    $user = UserModel::factory()->locked()->createElement();

    expect($user->locked)->toBeTrue();

    $this->users->unlockUser($user);

    $user = $this->users->getUserById($user->id);

    expect($user->locked)->toBeFalse();
    expect($user->lockoutDate)->toBeNull();
    expect($user->invalidLoginCount)->toBeNull();
});

test('suspend', function (): void {
    $user = UserModel::factory()->active()->createElement();

    expect($user->suspended)->toBeFalse();
    expect($user->getStatus())->toBe(User::STATUS_ACTIVE);

    $this->users->suspendUser($user);

    $user = $this->users->getUserById($user->id);

    expect($user->suspended)->toBeTrue();
    expect($user->getStatus())->toBe(User::STATUS_SUSPENDED);
});

test('unsuspend', function (): void {
    $user = UserModel::factory()->suspended()->createElement();

    expect($user->suspended)->toBeTrue();
    expect($user->getStatus())->toBe(User::STATUS_SUSPENDED);

    $this->users->unsuspendUser($user);

    $user = $this->users->getUserById($user->id);

    expect($user->suspended)->toBeFalse();
    expect($user->getStatus())->not()->toBe(User::STATUS_SUSPENDED);
});

test('shunned messages', function (): void {
    $user = UserModel::factory()->create();

    expect(DB::table(Table::SHUNNEDMESSAGES)->count())->toBe(0);
    expect($this->users->hasUserShunnedMessage($user->id, 'Some message'))->toBeFalse();

    $this->users->shunMessageForUser($user->id, 'Some message');

    expect(DB::table(Table::SHUNNEDMESSAGES)->count())->toBe(1);
    expect($this->users->hasUserShunnedMessage($user->id, 'Some message'))->toBeTrue();

    $this->users->shunMessageForUser($user->id, 'Some message');

    expect(DB::table(Table::SHUNNEDMESSAGES)->count())->toBe(1);
    expect($this->users->hasUserShunnedMessage($user->id, 'Some message'))->toBeTrue();

    $this->users->unshunMessageForUser($user->id, 'Some message');

    expect(DB::table(Table::SHUNNEDMESSAGES)->count())->toBe(0);
    expect($this->users->hasUserShunnedMessage($user->id, 'Some message'))->toBeFalse();
});

test('shunned messages expire', function (): void {
    $user = UserModel::factory()->create();

    $this->users->shunMessageForUser($user->id, 'Some message', now()->addDay());

    expect($this->users->hasUserShunnedMessage($user->id, 'Some message'))->toBeTrue();

    $this->travel(25)->hours();

    expect($this->users->hasUserShunnedMessage($user->id, 'Some message'))->toBeFalse();
});

test('set verification code', function (bool $tokenFailure): void {
    $user = UserModel::factory()->createElement(['active' => false, 'pending' => false]);

    if ($tokenFailure) {
        Password::shouldReceive('getDefaultDriver')->once()->andReturn('users');
        Password::shouldReceive('broker->createToken')->once()->andThrow(new RuntimeException('Token failed'));
        expect(fn () => $this->users->setVerificationCodeOnUser($user))->toThrow(RuntimeException::class, 'Token failed');
        expect($user->pending)->toBeFalse()->and(UserModel::findOrFail($user->id)->pending)->toBeFalse();

        return;
    }

    $verificationCode = $this->users->setVerificationCodeOnUser($user);

    expect(strlen((string) $verificationCode))->toBe(64);
    expect($user->pending)->toBeTrue()->and(UserModel::findOrFail($user->id)->pending)->toBeTrue();
})->with(['success' => false, 'token failure' => true]);

test('assignUserToGroups', function (): void {
    Edition::set(Edition::Pro);

    $user = UserModel::factory()->active()->createElement();

    $group1 = UserGroup::factory()->create();
    $group2 = UserGroup::factory()->create();
    $group3 = UserGroup::factory()->create();

    expect($user->getGroups())->toBeEmpty();

    $this->users->assignUserToGroups($user->id, [$group1->id, $group2->id]);

    $user = $this->users->getUserById($user->id);

    expect($user->getGroups())->toHaveCount(2);

    $this->users->assignUserToGroups($user->id, [$group3->id]);

    $user = $this->users->getUserById($user->id);

    expect($user->getGroups())->toHaveCount(1);
});

test('account changes invalidate cached user index queries', function (Closure $createUser, Closure $isListed, Closure $change): void {
    $user = $createUser();
    $group = UserGroup::factory()->create();

    // Index queries are cached without specific IDs, so they depend on the user type’s tags
    expect($isListed($user, $group))->toBeFalse();

    $change($user, $group);

    expect($isListed($user, $group))->toBeTrue();
})->with([
    'suspendUser' => [
        fn () => UserModel::factory()->active()->createElement(),
        fn (User $user) => in_array($user->id, User::find()->status(User::STATUS_SUSPENDED)->cache()->ids()),
        fn (User $user) => app(Users::class)->suspendUser($user),
    ],
    'activateUser' => [
        fn () => UserModel::factory()->pending()->createElement(['active' => false]),
        fn (User $user) => in_array($user->id, User::find()->status(User::STATUS_ACTIVE)->cache()->ids()),
        fn (User $user) => app(Users::class)->activateUser($user),
    ],
    'handleValidLogin' => [
        fn () => UserModel::factory()->active()->createElement(['lastLoginDate' => null]),
        fn (User $user) => User::find()->status(null)->cache()->collect()
            ->firstWhere('id', $user->id)?->lastLoginDate !== null,
        fn (User $user) => app(Users::class)->handleValidLogin($user),
    ],
    'assignUserToGroups' => [
        fn () => UserModel::factory()->active()->createElement(),
        fn (User $user, UserGroup $group) => in_array($user->id, User::find()->groupId($group->id)->cache()->ids()),
        fn (User $user, UserGroup $group) => app(Users::class)->assignUserToGroups($user->id, [$group->id]),
    ],
]);

test('assignUserToDefaultGroup', function (): void {
    $user = UserModel::factory()->active()->createElement();

    $group = UserGroup::factory()->create();

    ProjectConfig::set('users.defaultGroup', $group->uid);

    $this->users->assignUserToDefaultGroup($user);

    $user = $this->users->getUserById($user->id);

    expect($user->getGroups())->toHaveCount(1);
    expect($user->getGroups()[0]->name)->toBe($group->name);
});

test('handleInvalidLogin', function (): void {
    Date::setTestNow(now('UTC'));

    $user = UserModel::factory()->active()->createElement();

    $this->users->handleInvalidLogin($user);

    $user = UserModel::findOrFail($user->id);

    expect($user->invalidLoginCount)->toBe(1);
    expect($user->invalidLoginWindowStart->getTimestamp())->toBe(now()->startOfSecond()->getTimestamp());
    expect($user->lastInvalidLoginDate->getTimestamp())->toBe(now()->startOfSecond()->getTimestamp());
    expect($user->lastLoginAttemptIp)->toBeNull();
});

test('handleInvalidLogin stores ip', function (): void {
    Cms::config()->security->storeUserIps = true;

    $user = UserModel::factory()->active()->createElement();

    $this->users->handleInvalidLogin($user);

    $user = UserModel::findOrFail($user->id);

    expect($user->lastLoginAttemptIp)->not()->toBeNull();
});

test('handleInvalidLogin without limit', function (): void {
    Cms::config()->security->maxInvalidLogins = false;
    Cms::config()->security->storeUserIps = true;

    $user = UserModel::factory()->active()->createElement();

    $this->users->handleInvalidLogin($user);

    $user = UserModel::findOrFail($user->id);

    expect($user->invalidLoginWindowStart)->toBeNull();
    expect($user->invalidLoginCount)->toBeNull();
    expect($user->lockoutDate)->toBeNull();
    expect($user->lastLoginAttemptIp)->not()->toBeNull();
    expect($user->lastInvalidLoginDate)->not()->toBeNull();
});

test('handleInvalidLogin with max outside window', function (): void {
    Date::setTestNow(now('UTC'));

    $user = UserModel::factory()->active()->createElement([
        'invalidLoginWindowStart' => null,
    ]);

    Cms::config()->security->maxInvalidLogins = 1;

    $this->users->handleInvalidLogin($user);

    $user = UserModel::findOrFail($user->id);

    expect($user->invalidLoginCount)->toBe(1);
    expect($user->locked)->toBeFalse();
    expect($user->invalidLoginWindowStart->getTimestamp())->toBe(now()->startOfSecond()->getTimestamp());
    expect($user->lockoutDate)->toBeNull();
});

test('handleInvalidLogin inside window', function (): void {
    Event::fake();
    Date::setTestNow(now('UTC'));

    $activeUser = UserModel::factory()->active()->createElement();

    UserModel::findOrFail($activeUser->id)->update([
        'invalidLoginWindowStart' => now(),
        'invalidLoginCount' => 1,
    ]);

    // 3 max - that's important for a little bit later. Also a 2 day invalidLoginWindowDuration
    Cms::config()->security->maxInvalidLogins = 3;
    Cms::config()->security->invalidLoginWindowDuration = 172800;

    // 1 st invalid login.
    $this->users->handleInvalidLogin($activeUser);

    // This should just increment the invalidLoginCount
    $user = UserModel::findOrFail($activeUser->id);
    expect($user->invalidLoginCount)->toBe(2);
    expect($user->locked)->toBeFalse();

    // 2nd invalid login.
    $this->users->handleInvalidLogin($activeUser);

    Event::assertDispatchedOnce(UserLocked::class);

    $user = UserModel::findOrFail($user->id);
    expect($user->locked)->toBeTrue();
    expect($user->invalidLoginCount)->toBeNull();
    expect($user->invalidLoginWindowStart)->toBeNull();
    expect($user->lockoutDate->getTimestamp())->toBe(now()->startOfSecond()->getTimestamp());
    expect(value($activeUser->getMetadata()['Login fail count']))->toBe('3');
});

test('handleValidLogin', function (): void {
    $activeUser = UserModel::factory()->active()->createElement();

    $user = UserModel::findOrFail($activeUser->id);

    expect($user->lastLoginDate)->toBeNull();

    $this->users->handleValidLogin($activeUser);

    expect($user->fresh()->lastLoginDate)->not()->toBeNull();
    expect($user->fresh()->lastLoginAttemptIp)->toBeNull();
});

test('handleValidLogin with ip collection', function (): void {
    Cms::config()->security->storeUserIps = true;

    $activeUser = UserModel::factory()->active()->createElement();

    $user = UserModel::findOrFail($activeUser->id);

    expect($user->fresh()->lastLoginAttemptIp)->toBeNull();

    $this->users->handleValidLogin($activeUser);

    expect($user->fresh()->lastLoginAttemptIp)->not()->toBeNull();
});

test('handleValidLogin clears values', function (): void {
    $activeUser = UserModel::factory()->active()->createElement();

    $user = UserModel::findOrFail($activeUser->id);
    $user->update([
        'invalidLoginWindowStart' => now(),
        'invalidLoginCount' => 5,
    ]);

    $this->users->handleValidLogin($activeUser);

    $user = UserModel::findOrFail($activeUser->id);
    expect($user->invalidLoginWindowStart)->toBeNull();
    expect($user->invalidLoginCount)->toBeNull();
});

test('an expired lockout counts as unlocked until the next login attempt clears it', function (string $attempt): void {
    Event::fake([UserUnlocked::class, UserLocked::class]);
    Cms::config()->security->cooldownDuration = 300;
    Cms::config()->security->maxInvalidLogins = 2;
    $user = UserModel::factory()->active()->createElement();
    UserModel::whereKey($user->id)->update(['locked' => true, 'lockoutDate' => now('UTC')->subMinutes(10)]);

    // Loading the user doesn't write the unlock
    $user = $this->users->getUserById($user->id);

    expect($user->isLocked())->toBeFalse()
        ->and(app(AuthMethods::class)->getAuthError($user))->toBeNull()
        ->and(UserModel::findOrFail($user->id)->locked)->toBeTrue();
    Event::assertNotDispatched(UserUnlocked::class);

    if ($attempt === 'valid') {
        $this->users->handleValidLogin($user);

        expect(UserModel::findOrFail($user->id))
            ->locked->toBeFalse()
            ->lockoutDate->toBeNull();
    } else {
        // The old lockout doesn't count, so it takes the full limit to lock them again
        $this->users->handleInvalidLogin($user);
        expect(UserModel::findOrFail($user->id))->locked->toBeFalse()->invalidLoginCount->toBe(1);

        $this->users->handleInvalidLogin($user);
        expect($user->isLocked())->toBeTrue();
        Event::assertDispatchedOnce(UserLocked::class);
    }

    Event::assertDispatchedOnce(UserUnlocked::class);
})->with(['valid', 'invalid']);

test('setVerificationCodeOnUser creates a valid broker token', function (): void {
    $user = UserModel::factory()->createElement();
    $token = $this->users->setVerificationCodeOnUser($user);

    expect(Password::broker()->tokenExists($user, $token))->toBeTrue();
});

test('sendActivationEmail', function (): void {
    Notification::fake();

    $user = UserModel::factory()->createElement([
        'active' => false,
        'pending' => true,
    ]);

    $this->users->sendActivationEmail($user);

    Notification::assertSentTo(
        $user,
        ActivationNotification::class,
        fn ($notification, $channels) => in_array(MailChannel::class, $channels)
    );
});

test('mail notifications use the user preferred language as the Laravel locale', function (): void {
    Mail::fake();

    $originalLocale = app()->getLocale();
    $capturedLocale = null;

    $user = UserModel::factory()->createElement();
    $this->users->saveUserPreferences($user, [
        'language' => 'de',
        'locale' => 'fr-BE',
    ]);

    $user->notifyNow(new class(function (string $locale) use (&$capturedLocale): void {
        $capturedLocale = $locale;
    }) extends LaravelNotification {
        public function __construct(private readonly Closure $captureLocale) {}

        public function via(mixed $notifiable): array
        {
            return [MailChannel::class];
        }

        public function toMail(mixed $notifiable): MailMessage
        {
            ($this->captureLocale)(app()->getLocale());

            return (new MailMessage)->line('Test');
        }
    });

    expect($capturedLocale)
        ->toBe('de')
        ->and(app()->getLocale())->toBe($originalLocale);
});

test('canImpersonate', function (): void {
    Edition::set(Edition::Pro);

    $admin1 = UserModel::factory()->active()->admin()->createElement();
    $admin2 = UserModel::factory()->active()->admin()->createElement();
    $user1 = UserModel::factory()->active()->createElement();
    $user2 = UserModel::factory()->active()->createElement();

    // Admins can impersonate anyone
    expect($this->users->canImpersonate($admin1, $user1))->toBeTrue();
    expect($this->users->canImpersonate($admin1, $admin2))->toBeTrue();

    // A normal user cannot impersonate an admin
    expect($this->users->canImpersonate($user1, $admin1))->toBeFalse();

    // A normal user cannot impersonate another user without the permission
    expect($this->users->canImpersonate($user1, $user2))->toBeFalse();
    UserPermissions::saveUserPermissions($user1->id, ['viewUsers', 'editUsers', 'impersonateUsers']);
    expect($this->users->canImpersonate($user1, $user2))->toBeTrue();
});

test('destroyOtherSessions destroys all of the user’s sessions when they aren’t signed in', function (): void {
    $user = UserModel::factory()->active()->createElement();
    $otherUser = UserModel::factory()->active()->createElement();
    $rememberToken = UserModel::findOrFail($user->id)->getRememberToken();

    foreach ([[$user, 'session-a'], [$user, 'session-b'], [$otherUser, 'session-other']] as [$sessionUser, $id]) {
        DB::table(Table::SESSIONS)->insert([
            'id' => $id,
            'user_id' => $sessionUser->id,
            'payload' => '',
            'last_activity' => time(),
        ]);
    }

    $this->users->destroyOtherSessions($user);

    expect(DB::table(Table::SESSIONS)->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table(Table::SESSIONS)->where('user_id', $otherUser->id)->count())->toBe(1)
        ->and(UserModel::findOrFail($user->id)->getRememberToken())->not->toBe($rememberToken);
});

test('destroyOtherSessions preserves the current session', function (): void {
    $user = UserModel::factory()->active()->createElement();
    actingAs($user);
    request()->setLaravelSession(app(Session::class));
    $currentSessionId = request()->session()->getId();

    foreach ([$currentSessionId, 'session-stale'] as $id) {
        DB::table(Table::SESSIONS)->insert([
            'id' => $id,
            'user_id' => $user->id,
            'payload' => '',
            'last_activity' => time(),
        ]);
    }

    $this->users->destroyOtherSessions($user);

    expect(DB::table(Table::SESSIONS)->where('user_id', $user->id)->pluck('id')->all())->toBe([$currentSessionId]);
});

test('a user model respects a custom gate’s restrictions on individual abilities', function (): void {
    $gate = new class(app(), fn () => null) extends LaravelGate
    {
        public function check($abilities, $arguments = []): bool
        {
            return $abilities !== 'publish' && parent::check($abilities, $arguments);
        }
    };
    $gate->define('publish', fn () => true);
    $gate->define('edit', fn () => true);
    app()->instance(Gate::class, $gate);

    $user = new UserModel;
    expect($user->can('publish'))->toBeFalse()
        ->and($user->can('edit'))->toBeTrue();
});

test('a user model’s element follows changes to the model and its element record', function (): void {
    $model = UserModel::findOrFail(UserModel::factory()->create(['firstName' => 'Ada'])->id);

    expect($model->asElement()->firstName)->toBe('Ada');

    $model->element->enabled = false;

    expect($model->asElement()->enabled)->toBeFalse();

    $model->firstName = 'Grace';

    expect($model->asElement()->firstName)->toBe('Grace');
});

test('a user model’s element has its element record’s dates', function (): void {
    $id = UserModel::factory()->create()->id;

    DB::table(Table::ELEMENTS)->where('id', $id)->update([
        'dateCreated' => '2020-01-01 12:00:00',
        'dateUpdated' => '2020-01-02 12:00:00',
    ]);
    DB::table(Table::USERS)->where('id', $id)->update([
        'dateCreated' => '2024-01-01 00:00:00',
        'dateUpdated' => '2024-01-02 00:00:00',
    ]);

    $element = UserModel::findOrFail($id)->asElement();
    $queried = User::find()->id($id)->status(null)->one();

    expect($queried->dateCreated->format('Y-m-d'))->toBe('2020-01-01')
        ->and($element->dateCreated?->getTimestamp())->toBe($queried->dateCreated->getTimestamp())
        ->and($element->dateUpdated?->getTimestamp())->toBe($queried->dateUpdated->getTimestamp());
});

test('the current user’s element has its custom field values', function (): void {
    $field = Field::factory()->create(['handle' => 'bio', 'type' => PlainText::class]);
    Fields::refreshFields();
    $layout = Fields::getLayoutByType(User::class);
    $layout->tab('Profile', fn (FieldLayoutTab $tab) => $tab->add(new CustomField(config: [
        'fieldUid' => $field->uid,
        'uid' => Str::uuid()->toString(),
    ])));
    expect(Fields::saveLayout($layout))->toBeTrue();

    $user = UserModel::factory()->createElement();
    $user->setFieldValue('bio', 'Hello');
    Elements::saveElement($user);

    actingAs(UserModel::findOrFail($user->id));

    expect(currentUserElement()->getFieldValue('bio'))->toBe('Hello');
});
