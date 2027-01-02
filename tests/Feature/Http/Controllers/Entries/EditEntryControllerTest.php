<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Events\EntryMetaFieldsResolving;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\Http\Controllers\Entries\StoreEntryController;
use CraftCms\Cms\Release\Releases;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site as SiteModel;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Structure\Models\Structure;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Models\UserGroup;
use CraftCms\Cms\Workflow\Models\Workflow;
use CraftCms\Cms\Workflow\UserReview\UserReviewStage;
use CraftCms\Cms\Workflow\Workflows;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Workbench\App\Workflow\AutomaticApprovalStage;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

beforeEach(function () {
    actingAs(User::findOne());

    $layout = FieldLayout::make(Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab): FieldLayoutTab => $tab->add(new EntryTitleField(['uid' => 'entry-title'])));
    $config = $layout->getConfig();
    $config['tabs'][0]['uid'] = 'entry-content';
    $layout = FieldLayoutModel::factory()->create(['type' => Entry::class, 'config' => $config]);
    $this->entryType = EntryType::factory()->create(['fieldLayoutId' => $layout->id]);
    $this->section = Section::factory()->withEntryTypes($this->entryType)->create([
        'handle' => 'news',
        'enableVersioning' => true,
        'previewTargets' => [
            ['label' => 'Primary entry page', 'urlFormat' => '{url}', 'refresh' => '1'],
        ],
    ]);
    // The site settings factory randomizes `hasUrls`, which would make preview
    // targets come and go between runs.
    SectionSiteSettings::query()
        ->where('sectionId', $this->section->id)
        ->update([
            'hasUrls' => true,
            'uriFormat' => 'news/{slug}',
            'template' => 'news/_entry',
        ]);
    Sections::refreshSections();

    $this->entry = EntryModel::factory()
        ->forSection($this->section)
        ->forEntryType($this->entryType)
        ->createElement([
            'title' => 'Current Title',
            'slug' => 'current-title',
        ]);
});

it('renders the entry edit screen as an Inertia page', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('elements/Edit')
            ->where('elementId', $this->entry->id)
            ->where('canonicalId', $this->entry->id)
            ->where('elementType', Entry::class)
            ->where('refHandle', 'entry')
            ->where('elementUrl', $this->entry->getUrl())
            ->where('siteId', $this->entry->siteId)
            ->where('title', 'Current Title')
            ->where('sectionHandle', 'news')
            ->where('saveId', $this->entry->id)
            ->where('readOnly', false)
            ->where('activityTimelineUrl', fn (?string $url): bool => is_string($url)
                && str_contains($url, 'elements/activity'))
            ->where('activityPageUrl', fn (?string $url): bool => is_string($url)
                && str_ends_with((string) parse_url($url, PHP_URL_PATH), '/activity'))
        );
});

it('compiles the field layout into a UI payload', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('ui.nodes')
            ->where('ui.nodes', fn (Collection $nodes) => $nodes
                ->contains(fn (array $node): bool => ($node['uid'] ?? null) === 'entry-content'))
            ->etc()
        );
});

it('points the form at the entry save action', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('saveUrl', fn (string $url): bool => str_contains($url, 'entries/save-entry'))
            ->etc()
        );
});

it('sends Save back to the entries index', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('redirectUrl', fn (string $url): bool => Crypt::decrypt($url) === cp_url('content/entries'))
            ->etc()
        );
});

it('keeps Save on a named draft', function () {
    $draft = app(Drafts::class)->createDraft($this->entry, auth()->id(), name: 'Working Draft');

    get(cp_url(sprintf('entries/news/%d-%s?draftId=%d', $this->entry->id, $this->entry->slug, $draft->draftId)))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('redirectUrl', fn (string $url): bool => Crypt::decrypt($url) === '{cpEditUrl}')
            ->etc()
        );
});

it('compiles the meta fields into a sidebar UI', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('sidebarUi.nodes', function (Collection $nodes) {
                $paths = $nodes
                    ->map(fn (array $node): string => implode('.', $node['control']['path'] ?? []))
                    ->all();
                $slug = $nodes->first(
                    fn (array $node): bool => ($node['control']['path'] ?? null) === ['slug'],
                );

                $postDate = $nodes->first(
                    fn (array $node): bool => ($node['control']['path'] ?? null) === ['postDate'],
                );

                return in_array('slug', $paths, true)
                    && in_array('postDate', $paths, true)
                    && in_array('expiryDate', $paths, true)
                    && in_array('enabled', $paths, true)
                    && in_array('notes', $paths, true)
                    && ($slug['control']['props']['autoGenerate'] ?? null) === false
                    && ($slug['props']['icon'] ?? null) === 'link'
                    && ($postDate['props']['icon'] ?? null) === 'calendar';
            })
            ->where('metadataHtml', fn (?string $html): bool => is_string($html) && $html !== '')
            ->etc()
        );
});

