<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\RequestedSite;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Models\User;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(User::first());

    $this->entryType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([new EntryTitleField]))
        ->create(['name' => 'Article', 'handle' => 'article']);

    $this->section = Section::factory()
        ->withEntryTypes($this->entryType)
        ->create(['name' => 'Articles', 'handle' => 'articles', 'enableVersioning' => true]);
});

it('creates an entry', function (): void {
    $page = visitCp('content/entries/articles')
        ->click('#main >> role=link[name="New entry"]')
        ->assertSeeIn('#main h1', 'Create a new entry');

    assertNoAccessibilityIssues($page)
        ->type('input[name="title"]', 'Hello world')
        ->click('#main >> role=button[name="Create entry"]')
        ->assertVisible('#main tbody >> role=link[name="Hello world"]')
        ->assertPathEndsWith('/content/entries/articles')
        ->assertSee('Entry created.');

    $entry = EntryElement::find()->section('articles')->title('Hello world')->one();

    expect($entry)->not->toBeNull()
        ->and($entry->slug)->toBe('hello-world')
        ->and($entry->getIsDraft())->toBeFalse();
});

it('lets authors choose a site when the section is unavailable in the current site', function (): void {
    $primary = Site::first();
    $french = Site::factory()->create(['name' => 'French', 'handle' => 'fr', 'groupId' => $primary->groupId]);
    Site::factory()->create(['name' => 'Dutch', 'handle' => 'nl', 'groupId' => $primary->groupId]);
    Section::factory()->withEntryTypes($this->entryType)->withSites($french)
        ->create(['handle' => 'news', 'propagationMethod' => PropagationMethod::None]);

    $page = visitCp('content/news/new?site=nl')
        ->assertVisible("#main >> role=link[name=\"$primary->name\"]")
        ->assertMissing('#main >> role=link[name="Dutch"]');

    app(RequestedSite::class)->reset();
    assertNoAccessibilityIssues($page)
        ->click('#main >> role=link[name="French"]')
        ->assertSeeIn('#main h1', 'Create a new entry')
        ->type('input[name="title"]', 'Paris')
        ->click('#main >> role=button[name="Create entry"]')
        ->assertSee('Entry created.');

    expect(EntryElement::find()->section('news')->site('*')->title('Paris')->one()?->siteId)->toBe($french->id);
    assertNoJavaScriptErrors($page);
});

it('saves changes to an entry', function (): void {
    $entry = Entry::factory()->forSection($this->section)->forEntryType($this->entryType)
        ->createElement(['title' => 'First draft']);

    visitCp('content/entries/articles')
        ->click('#main tbody >> role=link[name="First draft"]')
        ->assertValue('input[name="title"]', 'First draft')
        ->type('input[name="title"]', 'Final copy')
        ->click('#main >> role=button[name="Save"]')
        ->assertSee('Entry saved.')
        ->assertVisible('#main tbody >> role=link[name="Final copy"]');

    expect(EntryElement::find()->id($entry->id)->one()->title)->toBe('Final copy');
});

it('autosaves unsaved changes without touching the live entry', function (): void {
    $entry = Entry::factory()->forSection($this->section)->forEntryType($this->entryType)
        ->createElement(['title' => 'First draft']);

    visitCp("content/entries/articles/$entry->id")
        ->type('input[name="title"]', 'Work in progress')
        ->assertSee('Showing your unsaved changes.')
        ->refresh()
        ->assertValue('input[name="title"]', 'Work in progress');

    expect(EntryElement::find()->id($entry->id)->one()->title)->toBe('First draft')
        ->and(EntryElement::find()->provisionalDrafts()->draftOf($entry->id)->one()?->title)->toBe('Work in progress');
});

it('discards unsaved changes', function (): void {
    $entry = Entry::factory()->forSection($this->section)->forEntryType($this->entryType)
        ->createElement(['title' => 'First draft']);

    visitCp("content/entries/articles/$entry->id")
        ->type('input[name="title"]', 'Work in progress')
        ->click('#main >> role=button[name="Discard changes"]')
        ->assertValue('input[name="title"]', 'First draft')
        ->assertDontSee('Showing your unsaved changes.');

    expect(EntryElement::find()->provisionalDrafts()->draftOf($entry->id)->exists())->toBeFalse();
});

it('applies a draft to the live entry', function (): void {
    $entry = Entry::factory()->forSection($this->section)->forEntryType($this->entryType)
        ->createElement(['title' => 'First draft']);

    $page = visitCp("content/entries/articles/$entry->id")
        ->click('#main >> role=button[name="Create a draft"]')
        ->assertQueryStringHas('draftId')
        // Creating the draft also says "Draft saved."
        ->click('#messages >> role=button[name="Close"]')
        ->assertDontSee('Draft saved.')
        ->type('input[name="title"]', 'Second thoughts')
        ->click('#main >> role=button[name="Save draft"]')
        ->assertSee('Draft saved.');

    expect(EntryElement::find()->id($entry->id)->one()->title)->toBe('First draft')
        ->and(EntryElement::find()->drafts()->draftOf($entry->id)->one()?->title)->toBe('Second thoughts');

    $page->click('#main >> role=button[name="Apply draft"]')
        ->assertQueryStringMissing('draftId');

    expect(EntryElement::find()->id($entry->id)->one()->title)->toBe('Second thoughts')
        ->and(EntryElement::find()->drafts()->draftOf($entry->id)->exists())->toBeFalse();
});

it('reverts an entry to an earlier revision', function (): void {
    $entry = Entry::factory()->forSection($this->section)->forEntryType($this->entryType)
        ->createElement(['title' => 'Original']);
    $entry->title = 'Rewritten';
    Elements::saveElement($entry);

    visitCp("content/entries/articles/$entry->id")
        ->click('role=button[name="Versions"]')
        ->click('role=link[name="Revision 1"]')
        ->assertSee('You’re viewing a revision.')
        ->assertSeeIn('#main h1', 'Original')
        ->click('#main >> role=button[name="Revert content from this revision"]')
        ->assertQueryStringMissing('revisionId');

    expect(EntryElement::find()->id($entry->id)->one()->title)->toBe('Original');
});

describe('with the workbench content', function (): void {
    beforeEach(fn () => seedWorkbenchContent());

    it('renders the entry pages', function (string $path, string $heading): void {
        assertCpPageRenders($path, $heading);
    })->with([
        'all entries' => ['content/entries', 'All entries'],
        'channel' => ['content/entries/posts', 'Posts'],
        'structure' => ['content/entries/pages', 'Pages'],
        'structure view' => ['content/entries/pages?viewMode=structure', 'Pages'],
        'field showcase' => ['content/entries/showcase', 'Field Showcase'],
        'entry' => [fn () => cpEditPath(EntryElement::find()->section('posts')->title('Welcome to Craft 6')->one()), 'Welcome to Craft 6'],
        'entry activity' => [fn () => cpEditPath(EntryElement::find()->section('posts')->title('Welcome to Craft 6')->one()).'/activity', 'Activity for “Welcome to Craft 6”'],
        'field showcase entry' => [fn () => cpEditPath(EntryElement::find()->section('showcase')->slug('kitchen-sink')->one()), 'Kitchen sink'],
        'field showcase activity' => [fn () => cpEditPath(EntryElement::find()->section('showcase')->slug('kitchen-sink')->one()).'/activity', 'Activity for “Kitchen sink”'],
        'field showcase revisions' => [fn () => cpEditPath(EntryElement::find()->section('showcase')->slug('kitchen-sink')->one()).'/revisions', 'Revisions for “Kitchen sink”'],
    ]);
});
