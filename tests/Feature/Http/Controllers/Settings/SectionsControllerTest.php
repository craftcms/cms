<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Http\Controllers\Settings\SectionsController;
use CraftCms\Cms\Http\ViewModels\SectionEditViewModel;
use CraftCms\Cms\ProjectConfig\ProjectConfig as ProjectConfigPaths;
use CraftCms\Cms\Route\CurrentElement;
use CraftCms\Cms\Section\Data\SectionSiteSettings as SectionSiteSettingsData;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Site\Sites as SitesService;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\Workflow\Models\Workflow;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\DomCrawler\Crawler;

use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertSoftDeleted;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function () {
    actingAs(User::find()->one());

    $this->sections = app(Sections::class);

    Section::factory()->create(['name' => 'mmm Middle Section']);
});

it('requires authentication', function () {
    Auth::logout();

    get(action([SectionsController::class, 'index']))->assertRedirect();
    get(action([SectionsController::class, 'create']))->assertRedirect();
    get(action([SectionsController::class, 'edit'], [Section::first()->id]))->assertRedirect();
    postJson(action([SectionsController::class, 'renderUi']))->assertUnauthorized();
    postJson(action([SectionsController::class, 'store']))->assertUnauthorized();
    deleteJson(action([SectionsController::class, 'destroy'], [Section::first()->id]))->assertUnauthorized();
});

it('requires admin changes', function () {
    Cms::config()->allowAdminChanges = false;

    // Read only
    get(action([SectionsController::class, 'edit'], [Section::first()->id]))->assertInertia(fn (AssertableInertia $page) => $page->where('readOnly', true));

    // Not allowed
    get(action([SectionsController::class, 'create']))->assertForbidden();
    postJson(action([SectionsController::class, 'renderUi']))->assertForbidden();
    postJson(action([SectionsController::class, 'store']))->assertForbidden();
    deleteJson(action([SectionsController::class, 'destroy'], [Section::first()->id]))->assertForbidden();
});

