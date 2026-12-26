<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Events\ElementRestoring;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Element\Events\SetElementUri;
use CraftCms\Cms\Element\Exceptions\UnsupportedSiteException;
use CraftCms\Cms\Element\Jobs\ApplyNewPropagationMethod;
use CraftCms\Cms\Element\Jobs\ResaveElements;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\ProjectConfig\Events\ConfigEvent;
use CraftCms\Cms\ProjectConfig\ProjectConfig as ProjectConfigService;
use CraftCms\Cms\Section\Data\Section as SectionData;
use CraftCms\Cms\Section\Data\SectionSiteSettings as SectionSiteSettingsData;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Events\SectionDeleted;
use CraftCms\Cms\Section\Events\SectionDeleting;
use CraftCms\Cms\Section\Events\SectionDeletionApplying;
use CraftCms\Cms\Section\Events\SectionSaved;
use CraftCms\Cms\Section\Events\SectionSaving;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Site\Events\SiteDeleted;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\ElementSources as ElementSourcesFacade;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\Sections as SectionsFacade;
use CraftCms\Cms\Support\Facades\SiteGroups;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->sections = app(Sections::class);
});

it('is a singleton', function () {
    expect(SectionsFacade::getFacadeRoot())->toBe(app(Sections::class));
    expect($this->sections)->toBe(app(Sections::class));
});

it('can get all sections', function () {
    expect($this->sections->getAllSections())->toBeEmpty();
    expect($this->sections->getAllSectionIds())->toBeEmpty();
    expect($this->sections->getTotalSections())->toBe(0);

    $section = Section::factory()->create();
    $this->sections->refreshSections();

    expect($this->sections->getAllSections()->pluck('id'))->toContain($section->id);
    expect($this->sections->getAllSectionIds())->toContain($section->id);
    expect($this->sections->getTotalSections())->toBe(1);
});

it('can get editable sections', function () {
    expect($this->sections->getEditableSections())->toBeEmpty();
    expect($this->sections->getEditableSectionIds())->toBeEmpty();
    expect($this->sections->getTotalEditableSections())->toBe(0);

    $section = Section::factory()->create();
    $this->sections->refreshSections();

    expect($this->sections->getEditableSections()->pluck('id'))->toContain($section->id);
    expect($this->sections->getEditableSectionIds())->toContain($section->id);
    expect($this->sections->getTotalEditableSections())->toBe(1);
});

it('can get available entry move target sections', function () {
    Edition::set(Edition::Pro);

    $entryType = EntryType::factory()->create();
    $otherEntryType = EntryType::factory()->create();
    $currentSite = Sites::getCurrentSite();
    $otherSite = Site::factory()->create();

    $currentSection = Section::factory()->withEntryTypes($entryType)->create([
        'name' => 'Current',
        'handle' => 'current',
    ]);

    $targetBSection = Section::factory()->withEntryTypes($entryType)->create([
        'name' => 'B Target',
        'handle' => 'target-b',
    ]);

    $targetASection = Section::factory()->withEntryTypes($entryType)->create([
        'name' => 'A Target',
        'handle' => 'target-a',
    ]);

    Section::factory()->withEntryTypes($entryType)->create([
        'name' => 'Single',
        'handle' => 'single',
        'type' => SectionType::Single,
    ]);

    $wrongSiteSection = Section::factory()->withEntryTypes($entryType)->create([
        'name' => 'Wrong Site',
        'handle' => 'wrong-site',
    ]);
    SectionSiteSettings::query()
        ->where('sectionId', $wrongSiteSection->id)
        ->delete();
    SectionSiteSettings::factory()->create([
        'sectionId' => $wrongSiteSection->id,
        'siteId' => $otherSite->id,
    ]);

    Section::factory()->withEntryTypes($otherEntryType)->create([
        'name' => 'Wrong Type',
        'handle' => 'wrong-type',
    ]);

    Section::factory()->withEntryTypes($entryType)->create([
        'name' => 'Unauthorized',
        'handle' => 'unauthorized',
    ]);

    $user = UserModel::factory()
        ->withPermissions([
            "viewEntries:{$targetASection->uid}",
            "saveEntries:{$targetASection->uid}",
            "viewEntries:{$targetBSection->uid}",
            "saveEntries:{$targetBSection->uid}",
        ])
        ->create();

    actingAs($user);
    $this->sections->refreshSections();

    $availableSections = $this->sections->getAvailableEntryMoveTargetSections(
        entryTypeIds: [$entryType->id],
        siteId: $currentSite->id,
        currentSectionUid: $currentSection->uid,
    );

    expect(array_values(array_map(fn (SectionData $section) => $section->uid, $availableSections)))->toBe([
        $targetASection->uid,
        $targetBSection->uid,
    ]);
});

