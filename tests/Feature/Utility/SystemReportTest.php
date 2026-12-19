<?php

declare(strict_types=1);

use CraftCms\Cms\Console\SchedulerHeartbeat;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\Utility\Utilities\SystemReport;
use Illuminate\Support\Facades\Date;

function systemReportHtml(): string
{
    return app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve(SystemReport::ui(), new UiContext));
}

afterEach(function () {
    Date::setTestNow();
});

it('shows when the scheduler last ran, and warns when it hasn’t run recently', function () {
    $warning = 'Craft hasn’t detected a <a href="https://laravel.com/docs/13.x/scheduling#running-the-scheduler">scheduler</a> run in the last three minutes.';

    expect(systemReportHtml())
        ->toContain('None recorded')
        ->toContain('label="Not running"')
        ->toContain($warning);

    Date::setTestNow('2026-10-01 12:00:00');
    app(SchedulerHeartbeat::class)->record();

    Date::setTestNow('2026-10-01 12:02:00');
    expect(systemReportHtml())
        ->toContain('PDT (2 minutes ago)')
        ->toContain('label="Running"')
        ->not()->toContain('label="Not running"')
        ->not()->toContain('detected a <a');

    Date::setTestNow('2026-10-01 14:00:00');
    expect(systemReportHtml())
        ->toContain('PDT (2 hours ago)')
        ->toContain('label="Not running"')
        ->toContain($warning);
});

it('marks when the scheduler last ran with the formatting locale’s language, and says how long ago in the interface’s', function () {
    Date::setTestNow('2026-10-01 12:00:00');
    app(SchedulerHeartbeat::class)->record();
    Date::setTestNow('2026-10-01 12:02:00');

    expect(I18N::withLocale('de-DE', 'el-GR', fn () => systemReportHtml()))
        ->toMatch('/<span lang="el-GR">[^<]*μ\.μ\.<\/span> PDT \(vor 2 Minuten\)/u');
});
