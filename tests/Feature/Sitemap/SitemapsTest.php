<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Asset\Conditions\AssetCondition;
use CraftCms\Cms\Asset\Conditions\FileTypeConditionRule;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Conditions\SlugConditionRule;
use CraftCms\Cms\Entry\Conditions\EntryCondition;
use CraftCms\Cms\Entry\Conditions\SectionConditionRule;
use CraftCms\Cms\Entry\Conditions\ViewableConditionRule;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Data\Site as SiteData;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Sitemap\Contracts\SitemapSourceInterface;
use CraftCms\Cms\Sitemap\Data\SitemapUrl;
use CraftCms\Cms\Sitemap\Events\SitemapRendering;
use CraftCms\Cms\Sitemap\Events\SitemapUrlResolving;
use CraftCms\Cms\Sitemap\Sitemaps;
use CraftCms\Cms\Sitemap\SitemapSources;
use CraftCms\Cms\Structure\Enums\Mode;
use CraftCms\Cms\Structure\Models\Structure;
use CraftCms\Cms\Structure\Structures;
use CraftCms\Cms\Support\Facades\Drafts;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateRoots;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

use function CraftCms\Cms\currentUser;

beforeEach(function () {
    $this->templates = sys_get_temp_dir().'/sitemaps-'.uniqid();
    File::ensureDirectoryExists($this->templates);
    TemplateMode::set(TemplateMode::Site);
    Aliases::set('@templates', $this->templates);
    app(TemplateRoots::class)->register(TemplateMode::Site, '', $this->templates);
});

afterEach(function () {
    File::deleteDirectory($this->templates);
});

/**
 * Creates a section with URLs at `{slug}` in the primary site and the given ones.
 *
 * @param  array<string, mixed>  $attributes
 */
function sitemapSection(array $sites = [], array $attributes = [], string $uriFormat = '{slug}'): Section
{
    $section = Section::factory()->withEntryTypes(EntryType::factory()->create())->create($attributes);
    SectionSiteSettings::query()->where('sectionId', $section->id)->update(['hasUrls' => true, 'uriFormat' => $uriFormat]);

    foreach ($sites as $site) {
        SectionSiteSettings::factory()->create([
            'sectionId' => $section->id,
            'siteId' => $site->id,
            'hasUrls' => true,
            'uriFormat' => $uriFormat,
            'dateCreated' => $section->dateCreated,
            'dateUpdated' => $section->dateUpdated,
        ]);
    }

    Sections::refreshSections();

    return $section;
}

/**
 * Creates an entry in the section, sets the given element attributes and saves it.
 *
 * @param  array<string, mixed>  $attributes
 */
function sitemapEntry(Section $section, string $slug, array $attributes = []): Entry
{
    $entry = EntryModel::factory()->forSection($section)->forEntryType($section->entryTypes()->firstOrFail())->createElement(['slug' => $slug, 'title' => ucfirst($slug)]);
    $entry = Entry::find()->id($entry->id)->status(null)->one();

    foreach ($attributes as $name => $value) {
        $entry->$name = $value;
    }

    expect(Elements::saveElement($entry))->toBeTrue();

    return Entry::find()->id($entry->id)->status(null)->one();
}

/**
 * Creates a volume with public URLs at `$url`, on a local disk.
 */
function sitemapVolume(string $url): Volume
{
    $disk = 'sitemap-'.Str::random(8);
    config()->set("filesystems.disks.$disk", ['driver' => 'local', 'root' => storage_path("framework/testing/$disk"), 'url' => $url]);
    $volume = Volume::factory()->create(['disk' => $disk, 'hasUrls' => true]);
    Volumes::reset();

    return $volume;
}

/**
 * Creates an asset in the volume's root folder, in the primary site and the given ones.
 *
 * @param  list<Site>  $sites
 */
function sitemapAsset(Volume $volume, string $filename, string $kind, array $sites = []): Asset
{
    $folder = VolumeFolder::query()->where('volumeId', $volume->id)->whereNull('parentId')->first()
        ?? VolumeFolder::factory()->create(['volumeId' => $volume->id, 'parentId' => null, 'path' => '']);
    $asset = AssetModel::factory()->create(['volumeId' => $volume->id, 'folderId' => $folder->id, 'filename' => $filename, 'kind' => $kind]);

    foreach ($sites as $site) {
        DB::table(Table::ELEMENTS_SITES)->insert([
            'elementId' => $asset->id,
            'siteId' => $site->id,
            'enabled' => true,
            'dateCreated' => now(),
            'dateUpdated' => now(),
            'uid' => Str::uuid()->toString(),
        ]);
    }

    return Asset::find()->id($asset->id)->one();
}

