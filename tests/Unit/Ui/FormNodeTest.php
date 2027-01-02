<?php

declare(strict_types=1);

use CraftCms\Cms\Ui\Enums\Direction;
use CraftCms\Cms\Ui\Nodes\Button;
use CraftCms\Cms\Ui\Nodes\Form;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;

function formHtml(Form $form): string
{
    return app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve(Ui::make([$form]), new UiContext));
}

it('sends its request’s details and its submit buttons', function (): void {
    $payload = app(UiResolver::class)->resolve(Ui::make([
        Form::make('rebuild', [Button::make('go', 'Go')->submit()])
            ->action('/admin/rebuild')
            ->params(['force' => 1])
            ->confirm('Sure?'),
    ]), new UiContext)->jsonSerialize();

    expect($payload['nodes'][0]['props'])->toBe([
        'action' => '/admin/rebuild',
        'method' => 'post',
        'params' => ['force' => 1],
        'confirm' => 'Sure?',
    ])
        ->and($payload['nodes'][0]['children'][0]['props']['submit'])->toBeTrue();
});

it('needs an action', function (): void {
    app(UiResolver::class)->resolve(Ui::make([Form::make('rebuild')]), new UiContext);
})->throws(InvalidArgumentException::class);

it('rejects methods a request can’t use', function (): void {
    Form::make('rebuild')->method('options');
})->throws(InvalidArgumentException::class);

it('renders a form with a CSRF token and its params in HTML', function (): void {
    $html = formHtml(Form::make('discard', [Button::make('go', 'Go')->submit()])
        ->action('/admin/discard')
        ->method('DELETE')
        ->params(['return' => 'utilities', 'flags' => ['force' => true]])
        ->direction(Direction::Horizontal));

    expect($html)
        ->toContain('<form method="post" action="/admin/discard" data-ui-node="discard">')
        ->toContain('name="_token"')
        ->toContain('<input type="hidden" name="_method" value="DELETE">')
        ->toContain('<input type="hidden" name="return" value="utilities">')
        ->toContain('<input type="hidden" name="flags[force]" value="1">')
        ->toContain('<div class="ui-layout ui-layout--horizontal">')
        ->toContain('<button type="submit" class="btn" data-ui-node="go">Go</button>');
});

it('sends a GET form without a CSRF token', function (): void {
    $html = formHtml(Form::make('search')->action('/admin/search')->method('get'));

    expect($html)->toContain('<form method="get"')
        ->not->toContain('_token');
});
