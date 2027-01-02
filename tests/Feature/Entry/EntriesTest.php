<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Entries;
use CraftCms\Cms\Entry\Events\EntryMovedToSection;
use CraftCms\Cms\Entry\Events\EntryMovingToSection;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Entry\Policies\EntryPolicy;
use CraftCms\Cms\Field\Date;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Revisions;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Structures;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User as UserElement;
use CraftCms\Cms\User\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

/**
 * Records which `entries_authors` write statements (delete/insert) run during $callback.
 *
 * @return string[]
 */
function captureEntriesAuthorsCommands(Closure $callback): array
{
    $commands = [];

    DB::listen(function (QueryExecuted $query) use (&$commands): void {
        $sql = strtolower(ltrim($query->sql));
        if (! str_contains($sql, 'entries_authors')) {
            return;
        }

        if (str_starts_with($sql, 'delete')) {
            $commands[] = 'delete';
        } elseif (str_starts_with($sql, 'insert')) {
            $commands[] = 'insert';
        }
    });

    $callback();

    return $commands;
}

beforeEach(function (): void {
    $this->entries = app(Entries::class);
});

it('can get an entry by id', function (): void {
    $entry = Entry::factory()->create();

    expect($this->entries->getEntryById($entry->id))->toBeInstanceOf(EntryElement::class);
});

it('returns null when entry does not exist', function (): void {
    expect($this->entries->getEntryById(999))->toBeNull();
    expect($this->entries->getEntryById(0))->toBeNull();
});

it('can get an entry in a specific site', function (): void {
    $entry = Entry::factory()->create();

    $secondSite = Site::factory()->create();

    expect($this->entries->getEntryById($entry->id, Site::first()->id))->toBeInstanceOf(EntryElement::class);
    expect($this->entries->getEntryById($entry->id, $secondSite->id))->toBeNull();
});

it('can get single entries by handle', function (): void {
    $singleSection = Section::factory()->create([
        'handle' => 'contact',
        'type' => SectionType::Single,
    ]);

    expect($this->entries->getSingleEntriesByHandle(['contact']))->toBeEmpty();

    Entry::factory()->forSection($singleSection)->create();

    $this->entries->refreshSingleEntries();

    expect($this->entries->getSingleEntriesByHandle(['contact']))->not()->toBeEmpty();
});

it('can move an entry to a different section', function (): void {
    Event::fake([
        EntryMovingToSection::class,
        EntryMovedToSection::class,
    ]);

    Event::listen(EntryMovingToSection::class, fn () => null);
    Event::listen(EntryMovedToSection::class, fn () => null);

    $entryType = EntryType::factory()->create();

    $section1 = Section::factory()->create([
        'type' => SectionType::Channel,
    ]);

    $section2 = Section::factory()->withEntryTypes($entryType)->create([
        'type' => SectionType::Channel,
    ]);

    $entry = Entry::factory()->forSection($section1)->forEntryType($entryType)->create();

    expect($this->entries->getEntryById($entry->id)->sectionId)->toBe($section1->id);

    $this->entries->moveEntryToSection(
        $this->entries->getEntryById($entry->id),
        Sections::getSectionById($section2->id),
    );

    expect($this->entries->getEntryById($entry->id)->sectionId)->toBe($section2->id);

    Event::assertDispatchedOnce(EntryMovingToSection::class);
    Event::assertDispatchedOnce(EntryMovedToSection::class);
});

it('only changes an entry’s section by moving it', function (): void {
    actingAs(UserElement::findOne());
    $drafts = app(Drafts::class);
    $entryType = EntryType::factory()->create();
    $section1 = Section::factory()->withEntryTypes($entryType)->create(['type' => SectionType::Channel]);
    $section2 = Section::factory()->withEntryTypes($entryType)->create(['type' => SectionType::Channel]);

    // New entries still get their section from the request
    $newEntry = new EntryElement;
    $newEntry->setAttributesFromRequest(['sectionId' => $section2->id]);
    expect($newEntry->sectionId)->toBe($section2->id);

    // Existing entries and their drafts ignore a requested section
    $entry = Entry::factory()->forSection($section1)->forEntryType($entryType)->create();
    $element = $this->entries->getEntryById($entry->id);
    $element->setAttributesFromRequest(['sectionId' => $section2->id]);
    expect($element->sectionId)->toBe($section1->id);

    $draft = $drafts->createDraft($element);
    $draft->setAttributesFromRequest(['sectionId' => $section2->id]);
    expect($draft->sectionId)->toBe($section1->id);

    // A draft that's in another section anyway can't be applied
    $draft->sectionId = $section2->id;
    expect(Elements::saveElement($draft, false))->toBeTrue()
        ->and(fn () => $drafts->applyDraft($draft))->toThrow(InvalidArgumentException::class)
        ->and($this->entries->getEntryById($entry->id)->sectionId)->toBe($section1->id);
});

