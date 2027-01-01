<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Enums\ElementActivityType;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Http\Controllers\Elements\ElementRevisionsController;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\Fluent\AssertableJson;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function () {
    actingAs(User::findOne());

    $this->entryType = EntryType::factory()->create();
    $this->section = Section::factory()->withEntryTypes($this->entryType)->create([
        'handle' => 'blog',
        'enableVersioning' => true,
    ]);
});

dataset('elementRevisionRoutes', [
    'generic revisions route' => [
        fn (Entry $entry) => action([ElementRevisionsController::class, 'index'], [
            'id' => $entry->id,
            'slug' => "-$entry->slug",
        ]),
    ],
    'entries revisions route' => [
        fn (Entry $entry) => cp_url(sprintf(
            'entries/%s/%d-%s/revisions',
            $entry->getSection()->handle,
            $entry->id,
            $entry->slug,
        )),
    ],
    'content revisions route' => [
        fn (Entry $entry) => cp_url(sprintf(
            '%s/%d-%s/revisions',
            $entry->getSection()->getCpIndexUri(),
            $entry->id,
            $entry->slug,
        )),
    ],
]);

describe('index', function () {
    it('requires login for each control panel revisions route', function (Closure $route) {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'My Entry',
                'slug' => 'my-entry',
            ]);

        Auth::logout();

        get($route($entry))->assertRedirectContains('login');
    })->with('elementRevisionRoutes');

    it('renders the revisions screen for each control panel revisions route', function (Closure $route) {
        $timestamp = now()->startOfMinute();
        Date::setTestNow($timestamp);

        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Current Title',
                'slug' => 'current-title',
            ]);

        app(Revisions::class)->createRevision($entry, auth()->id(), 'Initial notes');

        Date::setTestNow($timestamp->copy()->addMinutes(5));

        $entry->title = 'Updated Title';
        Elements::saveElement($entry);

        Date::setTestNow();

        get($route($entry))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('title', 'Revisions for “Updated Title”')
                ->where('ui.nodes.0.props.rows.0.revision.label', 'Revision 1')
                ->where('ui.nodes.0.props.rows.0.notes', 'Initial notes')
                ->where('ui.nodes.0.props.rows.0.creator.html', fn (string $html) => str_contains($html, 'craft-chip'))
                ->where('ui.nodes.0.props.pagination.total', 1));
    })->with('elementRevisionRoutes');

    it('renders the revisions screen from the revisions URLs of an entry without a slug', function (Closure $url) {
        $entryType = EntryType::factory()->create([
            'hasTitleField' => false,
            'titleFormat' => null,
            'showSlugField' => false,
        ]);
        $section = Section::factory()->withEntryTypes($entryType)->create([
            'handle' => 'untitled',
            'enableVersioning' => true,
        ]);

        $entry = app(Entry::class);
        $entry->siteId = Sites::getPrimarySite()->id;
        $entry->sectionId = $section->id;
        $entry->typeId = $entryType->id;
        $entry->setAuthorIds([auth()->id()]);
        Elements::saveElement($entry);

        expect($entry->slug)->toBeNull();

        app(Revisions::class)->createRevision($entry, auth()->id());

        get($url($entry))->assertOk();
    })->with([
        'entry revisions URL' => [fn (Entry $entry) => $entry->getCpRevisionsUrl()],
        'generic revisions URL' => [ElementHelper::elementRevisionsUrl(...)],
    ]);

    it('pages through revisions', function () {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Paged',
                'slug' => 'paged',
            ]);

        foreach (range(1, 4) as $i) {
            Date::setTestNow(now()->addMinutes($i));
            $entry->title = "Version $i";
            Elements::saveElement($entry);
        }

        Date::setTestNow();

        get(cp_url("revisions/$entry->id-$entry->slug").'?per_page=2')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('ui.nodes.0.props.rows', 2)
                ->where('ui.nodes.0.props.pagination.total', 4)
                ->where('ui.nodes.0.props.pagination.last_page', 2));
    });

    it('marks each revision’s date with the formatting locale’s language', function () {
        Cms::config()->timezone('UTC');
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement(['title' => 'Dated', 'slug' => 'dated']);
        $entry->title = 'Dated again';
        Elements::saveElement($entry);

        // Greek writes “π.μ.” or “μ.μ.” in every short date and time
        I18N::withLocale('en-US', 'el-GR', fn () => get(cp_url("revisions/$entry->id-$entry->slug"))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('ui.nodes.0.props.rows.0.dateCreated.html', fn (string $html): bool => (bool) preg_match(
                    '/^<time datetime="[^"]+"><span lang="el-GR">[^<]+\x{202F}[πμ]\.μ\.<\/span> UTC<\/time>$/u',
                    $html,
                ))));
    });

    it('returns 400 when the element type does not support revisions', function () {
        $entryType = EntryType::factory()->create();
        $section = Section::factory()->withEntryTypes($entryType)->create([
            'handle' => 'plain',
            'enableVersioning' => false,
        ]);

        $entry = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($entryType)
            ->createElement([
                'title' => 'Plain Entry',
                'slug' => 'plain-entry',
            ]);

        get(cp_url("revisions/$entry->id-$entry->slug"))->assertBadRequest();
    });

    it('returns 400 for unpublished drafts', function () {
        $draft = app(Entry::class);
        $draft->siteId = Sites::getPrimarySite()->id;
        $draft->sectionId = $this->section->id;
        $draft->typeId = $this->entryType->id;
        $draft->title = 'Unpublished Draft';
        $draft->slug = 'unpublished-draft';
        $draft->setAuthorIds([auth()->id()]);

        app(Drafts::class)->saveElementAsDraft($draft, auth()->id(), markAsSaved: false);

        get(cp_url("revisions/$draft->id-$draft->slug"))->assertBadRequest();
    });
});

