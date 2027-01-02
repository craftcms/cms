<?php

declare(strict_types=1);

use CraftCms\Cms\Field\Dropdown;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\MultiSelect;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\RadioButtons;
use CraftCms\Cms\User\Models\User;

use function Pest\Laravel\actingAs;

beforeEach(fn () => actingAs(User::first()));

it('creates a plain text field and keeps editing it', function (): void {
    $page = visitCp('settings/fields')
        ->click('#cp-content-header >> role=link[name="New field"]')
        ->type('input[name="name"]', 'My Plain Text Field')
        ->assertValue('input[name="handle"]', 'myPlainTextField')
        ->click('#main >> role=button[name="Actions"]')
        ->click('role=button[name=/^Save and continue editing/]')
        ->assertSeeIn('#main h1', 'My Plain Text Field');

    $field = Field::query()->where('handle', 'myPlainTextField')->firstOrFail();

    expect($field->name)->toBe('My Plain Text Field')
        ->and($field->type)->toBe(PlainText::class);

    $page->assertPathEndsWith("/settings/fields/edit/$field->id");
});

it('removes group headings when switching a Dropdown to Radio Buttons', function (): void {
    Fields::saveField($field = new Dropdown([
        'name' => 'Ink',
        'handle' => 'ink',
        'options' => [
            ['optgroup' => 'Warm'],
            ['label' => 'Scarlet', 'value' => 'red', 'default' => true],
            ['optgroup' => 'Cool'],
            ['label' => 'Teal', 'value' => 'teal'],
        ],
    ]));

    visitCp("settings/fields/edit/$field->id")
        ->assertValue('role=textbox[name="Option Label, row 1"]', 'Warm')
        ->type('role=textbox[name="Option Label, row 4"]', 'Turquoise')
        ->click('role=combobox[name=/^Field Type/]')
        ->click('role=option[name="Radio Buttons"]')
        ->assertSee('Radio Button Options')
        ->assertValue('role=textbox[name="Option Label, row 1"]', 'Scarlet')
        ->assertValue('role=textbox[name="Option Label, row 2"]', 'Turquoise')
        ->type('role=textbox[name="Option Label, row 1"]', 'Crimson')
        ->keys('role=button[name="Reorder row 2"]', 'Enter')
        ->keys('role=button[name="Move up"]', 'Enter')
        ->assertValue('role=textbox[name="Option Label, row 1"]', 'Turquoise')
        ->click('role=combobox[name=/^Field Type/]')
        ->click('role=option[name="Dropdown"]')
        ->assertSee('Dropdown Options')
        ->assertValue('role=textbox[name="Option Label, row 1"]', 'Warm')
        ->assertValue('role=textbox[name="Option Label, row 2"]', 'Turquoise')
        ->assertValue('role=textbox[name="Option Label, row 3"]', 'Cool')
        ->assertValue('role=textbox[name="Option Label, row 4"]', 'Crimson')
        ->click('role=combobox[name=/^Field Type/]')
        ->click('role=option[name="Radio Buttons"]')
        ->assertSee('Radio Button Options')
        ->click('role=button[name="Save"]')
        ->assertPathEndsWith('/settings/fields')
        ->assertNoJavaScriptErrors();

    $saved = Field::findOrFail($field->id);
    expect($saved->type)->toBe(RadioButtons::class)
        ->and(array_column($saved->settings['options'], 'label'))->toBe(['Turquoise', 'Crimson'])
        ->and(array_column($saved->settings['options'], 'value'))->toBe(['teal', 'red'])
        ->and($saved->settings['options'][1]['default'])->toBeTrue();
});