it('cannot move if the entry is not saved', function (): void {
    $section = Section::factory()->create();
    $entry = Entry::factory()->forSection($section)->create();
    $entry = $this->entries->getEntryById($entry->id);
    $entry->id = null;

    $this->expectException(Exception::class);
    $this->expectExceptionMessage('Attempting to move an unsaved element.');

    expect($this->entries->moveEntryToSection($entry, Sections::getAllSections()->first()));
});

it('cannot move a nested entry', function (): void {
    $section = Section::factory()->create();
    $entry = Entry::factory()->forSection($section)->create();
    $entry = $this->entries->getEntryById($entry->id);
    $entry->primaryOwnerId = 1;

    $this->expectException(Exception::class);
    $this->expectExceptionMessage('Attempting to move a nested element.');

    expect($this->entries->moveEntryToSection($entry, Sections::getAllSections()->first()));
});

it('cannot move an entry to a section that does not support its type', function (): void {
    $entryType = EntryType::factory()->create();
    $otherEntryType = EntryType::factory()->create();
    $sourceSection = Section::factory()->withEntryTypes($entryType)->create();
    $targetSection = Section::factory()->withEntryTypes($otherEntryType)->create();
    $entry = Entry::factory()->forSection($sourceSection)->forEntryType($entryType)->create();

    expect(fn () => $this->entries->moveEntryToSection(
        $this->entries->getEntryById($entry->id),
        Sections::getSectionById($targetSection->id),
    ))->toThrow(Exception::class, 'Entry type is not supported by the target section.');

    expect($this->entries->getEntryById($entry->id)->sectionId)->toBe($sourceSection->id);
});

it('can reassign entries to a new author', function (): void {
    Event::fake([CacheTagsInvalidated::class]);

    $oldAuthor = User::factory()->create();
    $newAuthor = User::factory()->create();
    $unchangedAuthor = User::factory()->create();

    $reassignedEntry = Entry::factory()
        ->hasAttached($oldAuthor, ['sortOrder' => 1], 'authors')
        ->create();

    $unchangedEntry = Entry::factory()
        ->hasAttached($unchangedAuthor, ['sortOrder' => 1], 'authors')
        ->create();

    expect($this->entries->reassignEntries($oldAuthor->id, $newAuthor->id))->toBe(1);

    expect(DB::table(Table::ENTRIES_AUTHORS)
        ->where('entryId', $reassignedEntry->id)
        ->pluck('authorId')
        ->all())->toBe([$newAuthor->id]);

    expect(DB::table(Table::ENTRIES_AUTHORS)
        ->where('entryId', $unchangedEntry->id)
        ->pluck('authorId')
        ->all())->toBe([$unchangedAuthor->id]);

    Event::assertDispatched(fn (CacheTagsInvalidated $event): bool => $event->tags === ['element::'.EntryElement::class]);
});

it('cannot reassign entries to the same author', function (): void {
    $author = User::factory()->create();

    expect(fn () => $this->entries->reassignEntries($author->id, $author->id))
        ->toThrow(InvalidArgumentException::class, 'The new author must be different from the old author.');
});

it('does not reassign entries that already have the new author', function (): void {
    $oldAuthor = User::factory()->create();
    $newAuthor = User::factory()->create();

    $entry = Entry::factory()
        ->hasAttached($oldAuthor, ['sortOrder' => 1], 'authors')
        ->hasAttached($newAuthor, ['sortOrder' => 2], 'authors')
        ->create();

    expect($this->entries->reassignEntries($oldAuthor->id, $newAuthor->id))->toBe(0);

    expect(DB::table(Table::ENTRIES_AUTHORS)
        ->where('entryId', $entry->id)
        ->orderBy('sortOrder')
        ->pluck('authorId')
        ->all())->toBe([$oldAuthor->id, $newAuthor->id]);
});

