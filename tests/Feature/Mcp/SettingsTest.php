<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\Controllers\ProjectConfigRouteController;
use CraftCms\Cms\Http\Controllers\Settings\SettingsIndexController;
use CraftCms\Cms\Mcp\CapabilityRegistry;
use CraftCms\Cms\Mcp\Public\Access as PublicMcpAccess;
use CraftCms\Cms\Mcp\RouteRegistrar;
use CraftCms\Cms\Mcp\Settings;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Route\Data\Route as ProjectConfigRoute;
use CraftCms\Cms\Route\ProjectConfigRoutes;
use CraftCms\Cms\Route\Routes;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Tests\Support\McpCapabilities\Example;
use CraftCms\Cms\Tests\Support\McpCapabilities\LegacyExample;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Route as RouteBase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\Passport;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

it('exposes the authenticated MCP connection settings', function () {
    actingAs(User::find()->one());

    get(action(SettingsIndexController::class))
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('settings.Extend.mcp.label', 'MCP')
            ->where('settings.Extend.mcp.url', route('craft.cp.settings.mcp.index'))
            ->where('settings.Extend.mcp.iconName', fn ($iconName): bool => in_array($iconName, ['robot', 'light/robot'], true)))
        ->assertOk();

    get(route('craft.cp.settings.mcp.index'))
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('settings/mcp/Settings')
            ->where('ui.values.enabled', true)
            ->where('ui.values.route', '/mcp')
            ->where('ui.values.authorizationRoute', '/mcp/auth')
            ->where('ui.values.publicEnabled', false)
            ->where('ui.values.publicRoute', '/mcp')
            ->where('refreshUrl', route('craft.cp.settings.mcp.render-ui')))
        ->assertOk();
});

it('defaults the authenticated server to the control panel without public registration', function (bool $registration, string $route, string $authorizationRoute): void {
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->set('users.allowPublicRegistration', $registration);
    $projectConfig->remove('mcp');
    app()->forgetInstance(Settings::class);
    $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');

    expect(app(Settings::class))
        ->route->toBe(str_replace('{cp}', $cpTrigger, $route))
        ->authorizationRoute->toBe(str_replace('{cp}', $cpTrigger, $authorizationRoute))
        ->publicRoute->toBe('/mcp');
})->with([
    'without public registration' => [false, '/{cp}/mcp', '/{cp}/mcp/auth'],
    'with public registration' => [true, '/mcp', '/mcp/auth'],
]);

it('notes endpoints both servers share and missing OAuth signing keys', function (array $values, array $notices, bool $keys = true): void {
    actingAs(User::find()->one());

    if ($keys) {
        $key = passportKey();
        openssl_pkey_export($key, $privateKey);
        config()->set('passport.private_key', $privateKey);
        config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    }

    $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');
    $values = array_map(fn (mixed $value): mixed => is_string($value) ? str_replace('{cp}', $cpTrigger, $value) : $value, $values);

    $nodes = postJson(route('craft.cp.settings.mcp.render-ui'), ['values' => $values, 'scope' => []])
        ->assertOk()
        ->json('ui.nodes');

    expect(collect($nodes)->flatMap(fn (array $node): array => $node['children'] ?? [])->where('component', 'craft:callout')->pluck('uid')->values()->all())->toBe($notices);
})->with([
    'separate site endpoints' => [['enabled' => true, 'route' => '/mcp', 'publicEnabled' => true, 'publicRoute' => '/public-mcp'], []],
    'control panel endpoint' => [['enabled' => true, 'route' => '/{cp}/mcp', 'publicEnabled' => false, 'publicRoute' => '/mcp'], []],
    'shared endpoint' => [['enabled' => true, 'route' => '/mcp/', 'publicEnabled' => true, 'publicRoute' => '/mcp'], ['mcp-shared-endpoint-warning']],
    'shared endpoint with a disabled server' => [['enabled' => true, 'route' => '/mcp', 'publicEnabled' => false, 'publicRoute' => '/mcp'], []],
    'missing OAuth signing keys' => [['enabled' => true, 'route' => '/mcp', 'publicEnabled' => false, 'publicRoute' => '/mcp'], ['mcp-oauth-keys-warning'], false],
]);

