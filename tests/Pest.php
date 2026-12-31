<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\Gql\RouteRegistrar as GqlRouteRegistrar;
use CraftCms\Cms\Mcp\Public\Access;
use CraftCms\Cms\Mcp\RouteRegistrar;
use CraftCms\Cms\Mcp\Settings;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Tests\BrowserTestCase;
use CraftCms\Cms\Tests\TestCase;
use CraftCms\Cms\Tests\UnitTestCase;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Playwright\Playwright;
use Pest\Browser\Playwright\Servers\PlaywrightNpmServer;
use Pest\Browser\ServerManager;
use Pest\Browser\Support\PackageJsonDirectory;
use Pest\Browser\Support\Port;
use PHPUnit\Framework\Assert;
use Symfony\Component\DomCrawler\Crawler;
use Workbench\Database\Seeders\ContentSeeder;

uses(TestCase::class)->in('Feature');
uses(UnitTestCase::class)->in('Unit');
uses(BrowserTestCase::class)->in('Browser');

// Collect cycles in bounded batches, rather than during each application boot. Pest calls a copy of each hook, and a
// copied closure gets its own copy of a by-reference variable once this file's scope has ended, so the count lives on an
// object. Pest also drops afterAll hooks registered here, so automatic collection stays off for the rest of the worker.
$cycleCollection = new stdClass;
$cycleCollection->testsSinceCollection = 0;
pest()->beforeAll(fn () => gc_disable())
    ->afterEach(function () use ($cycleCollection) {
        if (++$cycleCollection->testsSinceCollection >= 50) {
            gc_collect_cycles();
            $cycleCollection->testsSinceCollection = 0;
        }
    })
    ->in('Feature', 'Unit');

// pest-plugin-browser 5.2.0 and earlier start the Playwright server with `sh -c` and no `exec`, so stopping it at the
// end of the run ends only the shell. Node keeps running, along with any copy of Pest's output pipe it inherited, so
// `pest | tail` never returns. Starting it with `exec` makes the shell and the server one process. Remove this once
// a release includes the fix (https://github.com/pestphp/pest-plugin-browser/pull/281); a fixed release adds its own
// `exec`, and `exec exec` fails.
if (PHP_OS_FAMILY !== 'Windows' && version_compare(InstalledVersions::getVersion('pestphp/pest-plugin-browser') ?? '', '5.2.0.0', '<=')) {
    (fn () => $this->playwright ??= PlaywrightNpmServer::create(
        PackageJsonDirectory::find(),
        'exec ./node_modules/.bin/playwright run-server --host %s --port %d --mode launchServer',
        Playwright::host() ?? ServerManager::DEFAULT_HOST,
        Port::find(),
        'Listening on',
    ))->call(ServerManager::instance());
}

// MCP routes follow the MCP settings, and tests start from cached routes registered before any settings existed.
pest()->beforeEach(fn () => enableMcp())->in('Feature/Mcp');

// GraphQL is disabled by default, and its routes follow its settings.
pest()->beforeEach(fn () => enableGql())->in('Feature/Gql', 'Feature/Http/Controllers/Gql', 'Feature/Console/Commands/Gql');

// Tests that exercise the external MCP server explicitly clear this cache.
pest()->beforeEach(fn () => cache()->put('craftcms-mcp-tools', []))->in('Feature/Ai');

/**
 * Sets the `craft` transformer’s settings and rebuilds it.
 *
 * @param  array<string, mixed>  $settings
 */
function configureCraftTransformer(array $settings): void
{
    $config = Cms::config()->assets;
    $config->addTransformer('craft', $settings);
    app(AssetTransformers::class)->forgetTransformers();
}

/**
 * Defines a transformer in the `assets` general config setting. Its driver defaults to the driver of the
 * same name.
 *
 * @param  array<string, mixed>  $config
 */
function defineAssetTransformer(string $name, array $config = []): void
{
    Cms::config()->assets->addTransformer($name, ['driver' => $name, ...$config]);
    app(AssetTransformers::class)->forgetTransformers();
}

/**
 * Defines a transformer and makes it the default.
 *
 * @param  array<string, mixed>  $config
 */
function useAssetTransformer(string $name, array $config = []): void
{
    defineAssetTransformer($name, $config);
    Cms::config()->assets->defaultTransformer($name);
}

/**
 * Saves MCP settings, enabling the authenticated server by default, and registers the routes they call for.
 *
 * @param  array<string, mixed>  $settings
 */