it('lets meta field listeners change the sidebar UI', function () {
    Event::listen(function (EntryMetaFieldsResolving $event) {
        unset($event->fields['postDate'], $event->fields['expiryDate']);
    });

    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('sidebarUi.nodes', function (Collection $nodes) {
                $paths = $nodes
                    ->map(fn (array $node): string => implode('.', $node['control']['path'] ?? []))
                    ->all();

                return in_array('slug', $paths, true)
                    && ! in_array('postDate', $paths, true)
                    && ! in_array('expiryDate', $paths, true);
            })
            ->etc()
        );
});

it('includes the parent field for structure entries', function () {
    $structure = Structure::factory()->create();
    $this->section->update([
        'type' => SectionType::Structure,
        'structureId' => $structure->id,
    ]);
    Sections::refreshSections();

    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('sidebarUi.nodes', fn (Collection $nodes) => $nodes
                ->contains(fn (array $node): bool => ($node['control']['path'] ?? null) === ['parentId']))
            ->etc()
        );
});

it('saves the meta fields the sidebar UI submits', function () {
    post(action(StoreEntryController::class), [
        'entryId' => $this->entry->id,
        'siteId' => $this->entry->siteId,
        'typeId' => $this->entry->typeId,
        'title' => 'Retitled',
        'slug' => 'retitled-slug',
        'enabled' => '1',
        'postDate' => ['date' => '2027-03-04', 'time' => '09:30'],
    ])->assertRedirect();

    $entry = Entry::find()->id($this->entry->id)->status(null)->one();

    expect($entry->title)->toBe('Retitled')
        ->and($entry->slug)->toBe('retitled-slug')
        ->and($entry->postDate->format('Y-m-d'))->toBe('2027-03-04');
});

it('offers a Create a draft button on a canonical entry', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('editorActions.buttons', function (Collection $actions) {
                $create = $actions->firstWhere('label', 'Create a draft');

                return $create !== null
                    && str_contains((string) $create['actionUrl'], 'elements/save-draft')
                    && ($create['params']['dropProvisional'] ?? null) === 1
                    && is_string($create['redirect']);
            })
            ->etc()
        );
});

it('offers the alternate save actions beside Save', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('editorActions.menu', function (Collection $actions) {
                $labels = $actions->pluck('label');

                return $labels->contains('Save and continue editing')
                    && $labels->contains('Save and add another')
                    && $actions->contains(fn (array $action): bool => str_contains(
                        (string) ($action['actionUrl'] ?? ''),
                        'elements/duplicate',
                    ));
            })
            ->etc()
        );
});

it('renders a named draft in the Inertia editor', function () {
    $draft = app(Drafts::class)->createDraft($this->entry, auth()->id(), name: 'Working Draft');

    get(cp_url(sprintf(
        'entries/news/%d-%s?draftId=%d',
        $this->entry->id,
        $this->entry->slug,
        $draft->draftId,
    )))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('elements/Edit')
            ->where('draftId', $draft->draftId)
            ->where('isProvisionalDraft', false)
            ->where('readOnly', false)
            ->where('editorActions.primary.label', 'Save draft')
            ->where('editorActions.primary.actionUrl', Url::actionUrl('elements/save-draft'))
            ->where('editorActions.buttons', fn (Collection $actions) => $actions
                ->pluck('label')->contains('Apply draft'))
            ->etc()
        );
});

it('renders a revision read-only in the Inertia editor', function () {
    $revision = Elements::getElementById(
        app(Revisions::class)->createRevision($this->entry, auth()->id(), 'Revision notes'),
    );

    get(cp_url(sprintf(
        'entries/news/%d-%s?revisionId=%d',
        $this->entry->id,
        $this->entry->slug,
        $revision->revisionId,
    )))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('elements/Edit')
            ->where('readOnly', true)
            ->where('activityTimelineUrl', fn (?string $url): bool => is_string($url)
                && str_contains($url, 'elements/activity'))
            ->where('canAutosave', false)
            ->where('notice', fn (?string $notice): bool => is_string($notice)
                && str_contains($notice, 'viewing a revision'))
            ->where('editorActions.buttons', fn (Collection $actions) => $actions
                ->pluck('label')->contains('Revert content from this revision'))
            ->etc()
        );
});