it('warns on the endpoint field when it is in the control panel', function (string $route, bool $warning): void {
    actingAs(User::find()->one());

    $route = str_replace('{cp}', trim((string) Cms::config()->cpTrigger, '/'), $route);
    $nodes = postJson(route('craft.cp.settings.mcp.render-ui'), ['values' => ['enabled' => true, 'route' => $route], 'scope' => []])
        ->assertOk()
        ->json('ui.nodes');

    $field = collect($nodes)->flatMap(fn (array $node): array => $node['children'] ?? [])
        ->first(fn (array $node): bool => ($node['control']['path'] ?? null) === ['route']);

    expect(isset($field['props']['warning']))->toBe($warning);
})->with([
    'control panel endpoint' => ['/{cp}/mcp', true],
    'site endpoint' => ['/mcp', false],
]);

it('sends requests to a shared endpoint by whether they carry a bearer token', function (): void {
    $key = passportKey();
    openssl_pkey_export($key, $privateKey);
    config()->set('passport.private_key', $privateKey);
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    enableMcp(['publicEnabled' => true, 'publicRoute' => '/mcp', 'publicTools' => ['craft_context_get']]);
    $tools = fn (array $headers = []): array => array_column(McpRequest::tools($this, $headers), 'name');

    expect($tools())->toBe(['craft_context_get']);

    $this->app['auth']->forgetGuards();
    postJson('/mcp', McpRequest::payload('tools/list'), [...McpRequest::headers('tools/list'), 'Authorization' => 'Bearer nope'])
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate');

    // The authorization endpoint always asks for a token, so clients can discover how to sign in
    postJson('/mcp/auth', McpRequest::payload('tools/list'), McpRequest::headers('tools/list'))->assertUnauthorized();

    Passport::actingAs(UserModel::query()->firstOrFail(), ['mcp:read'], 'craft-mcp');
    expect($tools(['Authorization' => 'Bearer token']))->toContain('elements_list')->not->toContain('craft_context_get');
});

it('rejects access tokens of users suspended after the token was issued', function (): void {
    $key = passportKey();
    openssl_pkey_export($key, $privateKey);
    config()->set('passport.private_key', $privateKey);
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    enableMcp();
    $user = UserModel::factory()->create(['admin' => true]);
    Users::suspendUser($user->asElement());

    Passport::actingAs($user->fresh(), ['mcp:read'], 'craft-mcp');

    postJson('/mcp', McpRequest::payload('tools/list'), [...McpRequest::headers('tools/list'), 'Authorization' => 'Bearer token'])
        ->assertUnauthorized();
});