describe('revert', function () {
    it('requires login', function () {
        Auth::logout();

        postJson(action([ElementRevisionsController::class, 'revert']))->assertUnauthorized();
    });

    it('returns 400 when no revision is identified by the request', function () {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);

        postJson(action([ElementRevisionsController::class, 'revert']), [
            'elementType' => Entry::class,
            'elementId' => $entry->id,
            'siteId' => $entry->siteId,
        ])->assertBadRequest();
    });

    it('forbids reverting a revision when the user cannot save the canonical element', function () {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Canonical Title',
                'slug' => 'canonical-title',
            ]);
        /** @var Entry $revision */
        $revision = Elements::getElementById(app(Revisions::class)->createRevision($entry, auth()->id()));

        $viewer = UserModel::factory()
            ->withPermissions([
                'accessCp',
                sprintf('editSite:%s', Sites::getPrimarySite()->uid),
                sprintf('viewEntries:%s', $this->section->uid),
            ])
            ->createElement();

        actingAs($viewer);

        postJson(action([ElementRevisionsController::class, 'revert']), [
            'elementType' => Entry::class,
            'revisionId' => $revision->revisionId,
            'siteId' => $revision->siteId,
        ])->assertForbidden();
    });

    it('doesn’t revert to a revision whose entry type the section no longer allows', function () {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Original Title',
                'slug' => 'original-title',
            ]);
        /** @var Entry $revision */
        $revision = Elements::getElementById(app(Revisions::class)->createRevision($entry, auth()->id()));

        $newEntryType = EntryType::factory()->create();
        $this->section->entryTypes()->attach($newEntryType->id, ['sortOrder' => 2]);
        $this->section->entryTypes()->detach($this->entryType->id);
        EntryTypes::refreshEntryTypes();
        Sections::refreshSections();

        $entry = Entry::find()->id($entry->id)->status(null)->one();
        $entry->setTypeId($newEntryType->id);
        $entry->title = 'Updated Title';
        Elements::saveElement($entry);

        from($revision->getCpEditUrl())
            ->post(action([ElementRevisionsController::class, 'revert']), [
                'elementType' => Entry::class,
                'revisionId' => $revision->revisionId,
                'siteId' => $revision->siteId,
            ], ['X-Inertia' => 'true'])
            ->assertRedirect($revision->getCpEditUrl())
            ->assertCpMessage('error', t('This revision’s entry type is no longer available. You can still view it, but not revert to it.'));

        get($revision->getCpEditUrl())->assertOk();

        $canonical = Entry::find()->id($entry->id)->status(null)->one();

        expect($canonical->typeId)->toBe($newEntryType->id)
            ->and($canonical->title)->toBe('Updated Title');
    });

    it('doesn’t let a nested entry be reverted into a live owner the user can’t save', function () {
        $blockType = EntryType::factory()->create(['handle' => 'block', 'hasTitleField' => true]);
        $matrixField = Field::factory()->create([
            'handle' => 'blocks',
            'type' => Matrix::class,
            'settings' => ['entryTypes' => [$blockType->id]],
        ]);
        $ownerType = EntryType::factory()->withField($matrixField)->create(['handle' => 'owner']);
        $section = Section::factory()->withEntryTypes($ownerType)->create(['handle' => 'owners', 'enableVersioning' => true]);
        $otherSection = Section::factory()->withEntryTypes($ownerType)->create(['handle' => 'others', 'enableVersioning' => true]);
        $owner = EntryModel::factory()->forSection($section)->forEntryType($ownerType)->createElement(['title' => 'Owner']);
        $otherOwner = EntryModel::factory()->forSection($otherSection)->forEntryType($ownerType)->createElement(['title' => 'Other Owner']);
        EntryTypes::refreshEntryTypes();
        Fields::invalidateCaches();

        // The nested entry starts out in the other owner
        /** @var Entry $otherOwner */
        $otherOwner = Entry::find()->id($otherOwner->id)->status(null)->one();
        $blockUid = Str::uuid()->toString();
        $otherOwner->setFieldValueFromRequest('blocks', [
            'entries' => ["uid:$blockUid" => ['type' => 'block', 'title' => 'Block', 'enabled' => true]],
            'sortOrder' => [$blockUid],
        ]);
        expect(Elements::saveElement($otherOwner))->toBeTrue();
        /** @var Entry $block */
        $block = Entry::find()->fieldId($matrixField->id)->ownerId($otherOwner->id)->status(null)->one();
        /** @var Entry $revision */
        $revisionId = app(Revisions::class)->createRevision($block, auth()->id());

        // Revisions saved with their owner belong to the owner's revision, which reverting doesn't check.
        // This one belongs to the live owner, which is what the revision check is for.
        DB::table(Table::ENTRIES)->where('id', $revisionId)->update(['primaryOwnerId' => $otherOwner->id]);
        DB::table(Table::ELEMENTS_OWNERS)->where('elementId', $revisionId)->update(['ownerId' => $otherOwner->id]);
        $revision = Elements::getElementById($revisionId);
        expect($revision->getPrimaryOwnerId())->toBe($otherOwner->id);

        // Then it moves to the owner the editor can save
        DB::table(Table::ENTRIES)->where('id', $block->id)->update(['primaryOwnerId' => $owner->id]);
        DB::table(Table::ELEMENTS_OWNERS)->where('elementId', $block->id)->update(['ownerId' => $owner->id]);

        $admin = auth()->user();
        $editor = UserModel::factory()
            ->withPermissions([
                'accessCp',
                sprintf('editSite:%s', Sites::getPrimarySite()->uid),
                sprintf('viewEntries:%s', $section->uid),
                sprintf('viewPeerEntries:%s', $section->uid),
                sprintf('saveEntries:%s', $section->uid),
                sprintf('savePeerEntries:%s', $section->uid),
                sprintf('viewEntries:%s', $otherSection->uid),
                sprintf('viewPeerEntries:%s', $otherSection->uid),
            ])
            ->createElement();
        $movedBlock = Entry::find()->id($block->id)->status(null)->one();
        expect(Gate::forUser($editor)->check('save', $movedBlock))->toBeTrue()
            ->and(Gate::forUser($editor)->check('save', $otherOwner))->toBeFalse();

        $params = [
            'elementType' => Entry::class,
            'revisionId' => $revision->revisionId,
            'siteId' => $revision->siteId,
        ];

        actingAs($editor);
        postJson(action([ElementRevisionsController::class, 'revert']), $params)->assertForbidden();

        expect(Entry::find()->id($block->id)->status(null)->one()->getPrimaryOwnerId())->toBe($owner->id);

        // Someone who can save both owners can still revert it
        // (the route keeps its controller, and the request injected into it, from the request above)
        Route::getRoutes()->getByAction(ElementRevisionsController::class.'@revert')->flushController();
        app()->forgetScopedInstances();
        actingAs($admin);
        postJson(action([ElementRevisionsController::class, 'revert']), $params)->assertOk();
    });

    it('reverts a revision to its canonical element and tracks save activity', function () {
        $entry = EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($this->entryType)
            ->createElement([
                'title' => 'Original Title',
                'slug' => 'original-title',
            ]);
        /** @var Entry $revision */
        $revision = Elements::getElementById(app(Revisions::class)->createRevision($entry, auth()->id(), 'Initial notes'));

        $entry->title = 'Updated Title';
        $entry->slug = 'updated-title';
        Elements::saveElement($entry);

        postJson(action([ElementRevisionsController::class, 'revert']), [
            'elementType' => Entry::class,
            'revisionId' => $revision->revisionId,
            'siteId' => $revision->siteId,
        ])->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('message', t('{type} reverted to past revision.', ['type' => Entry::displayName()]))
                ->where('element.title', 'Original Title')
                ->where('element.slug', 'original-title')
                ->etc()
            );

        /** @var Entry $canonical */
        $canonical = Entry::find()
            ->id($entry->id)
            ->siteId($entry->siteId)
            ->status(null)
            ->one();

        $activity = DB::table(Table::ELEMENTACTIVITY)->first();

        expect($canonical->title)->toBe('Original Title')
            ->and($canonical->slug)->toBe('original-title')
            ->and($activity->elementId)->toBe($entry->id)
            ->and($activity->userId)->toBe(auth()->id())
            ->and($activity->draftId)->toBeNull()
            ->and($activity->type)->toBe(ElementActivityType::Save->value);
    });
});
