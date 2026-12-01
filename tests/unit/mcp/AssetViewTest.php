<?php

namespace crafttests\unit\mcp;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\User;
use craft\mcp\HttpTransportMiddleware;
use craft\mcp\ServerFactory;
use craft\services\Mcp;
use craft\test\TestCase;
use crafttests\fixtures\AssetFixture;
use GuzzleHttp\Psr7\ServerRequest;
use Mcp\Server\Transport\StreamableHttpTransport;

class AssetViewTest extends TestCase
{
    private mixed $originalIdentity;

    public function _fixtures(): array
    {
        return ['assets' => ['class' => AssetFixture::class]];
    }

    protected function _before(): void
    {
        $this->originalIdentity = Craft::$app->getUser()->getIdentity();
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
    }

    protected function _after(): void
    {
        Craft::$app->getUser()->setIdentity($this->originalIdentity);
    }

    public function testViewReturnsEachImageScaledDownAfterItsLabel(): void
    {
        $assets = Asset::find()->filename(['shinybrad.png', 'shinybrad2.png'])->orderBy(['id' => SORT_DESC])->all();
        $ids = array_map(fn(Asset $asset) => $asset->id, $assets);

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
        $asset = new Asset([
            'tempFilePath' => $path,
            'filename' => 'notes.txt',
            'newFolderId' => 1000,
            'volumeId' => 1000,
        ]);
        $asset->avoidFilenameConflicts = true;
        $asset->setScenario(Asset::SCENARIO_CREATE);
        self::assertTrue(Craft::$app->getElements()->saveElement($asset));

        $result = $this->call('assets_view', ['ids' => [$asset->id]]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('isn’t an image', $result['content'][0]['text']);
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
