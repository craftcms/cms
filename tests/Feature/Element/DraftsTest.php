<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementLocks;
use CraftCms\Cms\Element\Events\DraftApplied;
use CraftCms\Cms\Element\Events\DraftApplying;
use CraftCms\Cms\Element\Events\DraftCreated;
use CraftCms\Cms\Element\Events\DraftCreating;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\DependencyAwareCache\Events\TagsInvalidated;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->drafts = app(Drafts::class);
});

it('can get editable drafts', function (): void {
    Entry::factory()->create();

    $element = EntryElement::findOne();

    $this->drafts->createDraft($element, User::findOne()->id);

    expect($this->drafts->getEditableDrafts($element))->toBeEmpty();

    actingAs(User::find()->one());

    expect($this->drafts->getEditableDrafts($element))->not()->toBeEmpty();
});

it('can create a draft', function (): void {
    actingAs(User::findOne());

    Event::fake([
        DraftCreating::class,
        DraftCreated::class,
    ]);

    Event::listen(DraftCreating::class, fn () => true);
    Event::listen(DraftCreated::class, fn () => true);

    Entry::factory()->create();
    $element = EntryElement::findOne();

    expect($draft = $this->drafts->createDraft(
        canonical: $element,
        name: 'My draft',
        notes: 'Some notes',
    ))->toBeInstanceOf(ElementInterface::class);

    expect($draft->draftName)->toBe('My draft');
    expect($draft->draftNotes)->toBe('Some notes');

    Event::assertDispatchedOnce(DraftCreating::class);
    Event::assertDispatchedOnce(DraftCreated::class);
});

it('can generate unique draft names', function (): void {
    expect($this->drafts->generateDraftName(1))->toBe('Draft 1');

    DB::table(Table::DRAFTS)->insert([
        'canonicalId' => 1,
        'name' => 'Draft 1',
    ]);

    expect($this->drafts->generateDraftName(1))->toBe('Draft 2');
});

it('can save an element as draft', function (): void {
    Entry::factory()->create();
    $element = EntryElement::findOne();

    expect($element->getIsDraft())->toBeFalse();

    $this->drafts->saveElementAsDraft($element, User::find()->one()->id);

    expect($element->getIsDraft())->toBeTrue();
});

it('can apply a draft', function (): void {
    actingAs(User::findOne());

    Event::fake([
        DraftApplying::class,
        DraftApplied::class,
    ]);

    Event::listen(DraftApplying::class, fn () => true);
    Event::listen(DraftApplied::class, fn () => true);

    Entry::factory()->create();
    $element = EntryElement::findOne();

    $draft = $this->drafts->createDraft(
        canonical: $element,
        name: 'My draft',
        notes: 'Some notes',
    );

    expect(DB::table(Table::DRAFTS)->count())->toBe(1);

    $element = $this->drafts->applyDraft($draft);

    expect(DB::table(Table::DRAFTS)->count())->toBe(0);

    expect($element->revisionNotes)->toBe('Some notes');

    Event::assertDispatchedOnce(DraftApplying::class);
    Event::assertDispatchedOnce(DraftApplied::class);
});

it('doesn’t apply a draft while another process holds the canonical element’s lock', function (): void {
    actingAs(User::findOne());
    Entry::factory()->createElement(['title' => 'Canonical title']);
    $element = EntryElement::findOne();
    $draft = $this->drafts->createDraft($element);
    $draft->title = 'Draft title';
    Elements::saveElement($draft);

    $lock = Cache::lock("element:$element->id", 15, 'other-process');
    expect($lock->get())->toBeTrue();

    try {
        expect(fn () => $this->drafts->applyDraft($draft))->toThrow(LockTimeoutException::class);
    } finally {
        $lock->release();
    }

    expect(EntryElement::find()->id($element->id)->one()->title)->toBe('Canonical title')
        ->and(DB::table(Table::DRAFTS)->count())->toBe(1);
});