function enableMcp(array $settings = []): void
{
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->set('mcp', ['route' => '/mcp', 'authorizationRoute' => '/mcp/auth', ...($projectConfig->get('mcp') ?? []), 'enabled' => true, ...$settings]);
    app()->forgetInstance(Settings::class);
    app()->forgetInstance(Access::class);

    // Cached routes are compiled, and compiled collections can't look up routes named after they were added. Start
    // from a plain collection without any MCP routes from earlier settings.
    $routes = new RouteCollection;

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (($route->defaults['mcp'] ?? false) !== true && ! str_starts_with((string) $route->getName(), 'craft.mcp.')) {
            $routes->add($route);
        }
    }

    Route::setRoutes($routes);
    app(UrlGenerator::class)->setRoutes($routes);
    app(RouteRegistrar::class)->register();
}

/**
 * Caches the router's routes, as `route:cache` does, and returns a router that counts the route objects Laravel creates
 * from them.
 *
 * @param  (Closure(LaravelRoute): bool)|null  $filter  The routes to cache, or null for all of them.
 */
function cacheRoutes(?Closure $filter = null): Router
{
    $routes = new RouteCollection;

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if ($filter === null || $filter($route)) {
            $routes->add($route);
        }
    }

    Route::setCompiledRoutes($routes->compile());

    $counter = new class(app(Dispatcher::class), app()) extends Router
    {
        public int $created = 0;

        public function newRoute($methods, $uri, $action): LaravelRoute
        {
            $this->created++;

            return parent::newRoute($methods, $uri, $action);
        }
    };

    Route::getRoutes()->setRouter($counter);

    return $counter;
}

/**
 * Enables the GraphQL API and re-registers its routes for the new settings.
 *
 * @param  array{enabled?: bool, authenticatedEnabled?: bool, route?: string}  $settings
 */
function enableGql(array $settings = []): void
{
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.enabled', $settings['enabled'] ?? true);
    $projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.authenticatedEnabled', $settings['authenticatedEnabled'] ?? true);
    $projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.route', $settings['route'] ?? '/graphql');
    app(GqlRouteRegistrar::class)->refresh();
}

// Read capture swaps PHP's file:// stream wrapper for one written in PHP, so
// TIA can link tests to the files they read. While it records, PHP workers
// segfault in random tests on Linux and Windows.
$tia = pest()->tia()
    ->defaultBranch('6.x')
    ->filtered()
    ->withoutReadCapture();

$tiaDirectory = getenv('CRAFT_TIA_DIRECTORY');

if (is_string($tiaDirectory) && $tiaDirectory !== '') {
    $tia->directory($tiaDirectory);

    if (getenv('GITHUB_EVENT_NAME') === 'pull_request') {
        $tia->always();
    }
} else {
    $tia->locally()->baselined();
}

/**
 * Asserts the HTML under expectation contains an element with the given tag
 * name, optionally carrying the given attributes. Attribute matching is
 * order-independent (the HTML is parsed into a DOM), so tests don't break when
 * attribute order or whitespace changes.
 *
 *     expect($html)->toContainTag('craft-button-group', ['id' => 'bg', 'role' => 'group']);
 *     expect($html)->toContainTag('craft-button', ['disabled' => true]);   // boolean attr present
 *     expect($html)->not->toContainTag('input', ['type' => 'hidden']);     // no matching element
 *
 * Attribute values: a string must match exactly; `true` asserts the attribute
 * is present (any value); `false` asserts it is absent.
 */
