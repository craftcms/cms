<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Events\ElementRevertingToRevision;
use CraftCms\Cms\Element\Events\RevertedToRevision;
use CraftCms\Cms\Element\Events\RevisionCreated;
use CraftCms\Cms\Element\Events\RevisionCreating;
use CraftCms\Cms\Element\Models\Element as ElementModel;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Tests\TestClasses\Element\TestRevisionableElement;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->revisions = app(Revisions::class);

    actingAs(User::findOne());
});

it('can create a revision', function () {
    Event::fake([
        RevisionCreating::class,
        RevisionCreated::class,
    ]);

    Event::listen(RevisionCreating::class, fn () => true);
    Event::listen(RevisionCreated::class, fn () => true);

    Entry::factory()->create();
    $element = EntryElement::findOne();

    $revisionId = $this->revisions->createRevision(
        canonical: $element,
        notes: 'Some notes',
    );
    $revision = Elements::getElementById($revisionId);

    expect($revision)->toBeInstanceOf(EntryElement::class);
    expect($revision->getIsRevision())->toBeTrue();
    expect($revision->revisionNotes)->toBe('Some notes');

    Event::assertDispatchedOnce(RevisionCreating::class);
    Event::assertDispatchedOnce(RevisionCreated::class);
});

it('creates a revision of content that doesn’t pass its field rules', function () {
    $result = Entry::factory()
        ->withField('amount', Number::class, ['min' => 0])
        ->createElementWithFields(save: false);
    $result->element->setFieldValue('amount', -1);
    Elements::saveElement($result->element, runValidation: false);
    $element = EntryElement::find()->id($result->element->id)->one();

    $revision = Elements::getElementById($this->revisions->createRevision($element, force: true));

    expect($revision->getFieldValue('amount'))->toEqual(-1);
});

it('reuses the last revision when the element hasn’t changed since', function () {
    Entry::factory()->create();
    $element = EntryElement::findOne();

    $revisionId = $this->revisions->createRevision($element);

    expect($this->revisions->createRevision($element))->toBe($revisionId)
        ->and($this->revisions->createRevision($element, force: true))->not->toBe($revisionId);
});

it('can revert an element to a revision', function () {
    Event::fake([
        ElementRevertingToRevision::class,
        RevertedToRevision::class,
    ]);

    Event::listen(ElementRevertingToRevision::class, fn () => true);
    Event::listen(RevertedToRevision::class, fn () => true);

    Entry::factory()->create();
    $element = EntryElement::findOne();

    $revisionId = $this->revisions->createRevision(
        canonical: $element,
        notes: 'Some notes',
    );
    $revision = Elements::getElementById($revisionId);

    $element = $this->revisions->revertToRevision($revision, 1);

    expect($element->getIsRevision())->toBeFalse();

    Event::assertDispatchedOnce(ElementRevertingToRevision::class);
    Event::assertDispatchedOnce(RevertedToRevision::class);
});