it('keeps the return URL when reverting to a revision', function () {
    $revision = Elements::getElementById(
        app(Revisions::class)->createRevision($this->entry, auth()->id(), 'Revision notes'),
    );
    $returnUrl = Crypt::encrypt(cp_url('content/entries/news', ['sort' => 'title']));

    $revert = get(cp_url(sprintf('entries/news/%d-%s', $this->entry->id, $this->entry->slug), [
        'revisionId' => $revision->revisionId,
        'returnUrl' => $returnUrl,
    ]))->inertiaProps('editorActions.buttons');
    $revert = collect($revert)->firstWhere('label', 'Revert content from this revision');
    app()->forgetScopedInstances();

    $location = post($revert['actionUrl'], [...$revert['params'], 'redirect' => $revert['redirect']])
        ->assertRedirect()
        ->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith($this->entry->getCpEditUrl())
        ->and($query['returnUrl'])->toBe($returnUrl);
});

it('lists drafts and revisions in the context menu', function () {
    app(Drafts::class)->createDraft($this->entry, auth()->id(), name: 'Working Draft');
    app(Revisions::class)->createRevision($this->entry, auth()->id(), 'Revision notes');

    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('contextMenu.items', function (Collection $items) {
                $labels = $items->pluck('label');

                return $labels->contains('Current')
                    && $labels->contains('Drafts')
                    && $labels->contains('Working Draft')
                    && $items->contains(fn (array $item): bool => ($item['selected'] ?? false) === true);
            })
            ->etc()
        );
});

it('ends the breadcrumbs with a revision switcher instead of naming the draft in the chip', function () {
    $draft = app(Drafts::class)->createDraft($this->entry, auth()->id(), name: 'Working Draft');

    get(cp_url(sprintf('entries/news/%d-%s?draftId=%d', $this->entry->id, $this->entry->slug, $draft->draftId)))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('crumbs', function (Collection $crumbs) {
                $chip = $crumbs->get($crumbs->count() - 2);
                $revisionCrumb = $crumbs->last();
                $drafts = collect($revisionCrumb['items'])->firstWhere('heading', 'Drafts');

                return ! str_contains($chip['html'], 'Working Draft')
                    && str_contains($chip['html'], '<a ')
                    && $revisionCrumb['label'] === 'Working Draft'
                    && $revisionCrumb['items'][0]['label'] === 'Current'
                    && $drafts['items'][0]['label'] === 'Working Draft'
                    && $drafts['items'][0]['selected'] === true
                    && str_starts_with($drafts['items'][0]['description'], 'Saved ');
            })
            ->etc()
        );
});

it('lists the section switcher’s options when the user can’t edit every section', function () {
    // Sorts first, so the user's sections don't start at the first position.
    Section::factory()->withEntryTypes($this->entryType)->create(['name' => 'Aardvarks', 'handle' => 'aardvarks']);
    $pages = Section::factory()->withEntryTypes($this->entryType)->create(['name' => 'Pages', 'handle' => 'pages']);
    Sections::refreshSections();

    actingAs(UserModel::factory()->withPermissions([
        'accessCp',
        "viewEntries:{$this->section->uid}",
        "viewPeerEntries:{$this->section->uid}",
        "viewEntries:$pages->uid",
    ])->createElement());
    // Console requests get every section as editable.
    (fn (): false => $this->isRunningInConsole = false)->call(app());

    $sectionCrumb = collect(get($this->entry->getCpEditUrl())->assertOk()->inertiaProps('crumbs'))
        ->firstWhere('label', $this->section->name);

    expect($sectionCrumb['items'])->toBeList()
        ->and(array_column($sectionCrumb['items'], 'label'))->toEqualCanonicalizing([$this->section->name, 'Pages']);
});

it('describes Current by the entry’s save time while a draft saved later is open', function () {
    // The entry has no revision from its own save time, and the draft is saved days after it.
    DB::table(Table::ELEMENTS)->where('id', $this->entry->id)->update(['dateUpdated' => now()->subDays(3)]);
    $draft = app(Drafts::class)->createDraft($this->entry, auth()->id(), name: 'Working Draft');
    $draft->title = 'Draft Title';
    Elements::saveElement($draft);
    $current = function (string $url): string {
        app()->forgetScopedInstances();

        return collect(get($url)->assertOk()->inertiaProps('contextMenu.items'))->firstWhere('label', 'Current')['description'];
    };

    expect($current(cp_url(sprintf('entries/news/%d-%s?draftId=%d', $this->entry->id, $this->entry->slug, $draft->draftId))))
        ->toBe($current($this->entry->getCpEditUrl()));
});

