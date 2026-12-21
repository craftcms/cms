<?php

namespace crafttests\unit\mcp;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\User;
use craft\enums\PropagationMethod;
use craft\helpers\ArrayHelper;
use craft\mcp\HttpTransportMiddleware;
use craft\mcp\ServerFactory;
use craft\models\Site;
use craft\services\Mcp;
use craft\test\TestCase;
use crafttests\fixtures\AssetFixture;
use crafttests\fixtures\SitesFixture;
use GuzzleHttp\Psr7\ServerRequest;
use Imagick;
use Mcp\Server\Transport\StreamableHttpTransport;

class AssetViewTest extends TestCase
{
    private mixed $originalIdentity;

    public function _fixtures(): array
    {
        return [
            'assets' => ['class' => AssetFixture::class],
            'sites' => ['class' => SitesFixture::class],
        ];
    }

    protected function _before(): void
    {
        $this->originalIdentity = Craft::$app->getUser()->getIdentity();
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
    }

    protected function _after(): void
    {
        Craft::$app->getVolumes()->getVolumeById(1000)->propagationMethod = PropagationMethod::All;
        Craft::$app->getUser()->setIdentity($this->originalIdentity);
    }

    public function testViewReturnsEachImageScaledDownAfterItsLabel(): void
    {
        $assets = Asset::find()->filename(['shinybrad.png', 'shinybrad2.png'])->orderBy(['id' => SORT_DESC])->all();
        $ids = array_map(fn (Asset $asset): ?int => $asset->id, $assets);

        $result = $this->call('assets_view', ['ids' => $ids, 'size' => 100]);

        self::assertSame($ids, array_column($result['structuredContent']['assets'], 'id'));
        self::assertSame([460, 460], [$result['structuredContent']['assets'][0]['width'], $result['structuredContent']['assets'][0]['height']]);
        // The JSON text, then a label and image per asset, in the order requested
        self::assertCount(5, $result['content']);

        foreach ($assets as $i => $asset) {
            $label = $result['content'][1 + $i * 2];
            $image = $result['content'][2 + $i * 2];
            self::assertSame("Asset $asset->id ($asset->filename):", $label['text']);
            self::assertSame('image', $image['type']);
            self::assertSame('image/png', $image['mimeType']);
            self::assertSame([100, 100], array_slice(getimagesizefromstring(base64_decode($image['data'])), 0, 2));
        }
    }