it('stores public MCP settings in project config', function (): void {
    actingAs(User::find()->one());
    $siteHandle = Sites::getPrimarySite()->handle;
    $projectConfig = app(ProjectConfig::class);

    post(route('craft.cp.settings.mcp.store'), [
        ...new Settings([
            'publicEnabled' => true,
            'publicRoute' => '/services/mcp',
            'publicElementTypes' => [Address::class],
            'publicSiteHandles' => [$siteHandle],
            'publicTools' => ['craft_context_get', 'craft_query'],
        ])->toArray(),
        // The Users group's “Query all users” option
        'publicUsers' => ['*'],
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($projectConfig->get('mcp.publicEnabled'))->toBeTrue()
        ->and($projectConfig->get('mcp.publicRoute'))->toBe('/services/mcp')
        ->and($projectConfig->get('mcp.publicElementTypes'))->toBe([Address::class, 'user'])
        ->and($projectConfig->get('mcp.publicSiteHandles'))->toBe([$siteHandle])
        ->and($projectConfig->get('mcp.publicTools'))->toBe(['craft_context_get', 'craft_query']);

    app()->instance(Settings::class, new Settings($projectConfig->get('mcp')));
    get(route('craft.cp.settings.mcp.index'))
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('ui.values.publicElementTypes', [Address::class])
            ->where('ui.values.publicUsers', ['*']))
        ->assertOk();
});

it('returns the settings’ own validation errors to the form', function (): void {
    actingAs(User::find()->one());

    post(route('craft.cp.settings.mcp.store'), new Settings(['publicEnabled' => true, 'publicSiteHandles' => ['missing']])->toArray())
        ->assertRedirect()
        ->assertSessionHasErrors(['publicSiteHandles' => 'Public site handles contains an unknown handle [missing].']);

    expect(app(ProjectConfig::class)->get('mcp.publicSiteHandles'))->toBeNull();
});

it('rejects an endpoint that a control panel route with a wildcard would match', function (): void {
    actingAs(User::find()->one());

    // GET requests would reach the entries index at `{cpTrigger}/entries/{sectionHandle}` instead of the endpoint
    post(route('craft.cp.settings.mcp.store'), new Settings(['enabled' => true, 'route' => '/admin/entries/mcp-probe'])->toArray())
        ->assertRedirect()
        ->assertSessionHasErrors(['route' => 'The MCP endpoint [/admin/entries/mcp-probe] conflicts with an existing [GET, HEAD] route.']);
});

it('serves the MCP endpoint ahead of Settings → Routes routes that match its path', function (bool $compiled): void {
    actingAs(User::find()->one());

    // Craft registers Settings → Routes routes before MCP's when it boots, and both after any cached routes
    $routes = new RouteCollection;

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with((string) $route->getName(), 'craft.mcp.')) {
            $routes->add($route);
        }
    }

    $compiled ? Route::setCompiledRoutes($routes->compile()) : Route::setRoutes($routes);
    app(UrlGenerator::class)->setRoutes(Route::getRoutes());
    expect(Route::getRoutes())->toBeInstanceOf($compiled ? CompiledRouteCollection::class : RouteCollection::class);

    app(Routes::class)->saveRoute(new ProjectConfigRoute(uriParts: [['slug', '[^\/]+']], template: 'catch-all'));
    app(ProjectConfigRoutes::class)->register();

    post(route('craft.cp.settings.mcp.store'), new Settings(['enabled' => true, 'route' => '/mcp'])->toArray())
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    app()->instance(Settings::class, new Settings(['enabled' => true, 'route' => '/mcp']));
    app(RouteRegistrar::class)->register();

    $assertMcp = function (): void {
        get('/mcp', ['Accept' => 'text/html'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->component('auth/McpEndpoint'));
        postJson('/mcp', McpRequest::payload('tools/list'), McpRequest::headers('tools/list'))
            ->assertUnauthorized();
    };

    $assertMcp();

    // Re-registers the Settings → Routes routes after MCP's, including one with the endpoint's exact URI, which would
    // replace the endpoint's GET route
    app(Routes::class)->saveRoute(new ProjectConfigRoute(uriParts: ['mcp/'], template: 'mcp-page'));
    app(ProjectConfigRoutes::class)->refresh();

    expect(Arr::last(Route::getRoutes()->getRoutes())->getControllerClass())->toBe(ProjectConfigRouteController::class);
    $assertMcp();

    // Moving the endpoint restores the Settings → Routes route at its old path, in the order a worker refreshes them
    app(ProjectConfig::class)->set('mcp.route', '/mcp-moved');
    app(RouteRegistrar::class)->refresh();
    app(ProjectConfigRoutes::class)->refresh();

    expect(array_filter(
        Route::getRoutes()->getRoutes(),
        fn (RouteBase $route): bool => $route->uri() === 'mcp' && $route->getControllerClass() === ProjectConfigRouteController::class,
    ))->toHaveCount(1);
})->with(['route collection' => [false], 'compiled route collection' => [true]]);