it('can reassign entries from multiple old authors', function (): void {
    $oldAuthorA = User::factory()->create();
    $oldAuthorB = User::factory()->create();
    $newAuthor = User::factory()->create();

    $entryA = Entry::factory()
        ->hasAttached($oldAuthorA, ['sortOrder' => 1], 'authors')
        ->create();

    $entryB = Entry::factory()
        ->hasAttached($oldAuthorB, ['sortOrder' => 1], 'authors')
        ->create();

    expect($this->entries->reassignEntries([$oldAuthorA->id, $oldAuthorB->id], $newAuthor->id))->toBe(2);

    expect(DB::table(Table::ENTRIES_AUTHORS)
        ->whereIn('entryId', [$entryA->id, $entryB->id])
        ->pluck('authorId')
        ->all())->toBe([$newAuthor->id, $newAuthor->id]);
});

it('preserves lazily loaded authors across reads and saves', function (string $getter): void {
    Edition::set(Edition::Pro);

    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create([
        'type' => SectionType::Channel,
        'maxAuthors' => 2,
    ]);
    $author = User::factory()->withPermissions(["viewEntries:$section->uid", "saveEntries:$section->uid"])->create();
    $coauthor = User::factory()->create();
    $entry = Entry::factory()->forSection($section)->forEntryType($entryType)
        ->hasAttached($coauthor, ['sortOrder' => 1], 'authors')
        ->hasAttached($author, ['sortOrder' => 2], 'authors')
        ->createElement();
    $authorless = Entry::factory()->forSection($section)->forEntryType($entryType)->createElement();
    [$entry, $authorless] = EntryElement::find()->id([$entry->id, $authorless->id])->fixedOrder()->status(null)->all();

    expect($entry->{$getter}())->toBe($entry->{$getter}());

    $queryCount = 0;
    DB::listen(function (QueryExecuted $query) use (&$queryCount): void {
        $queryCount++;
    });

    $expectedIds = [$coauthor->id, $author->id];
    expect($entry->getAuthorIds())->toBe($expectedIds)
        ->and(array_column($entry->getAuthors(), 'id'))->toBe($expectedIds)
        ->and($authorless->getAuthorIds())->toBe([])
        ->and($authorless->getAuthors())->toBe([]);
    expect($queryCount)->toBe(0);
    expect(app(EntryPolicy::class)->save($author, $entry))->toBeTrue();

    expect(Elements::saveElement($entry))->toBeTrue();
    expect(DB::table(Table::ENTRIES_AUTHORS)->where('entryId', $entry->id)
        ->orderBy('sortOrder')->pluck('authorId')->all())->toBe($expectedIds);
})->with(['getAuthors', 'getAuthor', 'getAuthorIds', 'getAuthorId']);

it('loads authors for a clone of an entry from a multi-result query', function (): void {
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create([
        'type' => SectionType::Channel,
        'minAuthors' => 1,
    ]);
    $author = User::factory()->create();
    $otherAuthor = User::factory()->create();
    $entry = Entry::factory()->forSection($section)->forEntryType($entryType)
        ->hasAttached($author, ['sortOrder' => 1], 'authors')
        ->createElement();
    $otherEntry = Entry::factory()->forSection($section)->forEntryType($entryType)
        ->hasAttached($otherAuthor, ['sortOrder' => 1], 'authors')
        ->createElement();
    [$entry] = EntryElement::find()->id([$entry->id, $otherEntry->id])->fixedOrder()->status(null)->all();

    $clone = clone $entry;

    expect($clone->getAuthorIds())->toBe([$author->id]);

    $clone->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
    $clone->validate(['authorIds']);

    expect($clone->errors()->has('authorIds'))->toBeFalse();
});

it('keeps a single entry’s expiry date when saving it', function (): void {
    $section = Section::factory()->create(['type' => SectionType::Single]);
    $entry = Entry::factory()->forSection($section)->createElement();
    $entry->expiryDate = new DateTime('2030-01-01 00:00:00');

    expect(Elements::saveElement($entry))->toBeTrue()
        ->and(EntryElement::find()->id($entry->id)->status(null)->one()->expiryDate?->format('Y-m-d'))->toBe('2030-01-01');
});

it('does not delete missing author rows when saving an entry’s authors for the first time', function (): void {
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create([
        'type' => SectionType::Channel,
    ]);
    $author = User::factory()->create();

    $entry = Entry::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->createElement();
    $entry->setAuthorIds([$author->id]);

    $commands = captureEntriesAuthorsCommands(fn () => Elements::saveElement($entry));

    // No existing rows to delete yet, so the save shouldn’t issue a delete (which would otherwise
    // take a needless gap lock on the primary index and risk deadlocking against other transactions
    // inserting authors for their own new entries).
    expect($commands)->not->toContain('delete');
    expect($commands)->toContain('insert');
    expect(DB::table(Table::ENTRIES_AUTHORS)
        ->where('entryId', $entry->id)
        ->pluck('authorId')
        ->all())->toBe([$author->id]);
});