it('caps the context menu at ten revisions, listing every draft', function () {
    foreach (range(1, 12) as $i) {
        app(Drafts::class)->createDraft($this->entry, auth()->id(), name: "Draft $i");
        app(Revisions::class)->createRevision($this->entry, auth()->id(), "Revision $i", force: true);
    }

    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('contextMenu.items', function (Collection $items) {
                // The flat list is grouped by headings, so count the links
                // between each heading and whatever follows it.
                $group = function (string $heading) use ($items): Collection {
                    $start = $items->search(
                        fn (array $item): bool => ($item['label'] ?? null) === $heading,
                    );

                    return $items
                        ->slice($start + 1)
                        ->takeWhile(fn (array $item): bool => ($item['type'] ?? null) === 'link');
                };

                return $group('Drafts')->count() === 12
                    && $group('Recent Revisions')->count() === 10;
            })
            ->etc()
        );
});

it('links to every revision only when the context menu leaves some out', function (int $revisions, bool $linked) {
    foreach (range(1, $revisions) as $i) {
        app(Revisions::class)->createRevision($this->entry, auth()->id(), "Revision $i", force: true);
    }

    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('contextMenu.items', fn (Collection $items): bool => $items->pluck('label')->contains('View all revisions') === $linked)
            ->etc()
        );
})->with([
    'not when it lists them all' => [3, false],
    'when there are more than it lists' => [12, true],
]);

it('renders a provisional draft in the Inertia editor', function () {
    $draft = app(Drafts::class)->createDraft($this->entry, auth()->id(), provisional: true);

    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('elements/Edit')
            ->where('isProvisionalDraft', true)
            ->where('draftId', $draft->draftId)
            ->where('canonicalId', $this->entry->id)
            ->where('notice', 'Showing your unsaved changes.')
            ->where('applyDraftUrl', fn (string $url): bool => str_contains($url, 'elements/apply-draft'))
            ->where('sidebarUi.nodes', fn (Collection $nodes) => $nodes
                ->contains(fn (array $node): bool => ($node['control']['path'] ?? null) === ['slug']
                    && ($node['control']['props']['autoGenerate'] ?? null) === false))
            ->etc()
        );
});

it('autosaves against the shared draft action', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('autosaveUrl', fn (string $url): bool => str_contains($url, 'elements/save-draft'))
            ->where('discardDraftUrl', fn (string $url): bool => str_contains($url, 'elements/delete-draft'))
            ->where('canAutosave', true)
            ->where('isProvisionalDraft', false)
            ->where('draftId', null)
            ->etc()
        );
});

it('renders an unpublished draft as a create screen', function () {
    $draft = app(Entry::class);
    $draft->siteId = $this->entry->siteId;
    $draft->sectionId = $this->section->id;
    $draft->typeId = $this->entryType->id;
    $draft->title = 'Unpublished Draft';
    $draft->slug = 'unpublished-draft';
    $draft->setAuthorIds([auth()->id()]);

    app(Drafts::class)->saveElementAsDraft($draft, auth()->id(), markAsSaved: false);

    get($draft->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('elements/Edit')
            ->where('editorActions.primary.label', 'Create entry')
            ->where('editorActions.primary.actionUrl', null)
            ->where('contextMenu', null)
            ->etc()
        );
});

it('generates an unpublished draft’s slug from its title until the slug is customized', function (string $title, string $slug, bool $autoGenerate, string $language = 'en-US') {
    SiteModel::query()->whereKey($this->entry->siteId)->update(['language' => $language]);
    app(Sites::class)->refreshSites();

    $draft = app(Entry::class);
    $draft->siteId = $this->entry->siteId;
    $draft->sectionId = $this->section->id;
    $draft->typeId = $this->entryType->id;
    $draft->title = $title;
    $draft->slug = $slug;
    $draft->setAuthorIds([auth()->id()]);

    app(Drafts::class)->saveElementAsDraft($draft, auth()->id(), markAsSaved: false);

    get($draft->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('sidebarUi.nodes', fn (Collection $nodes) => $nodes
                ->contains(fn (array $node): bool => ($node['control']['path'] ?? null) === ['slug']
                    && ($node['control']['props']['autoGenerate'] ?? true) === $autoGenerate))
            ->etc()
        );
})->with([
    'slug generated from the title' => ['Unpublished Draft', 'unpublished-draft', true],
    'custom slug' => ['Unpublished Draft', 'custom-slug', false],
    'custom slug ending in a number' => ['Unpublished Draft', 'unpublished-draft-2026', false],
    // The Slug field lowercases “I” to “i”, not to the Turkish “ı”.
    'slug generated from the title on a Turkish site' => ['Istanbul', 'istanbul', true, 'tr'],
    'slug generated from a title with an unclosed “<”' => ['I <3 Craft', 'i-3-craft', true],
    'slug generated from a title with a letter outside the BMP' => ['foo𐐷bar', 'foo-bar', true],
    // Saving shortens the slug to fit the URI column.
    'slug generated from a long title' => [str_repeat('word ', 51), str_repeat('word-', 50).'word', true],
]);

