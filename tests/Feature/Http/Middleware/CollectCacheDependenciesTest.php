<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Factories\EntryFactory;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Http\Middleware\CollectCacheDependencies;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Support\Facades\CacheDependencyCollector;
use CraftCms\Cms\Support\Facades\CacheInvalidator;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;

use function CraftCms\Cms\renderString;

// Freeze time on minute boundaries because Craft rounds element expiry dates down to the minute.
beforeEach(function () {
    // Read the response after route middleware, but before HandleTokenRequest finishes.
    $this->collected = new ArrayObject;
    app()->instance(RecordResponseCacheability::class, new RecordResponseCacheability($this->collected));
    app(Kernel::class)->pushMiddleware(RecordResponseCacheability::class);
});

readonly class RecordResponseCacheability
{
    public function __construct(private ArrayObject $seen) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);

        $cacheability = app(ResponseCacheability::class);
        $this->seen['tags'] = $cacheability->getTags();
        $this->seen['expiry'] = $cacheability->getExpiryDate()?->getTimestamp();
        $this->seen['cacheable'] = $cacheability->isCacheable($response);

        return $response;
    }
}

it('collects dependencies from route bindings until the request terminates', function (bool $cp) {
    $this->travelTo(now()->startOfMinute());
    $entry = EntryFactory::new()->create(['expiryDate' => now()->addMinutes(10)]);
    $prefix = $cp ? Cms::config()->routing->cpTrigger.'/' : '';

    Route::bind('entry', fn ($id): ElementInterface|array|null => Entry::find()->id($id)->one());
    Route::middleware(['web', 'craft', ...($cp ? ['craft.cp'] : [])])->get("{$prefix}page/{entry}", fn (Entry $entry): ResponseFactory|Response => response((string) $entry->id));

    $this->get("/{$prefix}page/$entry->id")->assertOk()->assertContent((string) $entry->id);

    expect($this->collected['tags'])->toContain('element', 'element::'.Entry::class, "element::$entry->id")
        ->and($this->collected['expiry'])->toBe(now()->addMinutes(10)->getTimestamp())
        ->and(app(ResponseCacheability::class)->getTags())->toBe([]);
})->with(['site' => false, 'control panel' => true]);

it('limits response freshness to the expiry of entries read with a cursor', function () {
    $this->travelTo(now()->startOfMinute());
    $entry = EntryFactory::new()->create(['expiryDate' => now()->addMinutes(5)]);
    Route::middleware(['web', 'craft'])->get('cursor', function () use ($entry) {
        $result = Entry::find()->id($entry->id)->cursor()->first();

        return response((string) $result->id)->setPublic()->setMaxAge(3600);
    });

    $this->get('/cursor')->assertOk()->assertContent((string) $entry->id)->assertHeader('Cache-Control', 'max-age=300, public');
});

it('keeps the original block deadline on a miss and a hit', function () {
    $this->freezeSecond();
    Route::middleware(['web', 'craft'])->get('fragment', fn (): Response => response(renderString(
        "{% cache globally using key 'offers' for 5 minutes %}{{ now.timestamp }}{% endcache %}",
    ))->setPublic()->setMaxAge(3600));

    $first = $this->get('/fragment')->assertOk()->assertHeader('Cache-Control', 'max-age=300, public');
    $this->travel(1)->minute();
    app()->forgetScopedInstances();
    $this->get('/fragment')->assertOk()->assertContent($first->getContent())->assertHeader('Cache-Control', 'max-age=240, public');
});

it('leaves host routes out of response collection unless they opt in', function (bool $optIn) {
    $this->freezeSecond();
    $route = Route::middleware('web')->get('host', function () {
        CacheDependencyCollector::addTags('host');
        CacheDependencyCollector::addExpiryDate(now()->addMinutes(5));

        return response('ok')->setPublic()->setMaxAge(3600);
    });
    if ($optIn) {
        $route->middleware(CollectCacheDependencies::class);
    }

    $response = $this->head('/host')->assertOk();

    expect($this->collected['tags'])->toBe($optIn ? ['host'] : [])
        ->and($response->headers->getCacheControlDirective('max-age'))->toBe($optIn ? '300' : '3600');
})->with([false, true]);

it('rejects token responses before the token middleware sets no-store', function (bool $withToken) {
    Route::middleware(['web', 'craft'])->withLazySession()->get('page', fn (): Response => response('ok')->setPublic()->setMaxAge(3600));

    $headers = $withToken ? ['X-Craft-Token' => app(RouteTokens::class)->createToken('page')] : [];
    $this->get('/page', $headers)->assertOk();

    expect($this->collected['cacheable'])->toBe(! $withToken);
})->with([false, true]);