/**
 * Returns the `<loc>` values of a sitemap.
 *
 * @return list<string>
 */
function sitemapLocs(string $xml): array
{
    preg_match_all('/<loc>(.*?)<\/loc>/', $xml, $matches);

    return $matches[1];
}

/**
 * Returns the URLs of every sitemap the host’s index lists.
 *
 * @return list<string>
 */
function allSitemapLocs(): array
{
    $locs = [];

    foreach (sitemapLocs(test()->get('/sitemap.xml')->assertOk()->getContent()) as $sitemap) {
        array_push($locs, ...sitemapLocs(test()->get($sitemap)->assertOk()->getContent()));
    }

    return $locs;
}

/**
 * Returns the `<lastmod>` of a URL in a sitemap.
 */
function sitemapLastmod(string $xml, string $loc): ?string
{
    return preg_match('/<loc>'.preg_quote($loc, '/').'<\/loc>\s*<lastmod>(.*?)<\/lastmod>/', $xml, $match) ? $match[1] : null;
}

it('lists live entries with URLs, and leaves out disabled, pending, expired and draft ones', function () {
    $section = sitemapSection();
    $live = sitemapEntry($section, 'live');
    sitemapEntry($section, 'disabled', ['enabled' => false]);
    EntryModel::factory()->forSection($section)->forEntryType($section->entryTypes()->firstOrFail())->pending()->slug('pending')->create();
    EntryModel::factory()->forSection($section)->forEntryType($section->entryTypes()->firstOrFail())->expired()->slug('expired')->create();
    $draft = Drafts::createDraft($live, User::findOne()->id);
    $unpublished = new Entry(['sectionId' => $section->id, 'typeId' => $live->typeId, 'slug' => 'unpublished', 'title' => 'Unpublished']);
    expect(Drafts::saveElementAsDraft($unpublished, User::findOne()->id))->toBeTrue();

    $response = $this->get('/sitemap.xml')->assertOk()
        ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')
        ->assertHeader('Cache-Control', 'max-age=3600, public');
    $index = $response->getContent();
    $this->get('/sitemap.xml', ['If-None-Match' => $response->headers->get('ETag')])->assertStatus(304);
    $page = $this->get("/sitemap-defaultSite-entries-$section->handle-1.xml")->assertOk()->getContent();

    expect(sitemapLocs($index))->toBe(["https://localhost/sitemap-defaultSite-entries-$section->handle-1.xml"])
        ->and(simplexml_load_string($index))->not->toBeFalse()
        ->and(sitemapLocs($page))->toBe([$live->getUrl()])
        ->and(simplexml_load_string($page))->not->toBeFalse()
        ->and($draft->getUrl())->not->toBeNull()
        ->and($unpublished->getUrl())->not->toBeNull();
});

it('lists a section created after the index was cached', function () {
    $before = $this->get('/sitemap.xml')->assertOk()->getContent();
    $section = sitemapSection();
    // Saving the section through Sections clears the cached index, as creating one in the control panel does
    expect(Sections::saveSection(Sections::getSectionById($section->id), false))->toBeTrue();
    $entry = sitemapEntry($section, 'post');

    expect(sitemapLocs($before))->toBe([])
        ->and(allSitemapLocs())->toBe([$entry->getUrl()]);
});

it('lists an entry once its post date passes, and drops one once it expires, without a save', function () {
    // One URL per page, so the cached index’s page count changes too
    ProjectConfig::set('sitemaps.pageSize', 1);
    $section = sitemapSection();
    $live = sitemapEntry($section, 'live');
    $pending = sitemapEntry($section, 'pending', ['postDate' => now()->addHours(2)]);
    $expiring = sitemapEntry($section, 'expiring', ['expiryDate' => now()->addHour()]);

    $before = allSitemapLocs();
    $this->travel(90)->minutes();
    $expired = allSitemapLocs();
    $this->travel(90)->minutes();
    $published = allSitemapLocs();

    expect($before)->toBe([$live->getUrl(), $expiring->getUrl()])
        ->and($expired)->toBe([$live->getUrl()])
        ->and($published)->toBe([$live->getUrl(), $pending->getUrl()]);
});

