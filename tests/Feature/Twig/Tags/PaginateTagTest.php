<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\User\Elements\User as UserElement;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\View\TemplateManager;
use Illuminate\Pagination\Paginator;

beforeEach(function (): void {
    $this->manager = app(TemplateManager::class);
    Cms::config()->routing->pageTrigger = 'p';
});

afterEach(function (): void {
    Paginator::currentPageResolver(fn (string $pageName = 'page') => app('request')->integer($pageName, 1));
});

it('paginates a query with two-variable syntax', function (): void {
    $result = $this->manager->renderString(
        '{% paginate query as pageInfo, items %}{{ pageInfo.total }}:{{ items|length }}',
        ['query' => User::query()],
    );

    // The install creates 1 user
    expect(trim((string) $result))->toBe('1:1');
});

it('paginates with limit', function (): void {
    User::factory()->count(4)->create();

    $result = $this->manager->renderString(
        '{% paginate query as pageInfo, items %}total:{{ pageInfo.total }},page:{{ items|length }}',
        ['query' => tap(User::query(), fn ($query) => $query->getModel()->setPerPage(2))],
    );

    // 5 total users (1 from install + 4 created), limit 2 per page, page 1
    expect(trim((string) $result))->toContain('total:5')
        ->and(trim((string) $result))->toContain('page:2');
});

it('uses an element query limit as the page size', function (): void {
    User::factory()->count(4)->create();
    swapUrlRequest('/users?p=2');

    $result = $this->manager->renderString(
        '{% paginate query as pageInfo, items %}{{ pageInfo.currentPage }}/{{ pageInfo.totalPages }}:{{ items|length }}',
        ['query' => UserElement::find()->limit(2)],
    );

    expect(trim((string) $result))->toBe('2/3:2');
});

it('clamps an out-of-range page to the last page', function (): void {
    User::factory()->count(4)->create();
    swapUrlRequest('/users?p=9');

    $result = $this->manager->renderString(
        '{% paginate query as pageInfo, items %}{{ pageInfo.currentPage }}/{{ pageInfo.totalPages }}:{{ items|length }}',
        ['query' => UserElement::find()->limit(2)],
    );

    expect(trim((string) $result))->toBe('3/3:1');
});

it('uses paginate as default info variable with single-variable syntax', function (): void {
    $result = $this->manager->renderString(
        '{% paginate query as items %}{{ paginate.total }}',
        ['query' => User::query()],
    );

    expect(trim((string) $result))->toBe('1');
});

it('calculates totalPages correctly', function (): void {
    User::factory()->count(9)->create();

    $result = $this->manager->renderString(
        '{% paginate query as pageInfo, items %}{{ pageInfo.totalPages }}',
        ['query' => tap(User::query(), fn ($query) => $query->getModel()->setPerPage(5))],
    );

    // 10 total users, 5 per page = 2 pages
    expect(trim((string) $result))->toBe('2');
});

it('uses query-string pagination urls', function (): void {
    User::factory()->count(9)->create();
    swapUrlRequest('/users?p=2');

    $result = $this->manager->renderString(
        '{% paginate query as pageInfo, items %}{{ pageInfo.prevUrl }}|{{ pageInfo.nextUrl }}|{{ pageInfo.firstUrl }}|{{ pageInfo.lastUrl }}',
        ['query' => tap(User::query(), fn ($query) => $query->getModel()->setPerPage(3))],
    );

    expect(trim((string) $result))
        ->toContain('https://localhost/users')
        ->toContain('https://localhost/users?p=3')
        ->toContain('https://localhost/users?p=4');
});

it('uses the configured pageTrigger query param in twig pagination', function (): void {
    User::factory()->count(9)->create();
    Cms::config()->routing->pageTrigger = '?page=';
    swapUrlRequest('/users?page=2');

    $result = $this->manager->renderString(
        '{% paginate query as pageInfo, items %}{{ pageInfo.nextUrl }}',
        ['query' => tap(User::query(), fn ($query) => $query->getModel()->setPerPage(3))],
    );

    expect(trim((string) $result))->toContain('https://localhost/users?page=3');
});

it('does not treat old path-style urls as paginated requests', function (): void {
    User::factory()->count(4)->create();
    swapUrlRequest('/users/p2');

    $result = $this->manager->renderString(
        '{% paginate query as pageInfo, items %}{{ pageInfo.currentPage }}',
        ['query' => tap(User::query(), fn ($query) => $query->getModel()->setPerPage(2))],
    );

    expect(trim((string) $result))->toBe('1');
});

it('uses the paginator current page resolver', function (): void {
    User::factory()->count(4)->create();
    swapUrlRequest('/users?page=1');
    Paginator::currentPageResolver(fn () => 2);

    $result = $this->manager->renderString(
        '{% paginate query as pageInfo, items %}{{ pageInfo.currentPage }}:{{ items|length }}',
        ['query' => tap(User::query(), fn ($query) => $query->getModel()->setPerPage(2))],
    );

    expect(trim((string) $result))->toBe('2:2');
});
