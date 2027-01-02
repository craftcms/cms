<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Events\ElementRevertingToRevision;
use CraftCms\Cms\Element\Events\RevertedToRevision;
use CraftCms\Cms\Element\Events\RevisionCreated;
use CraftCms\Cms\Element\Events\RevisionCreating;
use CraftCms\Cms\Element\Models\Element as ElementModel;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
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

beforeEach(function (): void {
    $this->revisions = app(Revisions::class);

    actingAs(User::findOne());
});

it('can create a revision', function (): void {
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

it('gives a new revision its nested entries without deleting ownership rows first', function (): void {
    $blockType = EntryType::factory()->create(['handle' => 'block', 'hasTitleField' => true]);
    $matrixField = Field::factory()->create([
        'handle' => 'matrixField',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $entryModel = Entry::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($matrixField))
        ->create();

    $entry = entryQuery()->id($entryModel->id)->one();
    $entry->setFieldValueFromRequest('matrixField', [
        'entries' => [
            'new1' => ['type' => 'block', 'title' => 'First'],
            'new2' => ['type' => 'block', 'title' => 'Second'],
        ],
        'sortOrder' => ['new2', 'new1'],
    ]);
    Elements::saveElement($entry);

    $ownershipDeletes = [];
    DB::listen(function ($query) use (&$ownershipDeletes): void {
        if (preg_match('/^\s*delete from [`"]?'.preg_quote(DB::getTablePrefix(), '/').Table::ELEMENTS_OWNERS.'[`"]?\s/i', $query->sql)) {
            $ownershipDeletes[] = $query->sql;
        }
    });

    $revisionId = $this->revisions->createRevision($entry, force: true);

    // A delete that matches nothing can take a gap lock on MySQL and deadlock against other transactions
    // inserting ownership rows for their own new elements
    expect($ownershipDeletes)->toBe([])
        ->and(Elements::getElementById($revisionId)
            ->getFieldValue('matrixField')
            ->status(null)
            ->collect()
            ->map(fn (EntryElement $block) => $block->title)
            ->all())->toBe(['Second', 'First']);
});

it('creates a revision of content that doesn’t pass its field rules', function (): void {
    $result = Entry::factory()
        ->withField('amount', Number::class, ['min' => 0])
        ->createElementWithFields(save: false);
    $result->element->setFieldValue('amount', -1);
    Elements::saveElement($result->element, runValidation: false);
    $element = EntryElement::find()->id($result->element->id)->one();

    $revision = Elements::getElementById($this->revisions->createRevision($element, force: true));

    expect($revision->getFieldValue('amount'))->toEqual(-1);
});

it('reuses the last revision when the element hasn’t changed since', function (): void {
    Entry::factory()->create();
    $element = EntryElement::findOne();

    $revisionId = $this->revisions->createRevision($element);

    expect($this->revisions->createRevision($element))->toBe($revisionId)
        ->and($this->revisions->createRevision($element, force: true))->not->toBe($revisionId);
});

it('can revert an element to a revision', function (): void {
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

it('restores the revision’s authors in order', function (): void {
    $section = Section::factory()->create(['maxAuthors' => 2, 'enableVersioning' => true]);
    $entry = Entry::factory()->forSection($section)->createElement();
    [$first, $second] = UserModel::factory()->count(2)->admin()->create()->pluck('id')->all();
    $entry->setAuthorIds([$second, $first]);
    expect(Elements::saveElement($entry))->toBeTrue();
    $revisionId = $this->revisions->createRevision(EntryElement::findOne($entry->id), force: true);
    expect(Elements::getElementById($revisionId)->getAuthorIds())->toBe([$second, $first]);

    $entry->setAuthorIds([auth()->id()]);
    expect(Elements::saveElement($entry))->toBeTrue();
    expect(EntryElement::findOne($entry->id)->getAuthorIds())->toBe([auth()->id()]);

    $this->travel(1)->second();
    $drafts = app(Drafts::class);
    $draft = $drafts->createDraft($entry, auth()->id());
    expect(Elements::getElementById($draft->id)->getAuthorIds())->toBe([auth()->id()]);

    $revision = Elements::getElementById($revisionId);
    $this->revisions->revertToRevision($revision, auth()->id());
    expect(EntryElement::findOne($entry->id)->getAuthorIds())->toBe([$second, $first]);

    $draft = Elements::getElementById($draft->id);
    expect($draft->getAuthorIds())->toBe([auth()->id()]);
    $drafts->applyDraft($draft);
    expect(EntryElement::findOne($entry->id)->getAuthorIds())->toBe([$second, $first]);
});

it('keeps live authors when reverting to a revision missing required authors', function (): void {
    $section = Section::factory()->create(['minAuthors' => 1, 'enableVersioning' => true]);
    $entry = Entry::factory()->forSection($section)->createElement();
    $author = UserModel::factory()->admin()->createElement();
    $entry->setAuthor($author);
    expect(Elements::saveElement($entry))->toBeTrue();
    $id = $this->revisions->createRevision($entry, force: true);
    DB::table(Table::ENTRIES_AUTHORS)->where('entryId', $id)->delete();
    expect(Elements::getElementById($id)->getAuthorIds())->toBe([]);

    $this->revisions->revertToRevision(Elements::getElementById($id), auth()->id());
    expect(EntryElement::findOne($entry->id)->getAuthorIds())->toBe([$author->id]);
});

it('doesn’t revert an element while another process holds its lock', function (): void {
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

it('saves revisions for any element type that has revisions', function (): void {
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

it('doesn’t delete a revision another request created with the same number', function (): void {
    Entry::factory()->create();
    $element = EntryElement::findOne();
    $competitorId = null;

    // Another request takes the same number after this one's lock expired
    Event::listen(RevisionCreating::class, function () use ($element, &$competitorId): void {
        Event::forget(RevisionCreating::class);
        Cache::lock('revision:'.$element->id)->forceRelease();
        $competitorId = $this->revisions->createRevision($element, force: true);
    });

    expect(fn () => $this->revisions->createRevision($element, force: true))->toThrow(QueryException::class)
        ->and(Elements::getElementById($competitorId))->not->toBeNull();
});