it('merges author changes across sites when publishing a draft', function (string $change) {
    $site = Site::factory()->create();
    Sites::refreshSites();
    $section = Section::factory()->create([
        'maxAuthors' => 2,
        'enableVersioning' => true,
        'propagationMethod' => PropagationMethod::All,
    ]);
    SectionSiteSettings::factory()->create(['sectionId' => $section->id, 'siteId' => $site->id]);
    Sections::refreshSections();

    $entry = Entry::factory()->forSection($section)->createElement();
    [$first, $second] = UserModel::factory()->count(2)->admin()->create()->pluck('id')->all();
    $entry->setAuthorIds([$second, $first]);
    expect(Elements::saveElement($entry))->toBeTrue();
    $revisionId = $this->revisions->createRevision(EntryElement::findOne($entry->id), force: true);
    expect(Elements::getElementById($revisionId)->getAuthorIds())->toBe([$second, $first]);
    $revision = Elements::getElementById($revisionId);
    expect($revision->getCanonical()->getAuthorIds())->toBe([$second, $first]);

    $entry->setAuthorIds([auth()->id()]);
    expect(Elements::saveElement($entry))->toBeTrue();
    expect(EntryElement::findOne($entry->id)->getAuthorIds())->toBe([auth()->id()]);

    $this->travel(1)->second();
    $drafts = app(Drafts::class);
    $draft = $drafts->createDraft($entry, auth()->id());
    expect(Elements::getElementById($draft->id)->getAuthorIds())->toBe([auth()->id()]);

    if ($change === 'draft') {
        $draft->setAuthorIds([$first]);
        expect(Elements::saveElement($draft, propagate: false))->toBeTrue();
        expect(Elements::getElementById($draft->id, siteId: $site->id)->getAuthorIds())->toBe([$first]);
    }

    DB::transaction(function () use ($entry, $revision, $drafts, $draft, $second, $first, $site, $change) {
        if ($change === 'live') {
            $entry->setAuthorIds([$second, $first]);
            expect(Elements::saveElement($entry, propagate: false))->toBeTrue();
        } else {
            $this->revisions->revertToRevision($revision, auth()->id());
        }
        expect(EntryElement::findOne($entry->id)->getAuthorIds())->toBe([$second, $first]);

        $localizedDraft = Elements::getElementById($draft->id, siteId: $site->id);
        expect($localizedDraft->getAuthorIds())->toBe($change === 'draft' ? [$first] : [auth()->id()]);
        $drafts->applyDraft($localizedDraft);
    });
    expect(EntryElement::findOne($entry->id)->getAuthorIds())->toBe($change === 'draft' ? [$first] : [$second, $first]);
})->with(['revision', 'draft', 'live']);

it('keeps live authors when an old draft or revision lacks required authors', function (string $kind) {
    $section = Section::factory()->create(['minAuthors' => 1, 'enableVersioning' => true]);
    $entry = Entry::factory()->forSection($section)->createElement();
    $author = UserModel::factory()->admin()->createElement();
    $entry->setAuthor($author);
    expect(Elements::saveElement($entry))->toBeTrue();
    $this->travel(1)->second();
    $drafts = app(Drafts::class);
    $id = $kind === 'revision'
        ? $this->revisions->createRevision($entry, force: true)
        : $drafts->createDraft($entry, auth()->id())->id;
    DB::table(Table::ENTRIES_AUTHORS)->where('entryId', $id)->delete();
    expect(Elements::getElementById($id)->getAuthorIds())->toBe([]);
    $this->travel(1)->second();
    $entry->title = 'Updated title';
    expect(Elements::saveElement($entry))->toBeTrue();

    $element = Elements::getElementById($id);
    if ($kind === 'revision') {
        $this->revisions->revertToRevision($element, auth()->id());
    } else {
        if ($kind === 'publish') {
            $element->title = 'Draft title';
            expect($drafts->saveDraftForApplying($element, false, saveContent: true))->toBeTrue();
            expect($element->getAuthorIds())->toBe([$author->id]);
            expect(Elements::getElementById($id)->title)->toBe('Draft title');
            expect(Elements::getElementById($id)->isAttributeModified('authorIds'))->toBeFalse();
        }
        $drafts->applyDraft($element);
        if ($kind === 'publish') {
            expect(EntryElement::findOne($entry->id)->title)->toBe('Draft title');
        }
    }
    expect(EntryElement::findOne($entry->id)->getAuthorIds())->toBe([$author->id]);
})->with(['draft', 'publish', 'revision']);