it('only returns entry move target sections that support every entry type', function () {
    Edition::set(Edition::Pro);

    $entryTypeA = EntryType::factory()->create();
    $entryTypeB = EntryType::factory()->create();
    $currentSection = Section::factory()->withEntryTypes($entryTypeA, $entryTypeB)->create();
    $compatibleSection = Section::factory()->withEntryTypes($entryTypeA, $entryTypeB)->create();
    $partiallyCompatibleSection = Section::factory()->withEntryTypes($entryTypeA)->create();

    $user = UserModel::factory()
        ->withPermissions([
            "viewEntries:{$compatibleSection->uid}",
            "saveEntries:{$compatibleSection->uid}",
            "viewEntries:{$partiallyCompatibleSection->uid}",
            "saveEntries:{$partiallyCompatibleSection->uid}",
        ])
        ->create();

    actingAs($user);
    $this->sections->refreshSections();

    $availableSections = $this->sections->getAvailableEntryMoveTargetSections(
        entryTypeIds: [$entryTypeA->id, $entryTypeB->id],
        siteId: Sites::getCurrentSite()->id,
        currentSectionUid: $currentSection->uid,
    );

    expect(array_values(array_map(fn (SectionData $section) => $section->uid, $availableSections)))
        ->toBe([$compatibleSection->uid]);
});

it('can get sections by type', function () {
    expect($this->sections->getSectionsByType(SectionType::Single))->toBeEmpty();

    $section = Section::factory()->create([
        'type' => SectionType::Single,
    ]);
    $this->sections->refreshSections();

    expect($this->sections->getSectionsByType(SectionType::Single)->pluck('id'))->toContain($section->id);
    expect($this->sections->getSectionsByType(SectionType::Channel))->toBeEmpty();
});

it('can get a section by id', function () {
    $section = Section::factory()->create();
    $this->sections->refreshSections();

    expect($this->sections->getSectionById($section->id))->toBeInstanceOf(SectionData::class);
    expect($this->sections->getSectionById(999))->toBeNull();
});

it('can get a section by uid', function () {
    $section = Section::factory()->create();
    $this->sections->refreshSections();

    expect($this->sections->getSectionByUid($section->uid))->toBeInstanceOf(SectionData::class);
    expect($this->sections->getSectionByUid(Str::uuid()->toString()))->toBeNull();
});

it('can get a section by handle', function () {
    $section = Section::factory()->create();
    $this->sections->refreshSections();

    expect($this->sections->getSectionByHandle($section->handle))->toBeInstanceOf(SectionData::class);
    expect($this->sections->getSectionByHandle('some-other-handle'))->toBeNull();
});

it('can get a section\'s site settings', function () {
    $siteSettings = SectionSiteSettings::factory()->create();
    $this->sections->refreshSections();

    $sectionSiteSettings = $this->sections->getSectionSiteSettings($siteSettings->sectionId);

    expect($sectionSiteSettings)->not()->toBeEmpty();
    expect(Arr::last($sectionSiteSettings))->toBeInstanceOf(SectionSiteSettingsData::class);
    expect(Arr::last($sectionSiteSettings)->id)->toBe($siteSettings->id);
    expect(Arr::last($sectionSiteSettings)->hasUrls)->toBe($siteSettings->hasUrls);
});

it('can save a section', function () {
    Event::fake([
        SectionSaving::class,
        SectionSaved::class,
    ]);

    Event::listen(SectionSaving::class, fn () => null);
    Event::listen(SectionSaved::class, fn () => null);

    expect(Section::count())->toBe(0);

    $this->sections->saveSection(new SectionData([
        'name' => 'Test section',
        'handle' => 'testSection',
        'type' => SectionType::Channel,
        'entryTypes' => [EntryType::factory()->create()->id],
        'siteSettings' => [
            new SectionSiteSettingsData([
                'siteId' => Sites::getCurrentSite()->id,
            ]),
        ],
    ]));

    expect(Section::count())->toBe(1);

    Event::assertDispatchedOnce(SectionSaving::class);
    Event::assertDispatchedOnce(SectionSaved::class);
});

it('queues section jobs after committing section changes', function (string $configKey, string $value, string $jobClass) {
    $sectionModel = Section::factory()->create([
        'propagationMethod' => PropagationMethod::All,
    ]);
    $this->sections->refreshSections();

    $section = $this->sections->getSectionById($sectionModel->id);
    $config = $section->getConfig();
    $config[$configKey] = $value;

    Queue::fake();

    $this->sections->handleChangedSection(new class(path: ProjectConfigService::PATH_SECTIONS.'.'.$section->uid, newValue: $config, tokenMatches: [$section->uid]) extends ConfigEvent {});

    Queue::assertPushed($jobClass, fn (object $job) => $job->afterCommit === true);
})->with([
    'propagation updates' => ['propagationMethod', PropagationMethod::SiteGroup->value, ApplyNewPropagationMethod::class],
    'section resaves' => ['handle', 'updatedSection', ResaveElements::class],
]);

