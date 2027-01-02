<?php

declare(strict_types=1);

use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Events\FieldActionMenuItemsResolving;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\MissingField;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\Events\FieldLayoutComponentActionMenuItemsResolving;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\TitleField;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\ActionMenu;
use CraftCms\Cms\Ui\Nodes\CopyAttribute;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Users;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

function fieldActionNodes(
    BaseField $field,
    ControlMode $mode = ControlMode::Editable,
): array {
    return $field->uiNode(new FieldLayoutElementContext(null, new UiContext, $mode))->children();
}

function customTextField(): CustomField
{
    return new CustomField(new PlainText(['id' => 1, 'handle' => 'body', 'name' => 'Body']));
}

beforeEach(function (): void {
    $this->admin = User::findOne();
    actingAs($this->admin);
});

it('gives a native field a copy-attribute action menu', function (): void {
    $nodes = fieldActionNodes(new TitleField);

    expect($nodes)->toHaveCount(1)
        ->and($nodes[0])->toBeInstanceOf(ActionMenu::class)
        ->and($nodes[0]->uid())->toBe('field-actions:title:menu');

    $item = collect($nodes[0]->props()['items'])->firstWhere('label', 'Copy attribute name');

    expect($item['action'])->toBe([
        'type' => 'event',
        'name' => 'craft:copy-text-prompt',
        'detail' => ['label' => 'Attribute Name', 'value' => 'title'],
    ]);
});

it('gives a custom field the Field settings item alongside Copy field handle', function (): void {
    $items = fieldActionNodes(customTextField())[0]->props()['items'];
    $labels = array_column($items, 'label');

    expect($labels)->toContain('Field settings')
        ->and($labels)->toContain('Copy field handle');

    $settings = collect($items)->firstWhere('label', 'Field settings');

    expect($settings['icon'])->toBe('gear')
        ->and($settings['action'])->toBe([
            'type' => 'event',
            'name' => 'craft:edit-field',
            'detail' => ['fieldId' => 1],
        ]);
});

it('shows a non-admin only the value actions', function (): void {
    $user = UserModel::factory()->createElement(['admin' => false]);
    actingAs($user);

    $nodes = fieldActionNodes(customTextField());

    expect($nodes)->toHaveCount(1)
        ->and(array_column($nodes[0]->props()['items'], 'label'))->toBe(['Copy value', 'Paste value']);
});

it('offers to copy and paste the value of a field whose control can be read and written', function (): void {
    $items = collect(fieldActionNodes(customTextField())[0]->props()['items'])->keyBy('label');

    expect($items['Copy value']['action'])->toBe([
        'type' => 'event',
        'name' => 'craft:copy-field-value',
    ])
        ->and($items['Copy value'])->not->toHaveKey('hidden')
        ->and($items['Paste value']['action'])->toBe([
            'type' => 'event',
            'name' => 'craft:paste-field-value',
        ])
        // Shown by the browser once a value the field’s control takes is copied
        ->and($items['Paste value']['hidden'])->toBeTrue();
});

it('only lets a relation field take values copied from itself', function (): void {
    $context = new FieldContext(['fields', 'related']);
    $related = new Entries(['uid' => 'related-uid', 'handle' => 'related', 'name' => 'Related']);
    $featured = new Entries(['uid' => 'featured-uid', 'handle' => 'featured', 'name' => 'Featured']);

    expect($related->uiControl($context)->getValueScope())->toBe('related-uid')
        ->and($featured->uiControl($context)->getValueScope())->toBe('featured-uid')
        ->and(new PlainText(['uid' => 'body-uid'])->uiControl($context)->getValueScope())->toBeNull();
});

it('only offers to paste a value into an editable field', function (): void {
    $labels = array_column(fieldActionNodes(customTextField(), ControlMode::ReadOnly)[0]->props()['items'], 'label');

    expect($labels)->toContain('Copy value')
        ->not->toContain('Paste value');
});