it('follows a renamed structure parent in its children’s URLs and lastmod', function () {
    $structure = Structure::factory()->create();
    $section = sitemapSection(attributes: ['type' => SectionType::Structure, 'structureId' => $structure->id], uriFormat: "{parent ? parent.uri ~ '/'}{slug}");
    $parent = sitemapEntry($section, 'parent');
    $child = sitemapEntry($section, 'child');
    app(Structures::class)->appendToRoot($structure->id, $parent, Mode::Insert);
    app(Structures::class)->append($structure->id, $child, $parent, Mode::Insert);
    expect(Elements::saveElement(Entry::find()->id($child->id)->one()))->toBeTrue();
    $url = "/sitemap-defaultSite-entries-$section->handle-1.xml";

    $before = $this->get($url)->assertOk()->getContent();
    $this->travel(1)->hours();
    $parent = Entry::find()->id($parent->id)->one();
    $parent->slug = 'renamed';
    expect(Elements::saveElement($parent))->toBeTrue();
    $after = $this->get($url)->assertOk()->getContent();

    expect(sitemapLocs($before))->toBe(['https://localhost/parent', 'https://localhost/parent/child'])
        ->and(sitemapLocs($after))->toBe(['https://localhost/renamed', 'https://localhost/renamed/child'])
        ->and(Date::parse(sitemapLastmod($after, 'https://localhost/renamed/child')))
        ->toBeGreaterThan(Date::parse(sitemapLastmod($before, 'https://localhost/parent/child')));
});

it('lists nested entries with URLs in their owner’s section, and moves the owner’s lastmod when one is saved', function () {
    $site = Site::firstOrFail();
    $nestedType = EntryType::factory()->withFieldLayout()->create(['hasTitleField' => true]);
    $owner = EntryModel::factory()->withField('blocks', Matrix::class, [
        'entryTypes' => [$nestedType->id],
        'siteSettings' => [$site->uid => ['uriFormat' => 'nested/{slug}']],
    ], value: ['new1' => ['type' => $nestedType->handle, 'slug' => 'nested-entry', 'title' => 'Nested']])
        ->createElementWithFields()
        ->element;
    SectionSiteSettings::query()->where('sectionId', $owner->sectionId)->update(['hasUrls' => true, 'uriFormat' => '{slug}']);
    Sections::refreshSections();
    expect(Elements::saveElement(Entry::find()->id($owner->id)->one()))->toBeTrue();
    $owner = Entry::find()->id($owner->id)->one();
    $nested = Entry::find()->ownerId($owner->id)->one();
    $url = '/sitemap-defaultSite-entries-'.$owner->getSection()->handle.'-1.xml';

    $before = $this->get($url)->assertOk()->getContent();
    $this->travel(1)->hours();
    expect(Elements::saveElement($nested))->toBeTrue();
    $after = $this->get($url)->assertOk()->getContent();

    expect(sitemapLocs($before))->toBe([$owner->getUrl(), $nested->getUrl()])
        ->and($nested->getUrl())->toEndWith('/nested/nested-entry')
        ->and(Date::parse(sitemapLastmod($after, $owner->getUrl())))->toBeGreaterThan(Date::parse(sitemapLastmod($before, $owner->getUrl())));
});

it('serves nothing while disallowRobots or headlessMode is on', function (string $setting) {
    $entry = sitemapEntry(sitemapSection(), 'post');

    Cms::config()->$setting = true;
    $this->get('/sitemap.xml')->assertNotFound();

    Cms::config()->$setting = false;
    $index = $this->get('/sitemap.xml')->assertOk()->getContent();

    expect(sitemapLocs($this->get(sitemapLocs($index)[0])->assertOk()->getContent()))->toBe([$entry->getUrl()]);
})->with(['disallowRobots', 'headlessMode']);

it('serves nothing while sitemaps are turned off on Settings → Sitemaps', function () {
    $this->actingAs(User::find()->one());
    $entry = sitemapEntry(sitemapSection(), 'post');

    $this->post('/admin/settings/sitemaps', ['enabled' => false, 'pageSize' => 1000])->assertSessionHasNoErrors();
    $this->get('/sitemap.xml')->assertNotFound();
    $off = ProjectConfig::get('sitemaps');
    $this->post('/admin/settings/sitemaps', ['enabled' => true, 'pageSize' => 1000])->assertSessionHasNoErrors();

    expect($off)->toBe(['enabled' => false])
        ->and(ProjectConfig::get('sitemaps'))->toBeNull()
        ->and(allSitemapLocs())->toBe([$entry->getUrl()]);
});

