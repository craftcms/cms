<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\QueueController;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\User\Elements\User;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function () {
    actingAs(User::findOne());
});

it('lists jobs with links to their pages and the actions their status allows', function () {
    $progress = app(JobProgress::class);
    $progress->queued('pending', 'Pending Job');
    $progress->failed('failed', 'Failed Job', 'Out of memory');

    get('/admin/utilities/queue-manager')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('ui.nodes.0.component', 'craft:queue-tracker')
            ->where('ui.nodes.1.props.pagination.total', 2)
            ->where('ui.nodes.1.props.rows', function ($rows): bool {
                $actions = collect($rows)->mapWithKeys(fn (array $row): array => [
                    $row['id'] => array_column($row['actions']['actions'], 'url'),
                ]);
                $contexts = collect($rows)->mapWithKeys(fn (array $row): array => [
                    $row['id'] => array_unique(array_column($row['actions']['actions'], 'context')),
                ]);
                $base = '/'.Cms::config()->routing->cpTrigger.'/utilities/queue-manager';
                $links = collect($rows)->mapWithKeys(fn (array $row): array => [
                    $row['id'] => parse_url($row['description']['url'], PHP_URL_PATH),
                ]);

                return $contexts->all() === ['pending' => ['Pending Job'], 'failed' => ['Failed Job']]
                    && $links->all() === ['pending' => "$base/pending", 'failed' => "$base/failed"]
                    && $actions['pending'] === [action([QueueController::class, 'cancel'], ['id' => 'pending'])]
                    && $actions['failed'] === [
                        action([QueueController::class, 'retry'], ['id' => 'failed']),
                        action([QueueController::class, 'cancel'], ['id' => 'failed']),
                    ];
            })
            ->etc());
});

it('links its pages with the page trigger, keeping the page size', function () {
    Cms::config()->routing->pageTrigger('?p=');
    $progress = app(JobProgress::class);
    $progress->queued('first', 'First Job');
    $progress->queued('second', 'Second Job');

    get('/admin/utilities/queue-manager?per_page=1&p=2')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('ui.nodes.1.props.pagination.current_page', 2)
            ->where('ui.nodes.1.props.pagination.prev_page_url', function (string $url): bool {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                return $query === ['per_page' => '1', 'p' => '1'];
            })
            ->etc());
});

it('shows a job’s attributes and data, with its own toolbar', function () {
    app(JobProgress::class)->failed('job-1', 'Failed Job', 'Out of memory');

    get('/admin/utilities/queue-manager/job-1')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('toolbarHtml', fn (string $html): bool => str_contains($html, '<QueueJobToolbar'))
            ->where('ui.nodes.1.props.rows', fn ($rows): bool => collect($rows)->contains(
                fn (array $row): bool => $row['name'] === 'Error' && str_contains($row['value']['html'], 'Out of memory'),
            ))
            ->where('ui.nodes.2.children.0.props.html', fn (string $html): bool => str_contains($html, 'language-json') && str_contains($html, 'job-1'))
            ->etc());
});

it('changes the job toolbar with the job’s status, not its progress', function () {
    $progress = app(JobProgress::class);
    $progress->setProgress('job-1', 'Running Job', 10);
    $toolbar = fn (): string => get('/admin/utilities/queue-manager/job-1')->viewData('page')['props']['toolbarHtml'];

    $running = $toolbar();
    $progress->setProgress('job-1', 'Running Job', 50);
    expect($toolbar())->toBe($running);

    $progress->failed('job-1', 'Running Job', 'Out of memory');
    expect($toolbar())->not->toBe($running);
});
