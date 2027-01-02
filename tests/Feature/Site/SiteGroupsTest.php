<?php

declare(strict_types=1);

use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Site\Data\SiteGroup;
use CraftCms\Cms\Site\Events\SavedSiteGroup;
use CraftCms\Cms\Site\SiteGroups;
use CraftCms\Cms\Support\Facades\SiteGroups as SiteGroupsFacade;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->siteGroups = app(SiteGroups::class);
    $this->projectConfig = app(ProjectConfig::class);
});

it('is a singleton', function (): void {
    expect($this->siteGroups)->toBe(app(SiteGroups::class));
    expect($this->siteGroups)->toBe(SiteGroupsFacade::getFacadeRoot());
});

it('marks a saved site group as new only on its first save', function (): void {
    Event::fake([SavedSiteGroup::class]);

    $group = new SiteGroup(['name' => 'Europe']);
    $this->siteGroups->saveGroup($group);

    $group->name = 'Western Europe';
    $this->siteGroups->saveGroup($group);

    expect(Event::dispatched(SavedSiteGroup::class)->pluck('0.isNew')->all())->toBe([true, false]);
});
