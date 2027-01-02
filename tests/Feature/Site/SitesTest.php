<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Data\Site as SiteData;
use CraftCms\Cms\Site\Events\SiteDeleted;
use CraftCms\Cms\Site\Events\SiteDeleting;
use CraftCms\Cms\Site\Events\SiteDeletionApplying;
use CraftCms\Cms\Site\Events\SiteSaved;
use CraftCms\Cms\Site\Events\SiteSaving;
use CraftCms\Cms\Site\Events\SitesReordered;
use CraftCms\Cms\Site\Events\SitesReordering;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Site\Models\SiteGroup;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Facades\Sites as SitesFacade;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->sites = app(Sites::class);
    $this->projectConfig = app(ProjectConfig::class);
});

it('is a singleton', function (): void {
    expect($this->sites)->toBe(app(Sites::class));
    expect($this->sites)->toBe(SitesFacade::getFacadeRoot());
});

it('reuses the installation check until the sites are refreshed', function (): void {
    $uid = Cms::systemUid();
    $newUid = 'c540871a-4d7e-4333-ae1a-4a470e5aa38f';
    DB::table(Table::INFO)->where('id', 1)->update(['uid' => $newUid]);

    app()->forgetInstance(Sites::class);
    $sites = app(Sites::class);
    expect($sites->getAllSiteIds())->toHaveCount(1)
        ->and(Cms::systemUid())->toBe($uid);

    $sites->refreshSites();
    expect(Cms::systemUid())->toBe($newUid);
});

it('can determine if its multisite', function (): void {
    expect($this->sites->isMultiSite())->toBeFalse();

    $site = Site::factory()->create();
    $this->sites->refreshSites();

    expect($this->sites->isMultiSite())->toBeTrue();

    $site->delete();
    $this->sites->refreshSites();

    expect($this->sites->isMultiSite())->toBeFalse();
    expect($this->sites->isMultiSite(refresh: true, withTrashed: true))->toBeTrue();
    expect($this->sites->isMultiSiteWithTrashed())->toBeTrue();
});

it('can get all site ids', function (): void {
    expect($this->sites->getAllSiteIds())->toHaveCount(1);
});

it('can get site by uid', function (): void {
    expect($this->sites->getSiteByUid(Site::first()->uid)->handle)->toBe(Site::first()->handle);
});

it('can determine if the current site has been set', function (): void {
    $this->sites->setCurrentSite(Site::first()->id);

    expect($this->sites->getHasCurrentSite())->toBeTrue();

    app()->forgetInstance(Sites::class);

    expect(app(Sites::class)->getHasCurrentSite())->toBeFalse();
});

it('can get and set the current site', function (): void {
    $otherSite = Site::factory()->create();
    $this->sites->refreshSites();

    expect($this->sites->getCurrentSite()->id)->toBe(Site::first()->id);

    $this->sites->setCurrentSite($this->sites->getSiteById($otherSite->id));

    expect($this->sites->getCurrentSite()->id)->toBe($otherSite->id);
});

it('can set the current site by handle', function (): void {
    $otherSite = Site::factory()->create();
    $this->sites->refreshSites();

    $this->sites->setCurrentSite($otherSite->handle);

    expect($this->sites->getCurrentSite()->id)->toBe($otherSite->id);
});

it('can set the current site by id', function (): void {
    $otherSite = Site::factory()->create();
    $this->sites->refreshSites();

    $this->sites->setCurrentSite($otherSite->id);

    expect($this->sites->getCurrentSite()->id)->toBe($otherSite->id);
});

it('can get the primary site', function (): void {
    expect($this->sites->getPrimarySite()->id)->toBe(Site::first()->id);
});

it('can get editable sites', function (): void {
    // Not in multisite always returns the default site
    expect($this->sites->getTotalEditableSites())->toBe(1);
    expect($this->sites->getEditableSiteIds())->toHaveCount(1);
    expect($this->sites->getEditableSites())->toHaveCount(1);

    Site::factory()->create();
    $this->sites->refreshSites();

    // Not logged in is 0 sites.
    expect($this->sites->getTotalEditableSites())->toBe(0);
    expect($this->sites->getEditableSiteIds())->toHaveCount(0);
    expect($this->sites->getEditableSites())->toHaveCount(0);

    actingAs(User::find()->one());
    $this->sites->refreshSites();

    expect($this->sites->getTotalEditableSites())->toBe(2);
    expect($this->sites->getEditableSiteIds())->toHaveCount(2);
    expect($this->sites->getEditableSites())->toHaveCount(2);
});

it('can get all sites', function (): void {
    expect($this->sites->getAllSites())->toHaveCount(1);

    Site::factory()->create();
    $this->sites->refreshSites();

    expect($this->sites->getAllSites())->toHaveCount(2);
});