it('offers no value actions for a field whose control can’t be read and written', function (): void {
    $field = new CustomField(new MissingField(['id' => 1, 'handle' => 'gone', 'name' => 'Gone', 'expectedType' => 'Foo\\Bar']));
    $labels = array_column(fieldActionNodes($field)[0]->props()['items'], 'label');

    expect($labels)->toContain('Copy field handle')
        ->not->toContain('Copy value')
        ->not->toContain('Paste value');
});

it('swaps Copy field handle for the inline chip when the preference is on', function (): void {
    expect(fieldActionNodes(customTextField()))
        ->each->not->toBeInstanceOf(CopyAttribute::class);

    app(Users::class)->saveUserPreferences($this->admin, ['showFieldHandles' => true]);
    actingAs($this->admin);

    $nodes = fieldActionNodes(customTextField());
    $chip = collect($nodes)->first(fn ($node) => $node instanceof CopyAttribute);
    $labels = array_column(collect($nodes)->first(fn ($n) => $n instanceof ActionMenu)->props()['items'], 'label');

    expect($chip)->not->toBeNull()
        ->and($chip->uid())->toBe('field-actions:fields.body:handle')
        ->and($chip->props()['value'])->toBe('body')
        ->and($labels)->not->toContain('Copy field handle');
});

it('lets a listener amend the items', function (): void {
    Event::listen(function (FieldLayoutComponentActionMenuItemsResolving $event): void {
        expect($event->element)->toBeNull()
            ->and($event->mode)->toBe(ControlMode::Editable)
            ->and($event->fieldLayoutComponent)->toBeInstanceOf(TitleField::class);

        $event->items[] = ['label' => 'From a plugin', 'icon' => 'gear'];
    });

    $labels = array_column(fieldActionNodes(new TitleField)[0]->props()['items'], 'label');

    expect($labels)->toContain('From a plugin');
});

it('keeps field and field layout component listeners separate', function (): void {
    Event::listen(function (FieldActionMenuItemsResolving $event): void {
        $event->items[] = ['label' => 'From a field listener'];
    });
    Event::listen(function (FieldLayoutComponentActionMenuItemsResolving $event): void {
        $event->items[] = ['label' => 'From a field layout component listener'];
    });

    $field = new PlainText(['id' => 1, 'handle' => 'body', 'name' => 'Body']);
    $fieldLabels = array_column($field->getActionMenuItems(), 'label');
    $componentLabels = array_column(fieldActionNodes(new CustomField($field))[0]->props()['items'], 'label');

    expect($fieldLabels)
        ->toContain('From a field listener')
        ->not->toContain('From a field layout component listener')
        ->and($componentLabels)
        ->toContain('From a field layout component listener')
        ->not->toContain('From a field listener');
});

it('only contributes input actions in a field layout context', function (): void {
    $field = new Matrix([
        'id' => 1,
        'handle' => 'content',
        'name' => 'Content',
        'viewMode' => Matrix::VIEW_MODE_BLOCKS,
    ]);
    $context = new FieldLayoutElementContext(null, new UiContext);

    $fieldLabels = array_column($field->getActionMenuItems(), 'label');
    $componentLabels = array_column($field->getFieldLayoutActionMenuItems($context), 'label');

    expect($fieldLabels)
        ->toContain('Field settings')
        ->not->toContain('Expand all blocks')
        ->and($componentLabels)
        ->toContain('Field settings', 'Expand all blocks');
});

it('reports the control mode to listeners', function (): void {
    Event::listen(function (FieldLayoutComponentActionMenuItemsResolving $event): void {
        expect($event->mode)->toBe(ControlMode::ReadOnly);
    });

    fieldActionNodes(new TitleField, ControlMode::ReadOnly);
});

it('shows no action menu for a field without a visible label or instructions', function (): void {
    $field = customTextField()->label('__blank__');

    expect(collect(fieldActionNodes($field))->contains(fn ($node) => $node instanceof ActionMenu))->toBeFalse();
});

it('keeps the action menu for a field with a hidden label but instructions', function (): void {
    $field = customTextField()->label('__blank__');
    $field->instructions = 'Write something.';

    expect(collect(fieldActionNodes($field))->contains(fn ($node) => $node instanceof ActionMenu))->toBeTrue();
});
