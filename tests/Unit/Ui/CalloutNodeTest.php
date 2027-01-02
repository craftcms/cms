<?php

declare(strict_types=1);

use CraftCms\Cms\Ui\Nodes\Callout;

it('shows HTML in its content as text', function (): void {
    expect(Callout::make('note', 'Read <a href="/docs">the docs</a>')->props()['html'])
        ->toContain('&lt;a href=')
        ->not->toContain('<a href=');
});

it('keeps sanitized HTML when allowed', function (): void {
    $html = Callout::make('note', 'Read <a href="/docs">the docs</a><script>alert(1)</script>')
        ->allowHtml()
        ->props()['html'];

    expect($html)->toContain('<a href="/docs">the docs</a>')
        ->not->toContain('<script>');
});