it('deletes existing author rows when an entry’s authors change', function (): void {
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create([
        'type' => SectionType::Channel,
    ]);
    $oldAuthor = User::factory()->create();
    $newAuthor = User::factory()->create();

    $entry = Entry::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->createElement();
    $entry->setAuthorIds([$oldAuthor->id]);
    Elements::saveElement($entry);

    $entry->setAuthorIds([$newAuthor->id]);

    $commands = captureEntriesAuthorsCommands(fn () => Elements::saveElement($entry));

    // The old author row does exist this time, so the existing rows must still be removed.
    expect($commands)->toContain('delete');
    expect($commands)->toContain('insert');
    expect(DB::table(Table::ENTRIES_AUTHORS)
        ->where('entryId', $entry->id)
        ->pluck('authorId')
        ->all())->toBe([$newAuthor->id]);
});

it('records only the entry attributes that changed', function (): void {
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create([
        'type' => SectionType::Channel,
        'enableVersioning' => true,
    ]);
    $changedAttributes = fn (EntryElement $entry) => DB::table(Table::CHANGEDATTRIBUTES)
        ->where('elementId', $entry->id)
        ->pluck('attribute')
        ->all();

    $entry = new EntryElement([
        'sectionId' => $section->id,
        'typeId' => $entryType->id,
        'title' => 'Changed attributes',
    ]);

    expect(Elements::saveElement($entry))->toBeTrue();

    $revisionId = DB::table(Table::ELEMENTS)
        ->where('canonicalId', $entry->id)
        ->whereNotNull('revisionId')
        ->value('id');

    expect($revisionId)->not->toBeNull()
        ->and(DB::table(Table::CHANGEDATTRIBUTES)->where('elementId', $revisionId)->pluck('attribute')->all())->toBe([]);

    DB::table(Table::CHANGEDATTRIBUTES)->where('elementId', $entry->id)->delete();

    $entry = EntryElement::find()->id($entry->id)->status(null)->one();
    $entry->postDate = now()->addWeek();

    expect(Elements::saveElement($entry))->toBeTrue()
        ->and($changedAttributes($entry))->toBe(['postDate']);
});

it('keeps the draft’s ID when merging canonical changes', function (): void {
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create([
        'type' => SectionType::Channel,
    ]);
    $entry = Entry::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->createElement();
    $draft = app(Drafts::class)->createDraft($entry, User::factory()->create()->id);

    // Reverting to a revision saved by an older Craft version could record `id` as changed on the canonical entry
    DB::table(Table::CHANGEDATTRIBUTES)->upsert([
        'elementId' => $entry->id,
        'siteId' => $entry->siteId,
        'attribute' => 'id',
        'dateUpdated' => Query::prepareDateForDb(now()->addMinute()),
        'propagated' => false,
    ], ['elementId', 'siteId', 'attribute']);

    $draft = EntryElement::find()->draftId($draft->draftId)->status(null)->one();
    Elements::mergeCanonicalChanges($draft);

    expect($draft->id)->not->toBe($entry->id)
        ->and(EntryElement::find()->id($entry->id)->status(null)->exists())->toBeTrue()
        ->and(EntryElement::find()->id($entry->id)->status(null)->one()->getIsDraft())->toBeFalse();
});

it('records changed authors only on the save that changes them', function (): void {
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create([
        'type' => SectionType::Channel,
    ]);
    $oldAuthor = User::factory()->create();
    $newAuthor = User::factory()->create();
    $entry = Entry::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->createElement();
    $entry->setAuthorIds([$oldAuthor->id]);
    Elements::saveElement($entry);
    $entry = EntryElement::find()->id($entry->id)->status(null)->one();
    $authorsChanged = fn () => DB::table(Table::CHANGEDATTRIBUTES)
        ->where('elementId', $entry->id)
        ->where('attribute', 'authorIds')
        ->exists();
    DB::table(Table::CHANGEDATTRIBUTES)->where('elementId', $entry->id)->delete();

    $entry->setAuthorIds([$newAuthor->id]);
    Elements::saveElement($entry);
    expect($authorsChanged())->toBeTrue();

    DB::table(Table::CHANGEDATTRIBUTES)->where('elementId', $entry->id)->delete();
    Elements::saveElement($entry);
    expect($authorsChanged())->toBeFalse();

    $entry->setAuthorIds([$oldAuthor->id]);
    Elements::saveElement($entry);
    expect($authorsChanged())->toBeTrue();
});

