<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\OAuth\Actions\ButtonRenderer;
use CraftCms\Cms\Auth\OAuth\Data\ButtonData;
use CraftCms\Cms\Auth\OAuth\Data\ProviderDefinition;
use CraftCms\Cms\View\HtmlStack;
use CraftCms\Cms\View\TemplateMode;

test('it returns safe encoded markup for the login button', function () {
    $renderer = new ButtonRenderer;

    $button = $renderer->handle(new ButtonData(
        provider: new ProviderDefinition(
            handle: 'test',
            driver: 'test',
            providerClass: null,
            name: 'Test',
            label: 'Continue with <Test OAuth>',
            clientId: null,
            clientSecret: null,
        ),
        isCpRequest: true,
        url: '/admin/oauth/test/redirect',
        label: 'Continue with <Test OAuth>',
    ));

    expect($button->toHtml())
        ->toContain('&lt;Test OAuth&gt;')
        ->toContain('data-provider="test"')
        ->toContain('/admin/oauth/test/redirect');
});

test('it loads the web components for the button on a site page', function () {
    TemplateMode::set(TemplateMode::Site);

    $button = new ButtonRenderer()->handle(new ButtonData(
        provider: new ProviderDefinition(
            handle: 'test',
            driver: 'test',
            providerClass: null,
            name: 'Test',
            label: 'Sign in with Test',
            clientId: null,
            clientSecret: null,
        ),
        isCpRequest: false,
        url: 'https://example.com/oauth/test/redirect',
        label: 'Sign in with Test',
    ));

    expect($button->toHtml())->toBe('<craft-button href="https://example.com/oauth/test/redirect" variant="outline" class="w-full" data-provider="test">Sign in with Test</craft-button>')
        ->and(app(HtmlStack::class)->headHtml())->toContain('id="craft-web-components-translations"');
});
