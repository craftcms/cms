<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Filesystem\Models\UploadSession;
use CraftCms\Cms\Filesystem\Uploaders;
use CraftCms\Cms\Filesystem\Uploaders\TusUploader;
use Illuminate\Contracts\Container\Container;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    foreach (['upload-first', 'upload-second'] as $name) {
        config()->set("filesystems.disks.$name", ['driver' => 'local', 'root' => storage_path("framework/testing/$name")]);
        Storage::fake($name);
    }

    Cms::config()->assets->uploadSessionDisk = 'upload-first';
});

it('automatically selects the uploader for the supplied disk instead of the configured disk', function (): void {
    Cms::config()->assets->uploader = null;
    Storage::shouldReceive('disk')->once()->with('upload-s3')
        ->andReturn(Mockery::mock(AwsS3V3Adapter::class));

    expect(app(Uploaders::class)->getDefaultDriver('upload-s3'))->toBe('s3');
});

it('routes custom uploader operations to each sessions disk', function (): void {
    $manager = app(Uploaders::class);
    $manager->extend('custom', fn (Container $app) => $app->make(TusUploader::class));
    Cms::config()->assets->uploader = 'custom';

    expect($manager->getDefaultDriver())->toBe('custom');

    $uploader = $manager->driver();
    $sessions = [];

    foreach (['upload-first', 'upload-second'] as $disk) {
        $session = new UploadSession(['id' => $disk, 'disk' => $disk, 'size' => 3, 'chunkSize' => 3]);
        $setup = $uploader->start($session);
        $session->chunkSize = $setup->chunkSize;
        $session->state = $setup->state;
        $sessions[] = $session;
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'abc');
        rewind($stream);

        try {
            $uploader->receive($session, 0, $stream);
        } finally {
            fclose($stream);
        }
    }

    Storage::disk('upload-first')->assertExists('upload-sessions/upload-first/parts/0');
    Storage::disk('upload-first')->assertMissing('upload-sessions/upload-second/parts/0');
    Storage::disk('upload-second')->assertExists('upload-sessions/upload-second/parts/0');

    $uploader->abort($sessions[0]);
    Storage::disk('upload-first')->assertMissing('upload-sessions/upload-first/parts/0');
    Storage::disk('upload-second')->assertExists('upload-sessions/upload-second/parts/0');
});