it('formats dates that title formats print in the site’s locale', function (): void {
    Sites::getPrimarySite()->setLanguage('de');
    $entry = Entry::factory()
        ->withField('startDate', Date::class, ['showTime' => true])
        ->withField('day', Date::class, ['showTime' => false])
        ->createElementWithFields()->element;
    $entryType = $entry->getType();
    $entryType->hasTitleField = false;
    $entryType->titleFormat = '{startDate} | {day} | {postDate} | {startDate|date("Y")}';
    $entry->postDate = new DateTime('2026-03-04 05:06:00');
    $entry->setFieldValue('startDate', new DateTime('2026-10-09 10:00:00'));
    $entry->setFieldValue('day', new DateTime('2027-02-28'));

    expect(Elements::saveElement($entry))->toBeTrue()
        ->and($entry->title)->toBe('09.10.2026, 10:00 PDT | 28.02.2027 | 04.03.2026, 05:06 | 2026');
});

it('formats dates that UI label formats print in the current locale', function (): void {
    app()->setLocale('de');
    $entry = Entry::factory()
        ->withField('startDate', Date::class, ['showTime' => true])
        ->createElementWithFields()->element;
    $entry->getType()->uiLabelFormat = '{startDate} | {postDate} | {startDate|date("Y")}';
    $entry->postDate = new DateTime('2026-03-04 05:06:00');
    $entry->setFieldValue('startDate', new DateTime('2026-10-09 10:00:00'));

    expect($entry->getUiLabel())->toBe('09.10.2026, 10:00 PDT | 04.03.2026, 05:06 | 2026');
});

it('gives every site the new section’s URIs when moving an entry', function (bool $archived): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $oldSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'old-a/{slug}',
        $otherSiteId => 'old-b/{slug}',
    ]);
    $newSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'new-a/{slug}',
        $otherSiteId => 'new-b/{slug}',
    ]);
    $entry = saveEntryWithSlug($oldSection, $entryType, 'moving', [$primarySiteId, $otherSiteId]);

    DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $entry->id)
        ->where('siteId', $otherSiteId)
        ->update(['enabled' => false]);
    DB::table(Table::ELEMENTS)->where('id', $entry->id)->update(['archived' => $archived]);

    expect(elementUri($entry->id, $otherSiteId))->toBe('old-b/moving');

    $this->entries->moveEntryToSection(
        EntryElement::find()->id($entry->id)->siteId($primarySiteId)->status(null)->archived($archived)->one(),
        $newSection,
    );

    expect(elementUri($entry->id, $primarySiteId))->toBe('new-a/moving')
        ->and(elementUri($entry->id, $otherSiteId))->toBe('new-b/moving');
})->with([
    'default' => false,
    'archived entry' => true,
]);

it('keeps another site’s URI when the new section’s URI would collide there', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $oldSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'old-a/{slug}',
        $otherSiteId => 'old-b/{slug}',
    ]);
    $newSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'new-a/{slug}',
        $otherSiteId => 'new-b/fixed',
    ]);
    $existing = saveEntryWithSlug($newSection, $entryType, 'existing', [$primarySiteId, $otherSiteId]);
    $entry = saveEntryWithSlug($oldSection, $entryType, 'moving', [$primarySiteId, $otherSiteId]);

    $this->entries->moveEntryToSection($this->entries->getEntryById($entry->id), $newSection);

    expect($this->entries->getEntryById($entry->id)->sectionId)->toBe($newSection->id)
        ->and(elementUri($entry->id, $primarySiteId))->toBe('new-a/moving')
        ->and(elementUri($entry->id, $otherSiteId))->toBe('old-b/moving')
        ->and(elementUri($existing->id, $otherSiteId))->toBe('new-b/fixed');
});

it('takes an entry’s drafts and revisions out of the sites its new section doesn’t support', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $oldSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'old-a/{slug}',
        $otherSiteId => 'old-b/{slug}',
    ]);
    $newSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [$primarySiteId => 'new/{slug}']);
    $entry = saveEntryWithSlug($oldSection, $entryType, 'moving', [$primarySiteId, $otherSiteId]);
    $draft = app(Drafts::class)->createDraft($entry);
    $archivedDraft = app(Drafts::class)->createDraft($entry, newAttributes: ['archived' => true]);
    $revisionId = Revisions::createRevision($entry, force: true);

    $this->entries->moveEntryToSection($this->entries->getEntryById($entry->id), $newSection);

    expect(elementSiteIds([$entry->id]))->toBe([$primarySiteId])
        ->and(elementSiteIds([$draft->id]))->toBe([$primarySiteId])
        ->and(elementSiteIds([$revisionId]))->toBe([$primarySiteId])
        ->and(elementSiteIds([$archivedDraft->id]))->toBe([$primarySiteId])
        ->and(DB::table(Table::ENTRIES)->where('id', $archivedDraft->id)->value('sectionId'))->toBe($newSection->id);
});