it('queues section jobs even when a SectionSaved listener fails', function () {
    $sectionModel = Section::factory()->create();
    $this->sections->refreshSections();

    $section = $this->sections->getSectionById($sectionModel->id);
    $config = $section->getConfig();
    $config['handle'] = 'updatedSection';

    Queue::fake();
    Event::listen(SectionSaved::class, fn () => throw new RuntimeException('Listener failed'));

    expect(fn () => $this->sections->handleChangedSection(new class(path: ProjectConfigService::PATH_SECTIONS.'.'.$section->uid, newValue: $config, tokenMatches: [$section->uid]) extends ConfigEvent {}))
        ->toThrow(RuntimeException::class, 'Listener failed');

    Queue::assertPushed(ResaveElements::class);
});

it('queues section jobs even when restoring a section’s entries fails', function () {
    $section = Section::factory()->withEntryTypes(EntryType::factory()->create())->create();
    Entry::factory()->forSection($section)->createElement();
    $this->sections->refreshSections();
    ProjectConfig::rebuild();
    $config = ProjectConfig::get("sections.$section->uid");
    $this->sections->deleteSectionById($section->id);

    Queue::fake();
    Event::listen(ElementRestoring::class, fn () => throw new LogicException('Restore failed'));

    expect(fn () => ProjectConfig::set("sections.$section->uid", $config))
        ->toThrow(LogicException::class, 'Restore failed');

    Queue::assertPushed(ResaveElements::class);
});

it('creates a Single’s entry when project config adds the section', function () {
    $section = Section::factory()->withEntryTypes(EntryType::factory()->create())->create([
        'type' => SectionType::Single,
    ]);
    $this->sections->refreshSections();
    ProjectConfig::rebuild();

    $config = ProjectConfig::get("sections.$section->uid");
    $config['handle'] = 'newSingle';
    $uid = Str::uuid()->toString();

    ProjectConfig::set("sections.$uid", $config);

    expect(EntryElement::find()->section('newSingle')->status(null)->one())->not->toBeNull();
});

it('rejects invalid Single settings before rendering the URI', function (?int $siteId, string $attribute) {
    $section = new SectionData([
        'name' => 'Team',
        'handle' => 'team',
        'type' => SectionType::Single,
        'entryTypes' => $siteId ? [EntryType::factory()->create()->id] : [],
        'siteSettings' => [new SectionSiteSettingsData([
            'siteId' => $siteId ?? Sites::getPrimarySite()->id,
            'hasUrls' => true,
            'uriFormat' => 'about/{type.handle}',
        ])],
    ]);

    expect($this->sections->saveSection($section))->toBeFalse()
        ->and($section->errors()->has($attribute))->toBeTrue();
})->with([[null, 'entryTypes'], [999999, 'siteSettings[999999].siteId']]);

it('validates the Single URI supplied by a plugin', function () {
    Event::listen(SetElementUri::class, function (SetElementUri $event) {
        if ($event->element instanceof EntryElement && $event->element->getSection()?->handle === 'team') {
            $event->element->uri = 'about/team';
            $event->handled = true;
        }
    });
    $section = new SectionData([
        'name' => 'Our Team',
        'handle' => 'team',
        'type' => SectionType::Single,
        'entryTypes' => [EntryType::factory()->create()->id],
        'siteSettings' => [new SectionSiteSettingsData([
            'siteId' => Sites::getPrimarySite()->id,
            'hasUrls' => true,
            'uriFormat' => '{title}',
        ])],
    ]);
    expect($this->sections->saveSection($section))->toBeTrue()
        ->and(EntryElement::find()->sectionId($section->id)->one()->uri)->toBe('about/team');
});

it('checks the URI of the entry retained when converting a channel to a Single', function () {
    [$keep, $remove] = EntryType::factory()->count(2)->create();
    $model = Section::factory()->withEntryTypes($keep, $remove)->create(['type' => SectionType::Channel, 'handle' => 'team']);
    $entry = Entry::factory()->forSection($model)->forEntryType($keep)->createElement(['title' => 'Team', 'slug' => 'team', 'postDate' => now()->subDay()]);
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->update(['slug' => null]);
    Entry::factory()->forSection($model)->forEntryType($remove)->createElement(['slug' => 'other', 'postDate' => now()]);
    $this->sections->refreshSections();
    ProjectConfig::rebuild();
    $section = $this->sections->getSectionById($model->id);
    $section->type = SectionType::Single;
    $section->setEntryTypes([$keep->id]);
    $settings = $section->getSiteSettings()[Sites::getPrimarySite()->id];
    $settings->hasUrls = true;
    $settings->uriFormat = '{{ slug == "team" ? "about/team" : "bad uri" }}';

    expect($this->sections->saveSection($section))->toBeTrue(implode(', ', $section->errors()->all()))
        ->and(EntryElement::find()->id($entry->id)->one()->uri)->toBe('about/team');
});