test('index serves linked section rows and actions allowed by admin changes', function (bool $allowAdminChanges) {
    Cms::config()->allowAdminChanges = $allowAdminChanges;
    $section = Section::firstOrFail();
    $response = get(action([SectionsController::class, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Ui'));
    $table = collect(flattenUiNodes($response->inertiaProps('ui.nodes')))
        ->firstWhere('component', 'craft:admin-table');

    expect($table['props']['createUrl'])->toBe($allowAdminChanges ? action([SectionsController::class, 'create']) : null)
        ->and($table['props']['deletable'])->toBe($allowAdminChanges);

    expect($table['props']['rows'])->toHaveCount(1)
        ->and($table['props']['pagination']['total'])->toBe(1);
    $row = $table['props']['rows'][0];
    $handle = new Crawler($row['handle']['html'])->filter('craft-copy-attribute');

    expect($row)->toMatchArray([
        'id' => $section->id,
        'name' => ['label' => 'mmm Middle Section', 'url' => action([SectionsController::class, 'edit'], $section)],
        'type' => 'Channel',
    ])
        ->and($handle->attr('value'))->toBe($section->handle)
        ->and($handle->text())->toBe($section->handle);

    if ($allowAdminChanges) {
        expect($row['_deleteUrl'])->toBe(action([SectionsController::class, 'destroy'], $section))
            ->and($row['_deleteConfirmMessage'])->toBe('Are you sure you want to delete “mmm Middle Section” and all its entries?');
    } else {
        expect($row)->not->toHaveKey('_deleteUrl');
    }
})->with(['writable' => true, 'read-only' => false]);

it('requires admin access for the section index', function () {
    $user = UserModel::firstOrFail();
    $user->update(['admin' => false]);
    UserPermissions::saveUserPermissions($user->id, ['accessCp']);
    actingAs(User::findOne($user->id));

    get(action([SectionsController::class, 'index']))->assertForbidden();
});

test('index filters sorts and paginates sections', function (string $field, string $direction, string $name, ?string $mysqlName = null) {
    Section::firstOrFail()->update(['handle' => 'm_middle']);
    Section::factory()->create(['name' => 'zzz Last Section', 'handle' => 'a_last', 'type' => SectionType::Single]);
    Section::factory()->create(['name' => 'aaa First Section', 'handle' => 'z_first', 'type' => SectionType::Structure]);
    Section::factory()->create(['name' => 'Ignored record', 'handle' => 'ignored_record']);
    Cms::config()->routing->pageTrigger = 'custom-page';

    // MySQL sorts enum values by declaration order rather than alphabetically.
    $name = DB::isMysql() ? $mysqlName ?? $name : $name;

    get(action([SectionsController::class, 'index'], [
        'search' => 'Section',
        'sort' => [['field' => $field, 'direction' => $direction]],
        'per_page' => 2,
        'custom-page' => 2,
    ]), [
        'X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => 'Ui',
        'X-Inertia-Partial-Data' => 'ui',
    ])->assertOk()->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('component', 'Ui')
        ->assertJsonCount(1, 'props.ui.nodes.0.props.rows')
        ->assertJsonPath('props.ui.nodes.0.props.rows.0.name.label', $name)
        ->assertJsonPath('props.ui.nodes.0.props.pagination.total', 3)
        ->assertJsonPath('props.ui.nodes.0.props.pagination.per_page', 2)
        ->assertJsonPath('props.ui.nodes.0.props.pagination.current_page', 2)
        ->assertJsonPath('props.ui.nodes.0.props.pagination.last_page', 2)
        ->assertJsonPath('props.ui.nodes.0.props.pagination.from', 3)
        ->assertJsonPath('props.ui.nodes.0.props.pagination.to', 3);
})->with([
    'ascending names' => ['name', 'asc', 'zzz Last Section'],
    'descending names' => ['name', 'desc', 'aaa First Section'],
    'ascending handles' => ['handle', 'asc', 'aaa First Section'],
    'descending handles' => ['handle', 'desc', 'zzz Last Section'],
    'ascending types' => ['type', 'asc', 'aaa First Section'],
    'descending types' => ['type', 'desc', 'mmm Middle Section', 'zzz Last Section'],
]);

test('create can be loaded', function () {
    get(action([SectionsController::class, 'create']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/sections/Edit')
            ->where('title', t('Create a new section'))
            ->where('ui.values.sectionId', null)
            ->where('ui.values.type', SectionType::Channel->value)
            ->where('ui.refreshable', true)
            ->where('submit.url', action([SectionsController::class, 'store']))
            ->where('refreshUrl', action([SectionsController::class, 'renderUi']))
            ->where('ui.nodes', function ($nodes): bool {
                $paths = collect($nodes)->pluck('control.path')->filter();

                return $paths->contains(['entryTypes'])
                    && $paths->contains(['workflowId'])
                    && $paths->contains(['sites'])
                    && $paths->contains(['previewTargets']);
            }));
});

test('it can edit a section', function () {
    $section = $this->sections->getSectionById(Section::first()->id);

    get(action([SectionsController::class, 'edit'], [$section->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/sections/Edit')
            ->where('ui.values.sectionId', $section->id)
            ->where('ui.values.name', $section->name)
            ->where('ui.values.handle', $section->handle));
});

test('the edit slideout links to the section’s edit page', function () {
    $section = $this->sections->getSectionById(Section::first()->id);

    get(action([SectionsController::class, 'edit'], [$section->id]), [
        'Accept' => 'application/json',
        'X-Craft-Container-Id' => 'section-slideout',
        'X-Requested-With' => 'XMLHttpRequest',
    ])
        ->assertOk()
        ->assertJsonPath('editUrl', $section->getCpEditUrl());
});

function sectionUiValues(array $overrides = []): array
{
    return array_merge([
        'sectionId' => null,
        'name' => 'News',
        'handle' => 'news',
        'type' => SectionType::Channel->value,
        'entryTypes' => [],
        'enableVersioning' => true,
        'minAuthors' => 0,
        'maxAuthors' => '',
        'maxLevels' => '',
        'propagationMethod' => 'all',
        'defaultPlacement' => 'end',
        'previewTargets' => [],
        'sites' => ['default' => ['enabled' => true]],
    ], $overrides);
}

it('refreshes the fields that depend on the section type', function () {
    Site::factory()->create();
    app(SitesService::class)->refreshSites();
    $paths = fn (array $nodes) => collect(flattenUiNodes($nodes))->pluck('control.path')->filter()->values();

    $channel = postJson(action([SectionsController::class, 'renderUi']), [
        'values' => sectionUiValues(),
        'scope' => [],
    ])->assertOk();
    $structure = postJson(action([SectionsController::class, 'renderUi']), [
        'values' => sectionUiValues(['type' => SectionType::Structure->value]),
        'scope' => [],
    ])->assertOk();
    $single = postJson(action([SectionsController::class, 'renderUi']), [
        'values' => sectionUiValues(['type' => SectionType::Single->value]),
        'scope' => [],
    ])->assertOk();

    expect($paths($channel->json('ui.nodes')))
        ->toContain(['propagationMethod'], ['minAuthors'], ['maxAuthors'])
        ->not->toContain(['maxLevels'], ['defaultPlacement'])
        ->and($paths($structure->json('ui.nodes')))
        ->toContain(['propagationMethod'], ['maxLevels'], ['defaultPlacement'], ['minAuthors'], ['maxAuthors'])
        ->and($paths($single->json('ui.nodes')))
        ->not->toContain(['propagationMethod'], ['maxLevels'], ['defaultPlacement'], ['minAuthors'], ['maxAuthors']);
});

it('warns about changing a saved channel or structure’s type, whatever type is chosen', function () {
    $warning = fn (?int $sectionId, SectionType $type) => collect(flattenUiNodes(postJson(action([SectionsController::class, 'renderUi']), [
        'values' => sectionUiValues(['sectionId' => $sectionId, 'type' => $type->value]),
        'scope' => [],
    ])->assertOk()->json('ui.nodes')))->first(fn (array $node) => ($node['control']['path'] ?? null) === ['type'])['props']['warning'] ?? null;

    $channel = Section::factory()->create(['type' => SectionType::Channel]);
    $single = Section::factory()->create(['type' => SectionType::Single]);

    expect($warning($channel->id, SectionType::Single))->toBe(t('Changing this may result in data loss.'))
        ->and($warning($channel->id, SectionType::Structure))->toBe(t('Changing this may result in data loss.'))
        ->and($warning($single->id, SectionType::Channel))->toBeNull()
        ->and($warning(null, SectionType::Channel))->toBeNull();
});

function sectionUiControl(array $nodes, string $path): array
{
    return collect(flattenUiNodes($nodes))->first(fn (array $node) => ($node['control']['path'] ?? null) === [$path])['control'];
}

it('shows the site settings columns for the section type', function () {
    $columns = fn (string $type) => sectionUiControl(postJson(action([SectionsController::class, 'renderUi']), [
        'values' => sectionUiValues(['type' => $type]),
        'scope' => [],
    ])->assertOk()->json('ui.nodes'), 'sites')['props']['columns'];

    $channel = $columns(SectionType::Channel->value);
    $single = $columns(SectionType::Single->value);

    expect($channel['uriFormat']['type'])->toBe('singleline')
        ->and($channel['enabledByDefault']['type'])->toBe('lightswitch')
        ->and($channel['singleHomepage']['type'])->toBe('hidden')
        ->and($channel['singleUri']['type'])->toBe('hidden')
        ->and($single['singleHomepage']['type'])->toBe('checkbox')
        ->and($single['singleHomepage']['toggle'])->toBe(['!singleUri'])
        ->and($single['singleUri']['type'])->toBe('singleline')
        ->and($single['uriFormat']['type'])->toBe('hidden')
        ->and($single['enabledByDefault']['type'])->toBe('hidden')
        // Single-site installs have nothing to enable or disable.
        ->and($channel['enabled']['type'])->toBe('hidden')
        ->and($channel['destination']['type'])->toBe('template')
        ->and($channel['destination']['options'][0]['type'])->toBe('optgroup');
});

it('suggests named routes alongside templates for site settings destinations', function () {
    Route::name('pages.show')->get('pages/{slug}', fn () => null);
    Route::name('pages.store')->post('pages', fn () => null);

    $options = sectionUiControl(postJson(action([SectionsController::class, 'renderUi']), [
        'values' => sectionUiValues(),
        'scope' => [],
    ])->assertOk()->json('ui.nodes'), 'sites')['props']['columns']['destination']['options'];

    $routes = collect($options)->firstWhere('label', t('Routes'));

    expect(collect($options)->pluck('label')->all())->toBe([t('Templates'), t('Routes')])
        ->and(collect($routes['options'])->firstWhere('value', 'pages.show')['data']['hint'])->toBe('/pages/{slug}')
        ->and(collect($routes['options'])->pluck('value'))->not->toContain('pages.store');
});

it('only suggests routes that can accept entries for section destinations', function () {
    Route::name('entries.page')->get('entry-page/{slug}', fn (#[CurrentElement] EntryElement $entry) => null);
    Route::name('users.page')->get('user-page/{slug}', fn (#[CurrentElement] User $user) => null);
    Route::name('elements.page')->get('element-page/{slug}', fn (ElementInterface $element) => null);

    $options = sectionUiControl(postJson(action([SectionsController::class, 'renderUi']), [
        'values' => sectionUiValues(),
        'scope' => [],
    ])->assertOk()->json('ui.nodes'), 'sites')['props']['columns']['destination']['options'];

    $routes = collect(collect($options)->firstWhere('label', t('Routes'))['options'])->pluck('value');

    expect($routes)->toContain('entries.page', 'elements.page')
        ->and($routes)->not->toContain('users.page');
});

it('keeps the table rows when refreshing', function () {
    $ui = postJson(action([SectionsController::class, 'renderUi']), [
        'values' => sectionUiValues([
            'previewTargets' => [['label' => 'Page', 'urlFormat' => '{url}', 'refresh' => true]],
        ]),
        'scope' => [],
    ])->assertOk()->json('ui.nodes');

    // Saving submits only the values of controls in these row UIs.
    expect(sectionUiControl($ui, 'sites')['uis'][0]['scope'])->toBe(['sites', 'default'])
        ->and(sectionUiControl($ui, 'previewTargets')['uis'][0]['scope'])->toBe(['previewTargets', '0']);
});

it('lets each site be enabled in multi-site installs', function () {
    Site::factory()->create();
    app(SitesService::class)->refreshSites();

    $enabled = sectionUiControl(postJson(action([SectionsController::class, 'renderUi']), [
        'values' => sectionUiValues(),
        'scope' => [],
    ])->assertOk()->json('ui.nodes'), 'sites')['props']['columns']['enabled'];

    expect($enabled['type'])->toBe('lightswitch')
        ->and($enabled['toggle'])->toContain('uriFormat', 'destination', 'enabledByDefault');
});

it('checks the homepage box for a single saved at the homepage URI', function () {
    $section = $this->sections->getSectionById(Section::first()->id);
    $section->type = SectionType::Single;
    foreach ($section->getSiteSettings() as $siteSettings) {
        $siteSettings->uriFormat = Element::HOMEPAGE_URI;
    }

    $values = new SectionEditViewModel(
        $section,
        app(SitesService::class),
        app(UiResolver::class),
        brandNew: false,
        readOnly: false,
        headlessMode: false,
    )->ui()->values['sites'];

    expect(collect($values)->first())
        ->toMatchArray(['singleHomepage' => true, 'singleUri' => '']);
});

it('defaults new preview targets to auto-refresh', function () {
    $previewTargets = sectionUiControl(postJson(action([SectionsController::class, 'renderUi']), [
        'values' => sectionUiValues(),
        'scope' => [],
    ])->assertOk()->json('ui.nodes'), 'previewTargets');

    expect($previewTargets['props']['defaultValues']['refresh'])->toBeTrue()
        ->and($previewTargets['props']['allowAdd'])->toBeTrue()
        ->and($previewTargets['props']['addRowLabel'])->toBe(t('Add a target'));
});

it('rejects an invalid section type when refreshing', function () {
    postJson(action([SectionsController::class, 'renderUi']), [
        'values' => sectionUiValues(['type' => 'invalid']),
        'scope' => [],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('values.type');
});

it('404s when a section does not exist', function () {
    $missingId = Section::withTrashed()->max('id') + 1;

    get(action([SectionsController::class, 'edit'], [$missingId]))
        ->assertNotFound();
});

function validSectionData(array $overrides = []): array
{
    $entryType = EntryType::factory()->create();

    return array_merge([
        'name' => 'A new section',
        'handle' => 'a_new_section',
        'type' => SectionType::Single->value,
        'entryTypes' => [
            $entryType->id,
        ],
        'sites' => [
            Site::first()->handle => [
                'enabled' => true,
                'singleHomepage' => true,
                'template' => '_foo',
            ],
        ],
    ], $overrides);
}

it('saves and reloads normalized route destinations without requiring application code to exist', function (string $input, string $expected) {
    Route::name('services.show')->get('services/{slug}', fn () => null);

    $site = Site::first();
    $data = validSectionData();
    unset($data['sites'][$site->handle]['template']);
    $data['sites'][$site->handle]['destination'] = $input;

    postJson(action([SectionsController::class, 'store']), $data)->assertOk();

    $section = Section::where('handle', 'a_new_section')->firstOrFail();
    assertDatabaseHas('sections_sites', ['sectionId' => $section->id, 'siteId' => $site->id, 'template' => null, 'route' => $expected]);
    expect(ProjectConfig::get(ProjectConfigPaths::PATH_SECTIONS.'.'.$section->uid.'.siteSettings.'.$site->uid.'.route'))->toBe($expected);
    get(action([SectionsController::class, 'edit'], [$section->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ui.values.sites.'.$site->handle.'.destination', $expected));
})->with([
    'named route' => [' services.show ', 'services.show'],
    'invokable' => ['App\\Http\\Controllers\\ServiceController', 'App\\Http\\Controllers\\ServiceController'],
    'leading slash and class token' => [' \\App\\Http\\Controllers\\ServiceController::class ', 'App\\Http\\Controllers\\ServiceController'],
    'at method' => ['App\\Http\\Controllers\\ServiceController@show', 'App\\Http\\Controllers\\ServiceController@show'],
    'colon method' => ['App\\Http\\Controllers\\ServiceController::show', 'App\\Http\\Controllers\\ServiceController@show'],
    'class token and at method' => ['App\\Http\\Controllers\\ServiceController::class@show', 'App\\Http\\Controllers\\ServiceController@show'],
    'class token and colon method' => ['App\\Http\\Controllers\\ServiceController::class::show', 'App\\Http\\Controllers\\ServiceController@show'],
]);

it('clears a section route when switching its destination to a template', function () {
    Route::name('entries.show')->get('entries/{slug}', fn () => null);

    $site = Site::firstOrFail();
    $data = validSectionData();
    unset($data['sites'][$site->handle]['template']);
    $data['sites'][$site->handle]['destination'] = 'entries.show';
    postJson(action([SectionsController::class, 'store']), $data)->assertOk();

    $section = Section::where('handle', 'a_new_section')->firstOrFail();
    assertDatabaseHas('sections_sites', ['sectionId' => $section->id, 'siteId' => $site->id, 'template' => null, 'route' => 'entries.show']);

    $data['sectionId'] = $section->id;
    $data['sites'][$site->handle]['destination'] = 'entries/show';
    postJson(action([SectionsController::class, 'store']), $data)->assertOk();

    assertDatabaseHas('sections_sites', ['sectionId' => $section->id, 'siteId' => $site->id, 'template' => 'entries/show', 'route' => null]);
    get(action([SectionsController::class, 'edit'], [$section->id]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ui.values.sites.'.$site->handle.'.destination', 'entries/show'));
});

it('saves a section destination that isn’t a named route as a template', function () {
    $site = Site::firstOrFail();
    $data = validSectionData();
    unset($data['sites'][$site->handle]['template']);
    $data['sites'][$site->handle]['destination'] = 'entries.show';

    postJson(action([SectionsController::class, 'store']), $data)->assertOk();

    $section = Section::where('handle', 'a_new_section')->firstOrFail();
    assertDatabaseHas('sections_sites', ['sectionId' => $section->id, 'siteId' => $site->id, 'template' => 'entries.show', 'route' => null]);
});

it('rejects malformed route syntax when saving a section', function () {
    $data = validSectionData();
    $data['sites'][Site::first()->handle]['template'] = null;
    $data['sites'][Site::first()->handle]['route'] = 'App\\Controller@show()';

    postJson(action([SectionsController::class, 'store']), $data)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sites');
});

it('checks the selected entry type and generated slug when saving a Single', function () {
    $site = Site::firstOrFail();
    $type = EntryType::factory()->create(['handle' => 'page']);
    $data = validSectionData(['entryTypes' => [$type->id], 'sites' => [$site->handle => ['singleUri' => 'about/page']]]);
    postJson(action([SectionsController::class, 'store']), $data)->assertOk();

    $data['name'] = 'Our Team';
    $data['handle'] = 'team';
    $data['sites'][$site->handle]['singleUri'] = 'about/{type.handle}/{slug}';
    postJson(action([SectionsController::class, 'store']), $data)->assertOk();
    $this->assertDatabaseHas('elements_sites', ['uri' => 'about/page/our-team']);

    $data['name'] = 'Our-Team';
    $data['handle'] = 'anotherTeam';
    $otherSite = Site::factory()->create(['groupId' => $site->groupId, 'sortOrder' => $site->sortOrder + 1]);
    $data['sites'][$site->handle]['enabled'] = true;
    $data['sites'][$otherSite->handle] = [
        'enabled' => true,
        'singleUri' => '{{ slug == "our-team-2" ? "about/team" : "bad uri" }}',
    ];
    postJson(action([SectionsController::class, 'store']), $data)->assertOk();
    $this->assertDatabaseHas('elements_sites', ['uri' => 'about/page/our-team-2']);
    $this->assertDatabaseHas('elements_sites', ['siteId' => $otherSite->id, 'uri' => 'about/team']);
});

it('rejects a Single whose URI resolves to an existing entry', function (bool $archived) {
    $site = Site::firstOrFail();
    $data = validSectionData(['sites' => [$site->handle => ['singleUri' => 'about{% if false %} us{% endif %}/team']]]);
    postJson(action([SectionsController::class, 'store']), $data)->assertOk();
    if ($archived) {
        $entry = EntryElement::find()->uri('about/team')->one();
        DB::table('elements')->where('id', $entry->id)->update(['archived' => true]);
    }

    $data['name'] = 'Team';
    $data['handle'] = 'team';
    $data['sites'][$site->handle]['singleUri'] = '/about//team/';
    $config = ProjectConfig::get();
    postJson(action([SectionsController::class, 'store']), $data)
        ->assertUnprocessable()->assertJsonValidationErrors('sites');
    expect(ProjectConfig::get())->toBe($config);
})->with(['active' => false, 'archived' => true]);

it('rejects a Single with an invalid generated title or URI', function (string $titleFormat, string $uri) {
    $type = EntryType::factory()->create(['hasTitleField' => false, 'titleFormat' => $titleFormat]);
    $data = validSectionData([
        'name' => 'Team',
        'entryTypes' => [$type->id],
        'sites' => [Site::firstOrFail()->handle => ['singleUri' => $uri]],
    ]);
    $config = ProjectConfig::get();
    postJson(action([SectionsController::class, 'store']), $data)->assertUnprocessable()->assertJsonValidationErrors('sites');
    expect(ProjectConfig::get())->toBe($config);
})->with([
    'space in URI' => ['Our Team', '{title}'],
    'overlong title' => [str_repeat('Team', 64), 'team'],
]);

it('reports a generation error when a Single URI has no room for the slug', function () {
    $data = validSectionData(['sites' => [Site::firstOrFail()->handle => ['singleUri' => str_repeat('a', 255).'/{slug}']]]);
    postJson(action([SectionsController::class, 'store']), $data)->assertUnprocessable()
        ->assertJsonValidationErrors(['sites' => 'Could not generate a unique URI based on the URI format.']);
});

it('leaves project config unchanged when rejecting a section', function (string $field, ?string $uri) {
    $data = validSectionData();
    if ($field === 'entryTypes') {
        $data['entryTypes'][] = $data['entryTypes'][0];
    } else {
        $data['sites'][Site::firstOrFail()->handle] = ['singleUri' => $uri];
    }

    $config = ProjectConfig::get();
    $response = postJson(action([SectionsController::class, 'store']), $data);

    expect(Section::where('handle', $data['handle'])->exists())->toBeFalse()
        ->and(ProjectConfig::get())->toBe($config);
    $response->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'duplicate entry type' => ['entryTypes', null],
    'invalid URI' => ['sites', 'about us'],
    'overlong rendered URI' => ['sites', '{{ "'.str_repeat('a', 256).'" }}'],
    'space before a tag' => ['sites', 'about us/{slug}'],
    'unterminated print tag' => ['sites', '{{foo'],
    'invalid expression' => ['sites', '{{ 1 + }}'],
    'rendered space' => ['sites', '{{ "about us" }}'],
]);

it('can save a section', function () {
    expect(Section::count())->toBe(1);
    $workflow = Workflow::query()->create([
        'name' => 'Editorial workflow',
        'uid' => Str::uuid7()->toString(),
    ]);

    $response = post(action([SectionsController::class, 'store']), validSectionData([
        'workflowId' => $workflow->id,
    ]))
        ->assertSessionDoesntHaveErrors();

    expect(Section::count())->toBe(2);
    /** @var Section $section */
    $section = $this->sections->getSectionByHandle('a_new_section');
    // Saved without a redirect (Save and continue editing), a new section
    // lands on its own edit page rather than back on the blank form.
    $response->assertRedirect(route('craft.cp.settings.sections.edit', ['section' => $section->id]));
    expect($section->name)->toBe('A new section');
    expect($section->type)->toBe(SectionType::Single);
    expect($section->workflowId)->toBe($workflow->id);
    expect(ProjectConfig::get(ProjectConfigPaths::PATH_SECTIONS.'.'.$section->uid.'.workflow'))->toBe($workflow->uid);
    expect(Arr::first($section->getSiteSettings()))->toBeInstanceOf(SectionSiteSettingsData::class);
    expect(Arr::first($section->getSiteSettings())->template)->toBe('_foo');
});

it('follows a posted redirect after creating a section', function () {
    post(action([SectionsController::class, 'store']), validSectionData([
        'redirect' => Crypt::encrypt('settings/sections'),
    ]))
        ->assertSessionDoesntHaveErrors()
        ->assertRedirect(Url::cpUrl('settings/sections'));
});

test('values are validated', function (string $attribute, string $value = '', ?string $errorAttribute = null) {
    post(action([SectionsController::class, 'store']), validSectionData([
        $attribute => $value,
    ]))->assertSessionHasErrors($errorAttribute ?? $attribute);
})->with([
    ['name'],
    ['handle'],
    ['entryTypes'],
    ['sites', '', 'siteSettings'],

    // Reserved handles are invalid
    ['handle', 'id'],
    ['handle', 'dateCreated'],
    ['handle', 'dateUpdated'],
    ['handle', 'uid'],
    ['handle', 'title'],
    ['handle', Str::repeat('a', 256)],
]);

test('handle needs to be unique', function () {
    $data = validSectionData();

    post(action([SectionsController::class, 'store']), $data)
        ->assertSessionHasNoErrors();

    post(action([SectionsController::class, 'store']), $data)
        ->assertSessionHasErrors('handle');
});

test('handle needs to be unique without trashed', function () {
    $data = validSectionData();

    post(action([SectionsController::class, 'store']), $data)
        ->assertSessionHasNoErrors();

    CraftCms\Cms\Support\Facades\Sections::deleteSectionById(Section::latest('id')->first()->id);

    post(action([SectionsController::class, 'store']), $data)
        ->assertSessionHasNoErrors();
});

it('can delete a section', function () {
    $newSection = Section::factory()->create();
    assertDatabaseHas(Section::class, ['id' => $newSection->id]);

    ProjectConfig::rebuild();

    expect(Section::count())->toBe(2);

    deleteJson(action([SectionsController::class, 'destroy'], [$newSection->id]))
        ->assertOk()
        ->assertJsonPath('message', 'Section “'.$newSection->name.'” deleted.');

    assertSoftDeleted(Section::class, ['id' => $newSection->id]);
    expect(ProjectConfig::get(ProjectConfigPaths::PATH_SECTIONS.'.'.$newSection->uid))->toBeNull();
    expect(Section::count())->toBe(1);
});