it('splits a sitemap into pages of the page size set on Settings → Sitemaps', function () {
    $this->actingAs(User::find()->one());
    $this->post('/admin/settings/sitemaps', ['enabled' => true, 'pageSize' => 2])->assertSessionHasNoErrors();
    $section = sitemapSection();
    $entries = array_map(fn (string $slug) => sitemapEntry($section, $slug), ['one', 'two', 'three']);

    $index = $this->get('/sitemap.xml')->assertOk()->getContent();

    expect(sitemapLocs($index))->toBe([
        "https://localhost/sitemap-defaultSite-entries-$section->handle-1.xml",
        "https://localhost/sitemap-defaultSite-entries-$section->handle-2.xml",
    ])
        ->and(sitemapLocs($this->get("/sitemap-defaultSite-entries-$section->handle-2.xml")->assertOk()->getContent()))->toBe([$entries[2]->getUrl()]);

    $this->get("/sitemap-defaultSite-entries-$section->handle-3.xml")->assertNotFound();
    $this->get('/sitemap-defaultSite-entries-noSuchSection-1.xml')->assertNotFound();
});

it('lists a separate sitemap for each site on a host, under the site’s own path, in one index', function () {
    $fr = Site::factory()->create(['handle' => 'fr', 'baseUrl' => 'https://localhost/fr/', 'enabled' => true, 'groupId' => Sites::getPrimarySite()->groupId, 'hasUrls' => true, 'language' => 'fr-FR']);
    $other = Site::factory()->create(['handle' => 'other', 'baseUrl' => 'https://other.example/', 'enabled' => true, 'groupId' => Sites::getPrimarySite()->groupId, 'hasUrls' => true, 'language' => 'de-DE']);
    Sites::refreshSites();
    $section = sitemapSection([$fr, $other]);
    sitemapEntry($section, 'post');

    $index = $this->get('/sitemap.xml')->assertOk()->getContent();
    $page = $this->get("/sitemap-defaultSite-entries-$section->handle-1.xml")->assertOk()->getContent();
    $frPage = $this->get("/fr/sitemap-fr-entries-$section->handle-1.xml")->assertOk()->getContent();
    $this->get('/fr/sitemap.xml')->assertNotFound();
    $this->get("/sitemap-fr-entries-$section->handle-1.xml")->assertNotFound();
    $this->get("/fr/sitemap-defaultSite-entries-$section->handle-1.xml")->assertNotFound();
    $otherIndex = $this->get('https://other.example/sitemap.xml')->assertOk()->getContent();
    $otherPage = $this->get("https://other.example/sitemap-other-entries-$section->handle-1.xml")->assertOk()->getContent();
    $this->get("https://other.example/sitemap-defaultSite-entries-$section->handle-1.xml")->assertNotFound();

    expect(sitemapLocs($index))->toBe([
        "https://localhost/sitemap-defaultSite-entries-$section->handle-1.xml",
        "https://localhost/fr/sitemap-fr-entries-$section->handle-1.xml",
    ])
        ->and(sitemapLocs($page))->toBe(['https://localhost/post'])
        ->and(sitemapLocs($frPage))->toBe(['https://localhost/fr/post'])
        ->and(sitemapLocs($otherIndex))->toBe(["https://other.example/sitemap-other-entries-$section->handle-1.xml"])
        ->and(sitemapLocs($otherPage))->toBe(['https://other.example/post'])
        ->and(app(Sitemaps::class)->indexUrl(Sites::getSiteById($fr->id)))->toBe('https://localhost/sitemap.xml')
        ->and(app(Sitemaps::class)->indexUrl(Sites::getSiteById($other->id)))->toBe('https://other.example/sitemap.xml');
});

it('serves the index at the path the sites share when they don’t sit at the host root', function () {
    Site::firstOrFail()->update(['baseUrl' => 'https://localhost/blog/']);
    Sites::refreshSites();
    $section = sitemapSection();
    sitemapEntry($section, 'post');

    $index = $this->get('/blog/sitemap.xml')->assertOk()->getContent();

    expect(sitemapLocs($index))->toBe(["https://localhost/blog/sitemap-defaultSite-entries-$section->handle-1.xml"])
        ->and(app(Sitemaps::class)->indexUrl(Sites::getPrimarySite()))->toBe('https://localhost/blog/sitemap.xml');
    $this->get('/sitemap.xml')->assertNotFound();
});

