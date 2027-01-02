<?php

declare(strict_types=1);

use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\Alignment;
use CraftCms\Cms\Ui\Enums\Direction;
use CraftCms\Cms\Ui\Enums\FieldWidth;
use CraftCms\Cms\Ui\Enums\Spacing;
use CraftCms\Cms\Ui\Nodes\Card;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;

function resolveUi(Ui $ui): array
{
    return app(UiResolver::class)->resolve($ui, new UiContext)->jsonSerialize();
}

it('sends a layout only when one is set', function (): void {
    $payload = resolveUi(Ui::make([
        Group::make('plain', [Heading::make('a', 'A')]),
        Group::make('row', [Heading::make('b', 'B')])
            ->direction(Direction::Horizontal)
            ->gap(Spacing::Small)
            ->align(Alignment::Center)
            ->wrap(),
        Group::make('spaced', [Heading::make('c', 'C')])->gap(Spacing::None),
    ]));

    expect($payload['nodes'][0]['props'])->not->toHaveKey('layout')
        ->and($payload['nodes'][1]['props']['layout'])->toBe([
            'direction' => 'horizontal',
            'gap' => 'sm',
            'align' => 'center',
            'wrap' => true,
        ])
        ->and($payload['nodes'][2]['props']['layout'])->toBe(['direction' => 'vertical', 'gap' => 'none']);
});

it('sends the root gap only when one is set', function (): void {
    expect(resolveUi(Ui::make([])))->not->toHaveKey('gap')
        ->and(resolveUi(Ui::make([])->gap(Spacing::Large))['gap'])->toBe('lg');
});

it('renders a group’s layout in HTML', function (): void {
    $html = app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve(Ui::make([
        Group::make('row', [
            Field::make('Start', Text::make('start'))->width(FieldWidth::Half),
        ])->direction(Direction::Horizontal)->gap(Spacing::None),
        Group::make('grid', [Heading::make('a', 'A')]),
    ]), new UiContext));

    expect($html)
        ->toContain('<div class="ui-layout ui-layout--horizontal" style="--ui-layout-gap: 0px;">')
        ->toContain('<div data-ui-node="grid"><craft-field-group');
});

it('renders the root gap in HTML only when one is set', function (): void {
    $render = fn (Ui $ui): string => app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve($ui, new UiContext));

    expect($render(Ui::make([Heading::make('a', 'A')])->gap(Spacing::XLarge)))
        ->toStartWith('<div class="ui-layout" style="--ui-layout-gap: var(--c-spacing-xl);"><')
        ->and($render(Ui::make([Heading::make('a', 'A')])))->not->toContain('ui-layout');
});

it('renders a card’s layout in HTML', function (): void {
    $html = app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve(Ui::make([
        Card::make('card', [Heading::make('a', 'A')])->gap(Spacing::Small),
    ]), new UiContext));

    expect($html)->toContain('<div class="ui-layout" style="--ui-layout-gap: var(--c-spacing-sm);">');
});

it('renders a labelled group under a heading, or as a fieldset when asked', function (): void {
    $ui = Ui::make([
        Group::make('section', [
            Heading::make('a', 'A'),
            Group::make('nested', [Heading::make('b', 'B')])->label('Nested'),
        ])->label('Section'),
        Group::make('inputs', [Heading::make('c', 'C')])->label('Inputs')->fieldset(),
    ]);
    $payload = resolveUi($ui);
    $html = app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve($ui, new UiContext));

    expect($payload['nodes'][0]['props'])->not->toHaveKey('fieldset')
        ->and($payload['nodes'][1]['props']['fieldset'])->toBeTrue()
        ->and($html)->toContain('<h2 class="group-label">Section</h2>')
        ->toContain('<h3 class="group-label">Nested</h3>')
        ->toContain('<legend>Inputs</legend>')
        ->and(substr_count($html, '<fieldset'))->toBe(1);
});
