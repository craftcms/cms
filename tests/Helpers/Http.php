<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Json;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Testing\TestResponse;

/**
 * Sends a JSON request to the exact URL, unlike Laravel’s test helpers, which trim a trailing slash from it.
 *
 * @param  array<string, mixed>|null  $data
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function jsonToExactUrl(string $method, string $url, ?array $data = null, array $headers = []): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtr(strtoupper($name), '-', '_')] = $value;
    }

    $request = Request::create($url, $method, server: $server, content: $data !== null ? Json::encode($data) : null);

    return TestResponse::fromBaseResponse(app(Kernel::class)->handle($request));
}