it('keeps options in their groups after inserting and deleting rows in Radio Buttons', function (): void {
    Fields::saveField($field = new Dropdown([
        'name' => 'Ink',
        'handle' => 'ink',
        'options' => [
            ['optgroup' => 'Warm'],
            ['label' => 'Scarlet', 'value' => 'red'],
            ['label' => 'Amber', 'value' => 'gold'],
            ['optgroup' => 'Cool'],
            ['label' => 'Teal', 'value' => 'teal'],
        ],
    ]));

    visitCp("settings/fields/edit/$field->id")
        ->assertValue('role=textbox[name="Option Label, row 1"]', 'Warm')
        ->click('role=combobox[name=/^Field Type/]')
        ->click('role=option[name=/^Radio Buttons/]')
        ->assertSee('Radio Button Options')
        ->assertValue('role=textbox[name="Option Label, row 1"]', 'Scarlet')
        ->click('role=button[name="Delete row 1"]')
        ->assertValue('role=textbox[name="Option Label, row 1"]', 'Amber')
        ->keys('role=textbox[name="Option Label, row 1"]', 'Shift+Enter')
        ->assertValue('role=textbox[name="Option Label, row 2"]', 'Amber')
        ->type('role=textbox[name="Option Label, row 1"]', 'Orange')
        ->type('role=textbox[name="Value, row 1"]', 'orange')
        ->click('role=combobox[name=/^Field Type/]')
        ->click('role=option[name="Dropdown"]')
        ->assertSee('Dropdown Options')
        ->assertValue('role=textbox[name="Option Label, row 2"]', 'Orange')
        ->assertValue('role=textbox[name="Option Label, row 3"]', 'Amber')
        ->assertValue('role=textbox[name="Option Label, row 4"]', 'Cool')
        ->assertNoJavaScriptErrors();
});

it('saves both groups and edited labels when switching a Dropdown to Multi-select', function (): void {
    Fields::saveField($field = new Dropdown([
        'name' => 'Ink',
        'handle' => 'ink',
        'options' => [
            ['optgroup' => 'Warm'],
            ['label' => 'Scarlet', 'value' => 'red'],
            ['optgroup' => 'Cool'],
            ['label' => 'Teal', 'value' => 'teal'],
        ],
    ]));

    visitCp("settings/fields/edit/$field->id")
        ->type('role=textbox[name="Option Label, row 2"]', 'Crimson')
        ->click('role=combobox[name=/^Field Type/]')
        ->click('role=option[name=/^Multi-select/]')
        ->assertSee('Multi-select Options')
        ->assertValue('role=textbox[name="Option Label, row 1"]', 'Warm')
        ->assertValue('role=textbox[name="Option Label, row 3"]', 'Cool')
        ->click('role=button[name="Save"]')
        ->assertPathEndsWith('/settings/fields')
        ->click('role=link[name="Ink"]')
        ->assertSee('Multi-select Options')
        ->assertValue('role=textbox[name="Option Label, row 1"]', 'Warm')
        ->assertValue('role=textbox[name="Option Label, row 2"]', 'Crimson')
        ->assertValue('role=textbox[name="Option Label, row 3"]', 'Cool')
        ->assertValue('role=textbox[name="Option Label, row 4"]', 'Teal')
        ->assertNoJavaScriptErrors();

    expect(Field::findOrFail($field->id)->type)->toBe(MultiSelect::class);
});

it('forgets the original headings after saving Radio Buttons in a slideout', function (): void {
    Fields::saveField($field = new Dropdown([
        'name' => 'Ink',
        'handle' => 'ink',
        'options' => [['optgroup' => 'Warm'], ['label' => 'Scarlet', 'value' => 'red']],
    ]));

    $page = visitCp('settings/fields')->assertSeeIn('#main table', 'Ink');
    $page->script("window.dispatchEvent(new CustomEvent('craft:edit-field', {detail: {fieldId: $field->id}}))");

    $page->assertValue('role=textbox[name="Option Label, row 1"]', 'Warm')
        ->click('role=combobox[name=/^Field Type/]')
        ->click('role=option[name="Radio Buttons"]')
        ->assertSee('Radio Button Options')
        ->keys('role=textbox[name="Option Label, row 1"]', 'ControlOrMeta+s')
        ->assertSee('Field saved.')
        ->click('role=combobox[name=/^Field Type/]')
        ->click('role=option[name="Dropdown"]')
        ->assertSee('Dropdown Options')
        ->assertValue('role=textbox[name="Option Label, row 1"]', 'Scarlet')
        ->assertNoJavaScriptErrors();
});

describe('with the workbench content', function (): void {
    beforeEach(fn () => seedWorkbenchContent());

    it('renders the field pages', function (string $path, string $heading): void {
        assertCpPageRenders($path, $heading);
    })->with([
        'fields' => ['settings/fields', 'Fields'],
        'new field' => ['settings/fields/new', 'Create a new field'],
        'markdown field' => [fn () => 'settings/fields/edit/'.Fields::getFieldByHandle('body')->id, 'Body'],
        'link field' => [fn () => 'settings/fields/edit/'.Fields::getFieldByHandle('linkField')->id, 'Link'],
    ]);
});