it('lists the sources a plugin registers, with a sitemap per source and site', function () {
    ProjectConfig::set('sitemaps.pageSize', 1);
    app(SitemapSources::class)->register(fn () => [new class implements SitemapSourceInterface
    {
        public function handle(): string
        {
            return 'recipe-cards';
        }

        public function name(): string
        {
            return 'Recipe cards';
        }

        public function enabledByDefault(): bool
        {
            return true;
        }

        public function count(SiteData $site): int
        {
            return 2;
        }

        public function lastModified(SiteData $site): ?DateTimeInterface
        {
            return null;
        }

        public function urls(SiteData $site, int $offset, int $limit): array
        {
            return array_slice([new SitemapUrl("https://localhost/cards/$site->handle/a"), new SitemapUrl("https://localhost/cards/$site->handle/b")], $offset, $limit);
        }
    }]);

    $index = $this->get('/sitemap.xml')->assertOk()->getContent();

    expect(sitemapLocs($index))->toBe([
        'https://localhost/sitemap-defaultSite-recipe-cards-1.xml',
        'https://localhost/sitemap-defaultSite-recipe-cards-2.xml',
    ])
        ->and(sitemapLocs($this->get('/sitemap-defaultSite-recipe-cards-2.xml')->assertOk()->getContent()))->toBe(['https://localhost/cards/defaultSite/b']);
    $this->get('/sitemap-defaultSite-recipe-cards-3.xml')->assertNotFound();
    $this->get('/sitemap-defaultSite-recipe-1.xml')->assertNotFound();
});

it('lists a volume’s files only once an administrator includes it, narrowed by its condition', function () {
    $volume = sitemapVolume('https://localhost/files');
    sitemapAsset($volume, 'report.pdf', 'pdf');
    sitemapAsset($volume, 'photo.jpg', 'image');
    $handle = "assets-$volume->handle";

    expect(allSitemapLocs())->toBe([]);
    $this->get("/sitemap-defaultSite-$handle-1.xml")->assertNotFound();

    app(Sitemaps::class)->saveSettings(true, Sitemaps::DEFAULT_PAGE_SIZE, [$handle => ['enabled' => true]]);

    expect(ProjectConfig::get("sitemaps.sources.$handle.enabled"))->toBeTrue()
        ->and(allSitemapLocs())->toBe(['https://localhost/files/report.pdf', 'https://localhost/files/photo.jpg']);

    app(Sitemaps::class)->saveSettings(true, Sitemaps::DEFAULT_PAGE_SIZE, [$handle => ['enabled' => true, 'condition' => [
        'class' => AssetCondition::class,
        'elementType' => Asset::class,
        'conditionRules' => [
            ['class' => FileTypeConditionRule::class, 'uid' => Str::uuid()->toString(), 'operator' => 'in', 'values' => ['pdf']],
        ],
    ]]]);

    expect(allSitemapLocs())->toBe(['https://localhost/files/report.pdf']);

    app(Sitemaps::class)->saveSettings(true, Sitemaps::DEFAULT_PAGE_SIZE, []);

    expect(ProjectConfig::get('sitemaps'))->toBeNull()
        ->and(allSitemapLocs())->toBe([]);
});

it('lists a volume’s files in the sitemap of the site whose base URL contains them, and leaves out volumes on other hosts', function () {
    $fr = Site::factory()->create(['handle' => 'fr', 'baseUrl' => 'https://localhost/fr/', 'enabled' => true, 'hasUrls' => true, 'language' => 'fr-FR']);
    Sites::refreshSites();
    $volume = sitemapVolume('/fr/files');
    sitemapAsset($volume, 'guide.pdf', 'pdf', [$fr]);
    $cdn = sitemapVolume('https://cdn.example/files');
    ProjectConfig::set("sitemaps.sources.assets-$volume->handle.enabled", true);

    expect(app(SitemapSources::class)->sources()->keys()->all())->toContain("assets-$volume->handle")
        ->not->toContain("assets-$cdn->handle")
        ->and(sitemapLocs($this->get('/sitemap.xml')->assertOk()->getContent()))->toBe(["https://localhost/fr/sitemap-fr-assets-$volume->handle-1.xml"])
        ->and(sitemapLocs($this->get("/fr/sitemap-fr-assets-$volume->handle-1.xml")->assertOk()->getContent()))->toBe(['https://localhost/fr/files/guide.pdf']);
    $this->get("/sitemap-defaultSite-assets-$volume->handle-1.xml")->assertNotFound();
});

