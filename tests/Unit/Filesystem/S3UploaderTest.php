<?php

declare(strict_types=1);

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\S3Client;
use CraftCms\Cms\Filesystem\Data\UploadedFile;
use CraftCms\Cms\Filesystem\Models\UploadSession;
use CraftCms\Cms\Filesystem\Uploaders\S3Uploader;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter as S3Adapter;
use League\Flysystem\Filesystem;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    if (! class_exists(S3Client::class)) {
        $this->markTestSkipped('The optional S3 adapter and AWS SDK are not installed.');
    }

    $this->commands = [];
    $this->client = new S3Client([
        'version' => 'latest', 'region' => 'us-east-1',
        'credentials' => ['key' => 'test', 'secret' => 'test'],
        'handler' => function (CommandInterface $command): PromiseInterface {
            $this->commands[] = $command;

            return Create::promiseFor(new Result(match ($command->getName()) {
                'CreateMultipartUpload' => ['UploadId' => 'multipart-id'],
                'ListParts' => ['Parts' => [
                    ['PartNumber' => 1, 'Size' => 5242880, 'ETag' => 'first'],
                    ['PartNumber' => 2, 'Size' => 3145731, 'ETag' => 'second'],
                ]],
                'HeadObject' => ['ContentLength' => 5368709121],
                'UploadPartCopy' => ['CopyPartResult' => ['ETag' => 'copied']],
                default => [],
            }));
        },
    ]);
    $this->disk = Mockery::mock(AwsS3V3Adapter::class);
    $this->disk->shouldReceive('getClient')->andReturn($this->client);
    $this->disk->shouldReceive('getConfig')->andReturn(['bucket' => 'upload-bucket', 'region' => 'us-east-1']);
    $this->disk->shouldReceive('path')->andReturnUsing(fn (string $path) => 'prefix/'.$path);
    Storage::shouldReceive('disk')->with('uploads')->andReturn($this->disk);
});

it('signs direct multipart requests and completes using storage-verified parts', function (): void {
    $session = new UploadSession(['id' => 'session', 'disk' => 'uploads', 'filename' => 'movie.mp4', 'size' => 8388611]);
    $uploader = app(S3Uploader::class);
    $setup = $uploader->start($session);
    $session->chunkSize = $setup->chunkSize;
    $session->state = $setup->state;
    $request = $uploader->sign($session, 'PUT', 2);

    expect($request['url'])->toContain('uploadId=multipart-id', 'partNumber=2', 'X-Amz-Signature=')
        ->and(urldecode($request['url']))->toContain('X-Amz-SignedHeaders=content-length;host')
        ->and($session->chunkSize)->toBe(5242880);

    $this->disk->shouldReceive('exists')->once()->with($session->path())->andReturnFalse();
    $file = $uploader->complete($session);
    $completion = array_last($this->commands);
    expect($file->path)->toBe($session->path())
        ->and($completion->getName())->toBe('CompleteMultipartUpload')
        ->and($completion['MultipartUpload']['Parts'])->toBe([
            ['PartNumber' => 1, 'ETag' => 'first'], ['PartNumber' => 2, 'ETag' => 'second'],
        ]);
});

it('sizes S3 parts to match the default upload transport', function (int $size, int $chunkSize, int $partCount): void {
    $session = new UploadSession(['id' => 'session', 'disk' => 'uploads', 'filename' => 'movie.mp4', 'size' => $size]);
    $setup = app(S3Uploader::class)->start($session);
    $session->chunkSize = $setup->chunkSize;
    $session->state = $setup->state;

    expect($session->chunkSize)->toBe($chunkSize)
        ->and($session->partCount())->toBe($partCount);
})->with([
    'small file' => [1, 5242880, 1],
    'over ten thousand minimum-size parts' => [52428800001, 5242881, 10000],
]);

it('rejects storage parts that do not match the declared size', function (): void {
    $session = new UploadSession(['id' => 'session', 'disk' => 'uploads', 'filename' => 'movie.mp4', 'size' => 8388612]);
    $uploader = app(S3Uploader::class);
    $setup = $uploader->start($session);
    $session->chunkSize = $setup->chunkSize;
    $session->state = $setup->state;
    $this->disk->shouldReceive('exists')->andReturnFalse();

    expect(fn () => $uploader->complete($session))->toThrow(HttpException::class, 'incorrect size');
    expect(array_map(fn ($command) => $command->getName(), $this->commands))->not->toContain('CompleteMultipartUpload');
});

it('uses multipart storage copies for objects larger than five gib', function (): void {
    $this->disk->shouldReceive('getDriver')->andReturn(new Filesystem(
        new S3Adapter($this->client, 'upload-bucket', 'prefix'),
    ));
    $file = new UploadedFile($this->disk, 'staged/file', 'archive.zip');
    $file->storeAs($this->disk, 'assets/archive.zip', 'application/zip');

    $names = array_map(fn ($command) => $command->getName(), $this->commands);
    expect($names)->toContain('CreateMultipartUpload', 'UploadPartCopy', 'CompleteMultipartUpload')
        ->not->toContain('GetObject', 'PutObject');
    expect(count(array_filter($names, fn ($name) => $name === 'UploadPartCopy')))->toBeGreaterThan(1);
});

