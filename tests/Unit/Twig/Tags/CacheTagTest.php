<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\View\TemplateManager;
use Twig\Error\RuntimeError;

beforeEach(function (): void {
    $this->manager = app(TemplateManager::class);
});

it('renders body content', function (): void {
    $result = $this->manager->renderString('{% cache %}Cached content{% endcache %}');

    expect(trim((string) $result))->toBe('Cached content');
});

it('caches content on second render with global cache', function (): void {
    $result1 = $this->manager->renderString('{% cache globally using key "test-key" %}Hello{% endcache %}');
    $result2 = $this->manager->renderString('{% cache globally using key "test-key" %}Goodbye{% endcache %}');

    expect(trim((string) $result1))->toBe('Hello');
    expect(trim((string) $result2))->toBe('Hello');
});

it('renders dynamic content when cache is bypassed via unless', function (): void {
    $result1 = $this->manager->renderString('{% cache using key "unless-key" unless true %}First{% endcache %}');
    $result2 = $this->manager->renderString('{% cache using key "unless-key" unless true %}Second{% endcache %}');

    expect(trim((string) $result1))->toBe('First');
    expect(trim((string) $result2))->toBe('Second');
});

it('skips path-scoped caching in the console', function (): void {
    $result1 = $this->manager->renderString('{% cache using key "explicit-key" %}Hello{% endcache %}');
    $result2 = $this->manager->renderString('{% cache using key "explicit-key" %}Goodbye{% endcache %}');

    expect(trim((string) $result1))->toBe('Hello')
        ->and(trim((string) $result2))->toBe('Goodbye');
});

it('caches global content keyed by its template location', function (): void {
    $template = '{% cache globally %}{{ message }}{% endcache %}';

    $result1 = $this->manager->renderString($template, ['message' => 'Hello']);
    $result2 = $this->manager->renderString($template, ['message' => 'Goodbye']);

    expect(trim((string) $result1))->toBe('Hello')
        ->and(trim((string) $result2))->toBe('Hello');
});

it('closes its cache frame when the body throws', function (): void {
    $response = app(ResponseCacheability::class);
    $collector = app(CacheDependencyCollector::class);
    $response->start();
    $collector->addTags('before');

    $boom = new class
    {
        public function go(): string
        {
            throw new RuntimeException('Boom');
        }
    };

    $template = '{% cache globally %}{% cache globally %}{{ boom.go() }}{% endcache %}{% endcache %}';
    expect(fn () => $this->manager->renderString($template, ['boom' => $boom]))
        ->toThrow(RuntimeError::class);

    $collector->addTags('after');
    HtmlStack::html('<p>registered after</p>');

    expect($response->isResponseCollection($collector->current()))->toBeTrue()
        ->and($response->getTags())->toContain('before', 'after');
    $response->stop();
    expect($collector->isCollecting())->toBeFalse()
        ->and(HtmlStack::bodyHtml())->toContain('<p>registered after</p>');
});