it('publishes explicit author overrides on a draft with no authors', function (bool $overrideOnPublish, bool $siteOverride) {
    $section = Section::factory()->create(['minAuthors' => 0]);
    $entry = Entry::factory()->forSection($section)->createElement();
    $entry->setAuthorIds([auth()->id()]);
    expect(Elements::saveElement($entry))->toBeTrue();
    $drafts = app(Drafts::class);
    $this->travel(1)->second();
    $expected = $overrideOnPublish ? [UserModel::factory()->admin()->createElement()->id] : [];
    $attributes = $overrideOnPublish && ! $siteOverride ? ['authorId' => $expected[0]] : ['authorIds' => $expected];
    if ($siteOverride) {
        $attributes = ['siteAttributes' => [$entry->siteId => $attributes]];
    }
    $draft = $drafts->createDraft($entry, auth()->id(), newAttributes: $overrideOnPublish ? [] : $attributes);
    if ($overrideOnPublish) {
        DB::table(Table::ENTRIES_AUTHORS)->where('entryId', $draft->id)->delete();
    }
    $draft = Elements::getElementById($draft->id);
    expect($draft->getAuthorIds())->toBe([]);
    $drafts->applyDraft($draft, $overrideOnPublish ? $attributes : []);
    expect(EntryElement::findOne($entry->id)->getAuthorIds())->toBe($expected);
})->with(['override on creation' => false, 'override on publish' => true])
    ->with(['global' => false, 'site' => true]);

it('merges published authors into older drafts within the same transaction', function () {
    $entry = Entry::factory()->createElement();
    $entry->setAuthorIds([auth()->id()]);
    expect(Elements::saveElement($entry))->toBeTrue();
    $drafts = app(Drafts::class);
    $this->travel(1)->second();
    $older = $drafts->createDraft($entry, auth()->id());
    $draft = $drafts->createDraft($entry, auth()->id());
    $author = UserModel::factory()->admin()->createElement();
    $draft->setAuthor($author);
    expect(Elements::saveElement($draft))->toBeTrue();
    DB::transaction(function () use ($drafts, $draft, $older, $entry, $author) {
        $drafts->applyDraft(Elements::getElementById($draft->id));
        expect(EntryElement::findOne($entry->id)->getAuthorIds())->toBe([$author->id]);
        $drafts->applyDraft(Elements::getElementById($older->id));
    });
    expect(EntryElement::findOne($entry->id)->getAuthorIds())->toBe([$author->id]);
});

it('doesn’t revert an element while another process holds its lock', function () {
    Entry::factory()->createElement(['title' => 'Original title']);
    $element = EntryElement::findOne();
    $revision = Elements::getElementById($this->revisions->createRevision($element));
    $element->title = 'Changed title';
    Elements::saveElement($element);

    $lock = Cache::lock("element:$element->id", 15, 'other-process');
    expect($lock->get())->toBeTrue();

    try {
        expect(fn () => $this->revisions->revertToRevision($revision, 1))->toThrow(LockTimeoutException::class);
    } finally {
        $lock->release();
    }

    expect(EntryElement::find()->id($element->id)->one()->title)->toBe('Changed title');
});

it('saves revisions for any element type that has revisions', function () {
    Date::setTestNow('2026-10-01 12:00:00');
    $model = ElementModel::factory()->title('Original title')->create(['type' => TestRevisionableElement::class]);
    $element = TestRevisionableElement::find()->id($model->id)->one();

    Date::setTestNow('2026-10-01 13:00:00');
    $element->title = 'Updated title';
    expect(Elements::saveElement($element))->toBeTrue();

    $revisions = TestRevisionableElement::find()
        ->revisionOf($element)
        ->status(null)
        ->orderBy('num')
        ->all();

    expect($revisions)->toHaveCount(2)
        ->and($revisions[0]->title)->toBe('Original title')
        ->and($revisions[0]->revisionNotes)->toStartWith('Revision from ')
        ->and($revisions[1]->title)->toBe('Updated title');
});

it('doesn’t delete a revision another request created with the same number', function () {
    Entry::factory()->create();
    $element = EntryElement::findOne();
    $competitorId = null;

    // Another request takes the same number after this one's lock expired
    Event::listen(RevisionCreating::class, function () use ($element, &$competitorId) {
        Event::forget(RevisionCreating::class);
        Cache::lock('revision:'.$element->id)->forceRelease();
        $competitorId = $this->revisions->createRevision($element, force: true);
    });

    expect(fn () => $this->revisions->createRevision($element, force: true))->toThrow(QueryException::class)
        ->and(Elements::getElementById($competitorId))->not->toBeNull();
});