it('applies a draft while the same process holds the canonical element’s lock', function (): void {
    actingAs(User::findOne());
    Entry::factory()->createElement(['title' => 'Canonical title']);
    $element = EntryElement::findOne();
    $draft = $this->drafts->createDraft($element);
    $draft->title = 'Draft title';
    Elements::saveElement($draft);

    $canonical = app(ElementLocks::class)->withLock($element, fn () => $this->drafts->applyDraft($draft));

    expect($canonical->title)->toBe('Draft title')
        ->and(Cache::lock("element:$element->id", 15)->get())->toBeTrue();
});

it('holds the canonical element’s lock until the enclosing transaction commits', function (): void {
    actingAs(User::findOne());
    Entry::factory()->createElement(['title' => 'Canonical title']);
    $element = EntryElement::findOne();
    $draft = $this->drafts->createDraft($element);
    $draft->title = 'Draft title';
    Elements::saveElement($draft);

    DB::transaction(function () use ($draft, $element): void {
        $this->drafts->applyDraft($draft);

        expect(Cache::lock("element:$element->id", 15, 'other-process')->get())->toBeFalse();
    });

    expect(Cache::lock("element:$element->id", 15, 'other-process')->get())->toBeTrue();
});

it('merges canonical changes saved after the draft loaded its canonical element', function (): void {
    Date::setTestNow('2026-12-01 12:00:00');
    Entry::factory()->createElement(['title' => 'Canonical title']);
    $element = EntryElement::findOne();
    $draft = $this->drafts->createDraft($element);
    $draft->getCanonical();
    $draft->getOutdatedAttributes();

    Date::setTestNow('2026-12-01 12:05:00');
    $element->title = 'Newer canonical title';
    Elements::saveElement($element);

    Elements::mergeCanonicalChanges($draft);

    expect($draft->title)->toBe('Newer canonical title');
});

it('keeps canonical changes saved after the draft loaded its canonical element when applying the draft', function (): void {
    actingAs(User::findOne());
    Date::setTestNow('2026-12-01 12:00:00');
    Entry::factory()->createElement(['title' => 'Canonical title', 'slug' => 'canonical-slug']);
    $element = EntryElement::findOne();
    $draft = $this->drafts->createDraft($element);
    $draft->slug = 'draft-slug';
    Elements::saveElement($draft);
    $draft->getCanonical(true);
    $draft->getCanonical();

    Date::setTestNow('2026-12-01 12:05:00');
    $element->title = 'Newer canonical title';
    Elements::saveElement($element);

    $this->drafts->applyDraft($draft);

    $canonical = EntryElement::find()->id($element->id)->one();
    expect($canonical->title)->toBe('Newer canonical title')
        ->and($canonical->slug)->toBe('draft-slug');
});

it('merges canonical changes into a draft of an archived element', function (): void {
    Date::setTestNow('2026-12-01 12:00:00');
    Entry::factory()->createElement(['title' => 'Canonical title']);
    $element = EntryElement::findOne();
    $element->archived = true;
    Elements::saveElement($element);
    $draft = $this->drafts->createDraft($element);

    Date::setTestNow('2026-12-01 12:05:00');
    $element->title = 'Newer canonical title';
    Elements::saveElement($element);

    Elements::mergeCanonicalChanges($draft);

    expect($draft->title)->toBe('Newer canonical title');
});

it('waits for the canonical element’s lock before merging its changes into a draft', function (): void {
    Sleep::fake(syncWithCarbon: true);
    Entry::factory()->createElement(['title' => 'Canonical title']);
    $element = EntryElement::findOne();
    $draft = $this->drafts->createDraft($element);

    $lock = Cache::lock("element:$element->id", 15, 'other-process');
    expect($lock->get())->toBeTrue();

    try {
        expect(fn () => Elements::mergeCanonicalChanges($draft))->toThrow(LockTimeoutException::class);
    } finally {
        $lock->release();
    }
});

it('can remove draft data from an element', function (): void {
    actingAs(User::findOne());

    Entry::factory()->create();
    $element = EntryElement::findOne();

    $draft = $this->drafts->createDraft(
        canonical: $element,
        name: 'My draft',
        notes: 'Some notes',
    );

    expect($draft->draftId)->not()->toBeNull();

    $this->drafts->removeDraftData($draft);

    expect($draft->draftId)->toBeNull();
});

