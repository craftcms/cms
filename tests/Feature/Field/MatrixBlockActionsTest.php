<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Controls\NestedElementBlocks;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Gate;

use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;

/**
 * The per-block "⋮" menu is built server-side so both render paths get the same
 * items and the permission checks stay off the client.
 *
 * @see Matrix::blockActions()
 */

/** @return array{0: EntryElement, 1: string} */
function matrixActionsFixture(array $settings = []): array
{
    $innerField = Field::factory()->create([
        'name' => 'Inner Text',
        'handle' => 'actionsInnerText',
        'type' => PlainText::class,
    ]);

    $blockType = EntryType::factory()
        ->withField($innerField)
        ->create([
            'name' => 'Action Block',
            'handle' => 'actionBlock',
            'hasTitleField' => true,
        ]);

    $matrixField = Field::factory()->create([
        'name' => 'Actions Matrix',
        'handle' => 'actionsMatrix',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id], 'viewMode' => Matrix::VIEW_MODE_BLOCKS, ...$settings],
    ]);

    $entryModel = Entry::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($matrixField))
        ->create();

    /** @var EntryElement $entry */
    $entry = entryQuery()->id($entryModel->id)->one();
    $uid = Str::uuid()->toString();

    $entry->setFieldValueFromRequest('actionsMatrix', [
        'entries' => ["uid:$uid" => ['type' => $blockType->handle, 'title' => 'Block']],
        'sortOrder' => ["uid:$uid"],
    ]);
    Elements::saveElement($entry);

    /** @var EntryElement $reloaded */
    $reloaded = entryQuery()->id($entry->id)->status(null)->one();

    return [$reloaded, $uid];
}

function matrixActionsControl(EntryElement $owner): NestedElementBlocks
{
    /** @var Matrix $field */
    $field = app(Fields::class)->getFieldByHandle('actionsMatrix');

    /** @var NestedElementBlocks $control */
    $control = $field->uiControl(new FieldContext(
        path: 'actionsMatrix',
        value: $owner->getFieldValue('actionsMatrix'),
        element: $owner,
    ));

    return $control;
}

/** @return list<string> */
function matrixActionLabels(NestedElementBlocks $control, string $uid): array
{
    $actions = $control->props($control->getValue())['blocks'][$uid]['actions'] ?? [];

    return array_values(array_filter(array_map(
        fn (array $item): ?string => $item['label'] ?? null,
        $actions,
    )));
}

function makeMatrixActionsMultisite(EntryElement $owner): string
{
    $site = Site::factory()->create();
    Sites::refreshSites();
    SectionSiteSettings::factory()->create([
        'sectionId' => $owner->sectionId,
        'siteId' => $site->id,
        'hasUrls' => true,
    ]);
    Sections::refreshSections();

    return t($owner->getSite()->getName(), category: 'site');
}

beforeEach(fn () => actingAs(User::findOne()));

it('ships each block with its current site status', function () {
    [$owner, $uid] = matrixActionsFixture();
    $entry = matrixActionsControl($owner)->getValue()['entries'][$uid];

    expect($entry['enabledForSite'])->toBeTrue();
});

it('names each block for when it is folded up', function () {
    [$owner, $uid] = matrixActionsFixture();

    // The block's own fields aren't on screen once it's collapsed, so its UI
    // label stands in for them.
    expect(matrixActionsControl($owner)->props(matrixActionsControl($owner)->getValue())['blocks'][$uid]['label'])
        ->toBe('Block');
});

it('labels the add button with the field’s create button label', function () {
    [$owner] = matrixActionsFixture(['createButtonLabel' => 'Add a section']);
    $control = matrixActionsControl($owner);

    expect($control->props($control->getValue())['addLabel'])->toBe('Add a section');
});

it('builds a menu for each block', function () {
    [$owner, $uid] = matrixActionsFixture();
    $labels = matrixActionLabels(matrixActionsControl($owner), $uid);

    expect($labels)
        ->toContain('Collapse')
        ->toContain('Expand')
        ->toContain('Disable')
        ->toContain('Enable')
        ->toContain('Delete')
        ->toContain('Add Action Block above')
        // Needs a saved entry to have a CP edit URL to point at.
        ->toContain('Open in a new tab');
});

it('puts each entry type group’s add items in a submenu', function () {
    $image = EntryType::factory()->create(['name' => 'Image', 'handle' => 'image']);
    $video = EntryType::factory()->create(['name' => 'Video', 'handle' => 'video']);
    [$owner, $uid] = matrixActionsFixture();
    /** @var Matrix $field */
    $field = app(Fields::class)->getFieldByHandle('actionsMatrix');
    // Out of order, so the submenus have to follow the field's order of types
    // rather than group them by name.
    $field->setEntryTypes([
        ['id' => $image->id, 'group' => 'Media'],
        ['id' => $field->getEntryTypes()[0]->id],
        ['id' => $video->id, 'group' => 'Media'],
    ]);

    $control = matrixActionsControl($owner);
    $actions = $control->props($control->getValue())['blocks'][$uid]['actions'];
    $submenus = array_values(array_filter($actions, fn (array $item): bool => ($item['type'] ?? null) === 'submenu'));

    expect(array_column($submenus, 'label'))->toBe(['Add Media above', 'Add General above'])
        ->and(array_column($submenus[0]['items'], 'label'))->toBe(['Image', 'Video'])
        ->and($submenus[0]['items'][1]['action']['detail'])->toBe(['action' => 'add', 'uid' => $uid, 'entryType' => 'video'])
        ->and(array_column($submenus[1]['items'], 'label'))->toBe(['Action Block'])
        ->and(matrixActionLabels($control, $uid))->not->toContain('Add Action Block above');
});

