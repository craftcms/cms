<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Folders;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Database\Factories\AssetFactory;
use CraftCms\Cms\Database\Factories\UserFactory;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Field\Assets as AssetsField;
use CraftCms\Cms\Filesystem\Exceptions\InvalidSubpathException;
use CraftCms\Cms\Http\Controllers\Elements\ElementSelectorModalController;
use CraftCms\Cms\Http\Controllers\Elements\UpdateFieldLayoutController;
use CraftCms\Cms\Http\Controllers\Users\SaveUserController;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Users;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    Edition::set(Edition::Team);
});

it('succeeds when user edits their own profile without changing email or password', function (): void {
    $user = UserFactory::new()->createElement();

    actingAs($user)->post(action(SaveUserController::class), [
        'userId' => $user->id,
        'firstName' => 'Updated',
        'lastName' => 'User',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($user->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->firstName)->toBe('Updated');
    expect($updatedUser->lastName)->toBe('User');
});

it('returns names derived from the submitted names', function (array $params, string $name, string $friendlyName): void {
    $user = UserFactory::new()->createElement([
        'username' => 'nameless',
        'fullName' => null,
        'firstName' => null,
        'lastName' => null,
    ]);

    actingAs($user)->postJson(action(SaveUserController::class), [
        'userId' => $user->id,
        ...$params,
    ])
        ->assertOk()
        ->assertJsonPath('user.fullName', $name)
        ->assertJsonPath('user.name', $name)
        ->assertJsonPath('user.friendlyName', $friendlyName);
})->with([
    'full name' => [['fullName' => 'New Person'], 'New Person', 'New'],
    'first and last names' => [['firstName' => 'New', 'lastName' => 'Person'], 'New Person', 'New'],
]);

it('returns names set explicitly while saving', function (string $friendlyName, ?string $expectedFriendlyName): void {
    $user = UserFactory::new()->createElement();

    Event::listen(function (ElementSaving $event) use ($friendlyName): void {
        if ($event->element instanceof User) {
            $event->element->setName('Custom Name');
            $event->element->setFriendlyName($friendlyName);
        }
    });

    actingAs($user)->postJson(action(SaveUserController::class), [
        'userId' => $user->id,
        'fullName' => 'New Person',
    ])
        ->assertOk()
        ->assertJsonPath('user.fullName', 'New Person')
        ->assertJsonPath('user.name', 'Custom Name')
        ->assertJsonPath('user.friendlyName', $expectedFriendlyName);
})->with([
    'friendly name' => ['Custom', 'Custom'],
    'empty friendly name' => ['', null],
]);

describe('photo selection', function (): void {
    beforeEach(function (): void {
        $this->user = User::findOne();
        config()->set('filesystems.disks.profile-photos', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/profile-photos'),
        ]);
        $this->disk = Storage::fake('profile-photos');
        $this->volume = Volume::factory()->create(['disk' => 'profile-photos']);
        ProjectConfig::set('users.photoVolumeUid', $this->volume->uid);
        ProjectConfig::set('users.photoSubpath', 'profiles/{id}');
        $this->folder = app(Users::class)->userPhotoFolder($this->user);
        $this->photo = AssetFactory::new()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'filename' => 'avatar.png',
        ]);
        $this->bytes = UploadedFile::fake()->image('avatar.png', 20, 20)->getContent();
        $this->disk->put($this->photo->getPath(), $this->bytes);
        actingAs($this->user);
    });

    it('allows profile edits and photo removal after the photo volume is unset', function (): void {
        $this->user->setPhoto($this->photo);
        Elements::saveElement($this->user);
        ProjectConfig::set('users.photoVolumeUid', null);

        post(action(SaveUserController::class), [
            'userId' => $this->user->id,
            'firstName' => 'Updated',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $user = User::findOne($this->user->id);
        expect($user->firstName)->toBe('Updated')
            ->and($user->photoId)->toBe($this->photo->id);

        post(action(SaveUserController::class), [
            'userId' => $user->id,
            'deletePhoto' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        expect(User::findOne($user->id)->photoId)->toBeNull();
    });

    it('uses an uploaded asset selected in the photo folder as the user photo', function (): void {
        post(action(SaveUserController::class), [
            'userId' => $this->user->id,
            'photo' => [$this->photo->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $photos = Asset::find()->folderId($this->folder->id)->all();
        expect(User::findOne($this->user->id)->photoId)->toBe($this->photo->id)
            ->and(array_map(fn (Asset $photo) => [$photo->id, $photo->getFilename()], $photos))
            ->toBe([[$this->photo->id, 'avatar.png']]);
    });

    it('copies a selected asset that’s used elsewhere without changing the source', function (string $use): void {
        ProjectConfig::set('users.photoSubpath', $this->folder->path);

        if (in_array($use, ['photo', 'trashed user’s photo'], true)) {
            $otherUser = UserFactory::new()->createElement();
            $otherUser->setPhoto($this->photo);
            Elements::saveElement($otherUser, false);

            if ($use === 'trashed user’s photo') {
                Elements::deleteElement($otherUser);
            }
        } else {
            $field = Fields::createField(['type' => AssetsField::class, 'name' => 'Images', 'handle' => 'images']);
            Fields::saveField($field);
            $source = UserFactory::new()->createElement();

            if ($use === 'relation') {
                DB::table(Table::RELATIONS)->insert([
                    'fieldId' => $field->id,
                    'sourceId' => $source->id,
                    'targetId' => $this->photo->id,
                    'dateCreated' => now(),
                    'dateUpdated' => now(),
                    'uid' => fake()->uuid(),
                ]);
            } else {
                DB::table(Table::FIELDREFERENCES)->insert([
                    'fieldId' => $field->id,
                    'fieldInstanceUid' => fake()->uuid(),
                    'sourceId' => $source->id,
                    'sourceSiteId' => $source->siteId,
                    'targetId' => $this->photo->id,
                ]);
                Elements::deleteElement($source);
            }
        }

        post(action(SaveUserController::class), [
            'userId' => $this->user->id,
            'photo' => [$this->photo->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $saved = User::findOne($this->user->id)->getPhoto();
        expect($saved)->not->toBeNull()
            ->and($saved->id)->not->toBe($this->photo->id)
            ->and($saved->folderId)->toBe($this->folder->id)
            ->and($this->disk->get($this->photo->getPath()))->toBe($this->bytes);

        post(action(SaveUserController::class), [
            'userId' => $this->user->id,
            'photo' => [$saved->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        expect(User::findOne($this->user->id)->photoId)->toBe($saved->id);

        post(action(SaveUserController::class), [
            'userId' => $this->user->id,
            'photo' => [],
        ])->assertRedirect()->assertSessionHasNoErrors();

        expect(User::findOne($this->user->id)->photoId)->toBeNull()
            ->and(Asset::findOne($this->photo->id))->not->toBeNull()
            ->and($this->disk->get($this->photo->getPath()))->toBe($this->bytes);
    })->with(['photo', 'trashed user’s photo', 'relation', 'trashed element’s reference']);

    it('keeps the previous photo when a selected asset is copied', function (): void {
        ProjectConfig::set('users.photoSubpath', $this->folder->path);
        $previous = AssetFactory::new()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'filename' => 'previous.png',
        ]);
        $previousBytes = UploadedFile::fake()->image('previous.png', 30, 30)->getContent();
        $this->disk->put($previous->getPath(), $previousBytes);
        $this->user->setPhoto($previous);
        Elements::saveElement($this->user, false);
        $otherUser = UserFactory::new()->createElement();
        $otherUser->setPhoto($this->photo);
        Elements::saveElement($otherUser, false);

        post(action(SaveUserController::class), [
            'userId' => $this->user->id,
            'photo' => [$this->photo->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $previous = Asset::findOne($previous->id);
        expect(User::findOne($this->user->id)->photoId)->not->toBeIn([$previous->id, $this->photo->id])
            ->and($previous->getFilename())->toBe('previous.png')
            ->and($this->disk->get($previous->getPath()))->toBe($previousBytes);
    });

    it('shows the photo selection when the form refreshes, without saving it', function (bool $hasPhoto): void {
        if ($hasPhoto) {
            $this->user->setPhoto($this->photo);
            Elements::saveElement($this->user);
        }

        $selection = $hasPhoto ? [] : [$this->photo->id];

        postJson(action(UpdateFieldLayoutController::class), [
            'elementType' => User::class,
            'elementId' => $this->user->id,
            'photo' => $selection,
        ])->assertOk()->assertJsonPath('ui.values.photo', $selection);

        expect(User::findOne($this->user->id)->photoId)->toBe($hasPhoto ? $this->photo->id : null);
    })->with([
        'picked' => [false],
        'removed' => [true],
    ]);

    it('shows the stored photo when the form refreshes without applying params', function (): void {
        postJson(action(UpdateFieldLayoutController::class), [
            'elementType' => User::class,
            'elementId' => $this->user->id,
            'applyParams' => 0,
            'photo' => [$this->photo->id],
        ])->assertOk()->assertJsonPath('ui.values.photo', []);
    });

    it('only uses a selected asset the user uploaded or can delete as their photo', function (bool $ownUpload): void {
        Edition::set(Edition::Pro);
        $user = UserFactory::new()->createElement();
        $volumeUid = $this->volume->uid;
        UserPermissions::saveUserPermissions($user->id, ['accessCp', "viewAssets:$volumeUid", "viewPeerAssets:$volumeUid"]);
        ProjectConfig::set('users.photoSubpath', $this->folder->path);
        DB::table(Table::ASSETS)->where('id', $this->photo->id)->update(['uploaderId' => $ownUpload ? $user->id : $this->user->id]);

        actingAs($user)->post(action(SaveUserController::class), [
            'userId' => $user->id,
            'photo' => [$this->photo->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        expect(User::findOne($user->id)->photoId === $this->photo->id)->toBe($ownUpload);
    })->with(['own upload' => true, 'peer upload' => false]);

    it('rejects assets outside the configured photo folder', function (string $location): void {
        $volume = $location === 'other volume'
            ? Volume::factory()->create(['disk' => 'profile-photos'])
            : $this->volume;
        Volumes::reset();
        $path = match ($location) {
            'parent' => 'profiles',
            'sibling' => 'profiles/another-user',
            'child' => $this->folder->path.'child',
            default => $this->folder->path,
        };
        $folder = app(Folders::class)->ensureFolderByFullPathAndVolume($path, Volumes::getVolumeById($volume->id));
        $photo = AssetFactory::new()->createElement(['volumeId' => $volume->id, 'folderId' => $folder->id]);

        post(action(SaveUserController::class), [
            'userId' => $this->user->id,
            'firstName' => 'Should not save',
            'photo' => [$photo->id],
        ])->assertRedirect()->assertSessionHasErrors('photo');

        expect(User::findOne($this->user->id)->photoId)->toBeNull()
            ->and(User::findOne($this->user->id)->firstName)->toBe($this->user->firstName);
    })->with(['parent', 'sibling', 'child', 'other volume']);

    it('rejects invalid photo selections', function (array $selection): void {
        post(action(SaveUserController::class), [
            'userId' => $this->user->id,
            'photo' => $selection,
        ])->assertRedirect()->assertSessionHasErrors();

        expect(User::findOne($this->user->id)->photoId)->toBeNull();
    })->with([
        'missing asset' => [[999999]],
        'non-integer' => [['invalid']],
        'multiple assets' => [[1, 2]],
    ]);

    it('saves an empty photo selection when the user has no photo', function (): void {
        post(action(SaveUserController::class), [
            'userId' => $this->user->id,
            'photo' => [],
        ])->assertRedirect()->assertSessionHasNoErrors();

        expect(User::findOne($this->user->id)->photoId)->toBeNull();
    });

    it('rejects a non-image asset', function (): void {
        $photo = AssetFactory::new()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'filename' => 'document.txt',
            'kind' => 'text',
        ]);

        post(action(SaveUserController::class), [
            'userId' => $this->user->id,
            'photo' => [$photo->id],
        ])->assertRedirect()->assertSessionHasErrors('photo');

        expect(User::findOne($this->user->id)->photoId)->toBeNull();
    });

    it('rejects photos that aren’t images', function (Closure $photo): void {
        post(action(SaveUserController::class), [
            'userId' => $this->user->id,
            'firstName' => 'Should not save',
            'photo' => $photo(),
        ], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors(['photo' => t('The user photo provided is not an image.')]);

        expect(User::findOne($this->user->id))
            ->photoId->toBeNull()
            ->firstName->toBe($this->user->firstName);
    })->with([
        'base64 text' => fn () => ['filename' => 'note.txt', 'data' => 'data:text/plain;base64,YQ=='],
        'base64 text named as an image' => fn () => ['filename' => 'note.png', 'data' => 'data:text/plain;base64,YQ=='],
        'uploaded text named as an image' => fn () => UploadedFile::fake()->createWithContent('note.png', 'a'),
        'base64 text named as an SVG' => fn () => ['filename' => 'note.svg', 'data' => 'data:text/plain;base64,YQ=='],
        'base64 data without a type or extension' => fn () => ['filename' => 'portrait', 'data' => 'data:base64,YQ=='],
    ]);

    it('saves base64 photo data named without an extension', function (string $filename): void {
        postJson(action(SaveUserController::class), [
            'userId' => $this->user->id,
            'photo' => [
                'filename' => $filename,
                'data' => 'data:image/png;base64,'.base64_encode($this->bytes),
            ],
        ])->assertOk();

        $photo = User::findOne($this->user->id)->getPhoto();
        expect($photo->getFilename())->toBe("$filename.png")
            ->and($this->disk->mimeType($photo->getPath()))->toBe('image/png');
    })->with(['portrait', '0']);

    it('rejects an image the user cannot view', function (): void {
        $user = UserFactory::new()->createElement();
        ProjectConfig::set('users.photoSubpath', $this->folder->path);

        actingAs($user)->post(action(SaveUserController::class), [
            'userId' => $user->id,
            'photo' => [$this->photo->id],
        ])->assertForbidden();

        expect(User::findOne($user->id)->photoId)->toBeNull();
    });

    it('creates the configured folder and enables uploads to it', function (): void {
        ProjectConfig::set('users.photoSubpath', 'new-photos/{id}');
        $path = "new-photos/{$this->user->id}";
        $this->disk->assertMissing($path);

        get(cp_url('myaccount'))->assertOk()->assertInertia(function (AssertableInertia $page): void {
            $nodes = flattenUiNodes($page->toArray()['props']['ui']['nodes']);
            $control = collect($nodes)->firstWhere('control.path', ['photo'])['control'];
            $folder = app(Users::class)->userPhotoFolder($this->user);

            expect($control['props']['sources'])->toBe(["volume:{$this->volume->uid}/folder:{$folder->uid}"])
                ->and($control['props']['criteria'])->toBe(['volumeId' => $this->volume->id, 'folderId' => $folder->id, 'kind' => 'image'])
                ->and($control['props']['canUpload'])->toBeTrue()
                ->and($control['props']['uploadParams'])->toBe(['folderId' => $folder->id])
                ->and($control['props']['showFolders'])->toBeFalse();
        });

        $this->disk->assertExists($path);
    });

    it('only lists images in the photo folder without child folders', function (): void {
        AssetFactory::new()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'filename' => 'document.txt',
            'kind' => 'text',
        ]);
        app(Folders::class)->ensureFolderByFullPathAndVolume($this->folder->path.'child', $this->folder->getVolume());

        $response = postJson(action(ElementSelectorModalController::class), [
            'context' => 'modal',
            'elementType' => Asset::class,
            'sources' => ["volume:{$this->volume->uid}/folder:{$this->folder->uid}"],
            'criteria' => ['volumeId' => $this->volume->id, 'folderId' => $this->folder->id, 'kind' => 'image'],
            'showFolders' => false,
            'viewMode' => 'table',
        ])->assertOk();

        expect(array_column($response->json('props.data'), 'id'))->toBe([$this->photo->id]);
    });

    it('rejects traversal in the rendered photo subpath', function (string $subpath): void {
        ProjectConfig::set('users.photoSubpath', $subpath);

        expect(fn () => app(Users::class)->userPhotoFolder($this->user))
            ->toThrow(InvalidSubpathException::class);
    })->with(['../outside', 'profiles/../outside', 'profiles\\..\\outside']);
});

it('succeeds when user changes their email with correct current password', function (): void {
    $user = UserFactory::new()->createElement();

    actingAs($user)->post(action(SaveUserController::class), [
        'userId' => $user->id,
        'email' => 'newemail@example.com',
        'password' => 'password',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($user->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->email)->toBe('newemail@example.com');
});

it('fails when user changes email without providing current password', function (): void {
    $user = UserFactory::new()->createElement();

    actingAs($user)->post(action(SaveUserController::class), [
        'userId' => $user->id,
        'email' => 'newemail@example.com',
    ])
        ->assertRedirect()
        ->assertSessionHasErrors(['currentPassword']);
});

it('fails when user changes email with incorrect current password', function (): void {
    $user = UserFactory::new()->createElement();

    actingAs($user)->post(action(SaveUserController::class), [
        'userId' => $user->id,
        'email' => 'newemail@example.com',
        'password' => 'wrongpassword',
    ])
        ->assertRedirect()
        ->assertSessionHasErrors(['currentPassword']);
});

it('succeeds when user sets new password with correct current password', function (): void {
    $user = UserFactory::new()->createElement();
    $originalPassword = $user->password;

    actingAs($user)->post(action(SaveUserController::class), [
        'userId' => $user->id,
        'newPassword' => 'newSecurePassword123!',
        'password' => 'password',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($user->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->password)->not->toBe($originalPassword);
});

it('fails when user sets new password without current password', function (): void {
    $user = UserFactory::new()->createElement();

    actingAs($user)->post(action(SaveUserController::class), [
        'userId' => $user->id,
        'newPassword' => 'newSecurePassword123!',
    ])
        ->assertRedirect()
        ->assertSessionHasErrors(['currentPassword']);
});

it('fails when user sets new password with incorrect current password', function (): void {
    $user = UserFactory::new()->createElement();

    actingAs($user)->post(action(SaveUserController::class), [
        'userId' => $user->id,
        'newPassword' => 'newSecurePassword123!',
        'password' => 'wrongpassword',
    ])
        ->assertRedirect()
        ->assertSessionHasErrors(['currentPassword']);
});

it('can use currentPassword field instead of password for verification', function (): void {
    $user = UserFactory::new()->createElement();

    actingAs($user)->post(action(SaveUserController::class), [
        'userId' => $user->id,
        'email' => 'newemail@example.com',
        'currentPassword' => 'password',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($user->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->email)->toBe('newemail@example.com');
});

it('can update username when editing own profile', function (): void {
    $user = UserFactory::new()->createElement();

    actingAs($user)->post(action(SaveUserController::class), [
        'userId' => $user->id,
        'username' => 'newusername',
        'password' => 'password',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($user->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->username)->toBe('newusername');
});

it('properly handles email with leading/trailing spaces when editing', function (): void {
    $user = UserFactory::new()->createElement();

    actingAs($user)->post(action(SaveUserController::class), [
        'userId' => $user->id,
        'email' => '  trimmed@example.com  ',
        'password' => 'password',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($user->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->email)->toBe('trimmed@example.com');
});

it('returns proper error message on validation failure', function (): void {
    $user = UserFactory::new()->createElement();

    $response = actingAs($user)->postJson(action(SaveUserController::class), [
        'userId' => $user->id,
        'email' => 'invalid-email',
    ]);

    $response->assertBadRequest();

    $content = $response->json();
    expect($content)->toHaveKey('errors');
    expect($content['errors'])->toHaveKey('email');
});

it('does not require password when only changing name fields', function (): void {
    $user = UserFactory::new()->createElement();

    actingAs($user)->post(action(SaveUserController::class), [
        'userId' => $user->id,
        'firstName' => 'John',
        'lastName' => 'Doe',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($user->id)->one();
    expect($updatedUser)->not->toBeNull();
    expect($updatedUser->firstName)->toBe('John');
    expect($updatedUser->lastName)->toBe('Doe');
});

it('returns proper response on success', function (): void {
    $user = UserFactory::new()->createElement();

    $response = actingAs($user)->postJson(action(SaveUserController::class), [
        'userId' => $user->id,
        'firstName' => 'Updated',
    ]);

    $response->assertOk();

    $content = $response->json();
    expect($content)->toHaveKey('modelId');
    expect($content)->toHaveKey('user');
    expect($content['message'])->toBe('User saved.');
});

it('shares the success flash with the profile screen after a CP save', function (): void {
    $user = User::findOne();

    actingAs($user)->post(cp_url('actions/users/save-user'), [
        'userId' => $user->id,
        'firstName' => 'Updated',
    ])->assertRedirect(cp_url('myaccount'));

    get(cp_url('myaccount'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('users/Edit'))
        ->assertCpMessage('success', t('{type} saved.', ['type' => User::displayName()]));
});

it('shows validation errors on the profile screen after a failed CP save', function (): void {
    $user = User::findOne();

    actingAs($user)->post(cp_url('actions/users/save-user'), [
        'userId' => $user->id,
        'username' => '',
    ])
        ->assertRedirect()
        ->assertSessionHasErrors(['username']);

    // The error bag must not contain empty attribute entries — Inertia's
    // middleware resolves each entry's first message when rendering the
    // next page, and used to 500 on the empty 'email' entry that the
    // unverifiedEmail error copying left behind.
    $errors = session('errors')->getBag('default')->getMessages();
    expect(array_filter($errors, fn (array $messages) => $messages === []))->toBe([]);

    Pest\Laravel\get(cp_url('myaccount'))->assertOk();
});

it('redirects CP saves without a redirect param back to the profile screen', function (): void {
    $user = User::findOne();

    actingAs($user)->post(cp_url('actions/users/save-user'), [
        'userId' => $user->id,
        'firstName' => 'Updated',
    ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(cp_url('myaccount'));
});

it('can edit own profile when useEmailAsUsername is true', function (): void {
    $user = UserFactory::new()->createElement();
    ProjectConfig::set('general.useEmailAsUsername', true);

    actingAs($user)->post(action(SaveUserController::class), [
        'userId' => $user->id,
        'firstName' => 'Updated',
        'password' => 'password',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedUser = User::find()->id($user->id)->one();
    expect($updatedUser)->not->toBeNull();
});