it('loads the new creator of a draft created from a published draft', function (): void {
    $author = User::findOne();
    actingAs($author);
    $editor = CraftCms\Cms\User\Models\User::factory()->createElement();

    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create();
    $entry = new EntryElement([
        'sectionId' => $section->id,
        'typeId' => $entryType->id,
        'title' => 'Unpublished Title',
    ]);
    expect($this->drafts->saveElementAsDraft($entry, $author->id))->toBeTrue()
        ->and($entry->getDraftCreator()?->id)->toBe($author->id);

    $published = $this->drafts->applyDraft($entry);
    $draft = $this->drafts->createDraft($published, $editor->id);

    expect($published->getDraftCreator())->toBeNull()
        ->and($draft->getDraftCreator()?->id)->toBe($editor->id);
});

it('loads the creator of a draft created from an element with an eager-loaded empty creator', function (): void {
    actingAs(User::findOne());

    Entry::factory()->create();
    $entry = EntryElement::find()->with('draftCreator')->one();

    expect($entry->getDraftCreator())->toBeNull();

    $draft = $this->drafts->createDraft($entry, User::findOne()->id);

    expect($draft->getDraftCreator()?->id)->toBe(User::findOne()->id);
});

it('can replace canonical elements with provisional drafts', function (): void {
    actingAs(User::findOne());

    Entry::factory()->count(2)->create();
    $entries = EntryElement::find()->orderBy('elements.id')->all();

    $provisionalDraft = $this->drafts->createDraft($entries[0], User::findOne()->id, provisional: true);

    $elementsWithDrafts = $this->drafts->withProvisionalDrafts($entries);

    expect($elementsWithDrafts[0]->id)->toBe($provisionalDraft->id)
        ->and($elementsWithDrafts[0]->getCanonicalId())->toBe($entries[0]->id)
        ->and($elementsWithDrafts[1]->id)->toBe($entries[1]->id);
});

it('can replace canonical elements with provisional drafts for a preview user from context', function (): void {
    $previewUser = User::findOne();

    Entry::factory()->create();
    $entry = EntryElement::findOne();

    $provisionalDraft = $this->drafts->createDraft($entry, $previewUser->id, provisional: true);

    Context::addHidden(Drafts::CONTEXT_PREVIEW_USER_ID, $previewUser->id);

    expect($this->drafts->withProvisionalDrafts([$entry])[0]->id)->toBe($provisionalDraft->id);
});

it('can load provisional changes onto canonical elements', function (): void {
    actingAs(User::findOne());

    $field = Field::factory()->create([
        'handle' => 'testField',
        'type' => PlainText::class,
    ]);

    $entryModel = Entry::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($field))
        ->create();

    $entry = entryQuery()->id($entryModel->id)->one();
    $entry->title = 'Canonical title';
    $entry->slug = 'canonical-title';
    $entry->setFieldValue('testField', 'canonical field value');
    Elements::saveElement($entry);

    $draft = $this->drafts->createDraft($entry, User::findOne()->id, provisional: true);
    $draft->title = 'Draft title';
    $draft->setDirtyAttributes(['title']);
    $draft->setFieldValue('testField', 'draft field value');
    $draft->setDirtyFields(['testField']);
    Elements::saveElement($draft);

    expect(DB::table(Table::CHANGEDATTRIBUTES)
        ->where('elementId', $draft->id)
        ->where('siteId', $draft->siteId)
        ->where('attribute', 'title')
        ->exists())->toBeTrue()
        ->and(DB::table(Table::CHANGEDFIELDS)
            ->where('elementId', $draft->id)
            ->where('siteId', $draft->siteId)
            ->where('fieldId', $field->id)
            ->exists())->toBeTrue();

    $entry = entryQuery()->id($entry->id)->one();
    $draft = entryQuery()->id($draft->id)->drafts()->provisionalDrafts()->one();

    expect($draft->getModifiedAttributes())->toContain('title')
        ->and($draft->getModifiedFields())->toContain('testField');

    $this->drafts->loadProvisionalChanges([$entry], User::findOne());

    expect($entry->hasProvisionalChanges)->toBeTrue()
        ->and($entry->title)->toBe('Draft title')
        ->and($entry->getFieldValue('testField'))->toBe('draft field value');
});