it('keeps generating an unpublished draft’s slug after saving it makes the slug unique', function () {
    // The factory doesn't set URIs.
    Elements::saveElement($this->entry);
    expect($this->entry->uri)->toBe('news/current-title');

    $draft = app(Entry::class);
    $draft->siteId = $this->entry->siteId;
    $draft->sectionId = $this->section->id;
    $draft->typeId = $this->entryType->id;
    $draft->title = $this->entry->title;
    $draft->slug = $this->entry->slug;
    $draft->setAuthorIds([auth()->id()]);

    app(Drafts::class)->saveElementAsDraft($draft, auth()->id(), markAsSaved: false);

    expect($draft->slug)->toBe("{$this->entry->slug}-2");

    get($draft->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('sidebarUi.nodes', fn (Collection $nodes) => $nodes
                ->contains(fn (array $node): bool => ($node['control']['path'] ?? null) === ['slug']
                    && ! array_key_exists('autoGenerate', $node['control']['props'])))
            ->etc()
        );
});

it('saves an unpublished draft as a draft when the user cannot create the entry', function () {
    $user = UserModel::factory()->withPermissions([
        'accessCp',
        "viewEntries:{$this->section->uid}",
        "createEntries:{$this->section->uid}",
    ])->createElement();
    actingAs($user);

    $draft = app(Entry::class);
    $draft->siteId = $this->entry->siteId;
    $draft->sectionId = $this->section->id;
    $draft->typeId = $this->entryType->id;
    $draft->title = 'Unpublished Draft';
    $draft->slug = 'unpublished-draft';
    $draft->setAuthorIds([$user->id]);

    app(Drafts::class)->saveElementAsDraft($draft, $user->id, markAsSaved: false);

    get($draft->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('elements/Edit')
            ->where('editorActions.primary.label', 'Save draft')
            ->where('editorActions.primary.actionUrl', Url::actionUrl('elements/save-draft'))
            ->etc()
        );
});