it('can get sites by group id', function (): void {
    expect($this->sites->getSitesByGroupId(999))->toBeEmpty();
    expect($this->sites->getEditableSitesByGroupId(999))->toBeEmpty();

    $siteGroup = SiteGroup::factory()->create();

    Site::factory()->create([
        'groupId' => $siteGroup->id,
    ]);

    expect($this->sites->getSitesByGroupId($siteGroup->id))->toHaveCount(1);
    expect($this->sites->getEditableSitesByGroupId($siteGroup->id))->toBeEmpty();

    actingAs(User::find()->one());
    $this->sites->refreshSites();

    expect($this->sites->getEditableSitesByGroupId($siteGroup->id))->toHaveCount(1);
});

it('can get total amount of sites', function (): void {
    $initialCount = $this->sites->getTotalSites();

    expect($initialCount)->toBe(1);

    Site::factory()->create();

    expect($this->sites->getTotalSites())->toBe($initialCount + 1);

    SitesFacade::refreshSites();

    expect($this->sites->getTotalSites())->toBe($initialCount + 1);
});

it('can get sites by id', function (): void {
    expect($this->sites->getSiteById(1))->not()->toBeNull();
    expect($this->sites->getSiteById(999))->toBeNull();
});

it('respects disabled site visibility when looking up sites by id', function (bool $enabled, ?bool $withDisabled): void {
    $site = Site::factory()->create(['enabled' => $enabled, 'primary' => false]);
    $this->sites->refreshSites();

    expect($this->sites->getSiteById($site->id, $withDisabled)?->id)
        ->toBe($enabled || $withDisabled !== false ? $site->id : null);
})->with([true, false])->with([true, false, null]);

it('refreshes site id lookups when a site is enabled or disabled', function (): void {
    $site = Site::factory()->create(['enabled' => true, 'primary' => false]);
    $this->sites->refreshSites();

    expect($this->sites->getSiteById($site->id, false)?->id)->toBe($site->id);

    $site->update(['enabled' => false]);
    $this->sites->refreshSites();

    expect($this->sites->getSiteById($site->id, false))->toBeNull()
        ->and($this->sites->getSiteById($site->id, true)?->id)->toBe($site->id);

    $site->update(['enabled' => true]);
    $this->sites->refreshSites();

    expect($this->sites->getSiteById($site->id, false)?->id)->toBe($site->id);
});

it('can get sites by handle', function (): void {
    $defaultSite = Site::firstOrFail();

    expect($this->sites->getSiteByHandle($defaultSite->handle))->not()->toBeNull();
    expect($this->sites->getSiteByHandle('does-not-exist'))->toBeNull();
});

it('can get sites by language', function (): void {
    expect($this->sites->getSitesByLanguage('en-US'))->not()->toBeEmpty();
    expect($this->sites->getSitesByLanguage('xxx'))->toBeEmpty();
});

it('can get remaining sites', function (): void {
    expect($this->sites->getRemainingSites())->toBe(99);
});

it('can save a site', function (): void {
    /**
     * Retreive the model first so the install migration
     * runs before we start faking events
     */
    $siteModel = Site::firstOrFail();

    Event::fake([
        SiteSaving::class,
        SiteSaved::class,
    ]);

    $site = $this->sites->getSiteByHandle($siteModel->handle);

    $site->setName('Edited name');

    $this->sites->saveSite($site);

    expect($this->sites->getSiteByHandle($siteModel->handle)->getName())->toBe('Edited name');
    Event::assertDispatchedOnce(SiteSaving::class);
    Event::assertDispatchedOnce(SiteSaved::class);
});

it('can save a new site', function (): void {
    expect(Site::count())->toBe(1);

    $this->sites->saveSite($site = new SiteData([
        'name' => 'New site',
        'handle' => 'newSite',
        'language' => 'nl',
        'groupId' => SiteGroup::first()->id,
    ]));

    expect(Site::count())->toBe(2);
    tap(Site::query()->where('handle', 'newSite')->firstOrFail(), function (Site $site): void {
        expect($site->name)->toBe('New site');
        expect($site->handle)->toBe('newSite');
        expect($site->language)->toBe('nl');
        expect($site->groupId)->toBe(SiteGroup::first()->id);
    });

    $projectConfigData = $this->projectConfig->get(ProjectConfig::PATH_SITES.'.'.$site->uid);
    expect($projectConfigData['name'])->toBe('New site');
    expect($projectConfigData['handle'])->toBe('newSite');
});