    public function testViewRejectsFilesThatArentImages(): void
    {
        $path = Craft::$app->getPath()->getTempPath() . '/notes.txt';
        file_put_contents($path, 'Not an image');
        $asset = $this->createAsset('notes.txt', $path);

        $result = $this->call('assets_view', ['ids' => [$asset->id]]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('isn’t an image', (string) $result['content'][0]['text']);
    }

    public function testFindsAssetsThatAreOnlyInOtherSites(): void
    {
        // Element queries only filter by site once Craft knows the fixture's sites make it multi-site
        Craft::$app->getIsMultiSite(true, true);
        // Assets read their volume's propagation method from the cached volume
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $volume->propagationMethod = PropagationMethod::Custom;
        $otherSite = ArrayHelper::firstWhere(Craft::$app->getSites()->getAllSites(), fn (Site $site): bool => $site->id !== Craft::$app->getSites()->getCurrentSite()->id);
        $asset = $this->createAsset('photo.png', Craft::$app->getPath()->getTestsPath() . '/_craft/assets/shinybrad.png', $otherSite->id);
        self::assertNull(Asset::find()->id($asset->id)->one());

        self::assertFalse($this->call('assets_view', ['ids' => [$asset->id]])['isError'] ?? false);
        self::assertFalse($this->call('assets_download_url', ['id' => $asset->id])['isError'] ?? false);
        self::assertFalse($this->call('assets_view', ['ids' => [$asset->id], 'siteId' => $otherSite->id])['isError'] ?? false);
        self::assertTrue($this->call('assets_view', ['ids' => [$asset->id], 'siteId' => Craft::$app->getSites()->getCurrentSite()->id])['isError']);
    }

    public function testViewRasterizesSvgs(): void
    {
        $path = Craft::$app->getPath()->getTempPath() . '/source.svg';
        file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="20"><rect width="40" height="20" fill="red"/></svg>');
        $asset = $this->createAsset('shape.svg', $path);

        $result = $this->call('assets_view', ['ids' => [$asset->id], 'size' => 200]);

        self::assertSame('image/png', $result['content'][2]['mimeType'], json_encode($result));
        self::assertSame([200, 100], array_slice(getimagesizefromstring(base64_decode($result['content'][2]['data'])), 0, 2));
    }

    public function testViewKeepsJpegsAsJpegs(): void
    {
        $image = new Imagick();
        $image->newImage(300, 150, 'green', 'jpg');
        $path = Craft::$app->getPath()->getTempPath() . '/source.jpg';
        $image->writeImage($path);
        $asset = $this->createAsset('photo.jpg', $path);

        $result = $this->call('assets_view', ['ids' => [$asset->id], 'size' => 100]);

        self::assertSame('image/jpeg', $result['content'][2]['mimeType']);
        self::assertSame([100, 50, IMAGETYPE_JPEG], array_slice(getimagesizefromstring(base64_decode($result['content'][2]['data'])), 0, 3));
    }

    public function testViewShowsTheFirstFrameOfAnimatedGifs(): void
    {
        $gif = new Imagick();

        foreach (['red', 'blue'] as $color) {
            $frame = new Imagick();
            $frame->newImage(300, 150, $color, 'gif');
            $gif->addImage($frame);
        }

        $path = Craft::$app->getPath()->getTempPath() . '/source.gif';
        $gif->writeImages($path, true);
        $asset = $this->createAsset('animation.gif', $path);

        $result = $this->call('assets_view', ['ids' => [$asset->id], 'size' => 100]);

        self::assertSame('image/png', $result['content'][2]['mimeType']);
        $preview = new Imagick();
        $preview->readImageBlob(base64_decode($result['content'][2]['data']));
        self::assertSame([1, 100, 50], [$preview->getNumberImages(), $preview->getImageWidth(), $preview->getImageHeight()]);
        self::assertSame(['r' => 255, 'g' => 0, 'b' => 0], array_intersect_key($preview->getImagePixelColor(50, 25)->getColor(), ['r' => 0, 'g' => 0, 'b' => 0]));
    }

    public function testDownloadUrlsAreSingleUseTokensForTheUser(): void
    {
        $asset = Asset::find()->filename('shinybrad.png')->one();

        $result = $this->call('assets_download_url', ['id' => $asset->id])['structuredContent'];

        parse_str(parse_url($result['url'], PHP_URL_QUERY), $query);
        $token = (new Query())
            ->select(['route', 'usageLimit'])
            ->from(Table::TOKENS)
            ->where(['token' => $query[Craft::$app->getConfig()->getGeneral()->tokenParam]])
            ->one();
        self::assertSame(['assets/download-file', ['assetId' => $asset->id, 'userId' => Craft::$app->getUser()->getId()]], json_decode($token['route'], true));
        self::assertSame(1, (int)$token['usageLimit']);
        self::assertSame('shinybrad.png', $result['filename']);
    }

    private function createAsset(string $filename, string $source, ?int $siteId = null): Asset
    {
        $path = Craft::$app->getPath()->getTempPath() . '/' . uniqid() . '-' . $filename;
        copy($source, $path);
        $asset = new Asset([
            'tempFilePath' => $path,
            'filename' => $filename,
            'newFolderId' => 1000,
            'volumeId' => 1000,
            'siteId' => $siteId ?? Craft::$app->getSites()->getCurrentSite()->id,
        ]);
        $asset->avoidFilenameConflicts = true;
        $asset->setScenario(Asset::SCENARIO_CREATE);
        self::assertTrue(Craft::$app->getElements()->saveElement($asset));

        return $asset;
    }

    private function call(string $tool, array $arguments): array
    {
        Craft::$app->get('mcp')->tokenScopes = [Mcp::SCOPE_READ];
        $container = Craft::$app->get('mcp')->getCapabilityContainer();
        $request = new ServerRequest('POST', 'http://localhost/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/call',
            'Mcp-Name' => $tool,
        ], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => $tool,
            'arguments' => $arguments,
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => (object)[],
            ],
        ]]));
        $response = $container->get(ServerFactory::class)->authenticated()->run(new StreamableHttpTransport(
            request: $request,
            middleware: $container->get(HttpTransportMiddleware::class)->forRequest($request),
        ));
        $body = (string)$response->getBody();
        $result = json_decode($body, true)['result'] ?? null;
        self::assertIsArray($result, $body);

        return $result;
    }
}