expect()->extend('toContainTag', function (string $tag, array $attributes = []) {
    $html = (string) $this->value;

    $dom = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    // The XML encoding hint keeps multibyte content (e.g. “…”) intact; libxml
    // wraps the fragment in <html><body>, which getElementsByTagName sees past.
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    /** @var list<DOMElement> $elements */
    $elements = iterator_to_array($dom->getElementsByTagName($tag));

    $matches = array_values(array_filter($elements, function (DOMElement $el) use ($attributes): bool {
        foreach ($attributes as $name => $expected) {
            if ($expected === false) {
                if ($el->hasAttribute($name)) {
                    return false;
                }

                continue;
            }

            if (! $el->hasAttribute($name)) {
                return false;
            }

            if ($expected !== true && $el->getAttribute($name) !== (string) $expected) {
                return false;
            }
        }

        return true;
    }));

    // Assert through PHPUnit so the assertion is counted (and `->not` works).
    Assert::assertNotEmpty($matches, sprintf(
        "Expected the HTML to contain a <%s>%s, but %s.\nHTML: %s",
        $tag,
        $attributes === []
            ? ''
            : ' with attributes '.json_encode($attributes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $elements === []
            ? "no <$tag> elements were found"
            : sprintf('none of the %d <%s> element(s) matched', count($elements), $tag),
        $html,
    ));

    return $this;
});

/**
 * Opens a control panel page in the browser, once its main landmark has rendered.
 *
 *     visitCp('settings/sections')->assertSee('Sections');
 */
function visitCp(string $path = ''): AwaitableWebpage
{
    return visit(cpPath($path))->assertPresent('main[id]');
}

/**
 * The URL path of a control panel page, with the configured control panel trigger.
 *
 *     visitCp('assets/photos')->assertPathIs(cpPath('assets/photos'));
 */
function cpPath(string $path = ''): string
{
    $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');

    return '/'.ltrim("$cpTrigger/".ltrim($path, '/'), '/');
}

/**
 * Asserts the page has thrown no JavaScript errors. Chromium's “ResizeObserver loop” notice is left out: it reports
 * that a resize observer's callback ran out of frame time, not an error in the page, and it comes and goes.
 */
function assertNoJavaScriptErrors(AwaitableWebpage $page): AwaitableWebpage
{
    $messages = array_values(array_filter(
        array_column($page->page()->javaScriptErrors(), 'message'),
        fn (string $message): bool => ! str_starts_with($message, 'ResizeObserver loop'),
    ));

    expect($messages)->toBe([]);

    return $page;
}

/**
 * Asserts axe finds no accessibility issues on the page, down to minor ones.
 *
 * Axe's WCAG rules all run. Of its best-practice rules, only those that check a requirement in
 * `.github/instructions/a11y.instructions.md` run: heading order, content inside landmarks, one main landmark, an
 * `h1`, and a working skip link. The others are advice that the control panel's layout doesn't always follow on
 * purpose, such as a details column nested in an editor pane.
 *
 * The browser tests turn on the “Underline links” preference (see `BrowserTestCase`), so `link-in-text-block` checks
 * the case where someone relies on it. Without it, links in running text are told apart by color alone.
 *
 * Axe runs once the CSS transitions and animations that end have ended. Halfway through a fade, such as a message
 * appearing, text has less contrast than it will have, and axe reports it. Scroll-driven animations and the
 * navigation progress bar's script animation aren't waited for. Axe takes longer than the usual
 * assertion timeout on large pages, such as project config with the workbench content, so it gets 30 seconds.
 *
 * `$outsideLandmarks` names popups that legacy code attaches to `<body>`, outside every landmark, such as the field
 * layout designer's field library. The landmark check skips them; every other rule still checks them.
 *
 * The landmark check always skips the global skip links. Axe only exempts a skip link that comes before the page's
 * first other link, and can't place a link inside a shadow root, such as a `craft-button` in a control panel alert,
 * so it reports the skip links whenever one of those comes first. The `skip-link` rule still checks their targets.
 *
 * @param  list<string>  $outsideLandmarks
 */
function assertNoAccessibilityIssues(AwaitableWebpage $page, array $outsideLandmarks = []): AwaitableWebpage
{
    $page->script((string) file_get_contents(InstalledVersions::getInstallPath('pestphp/pest-plugin-browser').'/resources/js/axe.min.js'));
    $page->script(sprintf(<<<'JS'
        ((bestPractices, outsideLandmarks) => axe.configure({
            rules: [
                ...axe.getRules(['best-practice'])
                    .filter(rule => ! bestPractices.includes(rule.ruleId))
                    .map(rule => ({id: rule.ruleId, enabled: false})),
                {id: 'region', selector: `body *:not(${outsideLandmarks.map(s => `${s}, ${s} *`).join(', ')})`},
            ],
        }))(['heading-order', 'region', 'landmark-one-main', 'page-has-heading-one', 'skip-link'], %s)
        JS, Json::encode(['.skip-link--global', ...$outsideLandmarks])));
    $page->script(<<<'JS'
        Promise.all(document.getAnimations()
            .filter(animation => (animation instanceof CSSTransition || animation instanceof CSSAnimation)
                && animation.timeline === document.timeline
                && animation.effect?.getComputedTiming().iterations !== Infinity)
            .map(animation => animation.finished.catch(() => {})))
        JS);

    $timeout = Playwright::timeout();
    Playwright::setTimeout(30_000);

    try {
        return $page->assertNoAccessibilityIssues(3);
    } finally {
        Playwright::setTimeout($timeout);
    }
}

/**
 * Seeds the workbench's sample content, as in a site someone has worked on. Each test's database is rolled back but
 * its files aren't, so the volumes get a disk of their own, removed after the test.
 */
function seedWorkbenchContent(): void
{
    $root = public_path('test-assets');
    File::deleteDirectory($root);
    config()->set('filesystems.disks.assets.root', $root);
    config()->set('filesystems.disks.assets.url', '/test-assets');

    test()->seed(ContentSeeder::class);
    test()->beforeApplicationDestroyed(fn () => File::deleteDirectory($root));
}

/**
 * The path of an element's edit page, as `visitCp()` takes it.
 */
function cpEditPath(ElementInterface $element): string
{
    $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');

    return ltrim(str_replace("/$cpTrigger/", '/', (string) parse_url((string) $element->getCpEditUrl(), PHP_URL_PATH)), '/');
}

/**
 * Asserts a control panel page renders with the given heading, no JavaScript errors and no accessibility issues.
 */
function assertCpPageRenders(string $path, string $heading): void
{
    test()->withoutExceptionHandling();

    assertNoAccessibilityIssues(assertNoJavaScriptErrors(visitCp($path))->assertSeeIn('#main h1', $heading));
}

function swapUrlRequest(string $uri, string $method = 'GET', array $parameters = []): void
{
    app()->instance('request', Request::create($uri, $method, $parameters));
    app()->forgetScopedInstances();
}

/**
 * @param  list<array<string, mixed>>  $nodes
 * @return list<array<string, mixed>>
 */
function flattenUiNodes(array $nodes): array
{
    $flattened = [];

    foreach ($nodes as $node) {
        $flattened[] = $node;
        array_push($flattened, ...flattenUiNodes($node['children'] ?? []));
    }

    return $flattened;
}

/**
 * The `autocomplete` attribute of each input and select a field layout element renders, by name.
 *
 * @return array<string, string|null>
 */
function renderedAutocompletes(BaseField $field, ?ElementInterface $element): array
{
    $context = new UiContext;
    $node = $field->uiNode(new FieldLayoutElementContext($element, $context));
    $payload = app(UiResolver::class)->resolve(Ui::make([$node]), $context);
    $inputs = new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('input:not([type="hidden"]), select');

    return array_combine(
        $inputs->each(fn (Crawler $input) => $input->attr('name')),
        $inputs->each(fn (Crawler $input) => $input->attr('autocomplete')),
    );
}

function buildExpectedUrl(string $url, string $scheme): string
{
    $siteUrl = "$scheme://localhost/";
    $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');
    $cpUrl = $cpTrigger === '' ? rtrim($siteUrl, '/') : rtrim($siteUrl, '/')."/$cpTrigger";

    return str_replace(['{siteUrl}', '{cpUrl}'], [$siteUrl, $cpUrl], $url);
}

function passportKey(): OpenSSLAsymmetricKey
{
    static $key = openssl_pkey_new(['private_key_bits' => 2048]);

    return $key;
}

/**
 * Makes the dependency cache store fail to invalidate tags, and fakes exception reporting.
 */
function failCacheStore(): void
{
    Exceptions::fake();
    // Only invalidation fails; everything else still reaches the real store.
    $store = Mockery::mock(DependencyCache::store())->makePartial();
    $store->shouldReceive('deleteMultiple')->andThrow(new RuntimeException('Cache store unavailable'));
    DependencyCache::partialMock()->shouldReceive('store')->andReturn($store);
}

/**
 * Starts a collection that {@see stopCacheCollection()} stops.
 */
function startCacheCollection(bool $withNextStatusChange = true): void
{
    app(CacheDependencyCollector::class)->start($withNextStatusChange);
}

/**
 * @return array{TagDependency|null, int|null}
 */
function stopCacheCollection(): array
{
    $dependencyCollector = app(CacheDependencyCollector::class);
    $dependencies = $dependencyCollector->current() ?? throw new RuntimeException('No collection is open.');
    $dependencyCollector->stop($dependencies);

    return [$dependencies->getTagDependency(), $dependencies->getDuration()];
}

/**
 * Asserts that an experiment’s migrations install, uninstall without a trace, and install again to the same schema.
 *
 * The experiment must start uninstalled, and ends uninstalled.
 */
function assertExperimentRoundTrips(string $handle): void
{
    $experiments = app(Experiments::class);

    expect($experiments->isInstalled($handle))->toBeFalse("The “{$handle}” experiment must start uninstalled.");

    $before = databaseSchema();
    $experiments->install($handle);
    $installed = databaseSchema();
    $experiments->uninstall($handle);

    expect(databaseSchema())->toBe($before, "Uninstalling the “{$handle}” experiment didn’t restore the schema.");

    $experiments->install($handle);

    expect(databaseSchema())->toBe($installed, "Installing the “{$handle}” experiment again changed the schema differently.");

    $experiments->uninstall($handle);
}

/**
 * @return array<string, array{columns: array<mixed>, indexes: array<mixed>, foreignKeys: array<mixed>}> Each table’s structure, by table name
 */
function databaseSchema(): array
{
    // Without a schema, MySQL lists every database's tables, including other parallel test processes' databases
    $tables = Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false);
    sort($tables);

    return collect($tables)
        ->mapWithKeys(fn (string $table): array => [$table => [
            'columns' => Schema::getColumns($table),
            'indexes' => Schema::getIndexes($table),
            'foreignKeys' => Schema::getForeignKeys($table),
        ]])
        ->all();
}
