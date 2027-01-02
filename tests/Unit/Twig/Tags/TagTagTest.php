<?php

declare(strict_types=1);

use CraftCms\Cms\View\TemplateManager;

beforeEach(function (): void {
    $this->manager = app(TemplateManager::class);
});

it('renders a simple HTML tag', function (): void {
    $result = $this->manager->renderString(
        '{% tag "div" %}Hello{% endtag %}',
    );

    expect(trim((string) $result))->toBe('<div>Hello</div>');
});

it('renders a tag with attributes', function (): void {
    $result = $this->manager->renderString(
        '{% tag "div" with { class: "wrapper", id: "main" } %}Content{% endtag %}',
    );

    expect(trim((string) $result))->toContain('<div')
        ->toContain('class="wrapper"')
        ->toContain('id="main"')
        ->toContain('>Content</div>');
});

it('renders a self-closing void tag', function (): void {
    $result = $this->manager->renderString(
        '{% tag "br" %}{% endtag %}',
    );

    expect(trim((string) $result))->toBe('<br>');
});

it('renders a tag with dynamic tag name', function (): void {
    $result = $this->manager->renderString(
        '{% tag tagName %}Inner{% endtag %}',
        ['tagName' => 'span'],
    );

    expect(trim((string) $result))->toBe('<span>Inner</span>');
});

it('renders a tag with dynamic attributes', function (): void {
    $result = $this->manager->renderString(
        '{% tag "a" with attrs %}Click{% endtag %}',
        ['attrs' => ['href' => '/home', 'class' => 'link']],
    );

    expect(trim((string) $result))->toContain('href="/home"')
        ->toContain('class="link"')
        ->toContain('>Click</a>');
});

it('renders nested template content inside a tag', function (): void {
    $result = $this->manager->renderString(
        '{% tag "ul" %}{% for item in items %}<li>{{ item }}</li>{% endfor %}{% endtag %}',
        ['items' => ['A', 'B', 'C']],
    );

    expect(trim((string) $result))->toBe('<ul><li>A</li><li>B</li><li>C</li></ul>');
});
