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
 * Creates a “Home” page whose layout has a Matrix field of text blocks, shown in the given view mode, with any other
 * field settings given.
 */
function createPageWithMatrix(string $viewMode, array $settings = []): EntryElement
{
    $titleLayout = fn () => FieldLayout::factory()->withContentTab([new EntryTitleField]);

    $blockType = EntryType::factory()->withFieldLayout($titleLayout())
        ->create(['name' => 'Text block', 'handle' => 'textBlock']);

    $blocks = Field::factory()->create([
        'name' => 'Blocks',
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id], 'viewMode' => $viewMode, ...$settings],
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

/**
 * Creates a “Home” page with a cards-view “Groups” Matrix field, holding a “Group” entry titled “A”, whose own
 * cards-view “Items” Matrix field holds an “Item” entry titled “a1”.
 */
function createPageWithNestedMatrix(): EntryElement
{
    $titleLayout = fn () => FieldLayout::factory()->withContentTab([new EntryTitleField]);
    $cardsField = function (string $name, string $handle, EntryType $entryType): Field {
        $field = Field::factory()->create([
            'name' => $name,
            'handle' => $handle,
            'type' => Matrix::class,
            'settings' => ['entryTypes' => [$entryType->id], 'viewMode' => Matrix::VIEW_MODE_CARDS],
        ]);
        Fields::refreshFields();

        return $field;
    };

    $itemType = EntryType::factory()->withFieldLayout($titleLayout())->create(['name' => 'Item', 'handle' => 'item']);
    $items = $cardsField('Items', 'items', $itemType);

    $groupType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([
            new EntryTitleField,
            new CustomField(config: ['fieldUid' => $items->uid]),
        ]))
        ->create(['name' => 'Group', 'handle' => 'group']);
    $groups = $cardsField('Groups', 'groups', $groupType);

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

    $page = Entry::factory()->forSection($section)->forEntryType($pageType)->createElement(['title' => 'Home']);
    $page->setFieldValue('groups', [
        'new1' => [
            'type' => 'group',
            'title' => 'A',
            'fields' => [
                'items' => [
                    'new1' => ['type' => 'item', 'title' => 'a1'],
                ],
            ],
        ],
    ]);
    expect(Elements::saveElement($page))->toBeTrue();

    return $page;
}

/**
 * Saves the slideout of the page's group twice, opening it afresh each time and letting it autosave first, which gives
 * the group's derivative its own copy of the item. Then renames the item from within the group's slideout, and saves
 * both slideouts.
 * (https://github.com/craftcms/cms/issues/22190)
 */
function renameItemAfterSavingGroupTwice(string $path): void
{
    $group = '#main >> role=group[name="Groups"] >> role=button[name=/^Edit /]';

    foreach (['A edited', 'A edited again'] as $title) {
        $page = visitCp($path)
            ->click($group)
            ->type('role=dialog >> input[name="title"]', $title);

        // Saving the group's provisional draft, rather than the group itself, is what copies the item
        $draftSaved = fn (): bool => EntryElement::find()->provisionalDrafts()->title($title)->status(null)->exists();
        $deadline = microtime(true) + 5;
        while (! $draftSaved() && microtime(true) < $deadline) {
            $page->wait(0.2);
        }
        expect($draftSaved())->toBeTrue();

        $page
            ->click('role=dialog >> role=button[name="Save"]')
            ->assertMissing('role=dialog');
    }

    visitCp($path)
        ->click($group)
        ->click('#slideout-1 >> role=group[name="Items"] >> role=button[name=/^Edit /]')
        ->assertValue('#slideout-2 >> input[name="title"]', 'a1')
        ->type('#slideout-2 >> input[name="title"]', 'a1 changed')
        ->click('#slideout-2 >> role=button[name="Save"]')
        ->assertSeeIn('#slideout-1 >> role=group[name="Items"]', 'a1 changed')
        ->click('#slideout-1 >> role=button[name="Save"]')
        ->assertMissing('role=dialog');
}

/**
 * @return array{string|null, list<string>}
 */
function liveGroupAndItemTitles(EntryElement $page): array
{
    $group = EntryElement::find()->ownerId($page->id)->field('groups')->status(null)->one();

    return [
        $group?->title,
        EntryElement::find()->ownerId($group?->id)->field('items')->status(null)->collect()->pluck('title')->all(),
    ];
}

beforeEach(fn () => actingAs(User::first()));

it('keeps a change to a nested entry’s own nested entry after the nested entry’s slideout was saved twice', function (): void {
    $page = createPageWithNestedMatrix();

    renameItemAfterSavingGroupTwice("content/entries/pages/$page->id");

    visitCp("content/entries/pages/$page->id")
        ->click('#main >> role=button[name="Save"]')
        ->assertSee('Entry saved.');

    expect(liveGroupAndItemTitles($page))->toBe(['A edited again', ['a1 changed']]);
});

it('applies a change to a nested entry’s own nested entry from a draft after the nested entry’s slideout was saved twice', function (): void {
    $page = createPageWithNestedMatrix();
    $draft = app(Drafts::class)->createDraft($page, auth()->id());

    renameItemAfterSavingGroupTwice("content/entries/pages/$page->id?draftId=$draft->draftId");

    visitCp("content/entries/pages/$page->id?draftId=$draft->draftId")
        ->click('#main >> role=button[name="Apply draft"]')
        ->assertSee('Draft applied.');

    expect(liveGroupAndItemTitles($page))->toBe(['A edited again', ['a1 changed']]);
});