it('copies between S3 disks that share credentials without downloading the file', function (): void {
    $assets = Mockery::mock(AwsS3V3Adapter::class);
    $assets->shouldReceive('getClient')->andReturn($this->client);
    $assets->shouldReceive('getConfig')->andReturn([
        'bucket' => 'asset-bucket', 'region' => 'us-east-1', 'visibility' => 'public', 'options' => ['CacheControl' => 'max-age=60'],
    ]);
    $assets->shouldReceive('path')->andReturnUsing(fn (string $path) => 'assets/'.$path);
    $this->client->getHandlerList()->setHandler(function (CommandInterface $command): PromiseInterface {
        $this->commands[] = $command;

        return Create::promiseFor(new Result($command->getName() === 'HeadObject' ? ['ContentLength' => 3] : []));
    });

    new UploadedFile($this->disk, 'staged/photo.jpg', 'photo.jpg')->storeAs($assets, 'photos/photo.jpg', 'image/jpeg');

    $copy = array_find($this->commands, fn ($command) => $command->getName() === 'CopyObject');
    expect(array_map(fn ($command) => $command->getName(), $this->commands))->not->toContain('GetObject', 'PutObject')
        ->and(urldecode($copy['CopySource']))->toBe('/upload-bucket/prefix/staged/photo.jpg')
        ->and($copy['Bucket'])->toBe('asset-bucket')
        ->and($copy['Key'])->toBe('assets/photos/photo.jpg')
        ->and($copy['ACL'])->toBe('public-read')
        ->and($copy['ContentType'])->toBe('image/jpeg')
        ->and($copy['CacheControl'])->toBe('max-age=60')
        ->and($copy['MetadataDirective'])->toBe('REPLACE');
});

it('stores processed bytes when sanitization changed the local file', function (): void {
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, 'original');
    rewind($stream);
    $this->disk->shouldReceive('readStream')->once()->with('staged/file')->andReturn($stream);
    $this->disk->shouldReceive('size')->once()->with('staged/file')->andReturn(8);
    $file = new UploadedFile($this->disk, 'staged/file', 'image.svg');

    try {
        $path = $file->localPath();
        file_put_contents($path, 'sanitized');
        $this->disk->shouldReceive('writeStream')->once()->withArgs(fn ($destination, $bytes, $options) => $destination === 'assets/image.svg'
            && stream_get_contents($bytes) === 'sanitized'
            && $options['mimetype'] === 'image/svg+xml')->andReturnUsing(fn ($destination, $bytes) => fclose($bytes));

        $file->storeAs($this->disk, 'assets/image.svg', 'image/svg+xml', $path);
        expect($this->commands)->toBe([]);
    } finally {
        $file->release();
    }
});

it('aborts multipart storage and removes the staging prefix', function (): void {
    $session = new UploadSession(['id' => 'session', 'disk' => 'uploads', 'state' => ['uploadId' => 'multipart-id']]);
    $this->disk->shouldReceive('deleteDirectory')->once()->with('upload-sessions/session')->andReturnTrue();
    app(S3Uploader::class)->abort($session);

    expect($this->commands[0]->getName())->toBe('AbortMultipartUpload')
        ->and($this->commands[0]['Key'])->toBe('prefix/upload-sessions/session/file')
        ->and($this->commands[0]['UploadId'])->toBe('multipart-id');
});

it('only signs completion after verifying all S3 parts', function (): void {
    $session = new UploadSession(['id' => 'session', 'disk' => 'uploads', 'filename' => 'movie.mp4', 'size' => 8388611]);
    $uploader = app(S3Uploader::class);
    $setup = $uploader->start($session);
    $session->chunkSize = $setup->chunkSize;
    $session->state = $setup->state;

    $request = $uploader->sign($session, 'POST');
    expect($request['url'])->toContain('uploadId=multipart-id', 'X-Amz-Signature=');
    expect(array_last($this->commands)->getName())->toBe('ListParts');

    $session->size++;
    expect(fn () => $uploader->sign($session, 'POST'))->toThrow(HttpException::class, 'incorrect size');
});

it('rejects signing a part outside the session', function (): void {
    $session = new UploadSession(['id' => 'session', 'disk' => 'uploads', 'filename' => 'movie.mp4', 'size' => 3]);
    $uploader = app(S3Uploader::class);
    $setup = $uploader->start($session);
    $session->chunkSize = $setup->chunkSize;
    $session->state = $setup->state;

    expect(fn () => $uploader->sign($session, 'PUT', 2))->toThrow(HttpException::class, 'Invalid upload part');
});

it('recognizes bytes completed by the browser before Craft finalization', function (): void {
    $session = new UploadSession(['id' => 'session', 'disk' => 'uploads', 'filename' => 'movie.mp4', 'size' => 3]);
    $this->disk->shouldReceive('exists')->with($session->path())->andReturnTrue();
    $this->disk->shouldReceive('size')->with($session->path())->andReturn(3);
    $uploader = app(S3Uploader::class);

    expect($uploader->isUploaded($session))->toBeTrue()
        ->and($uploader->complete($session)->path)->toBe($session->path())
        ->and($this->commands)->toBe([]);
});