it('rejects sites without an active group before writing project config', function (string $group): void {
    $site = $this->sites->getPrimarySite();
    $originalConfig = $this->projectConfig->get(ProjectConfig::PATH_SITES.'.'.$site->uid);

    $site->groupId = match ($group) {
        'missing' => null,
        'unknown' => 999999,
        'deleted' => tap(SiteGroup::factory()->create(), fn (SiteGroup $group) => $group->delete())->id,
    };

    expect($this->sites->saveSite($site))->toBeFalse()
        ->and($site->errors()->has('groupId'))->toBeTrue()
        ->and($this->projectConfig->get(ProjectConfig::PATH_SITES.'.'.$site->uid))->toBe($originalConfig);
})->with(['missing', 'unknown', 'deleted']);

it('persists canonical site values without losing applicable environment expressions', function (): void {
    $primarySite = $this->sites->getPrimarySite();
    $primarySite->enabled = '$PRIMARY_SITE_ENABLED';
    $primarySite->hasUrls = false;
    $primarySite->baseUrl = '$PRIMARY_SITE_URL';

    expect($this->sites->saveSite($primarySite))->toBeTrue();

    $primaryConfig = $this->projectConfig->get(ProjectConfig::PATH_SITES.'.'.$primarySite->uid);

    expect($primaryConfig['enabled'])->toBeTrue()
        ->and($primaryConfig['baseUrl'])->toBeNull();

    $this->sites->saveSite($site = new SiteData([
        'name' => 'Environment site',
        'handle' => 'environmentSite',
        'language' => 'nl',
        'groupId' => SiteGroup::first()->id,
        'enabled' => '$SITE_ENABLED',
        'baseUrl' => '$SITE_URL',
    ]));

    $siteConfig = $this->projectConfig->get(ProjectConfig::PATH_SITES.'.'.$site->uid);

    expect($siteConfig['enabled'])->toBe('$SITE_ENABLED')
        ->and($siteConfig['baseUrl'])->toBe('$SITE_URL');
});

it('can reorder sites', function (): void {
    $this->sites->saveSite($otherSite = new SiteData([
        'name' => 'New site',
        'handle' => 'newSite',
        'language' => 'nl',
        'groupId' => SiteGroup::first()->id,
    ]));

    $defaultSite = Site::first();

    Event::fake([
        SitesReordering::class,
        SitesReordered::class,
    ]);

    $this->projectConfig->rebuild();

    $this->sites->reorderSites([$otherSite->id, $defaultSite->id]);

    Event::assertDispatchedOnce(SitesReordering::class);
    Event::assertDispatchedOnce(SitesReordered::class);

    expect($defaultSite->fresh()->sortOrder)->toBe(2);
    expect(Site::findOrFail($otherSite->id)->sortOrder)->toBe(1);
});

it('can delete a site by id', function (): void {
    $this->sites->saveSite($newSite = new SiteData([
        'name' => 'New site',
        'handle' => 'newSite',
        'language' => 'nl',
        'groupId' => SiteGroup::first()->id,
    ]));

    expect(Site::count())->toBe(2);

    $this->sites->deleteSiteById($newSite->id);

    expect(Site::count())->toBe(1);
    expect(Site::withTrashed()->count())->toBe(2);
});

it('can delete a site', function (): void {
    Event::fake([
        SiteDeleting::class,
        SiteDeletionApplying::class,
        SiteDeleted::class,
    ]);

    $this->sites->saveSite($newSite = new SiteData([
        'name' => 'New site',
        'handle' => 'newSite',
        'language' => 'nl',
        'groupId' => SiteGroup::first()->id,
    ]));

    expect(Site::count())->toBe(2);

    $this->sites->deleteSite($newSite);

    expect(Site::count())->toBe(1);
    expect(Site::withTrashed()->count())->toBe(2);

    Event::assertDispatchedOnce(SiteDeleting::class);
    Event::assertDispatchedOnce(SiteDeletionApplying::class);
    Event::assertDispatchedOnce(SiteDeleted::class);
});

it('can prevent deletion through an event', function (): void {
    $this->sites->saveSite($newSite = new SiteData([
        'name' => 'New site',
        'handle' => 'newSite',
        'language' => 'nl',
        'groupId' => SiteGroup::first()->id,
    ]));

    Event::listen(SiteDeleting::class, function (SiteDeleting $event): bool {
        $event->isValid = false;

        return false;
    });

    expect(Site::count())->toBe(2);

    expect($this->sites->deleteSite($newSite))->toBeFalse();

    expect(Site::count())->toBe(2);
});