it('rejects an authorization endpoint whose OAuth routes would replace existing ones', function (): void {
    Route::get('api/oauth/{action}', fn (): string => 'custom');
    actingAs(User::find()->one());

    post(route('craft.cp.settings.mcp.store'), new Settings(['enabled' => true, 'authorizationRoute' => '/api'])->toArray())
        ->assertRedirect()
        ->assertSessionHasErrors(['authorizationRoute' => 'The OAuth route [/api/oauth/authorize] conflicts with an existing [GET, HEAD] route.']);
});

it('serves only approved tools from the configured public endpoint', function (): void {
    $route = '/_test/public-mcp';
    app()->instance(Settings::class, new Settings([
        'publicEnabled' => true,
        'publicRoute' => $route,
        'publicSiteHandles' => [Sites::getPrimarySite()->handle],
        'publicTools' => ['craft_context_get'],
    ]));
    app()->forgetInstance(PublicMcpAccess::class);
    app(RouteRegistrar::class)->register();

    postJson($route, McpRequest::payload('tools/list'), McpRequest::headers('tools/list'))
        ->assertOk()
        ->assertJsonCount(1, 'result.tools')
        ->assertJsonPath('result.tools.0.name', 'craft_context_get');
});

it('queries only explicitly exposed public element types', function (): void {
    $route = '/_test/public-user-mcp';
    app()->instance(Settings::class, new Settings([
        'publicEnabled' => true,
        'publicRoute' => $route,
        'publicSiteHandles' => [Sites::getPrimarySite()->handle],
        'publicElementTypes' => ['user'],
        'publicTools' => ['craft_query'],
    ]));
    app()->forgetInstance(PublicMcpAccess::class);
    app(RouteRegistrar::class)->register();

    postJson(
        $route,
        McpRequest::payload('tools/call', [
            'name' => 'craft_query',
            'arguments' => ['type' => 'user', 'criteria' => ['limit' => 1]],
        ]),
        McpRequest::headers('tools/call', 'craft_query'),
    )
        ->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.type', 'user')
        ->assertJsonPath('result.structuredContent.limit', 1)
        ->assertJsonCount(1, 'result.structuredContent.elements');
});