it('lets an entry at sitemap.xml answer instead of core', function () {
    File::put("$this->templates/answer.twig", 'From the entry');
    $section = sitemapSection();
    SectionSiteSettings::query()->where('sectionId', $section->id)->update(['template' => 'answer']);
    Sections::refreshSections();
    $entry = sitemapEntry($section, 'sitemap');
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->update(['uri' => 'sitemap.xml']);

    expect($this->get('/sitemap.xml')->assertOk()->getContent())->toBe('From the entry');
});

it('lets listeners replace a sitemap or drop URLs', function () {
    $section = sitemapSection();
    $kept = sitemapEntry($section, 'kept');
    sitemapEntry($section, 'members-only');
    Event::listen(function (SitemapRendering $event) {
        if ($event->source === null) {
            $event->handled = true;
            $event->response = response('<sitemapindex/>', 200, ['Content-Type' => 'application/xml']);
        }
    });
    Event::listen(function (SitemapUrlResolving $event) {
        $event->include = ! str_ends_with($event->url->loc, '/members-only');
    });

    expect($this->get('/sitemap.xml')->assertOk()->getContent())->toBe('<sitemapindex/>')
        ->and(sitemapLocs($this->get("/sitemap-defaultSite-entries-$section->handle-1.xml")->assertOk()->getContent()))->toBe([$kept->getUrl()]);
});

it('applies each source’s toggle and condition as soon as they’re saved', function () {
    $this->actingAs(User::find()->one());
    $filtered = sitemapSection();
    $off = sitemapSection();
    $listed = sitemapEntry($filtered, 'listed');
    $unlisted = sitemapEntry($filtered, 'unlisted');
    $offEntry = sitemapEntry($off, 'off');
    $condition = [
        'class' => EntryCondition::class,
        'elementType' => Entry::class,
        'conditionRules' => [
            ['class' => SlugConditionRule::class, 'uid' => Str::uuid()->toString(), 'operator' => '=', 'value' => 'listed'],
        ],
    ];
    $offPage = "/sitemap-defaultSite-entries-$off->handle-1.xml";
    $withoutUrls = sitemapSection();
    SectionSiteSettings::query()->where('sectionId', $withoutUrls->id)->update(['hasUrls' => false, 'uriFormat' => null]);
    Sections::refreshSections();

    $before = allSitemapLocs();
    $this->get($offPage)->assertOk();
    $this->get('/admin/settings/sitemaps')->assertOk()
        ->assertSee("sitemap-source-entries-$filtered->handle", false)
        ->assertDontSee("sitemap-source-entries-$withoutUrls->handle", false);
    $this->post('/admin/settings/sitemaps', ['enabled' => true, 'pageSize' => 1000, 'sources' => [
        "entries-$filtered->handle" => ['enabled' => true, 'condition' => $condition],
        "entries-$off->handle" => ['enabled' => false],
    ]])->assertSessionHasNoErrors();
    $saved = ProjectConfig::get('sitemaps.sources');
    $after = allSitemapLocs();
    $this->get($offPage)->assertNotFound();
    $this->post('/admin/settings/sitemaps', ['enabled' => true, 'pageSize' => 1000, 'sources' => [
        "entries-$filtered->handle" => ['enabled' => true, 'condition' => ['class' => EntryCondition::class, 'elementType' => Entry::class]],
        "entries-$off->handle" => ['enabled' => true],
    ]])->assertSessionHasNoErrors();

    expect($before)->toEqualCanonicalizing([$listed->getUrl(), $unlisted->getUrl(), $offEntry->getUrl()])
        ->and(array_keys($saved))->toEqualCanonicalizing(["entries-$filtered->handle", "entries-$off->handle"])
        ->and($saved["entries-$off->handle"])->toBe(['enabled' => false])
        ->and($after)->toBe([$listed->getUrl()])
        ->and(ProjectConfig::get('sitemaps'))->toBeNull()
        ->and(allSitemapLocs())->toEqualCanonicalizing([$listed->getUrl(), $unlisted->getUrl(), $offEntry->getUrl()]);
});