it('keeps a trashed entry’s sites when moving it', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $uriFormats = fn (string $prefix): array => [$primarySiteId => "$prefix-a/{slug}", $otherSiteId => "$prefix-b/{slug}"];
    $oldSection = createSectionWithUriFormats(SectionType::Channel, $entryType, $uriFormats('old'));
    $newSection = createSectionWithUriFormats(SectionType::Channel, $entryType, $uriFormats('new'));
    $entry = saveEntryWithSlug($oldSection, $entryType, 'moving', [$primarySiteId, $otherSiteId]);
    Elements::deleteElement($entry);

    $this->entries->moveEntryToSection(EntryElement::find()->id($entry->id)->trashed()->one(), $newSection);

    expect(elementSiteIds([$entry->id]))->toBe([$primarySiteId, $otherSiteId]);
});

it('keeps a Custom propagation entry’s other sites when archiving it', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'a/{slug}',
        $otherSiteId => 'b/{slug}',
    ], PropagationMethod::Custom);
    $entry = saveEntryWithSlug($section, $entryType, 'archiving', [$primarySiteId, $otherSiteId]);

    $entry = $this->entries->getEntryById($entry->id);
    $entry->archived = true;
    expect(Elements::saveElement($entry))->toBeTrue()
        ->and(elementSiteIds([$entry->id]))->toBe([$primarySiteId, $otherSiteId]);
});

it('takes drafts out of sites only they were saved in when their entry moves', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $oldSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'old-a/{slug}',
        $otherSiteId => 'old-b/{slug}',
    ], PropagationMethod::Custom);
    $newSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [$primarySiteId => 'new/{slug}']);
    $entry = saveEntryWithSlug($oldSection, $entryType, 'moving', [$primarySiteId]);
    $draft = app(Drafts::class)->createDraft($entry);
    DB::table(Table::ELEMENTS_SITES)->insert([
        'elementId' => $draft->id,
        'siteId' => $otherSiteId,
        'slug' => 'moving',
        'enabled' => true,
        'dateCreated' => Query::prepareDateForDb(now()),
        'dateUpdated' => Query::prepareDateForDb(now()),
        'uid' => (string) Str::uuid(),
    ]);

    $this->entries->moveEntryToSection($this->entries->getEntryById($entry->id), $newSection);

    expect(elementSiteIds([$draft->id]))->toBe([$primarySiteId]);
});

it('takes drafts out of their preferred site when their entry’s new section drops it', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $oldSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'old-a/{slug}',
        $otherSiteId => 'old-b/{slug}',
    ]);
    $newSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [$otherSiteId => 'new/{slug}']);
    $entry = saveEntryWithSlug($oldSection, $entryType, 'moving', [$primarySiteId, $otherSiteId]);
    $draft = app(Drafts::class)->createDraft($entry);

    $this->entries->moveEntryToSection($this->entries->getEntryById($entry->id, $otherSiteId), $newSection);

    expect(elementSiteIds([$draft->id]))->toBe([$otherSiteId]);
});

it('keeps an archived draft’s sites when its entry moves between Custom propagation sections', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    $thirdSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $oldSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'old-a/{slug}',
        $otherSiteId => 'old-b/{slug}',
    ], PropagationMethod::Custom);
    $newSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'new-a/{slug}',
        $otherSiteId => 'new-b/{slug}',
        $thirdSiteId => 'new-c/{slug}',
    ], PropagationMethod::Custom);
    $entry = saveEntryWithSlug($oldSection, $entryType, 'moving', [$primarySiteId, $otherSiteId]);
    $archivedDraft = app(Drafts::class)->createDraft($entry, newAttributes: ['archived' => true]);

    $this->entries->moveEntryToSection($this->entries->getEntryById($entry->id), $newSection);

    expect(elementSiteIds([$archivedDraft->id]))->toBe([$primarySiteId, $otherSiteId]);
});

