<?php

declare(strict_types=1);

use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\Utility\Utilities\SystemReport;
use Symfony\Component\DomCrawler\Crawler;

it('lists each requirement with a status icon', function (): void {
    $payload = app(UiResolver::class)->resolve(SystemReport::ui(), new UiContext)->jsonSerialize();

    expect(array_column($payload['nodes'], 'uid'))
        ->toBe(['application-info', 'scheduler', 'plugins', 'aliases', 'requirements']);

    $requirementsSection = collect($payload['nodes'])->firstWhere('uid', 'requirements');
    $requirements = collect($requirementsSection['children'])->firstWhere('uid', 'requirements-table');

    expect($requirements['props']['rows'])->not->toBeEmpty()
        ->each(function ($row): void {
            $row->status->color->toBeIn(['success', 'warning', 'danger']);
            $row->memo->toHaveKey('html');
        });
});

it('makes each value’s name the header of its row', function (): void {
    $html = SystemReport::contentHtml();
    $crawler = new Crawler($html);

    foreach (['application-info', 'scheduler', 'aliases', 'requirements'] as $uid) {
        $rows = $crawler->filter("[data-ui-node=\"$uid-table\"] tbody tr");

        expect($rows->count())->toBeGreaterThan(0)
            ->and($rows->filter('th[scope="row"]')->count())->toBe($rows->count());
    }
});