it('discovers plugin capabilities in settings and requires approval before serving them', function (
    string $property,
    string $identity,
    string $label,
    string $method,
    array $params,
    string $resultPath,
    mixed $expected,
): void {
    $capabilities = app(CapabilityRegistry::class);
    $capabilities->register(Example::class);
    $capabilities->register(Example::class);
    actingAs(User::find()->one());
    $settings = new Settings(['publicEnabled' => true, 'publicRoute' => '/_test/plugin-mcp']);

    get(route('craft.cp.settings.mcp.index'))
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('ui.nodes', function ($nodes) use ($property, $identity, $label): bool {
                $field = collect($nodes)->flatMap(fn (array $node): array => $node['children'] ?? [])->firstWhere('control.path', [$property]);
                $permissions = $field['control']['props']['groups'][0]['permissions'] ?? [];

                return ($permissions[$identity]['label'] ?? null) === $label
                    && ! isset($permissions['example_manage']);
            })
            ->where("ui.values.$property", []));

    post(route('craft.cp.settings.mcp.store'), $settings->toArray())
        ->assertRedirect()
        ->assertSessionHasNoErrors();
    app()->forgetInstance(Settings::class);
    app(RouteRegistrar::class)->register();

    postJson($settings->publicRoute, McpRequest::payload($method, $params), McpRequest::headers($method, $params['name'] ?? $params['uri'] ?? null))->assertBadRequest()
        ->assertJsonPath('error.code', -32602);
    $publicRoute = Route::current();

    $settings->{$property} = [$identity];
    post(route('craft.cp.settings.mcp.store'), $settings->toArray())
        ->assertRedirect()
        ->assertSessionHasNoErrors();
    app()->forgetInstance(Settings::class);
    $publicRoute->flushController();

    postJson($settings->publicRoute, McpRequest::payload($method, $params), McpRequest::headers($method, $params['name'] ?? $params['uri'] ?? null))
        ->assertOk()
        ->assertJsonMissingPath('error')
        ->assertJsonPath($resultPath, $expected);

    $settings->{$property} = [];
    post(route('craft.cp.settings.mcp.store'), $settings->toArray())
        ->assertRedirect()
        ->assertSessionHasNoErrors();
    app()->forgetInstance(Settings::class);
    $publicRoute->flushController();

    postJson($settings->publicRoute, McpRequest::payload($method, $params), McpRequest::headers($method, $params['name'] ?? $params['uri'] ?? null))->assertBadRequest()
        ->assertJsonPath('error.code', -32602);
})->with([
    'tool' => ['publicTools', 'example_greet', 'Greet a visitor', 'tools/call', ['name' => 'example_greet', 'arguments' => ['name' => 'Ada']], 'result.structuredContent.greeting', 'Hello, Ada!'],
    'resource' => ['publicResources', 'example://welcome', 'Welcome message', 'resources/read', ['uri' => 'example://welcome'], 'result.contents.0.text', 'Welcome to the example plugin'],
    'resource template' => ['publicResourceTemplates', 'example://visitors/{name}', 'Visitor greeting', 'resources/read', ['uri' => 'example://visitors/Ada'], 'result.contents.0.text', 'Welcome, Ada'],
    'prompt' => ['publicPrompts', 'example-introduce', 'Introduce a visitor', 'prompts/get', ['name' => 'example-introduce', 'arguments' => ['name' => 'Ada']], 'result.messages.0.content.text', 'Introduce Ada'],
]);

it('runs plugin tools that import the mcp/sdk 0.9 class names', function (): void {
    app(CapabilityRegistry::class)->register(LegacyExample::class);
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    Passport::actingAs(UserModel::query()->firstOrFail(), ['mcp:admin'], 'craft-mcp');

    postJson(route('craft.mcp.server'), McpRequest::payload('tools/call', ['name' => 'legacy_greet', 'arguments' => ['name' => 'Ada']]), McpRequest::headers('tools/call', 'legacy_greet'))
        ->assertOk()
        ->assertJsonPath('result.content.0.text', 'Hello, Ada!');

    Route::getRoutes()->getByName('craft.mcp.server')->flushController();
    postJson(route('craft.mcp.server'), McpRequest::payload('tools/call', ['name' => 'legacy_fail']), McpRequest::headers('tools/call', 'legacy_fail'))
        ->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'Legacy tool failed.');
});