it('creates a workflow entry as a draft before offering review', function () {
    $workflow = Workflow::query()->create([
        'name' => 'Editorial workflow',
        'uid' => Str::uuid7()->toString(),
    ]);
    $this->section->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();
    $draft = app(Entry::class);
    $draft->siteId = $this->entry->siteId;
    $draft->sectionId = $this->section->id;
    $draft->typeId = $this->entryType->id;
    $draft->title = 'Unpublished Draft';
    $draft->slug = 'unpublished-draft';
    $draft->setAuthorIds([auth()->id()]);

    app(Drafts::class)->saveElementAsDraft($draft, auth()->id(), markAsSaved: false);

    get(Url::urlWithParams($draft->getCpEditUrl(), ['fresh' => 1]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('elements/Edit')
            ->where('editorActions.primary.label', 'Create entry')
            ->where('editorActions.primary.panelId', null)
            ->where('editorActions.primary.actionUrl', fn (string $url): bool => str_contains($url, 'elements/save-draft'))
            ->where('editorActions.primary.params.dropProvisional', 1)
            ->where('editorActions.primary.params.workflowSave', 1)
            ->where('workflow.current.canSubmit', false)
            ->where('editorActions.menu', function (Collection $actions) {
                $save = $actions->firstWhere('label', 'Save draft');
                $duplicate = $actions->firstWhere('label', 'Save as a new entry');

                return $save !== null
                    && str_contains($save['actionUrl'], 'elements/save-draft')
                    && $save['params']['workflowSave'] === 1
                    && $save['shortcut'] === true
                    && $duplicate !== null
                    && str_contains($duplicate['actionUrl'], 'elements/duplicate')
                    && $duplicate['params']['asUnpublishedDraft'] === 1;
            })
            ->etc()
        );
});

it('offers canonical creation for a disabled workflow entry', function () {
    $workflow = Workflow::query()->create([
        'name' => 'Editorial workflow',
        'uid' => Str::uuid7()->toString(),
    ]);
    $this->section->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();
    $draft = app(Entry::class);
    $draft->siteId = $this->entry->siteId;
    $draft->sectionId = $this->section->id;
    $draft->typeId = $this->entryType->id;
    $draft->title = 'Disabled Entry';
    $draft->slug = 'disabled-entry';
    $draft->enabled = false;
    $draft->setAuthorIds([auth()->id()]);

    app(Drafts::class)->saveElementAsDraft($draft, auth()->id(), markAsSaved: false);

    get(Url::urlWithParams($draft->getCpEditUrl(), ['fresh' => 1]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('elements/Edit')
            ->where('editorActions.primary.label', 'Create entry')
            ->where('editorActions.primary.actionUrl', null)
            ->where('editorActions.primary.panelId', null)
            ->where('workflow.current.canSubmit', false)
            ->etc()
        );
});

it('offers review instead of canonical save actions for an unpublished workflow draft', function () {
    $workflow = Workflow::query()->create([
        'name' => 'Editorial workflow',
        'uid' => Str::uuid7()->toString(),
        'stages' => [[
            'uid' => Str::uuid7()->toString(),
            'name' => 'Automatic Approval',
            'type' => AutomaticApprovalStage::class,
            'settings' => [],
        ]],
    ]);
    $this->section->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();
    $draft = app(Entry::class);
    $draft->siteId = $this->entry->siteId;
    $draft->sectionId = $this->section->id;
    $draft->typeId = $this->entryType->id;
    $draft->title = 'Unpublished Draft';
    $draft->slug = 'unpublished-draft';
    $draft->setAuthorIds([auth()->id()]);

    app(Drafts::class)->saveElementAsDraft($draft, auth()->id());

    get($draft->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('elements/Edit')
            ->where('editorActions.primary.label', 'Request review')
            ->where('editorActions.primary.panelId', 'workflow')
            ->where('editorActions.primary.actionUrl', fn (string $url): bool => str_contains($url, 'elements/save-draft'))
            ->where('editorActions.primary.params.workflowSave', 1)
            ->where('workflow.current.canSubmit', true)
            ->where('editorActions.menu', function (Collection $actions) {
                $save = $actions->firstWhere('label', 'Save draft');
                $duplicate = $actions->firstWhere('label', 'Save as a new entry');

                return $save !== null
                    && str_contains($save['actionUrl'], 'elements/save-draft')
                    && $save['params']['workflowSave'] === 1
                    && $save['shortcut'] === true
                    && $duplicate !== null
                    && str_contains($duplicate['actionUrl'], 'elements/duplicate')
                    && $duplicate['params']['asUnpublishedDraft'] === 1;
            })
            ->where('editorActions.buttons', function (Collection $actions) {
                $apply = $actions->firstWhere('label', 'Apply draft');

                return $apply !== null
                    && $apply['disabled'] === true
                    && $apply['disabledReason'] === 'This draft must be approved before it can be applied.';
            })
            ->etc()
        );

    app(Workflows::class)->submitForReview($draft);

    get($draft->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('editorActions.primary.label', 'Save draft')
            ->where('editorActions.primary.panelId', null)
            ->where('editorActions.primary.actionUrl', fn (string $url): bool => str_contains($url, 'elements/save-draft'))
            ->where('editorActions.primary.params.workflowSave', 1)
            ->where('workflow.current.canSubmit', false)
            ->where('editorActions.buttons', function (Collection $actions) {
                $apply = $actions->firstWhere('label', 'Apply draft');

                return $apply !== null && $apply['disabled'] === false;
            })
            ->etc()
        );
});

it('saves a released draft that can be submitted for review instead of opening the workflow panel', function () {
    $workflow = Workflow::query()->create([
        'name' => 'Editorial workflow',
        'uid' => Str::uuid7()->toString(),
        'stages' => [[
            'uid' => Str::uuid7()->toString(),
            'name' => 'Automatic Approval',
            'type' => AutomaticApprovalStage::class,
            'settings' => [],
        ]],
    ]);
    $this->section->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();
    $draft = app(Entry::class);
    $draft->siteId = $this->entry->siteId;
    $draft->sectionId = $this->section->id;
    $draft->typeId = $this->entryType->id;
    $draft->title = 'Released draft';
    $draft->slug = 'released-draft';
    $draft->setAuthorIds([auth()->id()]);
    app(Drafts::class)->saveElementAsDraft($draft, auth()->id());
    $release = app(Releases::class)->create('Launch', null, auth()->user());
    $release->items()->create(['draftId' => $draft->draftId, 'canonicalId' => $draft->getCanonicalId()]);

    get($draft->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('release.id', $release->id)
            ->where('release.blockers', ['The draft must complete its approval workflow before it can be added or published.'])
            ->where('workflow.current.canSubmit', true)
            ->where('editorActions.primary.label', 'Save draft')
            ->where('editorActions.primary.panelId', null)
            ->etc()
        );
});

it('reports whether a released draft blocks its release', function () {
    $draft = app(Drafts::class)->createDraft($this->entry, auth()->id(), name: 'Working Draft');
    app(Releases::class)->attach(app(Releases::class)->create('Launch', null, auth()->user()), $draft, auth()->user());

    get($draft->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('release.blockers', [])->etc());

    $draft->title = '';
    expect(Elements::saveElement($draft))->toBeTrue();

    get($draft->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('release.blockers', ['The Title field is required.'])->etc());
});

it('keeps draft actions visible and disables applying until workflow approval', function () {
    $workflow = Workflow::query()->create([
        'name' => 'Editorial workflow',
        'uid' => Str::uuid7()->toString(),
    ]);
    $this->section->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();
    $draft = app(Drafts::class)->createDraft($this->entry, auth()->id(), name: 'Working Draft');

    get($draft->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('editorActions.primary.label', 'Save draft')
            ->where('workflow.convertedToDraft', false)
            ->where('editorActions.menu', function (Collection $actions) {
                $save = $actions->firstWhere('label', 'Save and continue editing');

                return $save !== null
                    && str_contains($save['actionUrl'], 'elements/save-draft')
                    && $save['params']['workflowSave'] === 1;
            })
            ->where('editorActions.buttons', function (Collection $actions) {
                $apply = $actions->firstWhere('label', 'Apply draft');

                return $apply !== null
                    && $apply['disabled'] === true
                    && $apply['disabledReason'] === 'This draft must be approved before it can be applied.';
            })
            ->etc()
        );
});

it('links reviewers from the canonical entry to drafts awaiting their review', function () {
    Edition::set(Edition::Pro);
    $author = User::findOne();
    $reviewer = UserModel::factory()->admin()->createElement(['fullName' => 'Ada Reviewer']);
    $reviewerGroup = UserGroup::factory()->create();
    $reviewerGroup->users()->sync([$reviewer->id]);
    $workflow = Workflow::query()->create([
        'name' => 'Editorial workflow',
        'uid' => Str::uuid7()->toString(),
        'stages' => [[
            'uid' => Str::uuid7()->toString(),
            'name' => 'Editorial review',
            'type' => UserReviewStage::class,
            'settings' => [
                'approvalsRequired' => 1,
                'userGroups' => [$reviewerGroup->uid],
            ],
        ]],
    ]);
    $this->section->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();
    $draft = app(Drafts::class)->createDraft($this->entry, $author->id, name: 'Homepage refresh');
    app(Drafts::class)->createDraft($this->entry, $author->id, name: 'Not submitted');
    $withdrawn = app(Drafts::class)->createDraft($this->entry, $author->id, name: 'Withdrawn');
    actingAs($author);
    app(Workflows::class)->submitForReview($draft);
    $withdrawnRun = app(Workflows::class)->submitForReview($withdrawn);
    app(Workflows::class)->prepareForEditing($withdrawn, $withdrawnRun->id);
    actingAs($reviewer);

    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('workflow.draftReviews', 1)
            ->where('workflow.draftReviews.0.name', 'Homepage refresh')
            ->where('workflow.draftReviews.0.requester', $author->name)
            ->where('workflow.draftReviews.0.stage', 'Editorial review')
            ->where('workflow.draftReviews.0.statusLabel', 'Awaiting approval')
            ->where('workflow.draftReviews.0.url', fn (string $url): bool => str_contains($url, 'draftId='.$draft->draftId)
                && str_ends_with($url, '#workflow'))
            ->etc()
        );
});

it('uses the standard draft publishing controls below Craft Pro', function () {
    $workflow = Workflow::query()->create([
        'name' => 'Editorial workflow',
        'uid' => Str::uuid7()->toString(),
    ]);
    $this->section->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();
    $draft = app(Drafts::class)->createDraft($this->entry, auth()->id(), name: 'Working Draft');
    Edition::set(Edition::Team);

    get($draft->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('workflow.current', null)
            ->where('editorActions.menu', fn (Collection $actions) => $actions->isNotEmpty())
            ->where('editorActions.buttons', fn (Collection $actions) => $actions
                ->pluck('label')->contains('Apply draft'))
            ->etc()
        );
});

it('exposes the action menu as behavior descriptors', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('actionMenu', function (Collection $items) {
                $labels = $items->pluck('label');
                $behaviors = $items->pluck('behavior.type');

                return $labels->contains('Validate entry')
                    && $labels->contains('Copy entry')
                    && $labels->contains('Entry type settings')
                    && $labels->contains('Section settings')
                    && $behaviors->contains('submit')
                    && $behaviors->contains('copy')
                    && $behaviors->contains('slideout');
            })
            ->etc()
        );
});

