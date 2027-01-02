<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Factories\UserFactory;
use Illuminate\Support\Facades\Storage;

it('rejects invalid rebrand paths and files outside the requested image folder', function (string $path): void {
    $this->actingAs(UserFactory::new()->admin()->create());
    $disk = Storage::fake('rebrand');
    $disk->makeDirectory('logo');
    $disk->makeDirectory('icon');
    $disk->put('private.svg', '<svg/>');

    $this->get('/'.Cms::config()->routing->cpTrigger.'/rebrand/'.$path)->assertNotFound();
})->with([
    'disk root' => 'logo/%2e%2e/private.svg',
    'backslash' => 'icon/..%5Cprivate.svg',
    'above disk root' => 'logo/..%5C..%5Cprivate.svg',
    'encoded NUL' => 'logo/bad%00.svg',
]);