it('checks a restored Single URI without restoring the entry on failure', function () {
    $type = EntryType::factory()->create();
    $model = Section::factory()->withEntryTypes($type)->create(['type' => SectionType::Channel, 'handle' => 'team']);
    $entry = Entry::factory()->forSection($model)->forEntryType($type)->createElement(['slug' => 'team']);
    Elements::deleteElement($entry);
    $this->sections->refreshSections();
    ProjectConfig::rebuild();
    $config = ProjectConfig::get();
    $section = $this->sections->getSectionById($model->id);
    $section->type = SectionType::Single;
    $settings = $section->getSiteSettings()[Sites::getPrimarySite()->id];
    $settings->hasUrls = true;
    $settings->uriFormat = '{{ object.trashed or object.dateDeleted ? "team" : "bad uri" }}';
    expect($this->sections->saveSection($section))->toBeFalse()
        ->and($section->errors()->has("siteSettings[$settings->siteId].uriFormat"))->toBeTrue()
        ->and(ProjectConfig::get())->toBe($config)
        ->and(EntryElement::find()->id($entry->id)->trashed()->status(null)->exists())->toBeTrue();
});

it('checks all sites when converting a non-propagating channel to a Single', function () {
    $primary = Sites::getPrimarySite()->id;
    $other = Site::factory()->create()->id;
    Sites::refreshSites();
    SiteGroups::refreshGroups();
    $section = new SectionData([
        'name' => 'Team',
        'handle' => 'team',
        'type' => SectionType::Channel,
        'propagationMethod' => PropagationMethod::None,
        'entryTypes' => [EntryType::factory()->create()->id],
        'siteSettings' => [
            new SectionSiteSettingsData(['siteId' => $primary, 'hasUrls' => true, 'uriFormat' => '{slug}']),
            new SectionSiteSettingsData(['siteId' => $other]),
        ],
    ]);
    expect($this->sections->saveSection($section))->toBeTrue();
    $config = ProjectConfig::get();
    $section->type = SectionType::Single;
    $section->getSiteSettings()[$primary]->uriFormat = '{{ object.getSupportedSites()|length == 1 ? "team" : "bad uri" }}';
    expect($this->sections->saveSection($section))->toBeFalse()
        ->and($section->errors()->has("siteSettings[$primary].uriFormat"))->toBeTrue()
        ->and(ProjectConfig::get())->toBe($config);
});

it('checks the newest entry when converting a structure to a Single', function () {
    $siteId = Sites::getPrimarySite()->id;
    $type = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $type, [$siteId => '{slug}']);
    $first = saveEntryWithSlug($section, $type, 'first', [$siteId]);
    $first->postDate = now()->subDay();
    expect(Elements::saveElement($first))->toBeTrue();
    $latest = saveEntryWithSlug($section, $type, 'latest', [$siteId], $first->id);
    expect(EntryElement::find()->sectionId($section->id)->one()->id)->toBe($first->id);
    ProjectConfig::rebuild();
    $section = clone $this->sections->getSectionById($section->id);
    $section->handle = 'team';
    $section->type = SectionType::Single;
    $section->setSiteSettings([new SectionSiteSettingsData([
        'siteId' => $siteId,
        'hasUrls' => true,
        'uriFormat' => '{{ slug == "latest" and not section.structureId ? "team" : "bad uri" }}',
    ])]);
    expect($this->sections->saveSection($section))->toBeTrue(implode(', ', $section->errors()->all()))
        ->and(elementUri($latest->id, $siteId))->toBe('team');
});

it('checks a Single URI against the replacement entry type', function () {
    $replacement = EntryType::factory()->create(['name' => 'Blog Post']);
    $section = new SectionData([
        'name' => 'Team',
        'handle' => 'team',
        'type' => SectionType::Single,
        'entryTypes' => [EntryType::factory()->create(['name' => 'Page'])->id],
        'siteSettings' => [new SectionSiteSettingsData([
            'siteId' => Sites::getPrimarySite()->id,
            'hasUrls' => true,
            'uriFormat' => '{type.name}',
        ])],
    ]);
    expect($this->sections->saveSection($section))->toBeTrue();
    $section->setEntryTypes([$replacement->id]);
    expect($section->getEntryTypes()[0]->name)->toBe('Blog Post');
    $config = ProjectConfig::get();
    expect($this->sections->saveSection($section))->toBeFalse()
        ->and(ProjectConfig::get())->toBe($config);
});

it('checks the length of a Single URI with room for its numeric ID', function () {
    $prefix = str_repeat('a', 244).'/';
    $section = new SectionData([
        'name' => 'Team',
        'handle' => 'team',
        'type' => SectionType::Single,
        'entryTypes' => [EntryType::factory()->create()->id],
        'siteSettings' => [new SectionSiteSettingsData([
            'siteId' => Sites::getPrimarySite()->id,
            'hasUrls' => true,
            'uriFormat' => $prefix.'{id}',
        ])],
    ]);
    expect($this->sections->saveSection($section))->toBeTrue();
    $entry = EntryElement::find()->sectionId($section->id)->one();
    expect($entry->uri)->toBe($prefix.$entry->id);
});

