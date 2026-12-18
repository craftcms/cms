<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Enums\TableAppearance;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use Symfony\Component\DomCrawler\Crawler;

it('renders dated cells as readable times and missing dates as empty cells without JavaScript', function () {
    $ui = Ui::make([
        Table::make('tokens')
            ->columns([['key' => 'expires', 'label' => 'Expires']])
            ->rows([
                ['expires' => ['date' => '2026-12-31T12:00:00+00:00']],
                ['expires' => null],
            ]),
    ]);
    $payload = app(UiResolver::class)->resolve($ui, new UiContext);
    $cells = new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('tbody td');

    expect($cells->eq(0)->filter('time')->text())->toBe('December 31, 2026')
        ->and($cells->eq(0)->filter('time')->attr('datetime'))->toBe('2026-12-31T12:00:00+00:00')
        ->and($cells->eq(1)->text())->toBe('');
});

it('renders dated cells in the formatting locale, marked with its language when that isn’t the interface’s', function () {
    $ui = Ui::make([
        Table::make('tokens')
            ->columns([['key' => 'expires', 'label' => 'Expires']])
            ->rows([['expires' => ['date' => '2026-12-31T12:00:00+00:00']]]),
    ]);
    $html = I18N::withLocale('en-US', 'ro-MD', fn () => app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve($ui, new UiContext)));

    expect(new Crawler($html)->filter('tbody td time')->html())->toBe('<span lang="ro-MD">31 decembrie 2026</span>');
});

it('renders action cells as forms that post without JavaScript', function () {
    $ui = Ui::make([
        Table::make('jobs')
            ->columns([['key' => 'actions', 'label' => 'Actions']])
            ->rows([[
                'actions' => ['actions' => [[
                    'label' => 'Release',
                    'url' => 'https://example.com/release',
                    'confirm' => 'Release it?',
                    'params' => ['force' => true, 'quiet' => false, 'ids' => [3, 5]],
                    'context' => 'Import assets',
                ]]],
            ]]),
    ]);
    $payload = app(UiResolver::class)->resolve($ui, new UiContext);
    $form = new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('tbody td form');

    expect($form->attr('method'))->toBe('post')
        ->and($form->attr('action'))->toBe('https://example.com/release')
        ->and($form->attr('data-confirm'))->toBe('Release it?')
        ->and($form->filter('input[name="force"]')->attr('value'))->toBe('1')
        ->and($form->filter('input[name="quiet"]')->attr('value'))->toBe('0')
        ->and($form->filter('input[name="ids[0]"]')->attr('value'))->toBe('3')
        ->and($form->filter('input[name="ids[1]"]')->attr('value'))->toBe('5')
        ->and($form->filter('button')->text())->toBe('Release')
        ->and($form->filter('button')->attr('aria-label'))->toBe('Release Import assets');
});

