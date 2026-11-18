<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\MarkdownResponsesConfig;
use CraftCms\Cms\MarkdownResponses\Events\MarkdownConverting;
use CraftCms\Cms\MarkdownResponses\MarkdownResponses;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Facades\Template;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir().'/craft-markdown-responses-test-'.uniqid();

    File::ensureDirectoryExists($this->tempDir);
    File::put($this->tempDir.'/index.twig', '<html><head><title>Home</title></head><body><h1>Welcome</h1></body></html>');
    File::put($this->tempDir.'/about.twig', '<html><head><title>About</title><style>p{}</style></head><body><h1>About &amp; us</h1><p>Hello <strong>world</strong></p><script>alert(1)</script></body></html>');

    Aliases::set('@templates', $this->tempDir);
    TemplateMode::set(TemplateMode::Site);

    Cms::config()->devMode = false;
    Cms::config()->markdownResponses = MarkdownResponsesConfig::create()->enabled();
});

afterEach(function () {
    File::deleteDirectory($this->tempDir);
});

it('serves a page as Markdown when .md is appended to its URL', function () {
    $response = $this->get('/about.md')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/markdown; charset=UTF-8')
        ->assertHeader('X-Robots-Tag', 'noindex');

    expect($response->getContent())->toBe("# About & us\n\nHello **world**\n");
});

it('serves the home page from index.md', function () {
    expect($this->get('/index.md')->assertOk()->getContent())->toBe("# Welcome\n");
});

it('returns a 404 for .md URLs of missing pages and of routes outside the site middleware', function () {
    Route::middleware('web')->get('plugin-page', fn () => '<h1>Plugin page</h1>');

    $this->get('/missing.md')->assertNotFound();
    $this->get('/plugin-page')->assertOk();
    $this->get('/plugin-page.md')->assertNotFound();
});

it('serves Markdown at the page URL for Accept: text/markdown without letting shared caches store it', function () {
    $response = $this->get('/about', ['Accept' => 'text/markdown'])
        ->assertOk()
        ->assertHeader('Content-Type', 'text/markdown; charset=UTF-8');

    expect($response->headers->get('Vary'))->toContain('Accept')
        ->and($response->headers->get('Cache-Control'))->toContain('private');
});

it('advertises the Markdown URL on HTML pages', function () {
    $response = $this->get('/about')->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('text/html')
        ->and($response->headers->get('Link'))->toBe('<http://localhost/about.md>; rel="alternate"; type="text/markdown"')
        ->and($response->headers->get('Vary'))->toContain('User-Agent');
});

it('redirects matching AI agents to the .md URL', function () {
    Cms::config()->markdownResponses->addUserAgents('ExampleAgent');

    $this->get('/about', ['User-Agent' => 'Mozilla/5.0 (compatible; ClaudeBot/1.0)'])
        ->assertRedirect('http://localhost/about.md');

    $this->get('/about', ['User-Agent' => 'exampleagent/2.0'])
        ->assertRedirect('http://localhost/about.md');

    $this->get('/about.md', ['User-Agent' => 'Mozilla/5.0 (compatible; ClaudeBot/1.0)'])
        ->assertOk()
        ->assertHeader('Content-Type', 'text/markdown; charset=UTF-8');
});

it('leaves pages alone when the feature is off', function () {
    Cms::config()->markdownResponses = MarkdownResponsesConfig::create();

    $this->get('/about.md')->assertNotFound();
    $response = $this->get('/about', ['Accept' => 'text/markdown'])->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('text/html')
        ->and($response->headers->has('Link'))->toBeFalse();
});

it('does not serve excluded URIs as Markdown', function () {
    Cms::config()->markdownResponses->excludedUriPatterns(['abo*']);

    $this->get('/about.md')->assertNotFound();
    $this->get('/index.md')->assertOk();
});

it('does not serve pages as Markdown when a MarkdownConverting listener marks them invalid', function () {
    Event::listen(MarkdownConverting::class, function (MarkdownConverting $event) {
        $event->isValid = ! str_contains($event->html, 'About');
    });

    $this->get('/about.md')->assertNotFound();
    $this->get('/index.md')->assertOk();
});

it('does not convert token requests, which can show drafts', function () {
    File::put($this->tempDir.'/draft.twig', '<h1>Draft</h1>');
    $token = app(RouteTokens::class)->createToken('draft');

    $response = $this->get('/about', ['X-Craft-Token' => $token, 'Accept' => 'text/markdown'])->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('text/html');
});

it('does not cache Markdown rendered for logged-in users, whose pages can differ', function () {
    File::put($this->tempDir.'/account.twig', '<p>{{ random() }}</p>');
    actingAs(UserModel::factory()->createElement());
    $userMarkdown = $this->get('/account.md')->getContent();

    auth()->logout();

    expect($this->get('/account.md')->getContent())->not->toBe($userMarkdown);
});

it('builds .md URLs for pages and the home page', function () {
    $urls = app(MarkdownResponses::class);

    expect($urls->url('http://localhost/blog/post/'))->toBe('http://localhost/blog/post.md')
        ->and($urls->url('http://localhost/blog?page=2#top'))->toBe('http://localhost/blog.md?page=2#top')
        ->and($urls->url('http://localhost/'))->toBe('http://localhost/index.md')
        ->and(Template::renderString('{{ "http://localhost/about"|markdownUrl }}'))->toBe('http://localhost/about.md');

    app(Sites::class)->getPrimarySite()->setBaseUrl('https://localhost/en/');

    expect($urls->url('http://localhost/en/'))->toBe('http://localhost/en/index.md')
        ->and($urls->url('https://localhost/en/blog'))->toBe('https://localhost/en/blog.md')
        ->and($urls->url('/en/'))->toBe('/en/index.md')
        ->and($urls->url('/en/blog?page=2'))->toBe('/en/blog.md?page=2');

    Cms::config()->markdownResponses->detectViaMdSuffix(false);

    expect($urls->url('http://localhost/about'))->toBeNull();
});
