<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql\mutations;

use Craft;
use craft\elements\Asset as AssetElement;
use craft\gql\resolvers\mutations\Asset;
use craft\services\Config;
use craft\test\TestCase;
use CraftCms\UrlValidator\UrlValidator;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;

class AssetMutationDownloadTest extends TestCase
{
    /**
     * Test that URL downloads bypass any configured proxy and stay pinned to the validated IPs.
     *
     * @throws Throwable
     */
    public function testUrlDownloadBypassesProxy(): void
    {
        $requestOptions = null;
        $handler = new MockHandler([
            function ($request, array $options) use (&$requestOptions): Response {
                $requestOptions = $options;
                return new Response(200, [], 'hello');
            },
        ]);
        // A client with a proxy, as Craft::createGuzzleClient() returns when `httpProxy` is set
        $client = new Client([
            'handler' => HandlerStack::create($handler),
            'proxy' => 'http://proxy.example.com:3128',
        ]);

        $resolver = $this->make(Asset::class, [
            'createGuzzleClient' => $client,
        ]);
        $urlValidator = new ReflectionProperty(Asset::class, 'urlValidator');
        $urlValidator->setValue($resolver, new UrlValidator(static fn (): array => ['93.184.216.34']));

        $handleUpload = new ReflectionMethod(Asset::class, 'handleUpload');
        $asset = new AssetElement();
        self::assertTrue($handleUpload->invoke($resolver, $asset, ['url' => 'https://example.com/file.txt']));

        self::assertSame('hello', file_get_contents($asset->tempFilePath));
        self::assertSame('', $requestOptions['proxy']);
        self::assertSame(['example.com:443:93.184.216.34'], $requestOptions['curl'][CURLOPT_RESOLVE]);
        self::assertFalse($requestOptions['allow_redirects']);
    }

    /**
     * Test that the download client uses the cURL handler, even when `config/guzzle.php` sets another one.
     *
     * @throws Throwable
     */
    public function testDownloadClientUsesCurlHandler(): void
    {
        $originalConfig = Craft::$app->getConfig();
        $generalConfig = $originalConfig->getGeneral();
        // A non-cURL handler from config/guzzle.php would ignore CURLOPT_RESOLVE
        Craft::$app->set('config', $this->make(Config::class, [
            'getGeneral' => $generalConfig,
            'getConfigFromFile' => fn (string $filename): array => $filename === 'guzzle'
                ? ['handler' => HandlerStack::create(new MockHandler())]
                : [],
        ]));

        try {
            $createGuzzleClient = new ReflectionMethod(Asset::class, 'createGuzzleClient');
            /** @var Client $client */
            $client = $createGuzzleClient->invoke($this->make(Asset::class));
        } finally {
            Craft::$app->set('config', $originalConfig);
        }

        $stack = $client->getConfig('handler');
        self::assertInstanceOf(HandlerStack::class, $stack);
        $handler = new ReflectionProperty(HandlerStack::class, 'handler');
        self::assertInstanceOf(CurlHandler::class, $handler->getValue($stack));
    }
}
