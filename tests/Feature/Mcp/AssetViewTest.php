<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Http\Routing\ActionRoute;
use CraftCms\Cms\Image\Images;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;

beforeEach(function (): void {
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    $this->user = User::query()->firstOrFail();
    Passport::actingAs($this->user, ['mcp:read'], 'craft-mcp');
    config()->set('filesystems.disks.asset-view', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/asset-view'),
    ]);
    Storage::fake('asset-view');
    $this->volume = Volume::factory()->create(['disk' => 'asset-view']);

    $this->createAsset = function (string $filename, string $contents, string $kind = 'image'): CraftCms\Cms\Asset\Elements\Asset {
        $size = $kind === 'image' ? getimagesizefromstring($contents) : null;
        $asset = Asset::factory()->createElement([
            'volumeId' => $this->volume->id,
            'filename' => $filename,
            'kind' => $kind,
            'width' => $size[0] ?? null,
            'height' => $size[1] ?? null,
            'size' => strlen($contents),
        ]);
        Storage::disk('asset-view')->put($asset->getPath(), $contents);

        return $asset;
    };

    $this->image = function (int $width, int $height, string $format, array $colors = ['green']): string {
        if (! extension_loaded('imagick')) {
            $this->markTestSkipped('Need Imagick to create the test images.');
        }

        $image = new Imagick;

        foreach ($colors as $color) {
            $frame = new Imagick;
            $frame->newImage($width, $height, $color, $format);
            $image->addImage($frame);
        }

        return $image->getImagesBlob();
    };

    $this->call = fn (string $tool, array $arguments) => McpRequest::send($this, 'tools/call', ['name' => $tool, 'arguments' => $arguments])
        ->assertOk()
        ->json('result');
});

it('returns each image scaled down after its label, in the requested order', function (): void {
    $first = ($this->createAsset)('first.png', ($this->image)(460, 460, 'png'));
    $second = ($this->createAsset)('second.png', ($this->image)(460, 460, 'png'));

    $result = ($this->call)('assets_view', ['ids' => [$second->id, $first->id], 'size' => 100]);

    expect($result['isError'])->toBeFalse()
        ->and(array_column($result['structuredContent']['assets'], 'id'))->toBe([$second->id, $first->id])
        ->and($result['structuredContent']['assets'][0])->toMatchArray(['filename' => 'second.png', 'width' => 460, 'height' => 460])
        // The JSON text, then a label and image per asset
        ->and($result['content'])->toHaveCount(5);

    foreach ([$second, $first] as $i => $asset) {
        $image = $result['content'][2 + $i * 2];

        expect($result['content'][1 + $i * 2]['text'])->toBe("Asset $asset->id ({$asset->getFilename()}):")
            ->and($image['type'])->toBe('image')
            ->and($image['mimeType'])->toBe('image/png')
            ->and(array_slice(getimagesizefromstring(base64_decode($image['data'])), 0, 2))->toBe([100, 100]);
    }
});

it('keeps JPEGs as JPEGs', function (): void {
    $asset = ($this->createAsset)('photo.jpg', ($this->image)(300, 150, 'jpg'));

    $image = ($this->call)('assets_view', ['ids' => [$asset->id], 'size' => 100])['content'][2];

    expect($image['mimeType'])->toBe('image/jpeg')
        ->and(array_slice(getimagesizefromstring(base64_decode($image['data'])), 0, 3))->toBe([100, 50, IMAGETYPE_JPEG]);
});

it('shows the first frame of animated GIFs', function (): void {
    $asset = ($this->createAsset)('animation.gif', ($this->image)(300, 150, 'gif', ['red', 'blue']));

    $image = ($this->call)('assets_view', ['ids' => [$asset->id], 'size' => 100])['content'][2];
    $preview = new Imagick;
    $preview->readImageBlob(base64_decode($image['data']));

    expect($image['mimeType'])->toBe('image/png')
        ->and([$preview->getNumberImages(), $preview->getImageWidth(), $preview->getImageHeight()])->toBe([1, 100, 50])
        ->and(array_intersect_key($preview->getImagePixelColor(50, 25)->getColor(), ['r' => 0, 'g' => 0, 'b' => 0]))->toBe(['r' => 255, 'g' => 0, 'b' => 0]);
});

it('rasterizes SVGs at the requested size', function (): void {
    if (! app(Images::class)->getCanRasterizeSvg()) {
        $this->markTestSkipped('Rasterized SVG loading is not supported by the active image driver.');
    }

    $asset = ($this->createAsset)('shape.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="20"><rect width="40" height="20" fill="red"/></svg>');

    $image = ($this->call)('assets_view', ['ids' => [$asset->id], 'size' => 200])['content'][2];

    expect($image['mimeType'])->toBe('image/png')
        ->and(array_slice(getimagesizefromstring(base64_decode($image['data'])), 0, 2))->toBe([200, 100]);
});

it('rejects files that aren’t images', function (): void {
    $asset = ($this->createAsset)('notes.txt', 'Not an image', 'text');

    $result = ($this->call)('assets_view', ['ids' => [$asset->id]]);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('isn’t an image', 'assets_download_url');
});