it('uses the generated Single title and the section name slug in the URI', function () {
    $section = new SectionData([
        'name' => 'Our Team',
        'handle' => 'team',
        'type' => SectionType::Single,
        'entryTypes' => [EntryType::factory()->create(['hasTitleField' => false, 'titleFormat' => 'staff'])->id],
        'siteSettings' => [new SectionSiteSettingsData([
            'siteId' => Sites::getPrimarySite()->id,
            'hasUrls' => true,
            'uriFormat' => '{title}/{slug}',
        ])],
    ]);
    expect($this->sections->saveSection($section))->toBeTrue()
        ->and(EntryElement::find()->sectionId($section->id)->one()->uri)->toBe('staff/our-team');
});

it('checks the title used to render the URI before a Single is localized', function () {
    $primary = Sites::getPrimarySite()->id;
    $other = Site::factory()->create()->id;
    Sites::refreshSites();
    SiteGroups::refreshGroups();
    $type = EntryType::factory()->create(['hasTitleField' => false, 'titleFormat' => 'site-{siteId}']);
    $section = new SectionData([
        'name' => 'Team',
        'handle' => 'team',
        'type' => SectionType::Single,
        'entryTypes' => [$type->id],
        'siteSettings' => [
            new SectionSiteSettingsData(['siteId' => $primary]),
            new SectionSiteSettingsData([
                'siteId' => $other,
                'hasUrls' => true,
                'uriFormat' => "{{ title == 'site-$primary' ? title : 'bad uri' }}",
            ]),
        ],
    ]);
    expect($this->sections->saveSection($section))->toBeTrue();
    $entry = EntryElement::find()->sectionId($section->id)->siteId($other)->one();
    expect($entry->title)->toBe("site-$other")->and($entry->uri)->toBe("site-$primary");
});

it('trims a Single title before inserting it into a URI', function () {
    $section = new SectionData([
        'name' => ' Team ',
        'handle' => 'team',
        'type' => SectionType::Single,
        'entryTypes' => [EntryType::factory()->create(['hasTitleField' => true])->id],
        'siteSettings' => [new SectionSiteSettingsData([
            'siteId' => Sites::getPrimarySite()->id,
            'hasUrls' => true,
            'uriFormat' => 'about/{title}/{{ object.getSupportedSites()|length }}',
        ])],
    ]);
    expect($this->sections->saveSection($section))->toBeTrue()
        ->and(EntryElement::find()->sectionId($section->id)->one()->uri)->toBe('about/Team/1');
});

it('checks a generated Single title even without URLs', function () {
    $section = new SectionData([
        'name' => 'Team',
        'handle' => 'team',
        'type' => SectionType::Single,
        'entryTypes' => [EntryType::factory()->create(['hasTitleField' => false, 'titleFormat' => str_repeat('Team', 64)])->id],
        'siteSettings' => [new SectionSiteSettingsData(['siteId' => Sites::getPrimarySite()->id])],
    ]);
    $config = ProjectConfig::get();
    expect($this->sections->saveSection($section))->toBeFalse()
        ->and(ProjectConfig::get())->toBe($config);
});

it('ignores a retained Single URI when URLs are disabled', function () {
    $section = new SectionData([
        'name' => 'Our Team',
        'handle' => 'team',
        'type' => SectionType::Single,
        'entryTypes' => [EntryType::factory()->create()->id],
        'siteSettings' => [new SectionSiteSettingsData([
            'siteId' => Sites::getPrimarySite()->id,
            'hasUrls' => false,
            'uriFormat' => '{title}',
        ])],
    ]);
    expect($this->sections->saveSection($section))->toBeTrue()
        ->and(EntryElement::find()->sectionId($section->id)->one()->uri)->toBeNull();
});

it('shares the primary Single title and slug when the replacement type requires it', function () {
    $site = Sites::getPrimarySite();
    Site::whereKey($site->id)->update(['primary' => false]);
    $primary = Site::factory()->create(['language' => 'fr', 'primary' => true])->id;
    Sites::refreshSites();
    SiteGroups::refreshGroups();
    $localized = new SectionSiteSettingsData(['siteId' => $site->id, 'hasUrls' => true, 'uriFormat' => 'team']);
    $shared = EntryType::factory()->create(['hasTitleField' => true, 'slugTranslationMethod' => 'none', 'titleTranslationMethod' => 'none']);
    $section = new SectionData([
        'name' => 'Our Team',
        'handle' => 'team',
        'type' => SectionType::Single,
        'entryTypes' => [EntryType::factory()->create(['hasTitleField' => true, 'slugTranslationMethod' => 'language', 'titleTranslationMethod' => 'site'])->id],
        'siteSettings' => [$localized, new SectionSiteSettingsData(['siteId' => $primary])],
    ]);
    expect($this->sections->saveSection($section))->toBeTrue();
    $entry = EntryElement::find()->sectionId($section->id)->siteId($primary)->one();
    $entry->title = 'Team';
    $entry->slug = 'team';
    expect(Elements::saveElement($entry))->toBeTrue();
    $section->setEntryTypes([$shared->id]);
    $section->getSiteSettings()[$site->id]->uriFormat = '{{ slug == "team" ? title : "bad uri" }}';
    expect($this->sections->saveSection($section))->toBeTrue()
        ->and(EntryElement::find()->id($entry->id)->siteId($site->id)->one()->title)->toBe('Team');
});

