<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Health\Data\HealthCheckResult;
use CraftCms\Cms\Health\HealthCheck;
use CraftCms\Cms\Health\HealthChecks;
use CraftCms\Cms\Health\HealthCheckTypes;
use CraftCms\Cms\User\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;

class FixableHealthCheck extends HealthCheck
{
    public static function handle(): string
    {
        return 'test:fixable';
    }

    public static function label(): string
    {
        return 'Fixable';
    }

    public function run(): HealthCheckResult
    {
        return Cache::get('fixable-health-check-fixed')
            ? HealthCheckResult::passed()
            : HealthCheckResult::failed('Something is wrong.', actions: [
                new ActionItem()->label('Fix it')->action(['type' => 'http', 'method' => 'POST', 'url' => url('fix-health-check')]),
            ]);
    }
}

it('focuses a check and announces its new status once one of its actions fixes it', function () {
    actingAs(User::first());
    Route::post('fix-health-check', fn () => Cache::forever('fixable-health-check-fixed', true));
    app(HealthCheckTypes::class)->register(FixableHealthCheck::class);
    app(HealthChecks::class)->run(FixableHealthCheck::class);

    visitCp('utilities/health')
        ->click('Fix it')
        ->assertSeeIn('[role="status"]', 'Fixable: Passed')
        ->assertScript("document.activeElement?.id ?? ''", 'health-check-test:fixable')
        ->assertSeeIn('section[aria-labelledby="health-passed"]', 'Fixable');
});

it('runs one check from its menu, then focuses it and announces its status', function () {
    actingAs(User::first());
    app(HealthCheckTypes::class)->register(FixableHealthCheck::class);

    visitCp('utilities/health')
        ->click('[aria-label="Actions for Fixable"]')
        ->click('craft-action-menu[open] craft-action-item')
        ->assertSeeIn('[role="status"]', 'Fixable: Failed')
        ->assertScript("document.activeElement?.id ?? ''", 'health-check-test:fixable')
        ->assertSee('Something is wrong.');

    expect(app(HealthChecks::class)->results()->keys()->all())->toBe(['test:fixable']);
});
