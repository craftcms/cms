<?php

declare(strict_types=1);

namespace CraftCms\Cms\Tests\Support;

use CraftCms\Cms\Tests\TestCase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Wire\McpHeader;
use Mcp\Server\RequestContext;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session;

class McpRequest
{
    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $headers
     */
    public static function send(TestCase $test, string $method, array $params = [], array $headers = []): TestResponse
    {
        Route::getRoutes()->getByName('craft.mcp.server')->flushController();

        return $test->postJson(
            route('craft.mcp.server'),
            self::payload($method, $params),
            [...self::headers($method, $params['name'] ?? $params['uri'] ?? null), ...$headers],
        );
    }

    /**
     * Lists every tool on the authenticated server, following pagination cursors.
     *
     * @param  array<string, string>  $headers
     * @return list<array<string, mixed>>
     */
    public static function tools(TestCase $test, array $headers = []): array
    {
        $tools = [];
        $cursor = null;

        do {
            $result = self::send($test, 'tools/list', $cursor === null ? [] : ['cursor' => $cursor], $headers)
                ->assertOk()
                ->json('result');
            $tools = [...$tools, ...$result['tools']];
            $cursor = $result['nextCursor'] ?? null;
        } while ($cursor !== null);

        return $tools;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public static function payload(string $method, array $params = []): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 'mcp-test',
            'method' => $method,
            'params' => [
                ...$params,
                // An empty PHP array encodes as a JSON list, but tool arguments must be an object.
                ...(($params['arguments'] ?? null) === [] ? ['arguments' => (object) []] : []),
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/clientCapabilities' => (object) [],
                ],
            ],
        ];
    }

    /** @return array<string, string> */
    public static function headers(string $method, ?string $name = null): array
    {
        return array_filter([
            McpHeader::PROTOCOL_VERSION => '2026-07-28',
            McpHeader::METHOD => $method,
            McpHeader::NAME => $name,
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * Returns the request context of a tool call, for calling a tool’s method directly.
     *
     * @param  array<string, mixed>  $arguments
     */
    public static function context(string $tool, array $arguments = []): RequestContext
    {
        return new RequestContext(new Session(new InMemorySessionStore), new CallToolRequest($tool, $arguments));
    }
}
