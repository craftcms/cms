<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\User\Models\User;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

/**
 * Creates a “Home” page whose layout has a Matrix field of text blocks, shown in the given view mode.
 */
function createPageWithMatrix(string $viewMode): EntryElement
{
    $titleLayout = fn () => FieldLayout::factory()->withContentTab([new EntryTitleField]);

    $blockType = EntryType::factory()->withFieldLayout($titleLayout())
        ->create(['name' => 'Text block', 'handle' => 'textBlock']);

    $blocks = Field::factory()->create([
        'name' => 'Blocks',
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id], 'viewMode' => $viewMode],
    ]);
    Fields::refreshFields();

    $pageType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([
            new EntryTitleField,
            new CustomField(config: ['fieldUid' => $blocks->uid]),
        ]))
        ->create(['name' => 'Page', 'handle' => 'page']);
    EntryTypes::refreshEntryTypes();

    $section = Section::factory()->withEntryTypes($pageType)->create(['name' => 'Pages', 'handle' => 'pages']);

    return Entry::factory()->forSection($section)->forEntryType($pageType)->createElement(['title' => 'Home']);
}

/**
 * @return list<string>
 */
function nestedEntryTitles(EntryElement $owner): array
{
    return EntryElement::find()->ownerId($owner->id)->field('blocks')->status(null)->orderBy('sortOrder')->collect()->pluck('title')->all();
}

beforeEach(fn () => actingAs(User::first()));

it('adds nested entries inline in blocks view', function () {
    $page = createPageWithMatrix(Matrix::VIEW_MODE_BLOCKS);

    visitCp("content/entries/pages/$page->id")
        ->click('#main >> role=button[name="New entry"]')
        ->type('role=group[name="Blocks"] >> role=listitem >> nth=0 >> role=textbox[name=/^Title/]', 'Intro')
        ->click('#main >> role=button[name="New entry"]')
        ->type('role=group[name="Blocks"] >> role=listitem >> nth=1 >> role=textbox[name=/^Title/]', 'Outro')
        ->click('#main >> role=button[name="Save"]')
        ->assertSee('Entry saved.');

    expect(nestedEntryTitles($page))->toBe(['Intro', 'Outro']);
});

it('creates nested entries in a slideout in cards view', function () {
    $page = createPageWithMatrix(Matrix::VIEW_MODE_CARDS);

    $editor = visitCp("content/entries/pages/$page->id")
        ->click('#main >> role=button[name="New entry"]')
        ->assertVisible('role=dialog >> input[name="title"]');

    assertNoAccessibilityIssues($editor)
        ->type('role=dialog >> input[name="title"]', 'Intro')
        ->click('role=dialog >> role=button[name="Create entry"]')
        ->assertMissing('role=dialog')
        ->assertSeeIn('#main', 'Intro')
        // The notice covers the Save button.
        ->click('.notification >> role=button[name="Close"]')
        ->click('#main >> role=button[name="Save"]')
        ->assertSee('Entry saved.');

    expect(nestedEntryTitles($page))->toBe(['Intro']);
});

it('identifies the invalid card until its title is corrected in the slideout', function () {
    $page = createPageWithMatrix(Matrix::VIEW_MODE_CARDS);
    $draft = app(Drafts::class)->createDraft($page, auth()->id());
    $draft->setFieldValue('blocks', [
        'new1' => ['type' => 'textBlock', 'title' => 'Intro'],
        'new2' => ['type' => 'textBlock', 'title' => 'Outro'],
    ]);
    expect(Elements::saveElement($draft))->toBeTrue();
    [$intro, $outro] = $draft->getFieldValue('blocks')->ids();
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $outro)->update(['title' => null]);

    visitCp("content/entries/pages/$page->id?draftId=$draft->draftId")
        ->click('#main >> role=button[name="Apply draft"]')
        ->assertSee('Couldn’t apply draft.')
        ->assertVisible("[data-nested-id='$outro'] >> role=img[name=\"Error\"]")
        ->assertMissing("[data-nested-id='$intro'] >> role=img[name=\"Error\"]")
        ->click("[data-nested-id='$outro'] >> role=button[name=/^Edit /]")
        ->type('role=dialog >> input[name="title"]', 'Closing credits')
        ->click('role=dialog >> role=button[name="Save"]')
        ->assertSeeIn("[data-nested-id='$outro']", 'Closing credits')
        ->assertMissing("[data-nested-id='$outro'] >> role=img[name=\"Error\"]")
        ->assertNoJavaScriptErrors();
});