it('gives singles a switch but no condition', function () {
    $this->actingAs(User::find()->one());
    $single = sitemapSection(attributes: ['type' => SectionType::Single]);
    $entry = sitemapEntry($single, 'about');
    $condition = [
        'class' => EntryCondition::class,
        'elementType' => Entry::class,
        'conditionRules' => [
            ['class' => SlugConditionRule::class, 'uid' => Str::uuid()->toString(), 'operator' => '=', 'value' => 'other'],
        ],
    ];

    $this->get('/admin/settings/sitemaps')->assertOk()
        ->assertSee("sitemap-source-entries-$single->handle", false)
        ->assertDontSee("\"sources\",\"entries-$single->handle\",\"condition\"", false);
    $this->post('/admin/settings/sitemaps', ['enabled' => true, 'pageSize' => 1000, 'sources' => [
        "entries-$single->handle" => ['enabled' => true, 'condition' => $condition],
    ]])->assertSessionHasNoErrors();
    $saved = ProjectConfig::get('sitemaps');

    // A condition already in the project config, such as one saved before the section became a single, is ignored
    ProjectConfig::set("sitemaps.sources.entries-$single->handle.condition", $condition);

    expect($saved)->toBeNull()
        ->and(allSitemapLocs())->toBe([$entry->getUrl()]);
});

it('neither offers nor applies the Section rule or rules that depend on the current user', function () {
    $this->actingAs(User::find()->one());
    $section = sitemapSection();
    $other = sitemapSection();
    $entry = sitemapEntry($section, 'listed');
    $condition = [
        'class' => EntryCondition::class,
        'elementType' => Entry::class,
        'conditionRules' => [
            ['class' => SectionConditionRule::class, 'uid' => Str::uuid()->toString(), 'operator' => 'in', 'values' => [$other->uid]],
            ['class' => ViewableConditionRule::class, 'uid' => Str::uuid()->toString(), 'value' => true],
            ['class' => SlugConditionRule::class, 'uid' => Str::uuid()->toString(), 'operator' => '=', 'value' => 'listed'],
        ],
    ];

    $this->post('/admin/settings/sitemaps', ['enabled' => true, 'pageSize' => 1000, 'sources' => ["entries-$section->handle" => ['enabled' => true, 'condition' => $condition]]])->assertSessionHasNoErrors();
    $saved = ProjectConfig::get("sitemaps.sources.entries-{$section->handle}.condition");

    // A rule already in the project config, such as one added by hand, is ignored
    ProjectConfig::set("sitemaps.sources.entries-{$section->handle}.condition", $condition);
    $this->get('/admin/settings/sitemaps')->assertOk()
        ->assertSee('"label":"Slug"', false)
        ->assertDontSee('"label":"Section"', false)
        ->assertDontSee('"label":"Viewable"', false)
        ->assertDontSee('"label":"Savable"', false);
    auth()->logout();

    expect(array_column($saved['conditionRules']['rules'], 'class'))->toBe([SlugConditionRule::class])
        ->and($saved)->not->toHaveKey('excludedRuleTypes')
        ->and(allSitemapLocs())->toBe([$entry->getUrl()]);
});

it('builds sitemaps as a logged-out visitor, whoever requests them', function () {
    $admin = User::find()->admin()->one();
    $this->actingAs($admin);
    $entry = sitemapEntry(sitemapSection(), 'listed');
    $seen = [];
    Event::listen(SitemapUrlResolving::class, function (SitemapUrlResolving $event) use (&$seen) {
        $seen[] = [currentUser(), Gate::check('view', $event->url->element)];
    });

    $before = Gate::check('view', $entry);
    $locs = allSitemapLocs();

    expect($before)->toBeTrue()
        ->and($locs)->toBe([$entry->getUrl()])
        ->and($seen)->toBe([[null, false]])
        ->and(currentUser()?->getCraftUserId())->toBe($admin->id);
});

it('rejects a sitemap condition for another element type', function () {
    $section = sitemapSection();
    $this->actingAs(User::find()->one());

    $this->post('/admin/settings/sitemaps', ['enabled' => true, 'pageSize' => 1000, 'sources' => ["entries-$section->handle" => ['condition' => ['class' => UserCondition::class, 'elementType' => User::class]]]])
        ->assertSessionHasErrors("sources.entries-{$section->handle}.condition");

    expect(ProjectConfig::get('sitemaps'))->toBeNull();
});