it('loads provisional changes for elements in different sites', function (): void {
    $user = User::findOne();
    $secondSite = Site::factory()->create();
    $primary = Entry::factory()->createElement(['title' => 'Primary']);
    $secondary = EntryElement::find()
        ->id(Entry::factory()->forSection(Section::factory()->withSites($secondSite)->create())->enabledForSites($secondSite)->createElement()->id)
        ->siteId($secondSite->id)
        ->status(null)
        ->one();

    foreach ([$primary, $secondary] as $entry) {
        $draft = $this->drafts->createDraft($entry, $user->id, provisional: true);
        $draft->title = "$entry->title, edited";
        Elements::saveElement($draft);
    }

    $this->drafts->loadProvisionalChanges([$primary, $secondary], $user);

    expect($primary->title)->toBe('Primary, edited')
        ->and($secondary->hasProvisionalChanges)->toBeTrue()
        ->and($secondary->title)->toEndWith(', edited');
});

it('gives a new draft its canonical element’s nested entries without an INSERT … SELECT', function (): void {
    actingAs(User::findOne());

    $matrixEntryType = EntryType::factory()->create(['handle' => 'matrixBlock', 'hasTitleField' => true]);
    $matrixField = Field::factory()->create([
        'handle' => 'matrixField',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$matrixEntryType->id]],
    ]);
    $entryModel = Entry::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($matrixField))
        ->create();

    $entry = entryQuery()->id($entryModel->id)->one();
    $entry->setFieldValueFromRequest('matrixField', [
        'entries' => [
            'new1' => ['type' => 'matrixBlock', 'title' => 'First'],
            'new2' => ['type' => 'matrixBlock', 'title' => 'Second'],
        ],
        'sortOrder' => ['new2', 'new1'],
    ]);
    Elements::saveElement($entry);

    $canonicalPlacements = DB::table(Table::ELEMENTS_OWNERS)
        ->where('ownerId', $entry->id)
        ->pluck('sortOrder', 'elementId')
        ->all();

    $insertSelects = [];
    DB::listen(function ($query) use (&$insertSelects): void {
        $sql = strtolower($query->sql);
        if (str_starts_with($sql, 'insert') && str_contains($sql, 'elements_owners') && str_contains($sql, 'select')) {
            $insertSelects[] = $query->sql;
        }
    });

    $draft = $this->drafts->createDraft($entry, User::findOne()->id);

    // On MySQL, an `INSERT … SELECT` locks what it reads, and deadlocks against other drafts being created at the same time
    expect($insertSelects)->toBe([])
        ->and($canonicalPlacements)->toHaveCount(2)
        ->and(DB::table(Table::ELEMENTS_OWNERS)
            ->where('ownerId', $draft->id)
            ->pluck('sortOrder', 'elementId')
            ->all())->toEqual($canonicalPlacements);
});