it('uses the pending Single slug on new sites and sites with shared slugs', function (bool $existing) {
    $site = Site::factory()->create();
    Sites::refreshSites();
    SiteGroups::refreshGroups();
    $section = new SectionData([
        'name' => 'Team',
        'handle' => 'team',
        'type' => SectionType::Single,
        'entryTypes' => [EntryType::factory()->create([
            'slugTranslationMethod' => $existing ? 'none' : 'site',
            'hasTitleField' => false,
            'titleFormat' => '{slug}',
            'titleTranslationMethod' => 'none',
        ])->id],
        'siteSettings' => [new SectionSiteSettingsData([
            'siteId' => Sites::getPrimarySite()->id,
            'hasUrls' => true,
            'uriFormat' => 'team/slug',
        ])],
    ]);
    if ($existing) {
        $section->setSiteSettings([...$section->getSiteSettings(), new SectionSiteSettingsData([
            'siteId' => $site->id,
            'hasUrls' => true,
            'uriFormat' => 'team/slug',
        ])]);
    }
    expect($this->sections->saveSection($section))->toBeTrue();
    $primary = Sites::getPrimarySite()->id;
    $taken = new SectionData([
        'name' => 'Taken',
        'handle' => 'taken',
        'type' => SectionType::Single,
        'entryTypes' => $section->getEntryTypes(),
        'siteSettings' => [new SectionSiteSettingsData([
            'siteId' => $primary,
            'hasUrls' => true,
            'uriFormat' => 'about/team',
        ])],
    ]);
    expect($this->sections->saveSection($taken))->toBeTrue();
    $section->name = 'About Us';
    $section->getSiteSettings()[$primary]->uriFormat = 'about/{slug}';
    $section->setSiteSettings([...$section->getSiteSettings(), new SectionSiteSettingsData([
        'siteId' => $site->id,
        'hasUrls' => true,
        'uriFormat' => '{{ slug == "team" ? "about/team" : "bad uri" }}',
    ])]);
    expect($section->validate())->toBeFalse()
        ->and($section->errors()->has("siteSettings[$site->id].uriFormat"))->toBeTrue();
    $section->getSiteSettings()[$site->id]->uriFormat = '{{ slug == "team-2" and title == slug ? "about/team" : "bad uri" }}';
    expect($this->sections->saveSection($section))->toBeTrue()
        ->and(EntryElement::find()->sectionId($section->id)->siteId($site->id)->one()->uri)->toBe('about/team');
})->with(['new site' => false, 'shared slug' => true]);

it('rejects an invalid Single URI regenerated after a slug collision', function () {
    $siteId = Sites::getPrimarySite()->id;
    $type = EntryType::factory()->create(['hasTitleField' => false, 'titleFormat' => '{{ slug == "team" ? "team" : "bad uri" }}']);
    $section = new SectionData([
        'name' => 'Team',
        'handle' => 'team',
        'type' => SectionType::Single,
        'entryTypes' => [$type->id],
        'siteSettings' => [new SectionSiteSettingsData(['siteId' => $siteId, 'hasUrls' => true, 'uriFormat' => 'original'])],
    ]);
    expect($this->sections->saveSection($section))->toBeTrue();
    $taken = new SectionData([
        'name' => 'Taken',
        'handle' => 'taken',
        'type' => SectionType::Single,
        'entryTypes' => [$type->id],
        'siteSettings' => [new SectionSiteSettingsData(['siteId' => $siteId, 'hasUrls' => true, 'uriFormat' => 'team/team'])],
    ]);
    expect($this->sections->saveSection($taken))->toBeTrue();
    $config = ProjectConfig::get();
    $section->getSiteSettings()[$siteId]->uriFormat = '{title}/{slug}';
    expect($this->sections->saveSection($section))->toBeFalse()
        ->and(ProjectConfig::get())->toBe($config);
});

it('includes a section saved after entry sources were read', function () {
    ElementSourcesFacade::getSources(EntryElement::class);

    $this->sections->saveSection(new SectionData([
        'name' => 'Later section',
        'handle' => 'laterSection',
        'type' => SectionType::Channel,
        'entryTypes' => [EntryType::factory()->create()->id],
        'siteSettings' => [
            new SectionSiteSettingsData([
                'siteId' => Sites::getCurrentSite()->id,
            ]),
        ],
    ]));

    expect(ElementSourcesFacade::getSources(EntryElement::class)->pluck('label'))->toContain('Later section');
});

it('propagates restored entries to a site added through project config', function () {
    $newSite = Site::factory()->create();
    Sites::refreshSites();
    SiteGroups::refreshGroups();

    $section = Section::factory()->withEntryTypes(EntryType::factory()->create())->create();
    $entry = Entry::factory()->forSection($section)->createElement();
    $this->sections->refreshSections();
    ProjectConfig::rebuild();
    $config = ProjectConfig::get("sections.$section->uid");
    $this->sections->deleteSectionById($section->id);

    $config['siteSettings'][$newSite->uid] = [
        'enabledByDefault' => true,
        'hasUrls' => false,
        'uriFormat' => null,
        'template' => null,
    ];

    ProjectConfig::set("sections.$section->uid", $config);

    expect(DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->orderBy('siteId')->pluck('siteId')->all())
        ->toBe([Sites::getPrimarySite()->id, $newSite->id]);
});