it('routes deletion through the deletion-blockers flow', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('actionMenu', function (Collection $items) {
                $delete = $items->first(fn (array $item): bool => ($item['behavior']['type'] ?? null) === 'delete');

                return $delete !== null
                    && ($delete['destructive'] ?? false) === true
                    && $delete['behavior']['elementId'] === $this->entry->id
                    && is_string($delete['behavior']['confirm'])
                    && is_string($delete['behavior']['redirect']);
            })
            ->etc()
        );
});

it('omits the Edit action and never offers it on the edit screen', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('actionMenu', fn (Collection $items) => $items
                ->pluck('label')
                ->doesntContain(fn (string $label): bool => str_starts_with($label, 'Edit ')))
            ->etc()
        );
});

it('drops the View action for revisions, which have no editable URL context', function () {
    $revision = Elements::getElementById(
        app(Revisions::class)->createRevision($this->entry, auth()->id(), 'Revision notes'),
    );

    get(cp_url(sprintf(
        'entries/news/%d-%s?revisionId=%d',
        $this->entry->id,
        $this->entry->slug,
        $revision->revisionId,
    )))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('actionMenu', fn (Collection $items) => $items
                ->pluck('label')->doesntContain('Validate entry'))
            ->etc()
        );
});

it('links preview targets straight at the element when it is live', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('previewTargets', fn (Collection $targets): bool => $targets->isNotEmpty()
                && $targets->every(fn (array $target): bool => ! str_contains((string) $target['url'], 'preview/create-token')))
            ->etc()
        );
});