it('serializes keyed rows as a JSON list in their supplied order', function (bool $asCollection) {
    $rows = [
        'review' => ['id' => 20, 'name' => 'Editorial review'],
        'draft' => ['id' => 10, 'name' => 'Draft preparation'],
    ];
    $ui = Ui::make([
        Table::make('workflows')
            ->columns([['key' => 'name', 'label' => 'Name']])
            ->rows($asCollection ? collect($rows) : $rows),
    ]);
    $payload = app(UiResolver::class)->resolve($ui, new UiContext);
    $serializedRows = json_decode(json_encode($payload, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR)
        ->nodes[0]->props->rows;

    expect($serializedRows)->toBeArray()
        ->and(array_column($serializedRows, 'id'))->toBe([20, 10])
        ->and(array_column($serializedRows, 'name'))->toBe(['Editorial review', 'Draft preparation']);
})->with(['array' => false, 'collection' => true]);

it('resolves footer visibility from pagination and bulk actions unless overridden', function (Closure $configure, bool $visible) {
    $table = Table::make('workflows')
        ->columns([['key' => 'name', 'label' => 'Name']])
        ->rows([['id' => 1, 'name' => 'Editorial review']]);
    $payload = app(UiResolver::class)->resolve(Ui::make([$configure($table)]), new UiContext);

    expect($payload->nodes[0]->props['showFooter'])->toBe($visible);
})->with([
    'static list' => [fn (Table $table) => $table, false],
    'paginated list' => [fn (Table $table) => $table->dataUrl('/workflows/table-data'), true],
    'Inertia-paginated list' => [fn (Table $table) => $table->pagination([
        'total' => 1, 'per_page' => 100, 'current_page' => 1, 'last_page' => 1,
        'next_page_url' => null, 'prev_page_url' => null, 'from' => 1, 'to' => 1,
    ]), true],
    'bulk deletion' => [fn (Table $table) => $table->bulkDeletable('/workflows'), true],
    'bulk actions' => [fn (Table $table) => $table->bulkActions([['label' => 'Approve', 'url' => '/workflows/approve']]), true],
    'status actions' => [fn (Table $table) => $table->statusActions([['label' => 'Enable', 'url' => '/workflows/enable']]), true],
    'move between pages' => [fn (Table $table) => $table->moveToPageUrl('/workflows/move'), true],
    'row deletion' => [fn (Table $table) => $table->deletable(), false],
    'explicitly shown' => [fn (Table $table) => $table->showFooter(), true],
    'explicitly hidden for pagination' => [fn (Table $table) => $table->showFooter(false)->dataUrl('/workflows/table-data'), false],
    'explicitly hidden for bulk actions' => [fn (Table $table) => $table->bulkDeletable('/workflows')->showFooter(false), false],
    'returned to static rows' => [fn (Table $table) => $table->dataUrl('/workflows/table-data')->rows([]), false],
]);

it('sends its appearance, leaving it to the page when unset', function (Closure $configure, ?string $appearance) {
    $table = $configure(Table::make('workflows')->columns([['key' => 'name', 'label' => 'Name']]));
    $payload = app(UiResolver::class)->resolve(Ui::make([$table]), new UiContext);

    expect($payload->nodes[0]->props['appearance'])->toBe($appearance);
})->with([
    'unset' => [fn (Table $table) => $table, null],
    'enum' => [fn (Table $table) => $table->appearance(TableAppearance::Raised), 'raised'],
    'string' => [fn (Table $table) => $table->appearance('flush'), 'flush'],
    'reset' => [fn (Table $table) => $table->appearance('flush')->appearance(null), null],
]);

it('rejects an unknown appearance', function () {
    Table::make('workflows')->appearance('bordered');
})->throws(ValueError::class);

it('sends whether its create action opens in a slideout, and how wide', function () {
    $props = Table::make('rules')->createAction('New rule', '/rules/new', slideout: true, slideoutWidth: '85vw')->props();

    expect($props['createSlideout'])->toBeTrue()
        ->and($props['createSlideoutWidth'])->toBe('85vw');

    $props = Table::make('rules')->createAction('New rule', '/rules/new', slideout: true)
        ->createActionMenu('New', [['label' => 'Rule', 'url' => '/rules/new']])
        ->props();

    expect($props['createSlideout'])->toBeFalse()
        ->and($props['createSlideoutWidth'])->toBeNull();
});

it('renders a row header column’s cells as row headers without JavaScript', function () {
    $ui = Ui::make([
        Table::make('settings')
            ->columns([
                ['key' => 'name', 'label' => 'Name', 'rowHeader' => true],
                ['key' => 'value', 'label' => 'Value'],
            ])
            ->rows([['name' => 'memory_limit', 'value' => '512M']]),
    ]);
    $payload = app(UiResolver::class)->resolve($ui, new UiContext);
    $row = new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('tbody tr');

    expect($row->filter('th[scope="row"]')->text())->toBe('memory_limit')
        ->and($row->filter('td')->text())->toBe('512M');
});

it('links to the other pages of a paginated table without JavaScript', function () {
    $ui = Ui::make([
        Table::make('jobs')
            ->columns([['key' => 'name', 'label' => 'Name']])
            ->rows([['name' => 'Second page job']])
            ->pagination([
                'total' => 120, 'per_page' => 50, 'current_page' => 2, 'last_page' => 3,
                'next_page_url' => '/admin/queue?p=3', 'prev_page_url' => '/admin/queue?p=1', 'from' => 51, 'to' => 100,
            ]),
    ]);
    $payload = app(UiResolver::class)->resolve($ui, new UiContext);
    $nav = new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('nav');

    expect($nav->filter('a[rel="prev"]')->attr('href'))->toBe('/admin/queue?p=1')
        ->and($nav->filter('a[rel="next"]')->attr('href'))->toBe('/admin/queue?p=3')
        ->and($nav->text())->toContain('51–100 of 120');
});