it('propagates existing entries to a site added through project config', function () {
    $newSite = Site::factory()->create();
    Sites::refreshSites();
    SiteGroups::refreshGroups();

    $section = Section::factory()->withEntryTypes(EntryType::factory()->create())->create();
    $entry = Entry::factory()->forSection($section)->createElement();
    $this->sections->refreshSections();
    ProjectConfig::rebuild();

    $config = ProjectConfig::get("sections.$section->uid");
    $config['siteSettings'][$newSite->uid] = [
        'enabledByDefault' => true,
        'hasUrls' => false,
        'uriFormat' => null,
        'template' => null,
    ];

    ProjectConfig::set("sections.$section->uid", $config);

    expect(DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->orderBy('siteId')->pluck('siteId')->all())
        ->toBe([Sites::getPrimarySite()->id, $newSite->id]);
});

it('keeps each site’s content when project config stops propagating a section’s entries', function () {
    $primarySite = Sites::getPrimarySite();
    $otherSite = Site::factory()->create();
    Sites::refreshSites();
    SiteGroups::refreshGroups();

    $section = Section::factory()->withEntryTypes(EntryType::factory()->create())->create([
        'propagationMethod' => PropagationMethod::All,
    ]);
    SectionSiteSettings::factory()->create([
        'sectionId' => $section->id,
        'siteId' => $otherSite->id,
        'hasUrls' => false,
    ]);
    $this->sections->refreshSections();

    $entry = Entry::factory()->forSection($section)->createElement(['title' => 'Primary title']);
    Elements::saveElement($entry);
    $otherSiteEntry = EntryElement::find()->id($entry->id)->siteId($otherSite->id)->status(null)->one();
    $otherSiteEntry->title = 'Other title';
    Elements::saveElement($otherSiteEntry);
    ProjectConfig::rebuild();

    $config = ProjectConfig::get("sections.$section->uid");
    $config['propagationMethod'] = PropagationMethod::None->value;

    ProjectConfig::set("sections.$section->uid", $config);

    $titles = fn (int $siteId) => EntryElement::find()->sectionId($section->id)->siteId($siteId)->status(null)->pluck('title', 'elements.id')->all();

    expect($titles($primarySite->id))->toBe([$entry->id => 'Primary title'])
        ->and($titles($otherSite->id))->toHaveCount(1)->toContain('Other title')->not->toHaveKey($entry->id);
});

it('stops propagating a section’s entries while removing one of its sites through project config', function () {
    $primarySite = Sites::getPrimarySite();
    $removedSite = Site::factory()->create();
    Sites::refreshSites();
    SiteGroups::refreshGroups();

    $section = Section::factory()->withEntryTypes(EntryType::factory()->create())->create([
        'propagationMethod' => PropagationMethod::All,
    ]);
    SectionSiteSettings::factory()->create([
        'sectionId' => $section->id,
        'siteId' => $removedSite->id,
        'hasUrls' => false,
    ]);
    $this->sections->refreshSections();

    $entry = Entry::factory()->forSection($section)->createElement(['title' => 'Primary title']);
    Elements::saveElement($entry);
    ProjectConfig::rebuild();

    $config = ProjectConfig::get("sections.$section->uid");
    $config['propagationMethod'] = PropagationMethod::None->value;
    unset($config['siteSettings'][$removedSite->uid]);

    Exceptions::fake();
    ProjectConfig::set("sections.$section->uid", $config);

    expect(EntryElement::find()->sectionId($section->id)->site('*')->status(null)->pluck('title', 'elements_sites.siteId')->all())
        ->toBe([$primarySite->id => 'Primary title']);
    Exceptions::assertNothingReported();
});

it('keeps a site’s content when splitting its entry fails while project config stops propagating a section’s entries', function () {
    $otherSite = Site::factory()->create();
    Sites::refreshSites();
    SiteGroups::refreshGroups();

    $section = Section::factory()->withEntryTypes(EntryType::factory()->create())->create([
        'propagationMethod' => PropagationMethod::All,
    ]);
    SectionSiteSettings::factory()->create([
        'sectionId' => $section->id,
        'siteId' => $otherSite->id,
        'hasUrls' => false,
    ]);
    $this->sections->refreshSections();

    $entry = Entry::factory()->forSection($section)->createElement(['title' => 'Primary title']);
    Elements::saveElement($entry);
    $otherSiteEntry = EntryElement::find()->id($entry->id)->siteId($otherSite->id)->status(null)->one();
    $otherSiteEntry->title = 'Other title';
    Elements::saveElement($otherSiteEntry);
    ProjectConfig::rebuild();

    $config = ProjectConfig::get("sections.$section->uid");
    $config['propagationMethod'] = PropagationMethod::None->value;

    Event::listen(ElementSaving::class, function (ElementSaving $event) use ($otherSite) {
        if ($event->element->duplicateOf) {
            throw new UnsupportedSiteException(new EntryElement, $otherSite->id);
        }
    });

    expect(fn () => ProjectConfig::set("sections.$section->uid", $config))->toThrow(UnsupportedSiteException::class);
    expect(EntryElement::find()->id($entry->id)->siteId($otherSite->id)->status(null)->one()?->title)->toBe('Other title');
});