it('preserves matrix nested field values through draft apply', function (): void {
    actingAs(User::findOne());

    $innerField = Field::factory()->create([
        'name' => 'Inner Text',
        'handle' => 'innerText',
        'type' => PlainText::class,
    ]);

    $matrixEntryType = EntryType::factory()
        ->withField($innerField)
        ->create([
            'name' => 'Matrix Block',
            'handle' => 'matrixBlock',
            'hasTitleField' => true,
        ]);

    $matrixField = Field::factory()->create([
        'name' => 'Matrix Field',
        'handle' => 'matrixField',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$matrixEntryType->id]],
    ]);

    $entryModel = Entry::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($matrixField))
        ->create();

    $entry = entryQuery()->id($entryModel->id)->one();
    $blockUid = Str::uuid()->toString();

    $entry->setFieldValueFromRequest('matrixField', [
        'entries' => [
            "uid:$blockUid" => [
                'type' => $matrixEntryType->handle,
                'title' => 'Block 1',
                'enabled' => true,
                'fields' => [
                    'innerText' => 'Canonical matrix value',
                ],
            ],
        ],
        'sortOrder' => [$blockUid],
    ]);

    Elements::saveElement($entry);

    expect($entry->getFieldValue('matrixField')->status(null)->one()->getFieldValue('innerText'))
        ->toBe('Canonical matrix value');

    $draft = $this->drafts->createDraft($entry, User::findOne()->id, name: 'Matrix draft');

    expect($draft->siteSettingsId)->not->toBeNull();

    $canonicalBlock = $draft->getFieldValue('matrixField')->status(null)->one();

    $draft->setFieldValueFromRequest('matrixField', [
        'entries' => [
            "uid:$canonicalBlock->uid" => [
                'type' => $matrixEntryType->handle,
                'title' => 'Block 1',
                'enabled' => true,
                'fields' => [
                    'innerText' => 'Draft matrix value',
                ],
            ],
        ],
        'sortOrder' => [$canonicalBlock->uid],
    ]);

    $draftMatrixQuery = $draft->getFieldValue('matrixField');
    $draftMatrixEntry = $draftMatrixQuery->getResultOverride()[0];

    expect($draftMatrixQuery->getResultOverride())->not->toBeNull()
        ->and($draftMatrixEntry->id)->not->toBe($canonicalBlock->id)
        ->and($draftMatrixEntry->draftId)->not->toBeNull()
        ->and($draftMatrixEntry->getOwnerId())->toBe($draft->id)
        ->and($draftMatrixEntry->getPrimaryOwnerId())->toBe($draft->id)
        ->and($draftMatrixEntry->getFieldValue('innerText'))->toBe('Draft matrix value');

    Elements::saveElement($draft);

    $savedDraftQuery = $draft->getFieldValue('matrixField')->status(null);
    $savedDraftBlock = $savedDraftQuery->one();
    $draftOwnedBlockIds = DB::table(Table::ELEMENTS_OWNERS)
        ->where('ownerId', $draft->id)
        ->pluck('elementId')
        ->all();

    expect($draftOwnedBlockIds)->toContain($savedDraftBlock->id)
        ->and($draftOwnedBlockIds)->toContain($draftMatrixEntry->id)
        ->and($draftOwnedBlockIds)->not->toContain($canonicalBlock->id)
        ->and($savedDraftBlock->getOwnerId())->toBe($draft->id)
        ->and($savedDraftBlock->getPrimaryOwnerId())->toBe($draft->id);

    expect($savedDraftBlock->getFieldValue('innerText'))
        ->toBe('Draft matrix value');

    $applied = $this->drafts->applyDraft($draft);
    $appliedBlock = $applied->getFieldValue('matrixField')->status(null)->one();

    expect($appliedBlock->getFieldValue('innerText'))
        ->toBe('Draft matrix value');
});

it('invalidates the canonical element’s caches once, after applying a draft commits', function (): void {
    actingAs(User::findOne());

    $entry = Entry::factory()->createElement(['title' => 'Old title']);
    $cachedTitle = fn (): string => EntryElement::find()->id($entry->id)->cache()->one()->title;

    expect($cachedTitle())->toBe('Old title');

    $draft = $this->drafts->createDraft($entry, User::findOne()->id);
    $draft->title = 'New title';
    expect(Elements::saveElement($draft))->toBeTrue();

    $outerLevel = DB::transactionLevel();
    $invalidations = [];
    Event::listen(TagsInvalidated::class, function (TagsInvalidated $event) use (&$invalidations): void {
        $invalidations[] = ['level' => DB::transactionLevel(), 'tags' => (array) $event->tags];
    });

    $titlesInListener = [];
    Event::listen(DraftApplied::class, function () use ($cachedTitle, &$titlesInListener): void {
        $titlesInListener[] = $cachedTitle();
    });

    $this->drafts->applyDraft($draft);

    expect($invalidations)->toHaveCount(1)
        ->and($invalidations[0]['level'])->toBe($outerLevel)
        ->and($invalidations[0]['tags'])->toContain("element::$entry->id")
        ->and($titlesInListener)->toBe(['New title'])
        ->and($cachedTitle())->toBe('New title');
});