// https://github.com/craftcms/cms/issues/22189
it('keeps a doubly nested entry changed in a saved draft out of the live entry', function () {
    $titleLayout = fn () => FieldLayout::factory()->withContentTab([new EntryTitleField]);

    $itemType = EntryType::factory()->withFieldLayout($titleLayout())->create(['name' => 'Item', 'handle' => 'item']);
    $items = Field::factory()->create([
        'name' => 'Items',
        'handle' => 'items',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$itemType->id], 'viewMode' => Matrix::VIEW_MODE_CARDS],
    ]);
    Fields::refreshFields();

    $groupType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([
            new EntryTitleField,
            new CustomField(config: ['fieldUid' => $items->uid]),
        ]))
        ->create(['name' => 'Group', 'handle' => 'group']);
    $groups = Field::factory()->create([
        'name' => 'Groups',
        'handle' => 'groups',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$groupType->id], 'viewMode' => Matrix::VIEW_MODE_CARDS],
    ]);
    Fields::refreshFields();

    $pageType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([
            new EntryTitleField,
            new CustomField(config: ['fieldUid' => $groups->uid]),
        ]))
        ->create(['name' => 'Page', 'handle' => 'page']);
    EntryTypes::refreshEntryTypes();
    $section = Section::factory()->withEntryTypes($pageType)->create([
        'name' => 'Pages',
        'handle' => 'pages',
        'enableVersioning' => true,
    ]);

    // 1. An entry with a group A that has one item, a1
    $page = Entry::factory()->forSection($section)->forEntryType($pageType)->createElement(['title' => 'Home']);
    $page->setFieldValue('groups', [
        'new1' => [
            'type' => 'group',
            'title' => 'A',
            'fields' => ['items' => ['new1' => ['type' => 'item', 'title' => 'a1']]],
        ],
    ]);
    expect(Elements::saveElement($page))->toBeTrue();
    $group = EntryElement::find()->ownerId($page->id)->field('groups')->status(null)->one();
    $liveItemTitles = fn () => EntryElement::find()->ownerId($group->id)->field('items')->status(null)->collect()->pluck('title')->all();
    expect($liveItemTitles())->toBe(['a1']);

    // 2. A saved draft of it
    $draft = app(Drafts::class)->createDraft($page, auth()->id());

    // Keep notices open until the test closes them, so a slow run doesn't lose one before clicking Close
    Cms::config()->cp->accessibilityDefaults['notificationDuration'] = 0;

    $browser = visitCp("content/entries/pages/$page->id?draftId=$draft->draftId");
    // The assertions don't retry, so each step waits for its own result before the next one runs.
    $waitFor = fn (string $selector, string $state = 'visible') => $browser->page()->locator($selector)->waitFor(['state' => $state]);
    // Closes the open notice, which covers the Save draft button, and saves the draft
    $saveDraft = function () use ($browser, $waitFor): void {
        $browser->click('.notification >> role=button[name="Close"]');
        $waitFor('.notification', 'hidden');
        $browser->click('#main >> role=button[name="Save draft"]');
        $waitFor('.notification >> text="Draft saved."');
    };

    // 3. Change A in the draft, save its slideout, and save the draft
    $browser
        ->click('#main >> role=button[name=/^Edit /]')
        ->type('role=dialog >> input[name="title"]', 'A changed')
        ->click('role=dialog >> role=button[name="Save"]');
    $waitFor('role=dialog', 'hidden');
    $waitFor('#main >> text="A changed"');
    $saveDraft();

    // 4. Open A again, and open a1 inside it
    $browser
        ->click('.notification >> role=button[name="Close"]')
        ->click('#main >> role=button[name=/^Edit /]')
        ->click('role=dialog >> role=button[name=/^Edit /]')
        // 5. Change a1 and save its slideout
        ->type('role=dialog >> nth=-1 >> input[name="title"]', 'a1 draft')
        ->click('role=dialog >> nth=-1 >> role=button[name="Save"]');
    $waitFor('role=dialog[name="A changed"] >> text="a1 draft"');

    // 6. The live group doesn’t have the change
    expect($liveItemTitles())->toBe(['a1']);

    // 7. Cancel A’s slideout, and save the draft
    $browser
        ->click('role=dialog[name="A changed"] >> role=button[name="Cancel"]')
        ->click('craft-dialog[label="Discard changes"] >> role=button[name="Discard"]');
    $waitFor('role=dialog[name="A changed"]', 'hidden');
    $saveDraft();

    expect($liveItemTitles())->toBe(['a1']);
    assertNoJavaScriptErrors($browser);
});

describe('with the workbench content', function () {
    beforeEach(fn () => seedWorkbenchContent());

    it('renders an entry with populated Matrix fields', function () {
        $entry = EntryElement::find()->section('matrixPlayground')->slug('populated-views')->one();

        assertCpPageRenders(cpEditPath($entry), 'Populated views');
    });
});