it('only shows and downloads assets the user can view', function (string $tool, array $arguments): void {
    $asset = ($this->createAsset)('private.png', ($this->image)(10, 10, 'png'));
    $this->user->update(['admin' => false]);
    app(UserPermissions::class)->saveUserPermissions($this->user->id, ['accessCp', 'accessMcp']);
    $arguments = array_map(fn (mixed $value): mixed => $value === 'ID' ? $asset->id : ($value === ['ID'] ? [$asset->id] : $value), $arguments);

    $result = ($this->call)($tool, $arguments);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toBe("Asset $asset->id not found.");
})->with([
    'assets_view' => ['assets_view', ['ids' => ['ID']]],
    'assets_download_url' => ['assets_download_url', ['id' => 'ID']],
]);

it('finds assets that are only in another site, unless a different site is requested', function (): void {
    $otherSite = Site::factory()->create();
    Sites::refreshSites();
    $asset = ($this->createAsset)('photo.png', ($this->image)(10, 10, 'png'));
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $asset->id)->update(['siteId' => $otherSite->id]);
    DB::table(Table::ASSETS_SITES)->where('assetId', $asset->id)->update(['siteId' => $otherSite->id]);

    expect(CraftCms\Cms\Asset\Elements\Asset::find()->id($asset->id)->one())->toBeNull()
        ->and(($this->call)('assets_view', ['ids' => [$asset->id]])['isError'])->toBeFalse()
        ->and(($this->call)('assets_download_url', ['id' => $asset->id])['isError'])->toBeFalse()
        ->and(($this->call)('assets_view', ['ids' => [$asset->id], 'siteId' => $otherSite->id])['isError'])->toBeFalse()
        ->and(($this->call)('assets_view', ['ids' => [$asset->id], 'siteId' => Sites::getPrimarySite()->id])['isError'])->toBeTrue();
});

it('returns single-use download URLs for the user that work on the MCP endpoint', function (): void {
    $asset = ($this->createAsset)('notes.txt', 'Private notes', 'text');

    $result = ($this->call)('assets_download_url', ['id' => $asset->id]);

    expect($result['isError'])->toBeFalse()
        ->and($result['structuredContent'])->toMatchArray(['filename' => 'notes.txt', 'size' => 13])
        ->and(parse_url($result['structuredContent']['url'], PHP_URL_PATH))->toBe(parse_url(route('craft.mcp.server'), PHP_URL_PATH));

    parse_str((string) parse_url($result['structuredContent']['url'], PHP_URL_QUERY), $query);
    $token = DB::table(Table::ROUTETOKENS)->where('token', $query['token'])->first();

    expect(Json::decode($token->route))->toBe([ActionRoute::uriForSegments(['assets', 'download-file'], false), ['assetId' => $asset->id, 'userId' => $this->user->id]])
        ->and($token->usageLimit)->toBe(1);

    expect($this->get($result['structuredContent']['url'])->assertOk()->streamedContent())->toBe('Private notes');
    // RouteTokens caches the routes it resolves for the rest of the request
    app()->forgetScopedInstances();

    expect(DB::table(Table::ROUTETOKENS)->where('token', $query['token'])->exists())->toBeFalse();
    $this->get($result['structuredContent']['url'])->assertHeaderMissing('Content-Disposition');
});

it('only downloads files for active users who can still view the asset', function (): void {
    $asset = ($this->createAsset)('notes.txt', 'Private notes', 'text');
    $user = User::factory()->create(['admin' => false]);
    app(UserPermissions::class)->saveUserPermissions($user->id, ['accessCp', 'accessMcp']);
    $download = function (int $userId) use ($asset) {
        $token = app(RouteTokens::class)->createToken([
            ActionRoute::uriForSegments(['assets', 'download-file'], false),
            ['assetId' => $asset->id, 'userId' => $userId],
        ], 1);

        return $this->get(route('craft.mcp.server', ['token' => $token]));
    };

    $download($user->id)->assertNotFound();

    app(UserPermissions::class)->saveUserPermissions($user->id, ['accessCp', 'accessMcp', "viewAssets:{$this->volume->uid}", "viewPeerAssets:{$this->volume->uid}"]);
    expect($download($user->id)->assertOk()->streamedContent())->toBe('Private notes');

    $user->update(['suspended' => true]);
    $download($user->id)->assertNotFound();
});

it('only downloads the file a download token was created for', function (): void {
    $asset = ($this->createAsset)('notes.txt', 'Private notes', 'text');
    $other = ($this->createAsset)('other.txt', 'Other notes', 'text');
    $token = app(RouteTokens::class)->createToken([
        ActionRoute::uriForSegments(['assets', 'download-file'], false),
        ['assetId' => $asset->id, 'userId' => $this->user->id],
    ], 1);

    $response = $this->json('GET', route('craft.mcp.server', ['token' => $token]), ['assetId' => $other->id]);

    expect($response->assertOk()->streamedContent())->toBe('Private notes');
});