it('takes trashed drafts out of the sites their entry’s new section doesn’t support', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $oldSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'old-a/{slug}',
        $otherSiteId => 'old-b/{slug}',
    ]);
    $newSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [$primarySiteId => 'new/{slug}']);
    $entry = saveEntryWithSlug($oldSection, $entryType, 'moving', [$primarySiteId, $otherSiteId]);
    $trashedDraft = app(Drafts::class)->createDraft($entry);
    Elements::deleteElement($trashedDraft);

    $this->entries->moveEntryToSection($this->entries->getEntryById($entry->id), $newSection);

    expect(elementSiteIds([$trashedDraft->id]))->toBe([$primarySiteId]);
});

it('makes drafts searchable in the sites only their entry’s new section supports', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $oldSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [$primarySiteId => 'old/{slug}']);
    $newSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'new-a/{slug}',
        $otherSiteId => 'new-b/{slug}',
    ]);
    $entry = saveEntryWithSlug($oldSection, $entryType, 'moving', [$primarySiteId]);
    $draft = app(Drafts::class)->createDraft($entry);

    $this->entries->moveEntryToSection($this->entries->getEntryById($entry->id), $newSection);

    expect(EntryElement::find()->drafts()->siteId($otherSiteId)->search('moving')->ids())->toBe([$draft->id]);
});

it('stores generated field values in the sites a moved entry is added to', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $fieldLayout = EntryTypes::getEntryTypeById($entryType->id)->getFieldLayout();
    $fieldLayout->setGeneratedFields([
        ['uid' => 'generated', 'handle' => 'siteTitle', 'template' => '{{ object.title }} {{ object.siteId }}'],
    ]);
    expect(Fields::saveLayout($fieldLayout))->toBeTrue();
    $oldSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [$primarySiteId => 'old/{slug}']);
    $newSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'new-a/{slug}',
        $otherSiteId => 'new-b/{slug}',
    ]);
    $entry = saveEntryWithSlug($oldSection, $entryType, 'moving', [$primarySiteId]);

    $this->entries->moveEntryToSection($this->entries->getEntryById($entry->id), $newSection);

    $content = DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->where('siteId', $otherSiteId)->value('content');
    expect(Json::decode($content)['generated'] ?? null)->toBe("moving $otherSiteId");
});

it('adds a moved entry to the sites only its new section supports', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $oldSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [$primarySiteId => 'old/{slug}']);
    $newSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'new-a/{slug}',
        $otherSiteId => 'new-b/{slug}',
    ]);
    $entry = saveEntryWithSlug($oldSection, $entryType, 'moving', [$primarySiteId]);

    $this->entries->moveEntryToSection($this->entries->getEntryById($entry->id), $newSection);

    expect(elementUri($entry->id, $otherSiteId))->toBe('new-b/moving')
        ->and(EntryElement::find()->siteId($otherSiteId)->search('moving')->ids())->toBe([$entry->id]);
});

/**
 * @param  int[]  $elementIds
 * @return int[]
 */
function elementSiteIds(array $elementIds): array
{
    return DB::table(Table::ELEMENTS_SITES)
        ->whereIn('elementId', $elementIds)
        ->distinct()
        ->orderBy('siteId')
        ->pluck('siteId')
        ->all();
}

it('updates child URIs when moving an entry out of a structure', function (): void {
    $siteId = Sites::getPrimarySite()->id;
    $entryType = EntryType::factory()->create();
    $structureSection = createSectionWithUriFormats(SectionType::Structure, $entryType, [
        $siteId => "{parent.uri ?? 'pages'}/{slug}",
    ]);
    $channel = createSectionWithUriFormats(SectionType::Channel, $entryType, [$siteId => 'news/{slug}']);
    $parent = saveEntryWithSlug($structureSection, $entryType, 'parent', [$siteId]);
    $child = saveEntryWithSlug($structureSection, $entryType, 'child', [$siteId], $parent->id);

    expect(elementUri($child->id, $siteId))->toBe('pages/parent/child');

    $this->entries->moveEntryToSection($this->entries->getEntryById($parent->id), $channel);

    expect(EntryElement::find()->id($child->id)->one()->level)->toBe(1)
        ->and(elementUri($child->id, $siteId))->toBe('pages/child');
});