it('adds nested entries inline in blocks view', function (): void {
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

it('creates nested entries in a slideout in cards view', function (): void {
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

it('identifies the invalid card until its title is corrected in the slideout', function (): void {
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
it('keeps a doubly nested entry changed in a saved draft out of the live entry', function (): void {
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

describe('with the workbench content', function (): void {
    beforeEach(fn () => seedWorkbenchContent());

    it('renders an entry with populated Matrix fields', function (): void {
        $entry = EntryElement::find()->section('matrixPlayground')->slug('populated-views')->one();

        assertCpPageRenders(cpEditPath($entry), 'Populated views');
    });

    it('keeps inline edits to a nested draft out of the published entry when saving its owner', function (): void {
        $owner = EntryElement::find()->section('matrixPlayground')->slug('populated-views')->one();
        $entry = $owner->getFieldValue('matrixIndex')->one();
        $original = $entry->getFieldValue('matrixText');
        $draft = app(Drafts::class)->createDraft($entry, auth()->id());

        $browser = visitCp(cpEditPath($owner))
            ->click('role=tab[name="Index"]')
            ->click('role=group[name="Index"] >> role=combobox[name="Status"]')
            ->click('role=option[name="Drafts"]')
            ->assertSeeIn('role=group[name="Index"]', $draft->draftName)
            ->click('role=group[name="Index"] >> role=button[name="Edit inline"]')
            ->type("textarea[name='inline[element-$draft->id][fields][matrixText]']", 'Draft text')
            ->click('role=group[name="Index"] >> role=button[name="Save"]')
            ->assertSee('Changes saved.');

        assertNoJavaScriptErrors($browser);
        visitCp(cpEditPath($owner))
            ->click('#main >> role=button[name="Save"]')
            ->assertSee('Entry saved.')
            ->assertNoJavaScriptErrors();

        expect(EntryElement::find()->id($entry->id)->one()->getFieldValue('matrixText'))->toBe($original)
            ->and(EntryElement::find()->draftId($draft->draftId)->one()->getFieldValue('matrixText'))->toBe('Draft text');
    });
});

it('offers Duplicate only while the field has room for another entry', function (string $viewMode, string $introMenu, string $outroMenu, string $delete, bool $confirm, string $item): void {
    $page = createPageWithMatrix($viewMode, ['maxEntries' => 2]);
    $page->setFieldValue('blocks', [
        'new1' => ['type' => 'textBlock', 'title' => 'Intro'],
        'new2' => ['type' => 'textBlock', 'title' => 'Outro'],
    ]);
    expect(Elements::saveElement($page))->toBeTrue();
    // Matches an enabled Duplicate item, whether a full field hides it or disables it
    $duplicate = 'craft-action-item:visible:text-is("Duplicate"):not([disabled]):not([aria-disabled="true"])';
    $deleteItem = "craft-action-item:visible:text-is(\"$delete\")";

    $editor = visitCp("content/entries/pages/$page->id")
        ->click($introMenu)
        // Waits for the menu to open, so the next assertion can't pass before it does
        ->assertVisible($deleteItem)
        ->assertMissing($duplicate)
        // Closes the menu, which can cover the other entry's actions button
        ->click($introMenu)
        ->click($outroMenu)
        ->click($deleteItem);

    if ($confirm) {
        $editor->click('craft-dialog[label="Delete"] >> role=button[name="Delete"]');
    }

    $editor
        ->assertCount("role=group[name=\"Blocks\"] >> $item", 1)
        ->click($introMenu)
        ->assertVisible($duplicate);
})->with([
    'blocks' => [
        Matrix::VIEW_MODE_BLOCKS,
        'role=group[name="Blocks"] >> role=button[name="Text block actions"] >> nth=0',
        'role=group[name="Blocks"] >> role=button[name="Text block actions"] >> nth=1',
        'Delete',
        false,
        '[data-matrix-block]',
    ],
    'cards' => [Matrix::VIEW_MODE_CARDS, 'role=button[name="Actions for Intro"]', 'role=button[name="Actions for Outro"]', 'Delete entry', true, '[data-nested-id]'],
    'element index' => [Matrix::VIEW_MODE_INDEX, 'role=button[name="Actions for Intro"]', 'role=button[name="Actions for Outro"]', 'Delete entry', true, '[data-nested-id]'],
]);

it('adds the only entry a blocks field allows on its own, and offers to copy it', function (): void {
    $page = createPageWithMatrix(Matrix::VIEW_MODE_BLOCKS, ['minEntries' => 1, 'maxEntries' => 1]);
    $block = 'role=group[name="Blocks"] >> [data-matrix-block]';

    visitCp("content/entries/pages/$page->id")
        ->assertCount($block, 1)
        ->assertMissing('#main >> role=button[name="New entry"]')
        ->click('role=group[name="Blocks"] >> role=button[name="Text block actions"]')
        ->assertVisible('craft-action-item:visible:text-is("Copy")')
        ->assertMissing('craft-action-item:visible:text-is("Duplicate")');
});

it('removes a new block when its owner’s changes are discarded', function (): void {
    $page = createPageWithMatrix(Matrix::VIEW_MODE_BLOCKS);

    visitCp("content/entries/pages/$page->id")
        ->click('#main >> role=button[name="New entry"]')
        ->type('role=group[name="Blocks"] >> role=listitem >> nth=0 >> role=textbox[name=/^Title/]', 'Intro')
        ->assertSee('Showing your unsaved changes.')
        ->click('#main >> role=button[name="Discard changes"]')
        ->assertDontSee('Showing your unsaved changes.')
        ->assertMissing('role=group[name="Blocks"] >> [data-matrix-block]');

    expect(nestedEntryTitles($page))->toBe([]);
});