it('can delete and restore a section by id', function () {
    Event::fake([
        SectionDeleting::class,
        SectionDeletionApplying::class,
        SectionDeleted::class,
    ]);

    Event::listen(SectionDeleting::class, fn () => null);
    Event::listen(SectionDeletionApplying::class, fn () => null);
    Event::listen(SectionDeleted::class, fn () => null);

    $types = EntryType::factory()->count(2)->create();
    $section = Section::factory()->withEntryTypes(...$types)->create();
    $entries = $types->map(fn (EntryType $type) => Entry::factory()->forSection($section)->forEntryType($type)->createElement());
    $trashed = Entry::factory()->forSection($section)->forEntryType($types->first())->createElement();
    Elements::deleteElement($trashed);
    $this->sections->refreshSections();
    ProjectConfig::rebuild();
    $config = ProjectConfig::get("sections.$section->uid");

    expect(Section::count())->toBe(1);

    expect($this->sections->deleteSectionById($section->id))->toBeTrue();

    expect(Section::count())->toBe(0);

    expect(DB::table(Table::ENTRIES)->where('deletedWithSection', true)->orderBy('id')->pluck('id')->all())->toBe($entries->pluck('id')->all());
    expect(DB::table(Table::ELEMENTS)->whereIn('id', $entries->pluck('id'))->whereNull('dateDeleted')->count())->toBe(0);

    ProjectConfig::set("sections.$section->uid", $config);

    expect(DB::table(Table::ELEMENTS)->whereIn('id', $entries->pluck('id'))->whereNull('dateDeleted')->count())->toBe(2);
    expect(DB::table(Table::ELEMENTS)->where('id', $trashed->id)->value('dateDeleted'))->not->toBeNull();
    expect(DB::table(Table::ENTRIES)->where('deletedWithSection', true)->count())->toBe(0);

    Event::assertDispatchedOnce(SectionDeleting::class);
    Event::assertDispatchedOnce(SectionDeletionApplying::class);
    Event::assertDispatchedOnce(SectionDeleted::class);
});

it('keeps a structure’s nesting when restoring a deleted section', function (bool $parentEnabled) {
    $siteId = Sites::getPrimarySite()->id;
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [$siteId => '{slug}']);
    $about = saveEntryWithSlug($section, $entryType, 'about', [$siteId]);
    $contact = saveEntryWithSlug($section, $entryType, 'contact', [$siteId]);
    $pricing = saveEntryWithSlug($section, $entryType, 'pricing', [$siteId], $about->id);
    DB::table(Table::ELEMENTS)->where('id', $about->id)->update(['enabled' => $parentEnabled]);
    ProjectConfig::rebuild();
    $config = ProjectConfig::get("sections.$section->uid");

    $this->sections->deleteSectionById($section->id);
    ProjectConfig::set("sections.$section->uid", $config);

    $restored = EntryElement::find()->sectionId($section->id)->status(null)->all();

    expect(array_map(fn (EntryElement $entry) => [$entry->id, $entry->level], $restored))
        ->toBe([[$about->id, 1], [$pricing->id, 2], [$contact->id, 1]]);
})->with([
    'enabled parent' => true,
    'disabled parent' => false,
]);

it('deletes site sections belonging to a deleted site', function () {
    $siteSettings = SectionSiteSettings::factory()->create();
    $this->sections->refreshSections();
    Sites::refreshSites();
    SiteGroups::refreshGroups();
    ProjectConfig::rebuild();

    $projectConfigKey = ProjectConfigService::PATH_SECTIONS.'.'.$siteSettings->section->uid.'.siteSettings.'.$siteSettings->site->uid;

    expect(ProjectConfig::get($projectConfigKey))->not()->toBeNull();

    $this->sections->pruneDeletedSite(new SiteDeleted(
        Sites::getSiteById($siteSettings->siteId),
    ));

    expect(ProjectConfig::get($projectConfigKey))->toBeNull();
});

it('returns laravel-style pagination metadata for table data', function () {
    Section::factory()->count(3)->create();
    $this->sections->refreshSections();

    [$pagination] = $this->sections->getSectionTableData(2, 2);

    expect($pagination)
        ->toMatchArray([
            'total' => 3,
            'per_page' => 2,
            'current_page' => 2,
            'last_page' => 2,
            'from' => 3,
            'to' => 3,
        ])
        ->and($pagination['prev_page_url'])->toContain('page=1')
        ->and($pagination['next_page_url'])->toBeNull();
});