it('links preview targets through a token when the element is not public', function () {
    $draft = app(Drafts::class)->createDraft($this->entry, auth()->id(), name: 'Working Draft');

    get(cp_url(sprintf(
        'entries/news/%d-%s?draftId=%d',
        $this->entry->id,
        $this->entry->slug,
        $draft->draftId,
    )))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('previewTargets', fn (Collection $targets): bool => $targets->isNotEmpty()
                && $targets->every(fn (array $target): bool => str_contains((string) $target['url'], 'preview/create-token')
                    && str_contains((string) $target['url'], 'redirect=')))
            ->etc()
        );
});

it('gives Live Preview untokenized targets and the token the View links share', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('preview.targets.0.label', 'Primary entry page')
            ->where('preview.targets.0.url', $this->entry->getUrl())
            ->where('preview.targets.0.refresh', true)
            ->where('preview.tokenParams.canonicalId', $this->entry->id)
            ->where('preview.token', fn (string $token): bool => strlen($token) === 32)
            ->etc()
        );
});

it('gives revisions Live Preview', function () {
    $revision = Elements::getElementById(
        app(Revisions::class)->createRevision($this->entry, auth()->id()),
    );

    get(cp_url(sprintf(
        'entries/news/%d-%s?revisionId=%d',
        $this->entry->id,
        $this->entry->slug,
        $revision->revisionId,
    )))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('preview.tokenParams.revisionId', $revision->revisionId)
            ->etc()
        );
});

it('polls for activity against the canonical element', function () {
    get($this->entry->getCpEditUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('activityUrl', fn (?string $url): bool => is_string($url)
                && str_contains($url, 'elements/recent-activity'))
            ->where('updatedTimestamps', fn (Collection $stamps): bool => $stamps->has('element')
                && $stamps->has('canonical'))
            ->where('elementDisplayName', 'entry')
            ->etc()
        );
});

it('does not poll for activity on a revision', function () {
    $revision = Elements::getElementById(
        app(Revisions::class)->createRevision($this->entry, auth()->id(), 'Revision notes'),
    );

    get(cp_url(sprintf(
        'entries/news/%d-%s?revisionId=%d',
        $this->entry->id,
        $this->entry->slug,
        $revision->revisionId,
    )))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('activityUrl', null)
            ->etc()
        );
});