it('collects GET requests to actions and stops after a request rewrite', function () {
    $entry = EntryFactory::new()->create();

    Route::middleware(['web', 'craft'])->get(Cms::config()->routing->actionTrigger.'/foo/bar', function () use ($entry) {
        Entry::find()->id($entry->id)->one();

        return response('ok');
    });

    $this->get('/?action=foo/bar')->assertOk();

    expect($this->collected['tags'])->toContain('element::'.Entry::class)
        ->and(CacheDependencyCollector::isCollecting())->toBeFalse();
});

it('doesn’t look up when pending entries go live, unless a cached block does', function () {
    $this->travelTo(now()->startOfMinute());
    EntryFactory::new()->create(['postDate' => now()->addMinutes(10)]);

    Route::middleware(['web', 'craft'])->get('/page', fn (): ResponseFactory|Response => response(renderString('{{ craft.entries.all()|length }}')));
    Route::middleware(['web', 'craft'])->get('/cached', fn (): ResponseFactory|Response => response(renderString("{% cache globally using key 'list' %}{{ craft.entries.all()|length }}{% endcache %}")));

    $this->get('/page')->assertOk();
    expect($this->collected['expiry'])->toBeNull();

    app()->forgetScopedInstances();
    $this->get('/cached')->assertOk();
    expect($this->collected['expiry'])->toBe(now()->addMinutes(10)->getTimestamp());
});

it('collects tags added through the CacheDependencyCollector façade in PHP and Twig', function () {
    Route::middleware(['web', 'craft'])->get('/page', function () {
        CacheDependencyCollector::addTags(['from-php']);

        return response(renderString("{% do CacheDependencyCollector.addTags(['from-twig']) %}ok"));
    });

    $this->get('/page');

    expect($this->collected['tags'])->toBe(['from-php', 'from-twig']);
});

it('keeps tags and element expiry dates from inside a cached block on a cache hit', function () {
    $this->travelTo(now()->startOfMinute());
    $entry = EntryFactory::new()->create(['expiryDate' => now()->addMinutes(10)]);

    Route::middleware(['web', 'craft'])->get('/page', fn (): ResponseFactory|Response => response(renderString(
        "{% cache globally using key 'nav' %}{% do CacheDependencyCollector.addTags(['nav']) %}"
        ."{{ craft.entries.id({$entry->id}).one().id }}-{{ random() }}{% endcache %}",
    )));

    $first = $this->get('/page');
    expect($this->collected['tags'])->toContain('nav', 'template', 'element::'.Entry::class);

    app()->forgetScopedInstances();
    $second = $this->get('/page');

    expect($second->getContent())->toBe($first->getContent())
        ->and($this->collected['tags'])->toContain('nav', 'template', 'element::'.Entry::class)
        ->and($this->collected['expiry'])->toBe(now()->addMinutes(10)->getTimestamp());
});

it('clears cached blocks that added a tag when the tag is invalidated', function () {
    Route::get('/page', fn (): ResponseFactory|Response => response(renderString(
        "{% cache globally using key 'nav' %}{% do CacheDependencyCollector.addTags(['nav']) %}{{ random() }}{% endcache %}",
    )));

    $first = $this->get('/page')->getContent();
    app()->forgetScopedInstances();
    expect($this->get('/page')->getContent())->toBe($first);

    CacheInvalidator::invalidateTags('nav');

    app()->forgetScopedInstances();
    expect($this->get('/page')->getContent())->not->toBe($first);
});

it('keeps numeric tags added inside a cached block', function () {
    Route::middleware(['web', 'craft'])->get('/page', fn (): ResponseFactory|Response => response(renderString(
        "{% cache globally using key 'year' %}{% do CacheDependencyCollector.addTags([2024]) %}{{ random() }}{% endcache %}",
    )));

    $first = $this->get('/page')->getContent();
    app()->forgetScopedInstances();
    expect($this->get('/page')->getContent())->toBe($first)
        ->and($this->collected['tags'])->toContain('2024');

    CacheInvalidator::invalidateTags('2024');

    app()->forgetScopedInstances();
    expect($this->get('/page')->getContent())->not->toBe($first);
});

it('only collects element tags for cacheable requests', function (string $method, string $uri) {
    $entry = EntryFactory::new()->create();

    Route::middleware(['web', 'craft'])->match(['GET', 'POST', 'QUERY'], $uri, function () use ($entry) {
        Entry::find()->id($entry->id)->one();

        return response(renderString("{% cache globally using key 'block' %}{{ craft.entries.id({$entry->id}).one().id }}{% endcache %}"));
    });

    // The second request replays the cached block.
    $this->call($method, $uri)->assertOk();
    $this->call($method, $uri)->assertOk();

    expect($this->collected['tags'])->toBe([])
        ->and($this->collected['expiry'])->toBeNull();
})->with([
    'POST' => ['POST', '/page'],
    'QUERY' => ['QUERY', '/page'],
]);