it('updates child URIs in each site when moving an entry out of a structure', function (): void {
    $siteA = Sites::getPrimarySite()->id;
    $siteB = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $structureSection = createSectionWithUriFormats(SectionType::Structure, $entryType, [
        $siteA => '{slug}',
        $siteB => "{parent.uri ?? 'pages'}/{slug}",
    ], PropagationMethod::Custom);
    $channel = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $siteA => 'news/{slug}',
        $siteB => 'news/{slug}',
    ]);
    $parent = saveEntryWithSlug($structureSection, $entryType, 'parent', [$siteB, $siteA]);
    $child = saveEntryWithSlug($structureSection, $entryType, 'child', [$siteB, $siteA], $parent->id);
    $grandchild = saveEntryWithSlug($structureSection, $entryType, 'grandchild', [$siteB, $siteA], $child->id);
    $siteBChild = saveEntryWithSlug($structureSection, $entryType, 'site-b-child', [$siteB], $parent->id);

    expect(elementUri($grandchild->id, $siteB))->toBe('pages/parent/child/grandchild')
        ->and(elementUri($siteBChild->id, $siteB))->toBe('pages/parent/site-b-child');

    $this->entries->moveEntryToSection($this->entries->getEntryById($parent->id, $siteA), $channel);

    expect(elementUri($child->id, $siteA))->toBe('child')
        ->and(elementUri($child->id, $siteB))->toBe('pages/child')
        ->and(elementUri($grandchild->id, $siteB))->toBe('pages/child/grandchild')
        ->and(elementUri($siteBChild->id, $siteB))->toBe('pages/site-b-child');
});

it('updates URIs in both sites when moving a structure entry', function (string $status): void {
    $siteA = Sites::getPrimarySite()->id;
    $siteB = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [
        $siteA => '{parent.uri}/{slug}',
        $siteB => '{parent.uri}/{slug}',
    ]);
    $parent = saveEntryWithSlug($section, $entryType, 'parent', [$siteA, $siteB]);
    $child = saveEntryWithSlug($section, $entryType, 'child', [$siteA, $siteB]);
    $child->enabled = $status !== 'disabled';
    $child->postDate = $status === 'pending' ? now()->addDay() : now()->subDays(2);
    $child->expiryDate = $status === 'expired' ? now()->subDay() : null;
    expect(Elements::saveElement($child))->toBeTrue();
    expect($child->getStatus())->toBe($status);

    Structures::append($section->structureId, $child, $parent);

    expect(elementUri($child->id, $siteA))->toBe('parent/child')
        ->and(elementUri($child->id, $siteB))->toBe('parent/child');
})->with(['disabled', 'pending', 'expired', 'live']);

it('builds each site’s URI from that site’s parent when propagating a new structure entry', function (): void {
    $siteA = Sites::getPrimarySite()->id;
    $siteB = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [
        $siteA => '{slug}',
        $siteB => "{parent.uri ?? 'pages'}/{slug}",
    ]);
    $parent = saveEntryWithSlug($section, $entryType, 'parent', [$siteA, $siteB]);
    $child = saveEntryWithSlug($section, $entryType, 'child', [$siteA, $siteB], $parent->id);
    $grandchild = saveEntryWithSlug($section, $entryType, 'grandchild', [$siteA, $siteB], $child->id);

    expect(elementUri($child->id, $siteB))->toBe('pages/parent/child')
        ->and(elementUri($grandchild->id, $siteB))->toBe('pages/parent/child/grandchild');
});

it('ignores ancestors eager-loaded for another site when propagating a structure entry', function (): void {
    $siteA = Sites::getPrimarySite()->id;
    $siteB = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [
        $siteA => '{slug}',
        $siteB => "{parent.uri ?? 'pages'}/{slug}",
    ], PropagationMethod::Custom);
    $parent = saveEntryWithSlug($section, $entryType, 'parent', [$siteA, $siteB]);
    $child = saveEntryWithSlug($section, $entryType, 'child', [$siteA], $parent->id);

    $child = EntryElement::find()->id($child->id)->siteId($siteA)->with('ancestors')->one();
    $child->setEnabledForSite([$siteA => true, $siteB => true]);
    expect(Elements::saveElement($child))->toBeTrue()
        ->and(elementUri($child->id, $siteB))->toBe('pages/parent/child');
});

it('places an entry under a parent that only exists in another site', function (): void {
    $siteA = Sites::getPrimarySite()->id;
    $siteB = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [
        $siteA => '{slug}',
        $siteB => "{parent.uri ?? 'pages'}/{slug}",
    ], PropagationMethod::Custom);
    $parent = saveEntryWithSlug($section, $entryType, 'parent', [$siteA]);
    $child = saveEntryWithSlug($section, $entryType, 'child', [$siteB], $parent->id);

    expect(EntryElement::find()->id($child->id)->siteId($siteB)->one()->level)->toBe(2);
});