it('returns sitemaps through the sitemap GraphQL query in headless mode, to schemas that can query them', function () {
    Cms::config()->headlessMode = true;
    $fr = Site::factory()->create(['handle' => 'fr', 'baseUrl' => 'https://localhost/fr/', 'enabled' => true, 'groupId' => Sites::getPrimarySite()->groupId, 'hasUrls' => true, 'language' => 'fr-FR']);
    Sites::refreshSites();
    $section = sitemapSection([$fr]);
    $entry = sitemapEntry($section, 'post');
    $site = Sites::getPrimarySite();
    $gql = app(Gql::class);
    $query = fn (GqlSchema $schema, string $file) => $gql->executeQuery($schema, '{ sitemap(file: "'.$file.'") }');
    $schema = new GqlSchema(['scope' => ["sites.$site->uid:read", 'sitemaps:read']]);

    $index = $query($schema, 'sitemap.xml')['data']['sitemap'];
    $page = $query($schema, "sitemap-defaultSite-entries-$section->handle-1.xml")['data']['sitemap'];
    $missing = $query($schema, 'sitemap-defaultSite-entries-noSuchSection-1.xml')['data']['sitemap'];
    $otherSite = $query($schema, "sitemap-fr-entries-$section->handle-1.xml")['data']['sitemap'];
    $gql->flushCaches();
    $withoutPermission = $gql->executeQuery(new GqlSchema(['scope' => ["sites.$site->uid:read"]]), '{ sitemap }');

    $this->get('/sitemap.xml')->assertNotFound();
    expect(sitemapLocs($index))->toBe(["https://localhost/sitemap-defaultSite-entries-$section->handle-1.xml"])
        ->and(sitemapLocs($page))->toBe([$entry->getUrl()])
        ->and($missing)->toBeNull()
        ->and($otherSite)->toBeNull()
        ->and($withoutPermission['data'] ?? [])->not->toHaveKey('sitemap');
});

it('reads and changes the sitemap settings through the admin MCP server', function () {
    Edition::set(Edition::Pro);
    enableMcp();
    config()->set('passport.public_key', openssl_pkey_get_details(passportKey())['key']);
    Passport::actingAs(UserModel::query()->where('admin', true)->firstOrFail(), ['mcp:admin'], 'craft-mcp');
    $call = fn (string $name, array $arguments = []) => McpRequest::send($this, 'tools/call', ['name' => $name, 'arguments' => $arguments])->assertOk();
    $filtered = sitemapSection();
    $off = sitemapSection();
    $listed = sitemapEntry($filtered, 'listed');
    sitemapEntry($filtered, 'unlisted');
    sitemapEntry($off, 'off');
    $call('sitemaps_update', ['pageSize' => 500])->assertJsonPath('result.isError', false);

    $before = $call('sitemaps_get')->assertJsonPath('result.isError', false)->json('result.structuredContent');
    $after = $call('sitemaps_update', ['sources' => [
        "entries-$filtered->handle" => ['condition' => [
            'class' => EntryCondition::class,
            'elementType' => Entry::class,
            'conditionRules' => [['class' => SlugConditionRule::class, 'operator' => '=', 'value' => 'listed']],
        ]],
        "entries-$off->handle" => ['enabled' => false],
    ]])->assertJsonPath('result.isError', false)->json('result.structuredContent');

    $call('sitemaps_update', ['sources' => ['nope' => ['enabled' => false]]])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'Unknown sitemap sources: nope. Call sitemaps_get for the available handles.');
    $call('sitemaps_update', ['sources' => ["entries-$off->handle" => ['condition' => ['class' => UserCondition::class, 'elementType' => User::class]]]])
        ->assertJsonPath('result.isError', true);
    $sources = collect($after['sources'])->keyBy('handle');

    expect($before['pageSize'])->toBe(500)
        ->and(collect($before['sources'])->firstWhere('handle', "entries-$filtered->handle"))->toMatchArray(['enabled' => true, 'conditionClass' => EntryCondition::class, 'condition' => null])
        ->and($after['pageSize'])->toBe(500)
        ->and($sources["entries-$off->handle"]['enabled'])->toBeFalse()
        ->and(array_column($sources["entries-$filtered->handle"]['condition']['conditionRules']['rules'], 'value'))->toBe(['listed'])
        ->and(ProjectConfig::get("sitemaps.sources.entries-$off->handle"))->toBe(['enabled' => false])
        ->and(allSitemapLocs())->toBe([$listed->getUrl()]);
});