it('matches the mcp/sdk 0.9 names in catch, instanceof, and type declarations on first use', function (): void {
    // catch blocks, instanceof checks, and type declarations don't trigger autoloading, so run them in a process that hasn't used the old names
    $code = <<<'PHP'
        require $argv[1];
        try {
            throw new Mcp\Server\Exception\ToolCallException('x');
        } catch (Mcp\Exception\ToolCallException) {
            echo 'caught,';
        }
        try {
            throw new Mcp\Client\Exception\ConnectionException('x');
        } catch (Mcp\Exception\ExceptionInterface) {
            echo 'caught,';
        }
        $tool = new Mcp\Schema\Tool(name: 't', title: null, inputSchema: ['type' => 'object'], description: null, annotations: null);
        echo (new Mcp\Server\Capability\Registry\ToolReference($tool, fn () => null)) instanceof Mcp\Capability\Registry\ToolReference ? 'instanceof,' : 'missed,';
        echo new Mcp\Server\Capability\Discovery\DiscoveryState instanceof Mcp\Capability\Discovery\DiscoveryState ? 'state,' : 'missed,';
        echo (new ReflectionClass(Mcp\Server\Event\ToolListChangedEvent::class))->newInstanceWithoutConstructor() instanceof Mcp\Event\ToolListChangedEvent ? 'event,' : 'missed,';
        $takesServer = fn (Mcp\Server $server): string => 'server,';
        echo $takesServer((new ReflectionClass(Mcp\Server\Server::class))->newInstanceWithoutConstructor());
        $registry = (new ReflectionClass(Mcp\Server\Capability\Registry::class))->newInstanceWithoutConstructor();
        $takesRegistry = fn (Mcp\Capability\RegistryInterface $registry): string => 'registry,';
        echo $registry instanceof Mcp\Capability\Registry ? $takesRegistry($registry) : 'missed,';
        $logger = (new ReflectionClass(Mcp\Server\Capability\Logger\ClientLogger::class))->newInstanceWithoutConstructor();
        $takesLogger = fn (Mcp\Capability\Logger\ClientLogger $logger): string => 'logger,';
        echo $logger instanceof Mcp\Capability\Logger\ClientLogger ? $takesLogger($logger) : 'missed,';
        echo class_exists('Mcp\Capability\Attribute\MCPTool') ? 'case' : 'missed';
        PHP;

    // A script file, because cmd.exe ends a -r argument at its first line break
    $script = tempnam(sys_get_temp_dir(), 'craft-mcp-aliases-');
    file_put_contents($script, "<?php\n".$code);

    try {
        $output = shell_exec(sprintf('%s %s %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($script), escapeshellarg(dirname(__DIR__, 3).'/vendor/autoload.php')));
    } finally {
        File::delete($script);
    }

    expect($output)->toBe('caught,caught,instanceof,state,event,server,registry,logger,case');
});

it('loads the autoloader after an older psr/log has loaded, as in Composer scripts', function (): void {
    $code = <<<'PHP'
        namespace Psr\Log {
            interface LoggerInterface
            {
                public function emergency($message, array $context = array());
            }
        }
        namespace {
            require $argv[1];
            echo 'loaded';
        }
        PHP;

    $script = tempnam(sys_get_temp_dir(), 'craft-mcp-aliases-');
    file_put_contents($script, "<?php\n".$code);

    try {
        $output = shell_exec(sprintf('%s %s %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($script), escapeshellarg(dirname(__DIR__, 3).'/vendor/autoload.php')));
    } finally {
        File::delete($script);
    }

    expect($output)->toBe('loaded');
});

it('applies Craft permissions to plugin capabilities on the authenticated server', function (): void {
    app(CapabilityRegistry::class)->register(Example::class);
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    $user = UserModel::query()->firstOrFail();
    Passport::actingAs($user, ['mcp:admin'], 'craft-mcp');

    postJson(route('craft.mcp.server'), McpRequest::payload('tools/call', ['name' => 'example_manage']), McpRequest::headers('tools/call', 'example_manage'))
        ->assertOk()
        ->assertJsonPath('result.content.0.text', 'Managed example');

    Route::getRoutes()->getByName('craft.mcp.server')->flushController();
    postJson(route('craft.mcp.server'), McpRequest::payload('tools/call', ['name' => 'example_greet', 'arguments' => ['name' => 'Ada']]), McpRequest::headers('tools/call', 'example_greet'))->assertBadRequest()
        ->assertJsonPath('error.code', -32602);

    Edition::set(Edition::Pro);
    $user->admin = false;
    app(UserPermissions::class)->saveUserPermissions($user->id, ['accessCp', 'accessMcp']);

    Route::getRoutes()->getByName('craft.mcp.server')->flushController();
    postJson(route('craft.mcp.server'), McpRequest::payload('tools/call', ['name' => 'example_manage']), McpRequest::headers('tools/call', 'example_manage'))->assertBadRequest()
        ->assertJsonPath('error.code', -32602);
});