it('identifies localized blocks from their owner’s supported sites', function () {
    [$owner] = matrixActionsFixture();
    $siteName = makeMatrixActionsMultisite($owner);
    $control = matrixActionsControl($owner);

    expect($control->props($control->getValue())['siteName'])->toBe($siteName);
});

it('keeps single-site status actions when the field does not propagate blocks', function () {
    [$owner, $uid] = matrixActionsFixture();
    makeMatrixActionsMultisite($owner);

    /** @var Matrix $field */
    $field = app(Fields::class)->getFieldByHandle('actionsMatrix');
    $field->propagationMethod = PropagationMethod::None;
    /** @var NestedElementBlocks $control */
    $control = $field->uiControl(new FieldContext(
        path: 'actionsMatrix',
        value: $owner->getFieldValue('actionsMatrix'),
        element: $owner,
    ));

    expect(matrixActionLabels($control, $uid))
        ->toContain('Disable')
        ->not->toContain('Disable globally');
});

it('keeps a block collapsed across a save', function () {
    [$owner, $uid] = matrixActionsFixture();

    // `collapsed` has no column — it only survives if the posted value is echoed
    // back onto the entry, or an autosave springs every collapsed block open.
    $owner->setFieldValueFromRequest('actionsMatrix', [
        'entries' => [$uid => ['type' => 'actionBlock', 'collapsed' => '1']],
        'sortOrder' => [$uid],
    ]);
    Elements::saveElement($owner);

    expect(matrixActionsControl($owner)->getValue()['entries'][$uid]['collapsed'])
        ->toBeTrue();
});

it('disables a block when the posted value says so', function () {
    [$owner, $uid] = matrixActionsFixture();

    $owner->setFieldValueFromRequest('actionsMatrix', [
        'entries' => [$uid => ['type' => 'actionBlock', 'enabled' => '']],
        'sortOrder' => [$uid],
    ]);
    Elements::saveElement($owner);

    /** @var EntryElement $reloaded */
    $reloaded = entryQuery()->id($owner->id)->status(null)->one();

    expect(matrixActionsControl($reloaded)->getValue()['entries'][$uid]['enabled'])
        ->toBeFalse();
});

it('applies a posted site status without changing the global status', function () {
    [$owner, $uid] = matrixActionsFixture();
    makeMatrixActionsMultisite($owner);

    $owner->setFieldValueFromRequest('actionsMatrix', [
        'entries' => [$uid => [
            'type' => 'actionBlock',
            'enabled' => '1',
            'enabledForSite' => '',
        ]],
        'sortOrder' => [$uid],
    ]);
    Elements::saveElement($owner);

    /** @var EntryElement $reloaded */
    $reloaded = entryQuery()->id($owner->id)->status(null)->one();
    $entries = $reloaded->getFieldValue('actionsMatrix')->status(null)->all();

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->enabled)->toBeTrue()
        ->and($entries[0]->getEnabledForSite())->toBeFalse();
});

it('offers the selection’s actions from the field menu, hidden until blocks are selected', function () {
    matrixActionsFixture();

    /** @var Matrix $field */
    $field = app(Fields::class)->getFieldByHandle('actionsMatrix');
    // The block view's items, without a whole field layout to render them in.
    $items = new ReflectionMethod($field, 'blockViewActionMenuItems')->invoke($field);
    $selection = array_values(array_filter(
        $items,
        fn (array $item): bool => ($item['action']['name'] ?? null) === 'craft:matrix-selection-action',
    ));

    expect(array_column($selection, 'label'))->toBe(['Select all entries', 'Deselect all entries', 'Collapse selected blocks', 'Disable selected entries'])
        ->and(array_column($selection, 'hidden'))->toBe([false, true, true, true])
        ->and(array_map(fn (array $item): string => $item['action']['detail']['action'], $selection))->toBe(['select', 'deselect', 'collapse', 'disable']);
});

it('groups the field menu items by what they do', function () {
    matrixActionsFixture();

    /** @var Matrix $field */
    $field = app(Fields::class)->getFieldByHandle('actionsMatrix');
    $items = new ReflectionMethod($field, 'blockViewActionMenuItems')->invoke($field);

    $kinds = array_map(fn (array $item): string => match (true) {
        ($item['type'] ?? null) === 'hr' => '---',
        ($item['action']['name'] ?? null) === 'craft:copy-nested-elements' => 'copy',
        ($item['action']['name'] ?? null) === 'craft:matrix-toggle-all' => 'fold',
        default => match ($item['action']['detail']['action'] ?? null) {
            'select', 'deselect' => 'select',
            'collapse', 'expand' => 'fold',
            'disable', 'enable' => 'enable',
        },
    }, $items);

    expect($kinds)->toBe([
        'select', 'select', '---',
        'fold', 'fold', 'fold', '---',
        'enable', '---',
        'copy',
    ]);
});

it('counts blocks afresh for Max Entries once the field has rendered', function () {
    [$owner, $uid] = matrixActionsFixture(['maxEntries' => 2, 'viewMode' => Matrix::VIEW_MODE_CARDS]);
    $block = fn () => entryQuery()->ownerId($owner->id)->status(null)->one();

    expect(Gate::allows('duplicate', $block()))->toBeTrue();

    app(Fields::class)->getFieldByHandle('actionsMatrix')->uiControl(new FieldContext(
        path: 'actionsMatrix',
        value: $owner->getFieldValue('actionsMatrix'),
        element: $owner,
    ));
    $owner->setFieldValueFromRequest('actionsMatrix', [
        'entries' => [$uid => ['type' => 'actionBlock'], 'new1' => ['type' => 'actionBlock', 'title' => 'Second']],
        'sortOrder' => [$uid, 'new1'],
    ]);
    Elements::saveElement($owner);

    expect(Gate::allows('duplicate', $block()))->toBeFalse();
});
