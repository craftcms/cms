<?php

declare(strict_types=1);

use CraftCms\Cms\View\TemplateHooks;
use CraftCms\Cms\View\TemplateManager;

beforeEach(function () {
    $this->manager = app(TemplateManager::class);
    app()->forgetScopedInstances();
});

it('renders output from a registered hook handler', function () {
    app(TemplateHooks::class)->register('myHook', fn (array &$context, bool &$handled): string => '<p>Hook content</p>');

    $result = $this->manager->renderString('{% hook "myHook" %}');

    expect(trim((string) $result))->toBe('<p>Hook content</p>');
});

it('renders empty string when no handlers are registered', function () {
    $result = $this->manager->renderString('before{% hook "unregistered" %}after');

    expect(trim((string) $result))->toBe('beforeafter');
});

it('concatenates output from multiple handlers', function () {
    $hooks = app(TemplateHooks::class);
    $hooks->register('multi', fn (array &$context, bool &$handled): string => 'A');
    $hooks->register('multi', fn (array &$context, bool &$handled): string => 'B');

    $result = $this->manager->renderString('{% hook "multi" %}');

    expect(trim((string) $result))->toBe('AB');
});

it('passes the template context to the hook handler', function () {
    app(TemplateHooks::class)->register('greeting', fn (array &$context, bool &$handled): string => 'Hello, '.($context['name'] ?? 'unknown'));

    $result = $this->manager->renderString(
        '{% hook "greeting" %}',
        ['name' => 'World'],
    );

    expect(trim((string) $result))->toBe('Hello, World');
});

it('stops invoking handlers when handled flag is set', function () {
    $hooks = app(TemplateHooks::class);
    $hooks->register('handled', function (array &$context, bool &$handled): string {
        $handled = true;

        return 'First';
    });
    $hooks->register('handled', fn (array &$context, bool &$handled): string => 'Second');

    $result = $this->manager->renderString('{% hook "handled" %}');

    expect(trim((string) $result))->toBe('First');
});
