<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Console\TerminalCommands;
use CraftCms\Cms\Mcp\RouteRegistrar;
use CraftCms\Cms\Mcp\Settings;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\Passport;

use function CraftCms\Cms\cp_url;

it('shows connection instructions when a browser opens the admin endpoint', function (): void {
    $this->get(route('craft.mcp.server'), ['Accept' => 'text/html,application/xhtml+xml'])
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/McpEndpoint')
            ->where('url', route('craft.mcp.authorization'))
            ->where('isPublic', false));
});

it('links to the Tokens screen only when the admin endpoint is in the control panel', function (): void {
    $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');
    app()->instance(Settings::class, new Settings(['enabled' => true, 'route' => "/$cpTrigger/mcp", 'authorizationRoute' => "/$cpTrigger/mcp/auth"]));
    app(RouteRegistrar::class)->register();

    $this->get("/$cpTrigger/mcp", ['Accept' => 'text/html'])
        ->assertInertia(fn (AssertableInertia $page) => $page->where('tokensUrl', cp_url('myaccount/tokens')));

    app()->instance(Settings::class, new Settings(['enabled' => true, 'route' => '/_test/mcp', 'authorizationRoute' => '/_test/mcp/auth']));
    app(RouteRegistrar::class)->register();

    $this->get('/_test/mcp', ['Accept' => 'text/html'])
        ->assertInertia(fn (AssertableInertia $page) => $page->where('tokensUrl', null));
});

it('tells people who open the admin endpoint when OAuth signing keys are missing', function (): void {
    $key = passportKey();
    openssl_pkey_export($key, $privateKey);
    config()->set('passport.private_key', $privateKey);
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);

    $this->get(route('craft.mcp.server'), ['Accept' => 'text/html'])
        ->assertInertia(fn (AssertableInertia $page) => $page->where('hasKeys', true));

    config()->set('passport.private_key');
    $previousKeyPath = Passport::$keyPath;
    Passport::loadKeysFrom(sys_get_temp_dir().'/craft-missing-passport-keys');

    try {
        $this->get(route('craft.mcp.server'), ['Accept' => 'text/html'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/McpEndpoint')
                ->where('hasKeys', false)
                ->where('keysCommand', app(TerminalCommands::class)->artisan('passport:keys')));
    } finally {
        Passport::$keyPath = $previousKeyPath;
    }
});

it('shows connection instructions for the public endpoint only while it is enabled', function (): void {
    $route = '/_test/public-mcp';

    $this->get($route, ['Accept' => 'text/html'])->assertNotFound();

    app()->instance(Settings::class, new Settings(['publicEnabled' => true, 'publicRoute' => $route]));
    app(RouteRegistrar::class)->register();

    $this->get($route, ['Accept' => 'text/html'])
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/McpEndpoint')
            ->where('url', url($route))
            ->where('isPublic', true));
});

it('rejects GET requests from MCP clients', function (): void {
    $route = '/_test/public-mcp';
    app()->instance(Settings::class, new Settings(['publicEnabled' => true, 'publicRoute' => $route]));
    app(RouteRegistrar::class)->register();

    $this->get(route('craft.mcp.server'), ['Accept' => 'text/event-stream'])->assertMethodNotAllowed();
    $this->get($route, ['Accept' => 'text/event-stream'])->assertMethodNotAllowed();
});