it('rejects invalid content transfer targets before mutating site data', function (string $target): void {
    $this->sites->saveSite($site = new SiteData([
        'name' => 'Site to delete',
        'handle' => 'siteToDelete',
        'language' => 'nl',
        'groupId' => SiteGroup::first()->id,
    ]));

    $section = Section::factory()->create();
    $section->siteSettings()->update(['siteId' => $site->id]);
    $entry = Entry::factory()->forSection($section)->create();
    $entry->element->siteSettings()->update(['siteId' => $site->id]);

    $deletedTargetSite = null;

    if ($target === 'deleted') {
        $deletedTargetSite = Site::factory()->createOne();
        $deletedTargetSite->delete();
        $this->sites->refreshSites();
    }

    $transferContentTo = match ($target) {
        'missing' => 999999,
        'self' => $site->id,
        'deleted' => $deletedTargetSite->id,
    };

    $this->projectConfig->rebuild();

    expect($this->sites->deleteSite($site, $transferContentTo))->toBeFalse()
        ->and(Site::find($site->id))->not->toBeNull()
        ->and($section->siteSettings()->pluck('siteId')->all())->toBe([$site->id])
        ->and($entry->element->siteSettings()->pluck('siteId')->all())->toBe([$site->id])
        ->and($this->projectConfig->get(ProjectConfig::PATH_SITES.'.'.$site->uid))->not->toBeNull();
})->with(['missing', 'self', 'deleted']);

it('moves the search indexes of transferred entries to the new site', function (): void {
    $this->sites->saveSite($site = new SiteData([
        'name' => 'Site to delete',
        'handle' => 'siteToDelete',
        'language' => 'nl',
        'groupId' => SiteGroup::first()->id,
    ]));
    $primarySiteId = $this->sites->getPrimarySite()->id;

    $section = Section::factory()->create();
    $section->siteSettings()->update(['siteId' => $site->id]);
    $entry = Entry::factory()->forSection($section)->create();
    $entry->element->siteSettings()->update(['siteId' => $site->id]);
    $nestedEntry = Entry::factory()->forSection($section)->create();
    $nestedEntry->element->siteSettings()->update(['siteId' => $site->id]);
    DB::table(Table::ENTRIES)->where('id', $nestedEntry->id)->update(['sectionId' => null, 'primaryOwnerId' => $entry->id]);
    DB::table(Table::SEARCHINDEX)->whereIn('elementId', [$entry->id, $nestedEntry->id])->delete();

    foreach ([
        [$entry->id, $site->id, ' orchard '],
        [$nestedEntry->id, $primarySiteId, ' stale '],
        [$nestedEntry->id, $site->id, ' pear '],
    ] as [$elementId, $siteId, $keywords]) {
        DB::table(Table::SEARCHINDEX)->insert([
            'elementId' => $elementId,
            'attribute' => 'title',
            'fieldId' => 0,
            'siteId' => $siteId,
            'keywords' => $keywords,
            ...(DB::connection()->isPgsql() ? ['keywords_vector' => $keywords] : []),
        ]);
    }

    $jobId = DB::table(Table::SEARCHINDEXQUEUE)->insertGetId(['elementId' => $entry->id, 'siteId' => $site->id]);

    $this->projectConfig->rebuild();

    expect($this->sites->deleteSite($site, $primarySiteId))->toBeTrue()
        ->and(DB::table(Table::SEARCHINDEX)->where('siteId', $site->id)->exists())->toBeFalse()
        ->and(DB::table(Table::SEARCHINDEX)->where('elementId', $entry->id)->where('siteId', $primarySiteId)->exists())->toBeTrue()
        ->and(DB::table(Table::SEARCHINDEX)->where('elementId', $nestedEntry->id)->pluck('keywords', 'siteId')->all())->toBe([$primarySiteId => ' pear '])
        ->and(DB::table(Table::SEARCHINDEXQUEUE)->where('id', $jobId)->exists())->toBeFalse();
});

it('can restore a site by id', function (): void {
    $this->sites->saveSite($newSite = new SiteData([
        'name' => 'New site',
        'handle' => 'newSite',
        'language' => 'nl',
        'groupId' => SiteGroup::first()->id,
    ]));

    $this->sites->deleteSiteById($newSite->id);

    expect(Site::count())->toBe(1);

    $this->sites->restoreSiteById($newSite->id);

    expect(Site::count())->toBe(2);
});

it('loads sites when the connection has a table prefix', function (): void {
    $connection = DB::connection();
    $originalPrefix = $connection->getTablePrefix();
    $prefix = $originalPrefix.'prefixed_';

    // Table renames roll back with the test transaction, except on MySQL, which commits DDL implicitly.
    foreach ([Table::INFO, Table::SITES, Table::SITEGROUPS] as $table) {
        $connection->statement(sprintf(
            'ALTER TABLE %s RENAME TO %s',
            $connection->getQueryGrammar()->wrapTable($table),
            $connection->getQueryGrammar()->wrapTable($table, $prefix),
        ));
    }

    $connection->setTablePrefix($prefix);

    try {
        $this->sites->refreshSites();

        expect($this->sites->getAllSites())->toHaveCount(1);
    } finally {
        $connection->setTablePrefix($originalPrefix);
    }
})->skip(fn () => DB::isMysql(), 'MySQL commits table renames immediately.');
