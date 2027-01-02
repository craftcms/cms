<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\Assets\IconController;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\User\Elements\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    actingAs(User::findOne());
    $this->cpTrigger = Cms::config()->routing->cpTrigger;
});

it('requires authentication', function (): void {
    auth()->logout();

    get(action(IconController::class, ['extension' => 'jpg']))
        ->assertRedirect();
});

it('returns SVG for known extension', function (): void {
    get(action(IconController::class, ['extension' => 'jpg']))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/svg+xml');
});

it('returns SVG for unknown extension', function (): void {
    get(action(IconController::class, ['extension' => 'xyz']))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/svg+xml');
});

it('lets the browser cache icons', function (bool $onDisk): void {
    $path = Path::assetsIcons('pdf');

    if ($onDisk) {
        File::put($path, '<svg xmlns="http://www.w3.org/2000/svg"/>');
    }

    try {
        get(action(IconController::class, ['extension' => 'pdf']))
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=31536000, private');
    } finally {
        File::delete($path);
    }
})->with([
    'generated' => false,
    'on disk' => true,
]);

it('returns a blank icon for files without an extension', function (): void {
    $response = get(action(IconController::class))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/svg+xml')
        ->assertHeader('Cache-Control', 'max-age=31536000, private');

    expect($response->getContent())->toMatch('/<text[^>]*><\/text>/');
});

it('picks the icon from the URL, not the request body', function (): void {
    $response = $this->json('GET', action(IconController::class), ['extension' => 'pdf'])->assertOk();

    expect($response->getContent())->toMatch('/<text[^>]*><\/text>/');
});

it('returns a blank icon with a 400 for invalid extensions', function (array $query): void {
    $response = get(action(IconController::class).'?'.http_build_query($query))
        ->assertBadRequest()
        ->assertHeader('Content-Type', 'image/svg+xml');

    expect($response->getContent())->toMatch('/<text[^>]*><\/text>/')
        ->and($response->headers->get('Cache-Control'))->toBe('no-cache, private');
})->with([
    'punctuation' => [['extension' => 'tar-gz']],
    'array' => [['extension' => ['pdf']]],
]);

it('returns the dark icon for the dark theme', function (): void {
    get(action(IconController::class, ['extension' => 'pdf', 'theme' => 'dark']))
        ->assertOk()
        ->assertSee('fill="#1a2231"', false)
        ->assertSee('fill="#a6b2c2"', false);

    get(action(IconController::class, ['extension' => 'pdf']))
        ->assertOk()
        ->assertDontSee('fill="#1a2231"', false)
        ->assertSee('fill="#5c6982"', false);
});
