<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Http\Controllers\Users\PreferencesController;
use CraftCms\Cms\Image\Enums\ImageTransformMode;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Tests\TestClasses\Asset\ControlPanelAssetTransformDriver;
use CraftCms\Cms\Tests\TestClasses\Field\ThumbnailField;
use CraftCms\Cms\User\Models\User;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function () {
    ThumbnailField::$requests = [];
    config()->set('filesystems.disks.test-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/user-thumbnails-test/test-disk'),
    ]);
    $this->driver = new ControlPanelAssetTransformDriver;
    $this->driver->register();
    useAssetTransformer('test');
    $this->user = User::factory()->createElement();
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $this->user->setPhoto(Asset::factory()->createElement(['volumeId' => $volume->id, 'width' => 800, 'height' => 400]));
});

it('preserves native square photo crops at both resolutions with a non-crop mode', function () {
    expect($this->user->getThumbHtml(120, ImageTransformMode::Letterbox))->toContainTag('craft-thumbnail', ['rounded' => true, 'mode' => 'letterbox'])
        ->and(array_column($this->driver->requests, 'parameters'))->toBe([
            ['height' => 120, 'mode' => 'crop', 'width' => 120],
            ['height' => 240, 'mode' => 'crop', 'width' => 240],
        ]);
});

it('defaults user thumbnails to fit while retaining native photo crops', function () {
    expect($this->user->getThumbHtml(120))->toContainTag('craft-thumbnail', ['mode' => 'fit'])
        ->and($this->driver->requests[0]->parameters)->toBe(['height' => 120, 'mode' => 'crop', 'width' => 120]);
});

it('forwards the requested mode to configured fields before falling back to native photos', function (?string $value) {
    $field = Field::factory()->create(['handle' => 'thumbnail', 'type' => ThumbnailField::class]);
    Fields::refreshFields();
    $customField = new CustomField(config: ['fieldUid' => $field->uid, 'uid' => Str::uuid()->toString()]);
    $layout = $this->user->getFieldLayout();
    $layout->tab('Thumbnail', fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add($customField));
    $layout->thumbSources = ["layoutElement:{$customField->uid}"];
    expect(Fields::saveLayout($layout))->toBeTrue();
    $this->user->setFieldValue('thumbnail', $value);

    $html = $this->user->getThumbHtml(120, ImageTransformMode::Letterbox);

    expect(ThumbnailField::$requests)->toBe($value ? [[$value, $this->user, 120, ImageTransformMode::Letterbox]] : []);
    if ($value) {
        expect($html)->toBe($value)
            ->and($this->driver->requests)->toBeEmpty();
    } else {
        expect($html)->toContainTag('craft-thumbnail', ['rounded' => true, 'mode' => 'letterbox'])
            ->and(array_column($this->driver->requests, 'parameters'))->toBe([
                ['height' => 120, 'mode' => 'crop', 'width' => 120],
                ['height' => 240, 'mode' => 'crop', 'width' => 240],
            ]);
    }
})->with([
    'configured HTML' => '<b>Configured thumbnail</b>',
    'normalized empty string fallback' => '',
    'null fallback' => [null],
]);

it('shares square crops of the user photo for the account menu avatar', function (bool $hasPhoto) {
    $user = User::factory()->admin()->createElement();
    $user->setPhoto($hasPhoto ? $this->user->getPhoto() : null);
    actingAs($user);

    get(action([PreferencesController::class, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('craft.currentUser.avatar', [
                'label' => $user->getName(),
                'src' => $hasPhoto ? '/transforms/40x40.webp' : null,
                'srcset' => $hasPhoto ? '/transforms/40x40.webp 40w, /transforms/80x80.webp 80w' : null,
                'animated' => null,
                'style' => sprintf('--c-avatar-color-start: var(--color-%s-500); --c-avatar-color-end: var(--color-%s-500)', ...$user->photoColors()),
            ])
            ->where('craft.currentUser.customThumb', false));
})->with([
    'with a photo' => true,
    'without a photo' => false,
]);

it('shares the account menu avatar from the user field layout’s thumb source', function (string $type) {
    $field = Field::factory()->create(['handle' => 'thumbnail', 'type' => $type]);
    Fields::refreshFields();
    $customField = new CustomField(config: ['fieldUid' => $field->uid, 'uid' => Str::uuid()->toString()]);
    $layout = $this->user->getFieldLayout();
    $layout->tab('Thumbnail', fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add($customField));
    $layout->thumbSources = ["layoutElement:{$customField->uid}"];
    expect(Fields::saveLayout($layout))->toBeTrue();

    $asset = Asset::factory()->createElement(['volumeId' => $this->user->getPhoto()->volumeId, 'filename' => 'portrait.gif', 'width' => 300, 'height' => 900]);
    $user = User::factory()->admin()->createElement();
    $user->setFieldValue('thumbnail', $type === Assets::class ? [$asset->id] : '<b>Custom thumbnail</b>');
    expect(Elements::saveElement($user))->toBeTrue();
    actingAs($user);
    $this->driver->requests = [];

    $response = get(action([PreferencesController::class, 'index']))->assertOk();

    if ($type === Assets::class) {
        $response->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('craft.currentUser.avatar.src', '/transforms/40x40.webp')
            ->where('craft.currentUser.avatar.srcset', '/transforms/40x40.webp 40w, /transforms/80x80.webp 80w')
            ->where('craft.currentUser.avatar.animated', true)
            ->where('craft.currentUser.customThumb', false));
        $avatarRequests = array_filter($this->driver->requests, fn ($request): bool => in_array($request->parameters['width'], [40, 80], true));
        expect(array_map(fn ($request): array => [$request->asset->id, $request->parameters['mode']], array_values($avatarRequests)))
            ->toBe([[$asset->id, 'crop'], [$asset->id, 'crop']]);
    } else {
        $response->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('craft.currentUser.avatar.src', null)
            ->where('craft.currentUser.customThumb', true)
            ->where('craft.currentUser.thumbHtml', '<b>Custom thumbnail</b>'));
    }
})->with([
    'an image from an Assets field' => Assets::class,
    'a thumbnail that isn’t an image' => ThumbnailField::class,
]);
