<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Conditions\TitleConditionRule;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Dropdown;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Events\FieldSaving;
use CraftCms\Cms\Field\FieldTypes;
use CraftCms\Cms\Field\Markdown;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field as FieldModel;
use CraftCms\Cms\Field\Money;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\RadioButtons;
use CraftCms\Cms\Field\Range;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\Field\TableCells\TableCell;
use CraftCms\Cms\Field\TableCellTypes;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\AddressField;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\CountryCodeField;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\LabelField;
use CraftCms\Cms\FieldLayout\LayoutElements\Assets\AltField;
use CraftCms\Cms\FieldLayout\LayoutElements\Assets\AssetTitleField;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Http\Controllers\FieldsController;
use CraftCms\Cms\Route\CurrentElement;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\Fluent\AssertableJson;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\DomCrawler\Crawler;

use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(User::find()->one());
});

it('needs authentication and admin changes for the routes', function (string $method, array $route, bool $requireAdminChanges): void {
    auth()->logout();

    $this->{$method}(action($route))->assertUnauthorized();

    CraftCms\Cms\User\Models\User::first()->update(['admin' => false]);
    UserPermissions::saveUserPermissions(CraftCms\Cms\User\Models\User::first()->id, ['accessCp']);
    actingAs(User::find()->one());

    $this->{$method}(action($route))->assertForbidden();

    CraftCms\Cms\User\Models\User::first()->update(['admin' => true]);
    actingAs(User::find()->one());

    if ($requireAdminChanges) {
        Cms::config()->allowAdminChanges(false);

        $this->{$method}(action($route))->assertForbidden();
    }
})->with([
    ['getJson', [FieldsController::class, 'index'], false],
    ['getJson', [FieldsController::class, 'edit'], false],
    ['postJson', [FieldsController::class, 'renderUi'], true],
    ['postJson', [FieldsController::class, 'renderFieldLayoutDesigner'], false],
    ['postJson', [FieldsController::class, 'renderGroupedEntryTypeManager'], true],
    ['postJson', [FieldsController::class, 'renderConditionBuilder'], true],
    ['postJson', [FieldsController::class, 'normalizeConditionBuilder'], true],
    ['postJson', [FieldsController::class, 'store'], true],
    ['postJson', [FieldsController::class, 'renderLayoutComponentSettings'], true],
    ['postJson', [FieldsController::class, 'applyLayoutTabSettings'], true],
    ['postJson', [FieldsController::class, 'applyLayoutElementSettings'], true],
    ['postJson', [FieldsController::class, 'renderCardPreview'], true],
]);

it('needs authentication and admin changes to delete', function (): void {
    auth()->logout();

    Fields::saveField($field = Fields::createField([
        'type' => PlainText::class,
        'name' => 'My plaintext field',
        'handle' => 'plainText',
    ]));

    $this->deleteJson(action([FieldsController::class, 'destroy'], ['fieldId' => $field->id]))->assertUnauthorized();

    CraftCms\Cms\User\Models\User::first()->update(['admin' => false]);
    UserPermissions::saveUserPermissions(CraftCms\Cms\User\Models\User::first()->id, ['accessCp']);
    actingAs(User::find()->one());

    $this->deleteJson(action([FieldsController::class, 'destroy'], ['fieldId' => $field->id]))->assertForbidden();

    CraftCms\Cms\User\Models\User::first()->update(['admin' => true]);
    actingAs(User::find()->one());

    Cms::config()->allowAdminChanges(false);

    $this->deleteJson(action([FieldsController::class, 'destroy'], ['fieldId' => $field->id]))->assertForbidden();
});

it('lists field descriptions, handles, types, usages, and permitted actions', function (bool $multiSite, bool $allowAdminChanges): void {
    Cms::config()->allowAdminChanges = $allowAdminChanges;

    if ($multiSite) {
        Site::factory()->create();
    }

    Fields::saveField($field = Fields::createField([
        'type' => PlainText::class,
        'name' => 'Body & Summary',
        'handle' => 'bodySummary',
        'searchable' => true,
        'translationMethod' => 'site',
    ]));
    EntryType::factory()->withField(FieldModel::findOrFail($field->id))->create();
    Fields::refreshFields();

    $response = $this->get(action([FieldsController::class, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Ui'));
    $table = collect(flattenUiNodes($response->inertiaProps('ui.nodes')))->firstWhere('component', 'craft:admin-table')['props'];
    $row = $table['rows'][0];
    $handle = new Crawler($row['handle']['html'])->filter('craft-copy-attribute');
    $searchIcon = new Crawler($row['searchable']['html'])->filter('craft-icon');
    $translationIcon = new Crawler($row['translatable']['html'])->filter('craft-icon');
    $type = new Crawler($row['type']['html']);

    expect($table['rows'])->toHaveCount(1)
        ->and($table['pagination']['total'])->toBe(1)
        ->and(in_array('translatable', array_column($table['columns'], 'key'), true))->toBe($multiSite)
        ->and($row['name']['label'])->toBe('Body & Summary')
        ->and(parse_url($row['name']['url'], PHP_URL_PATH))->toBe(route('craft.cp.settings.fields.edit', ['fieldId' => $field->id], false))
        ->and($handle->text())->toBe('bodySummary')
        ->and($handle->attr('value'))->toBe('bodySummary')
        ->and($searchIcon->attr('name'))->toBe('magnifying-glass')
        ->and($searchIcon->attr('label'))->toBe('This field’s values are used as search keywords.')
        ->and($translationIcon->attr('name'))->toBe('language')
        ->and($translationIcon->attr('family'))->toBe('custom-icons')
        ->and($translationIcon->attr('label'))->toBe('This field is translated for each site.')
        ->and($type->text())->toBe('Plain Text')
        ->and($type->filter('craft-icon')->attr('name'))->toBe('i-cursor')
        ->and($row['usages'])->toBe('1 layout')
        ->and($table['createUrl'])->toBe($allowAdminChanges ? action([FieldsController::class, 'create']) : null)
        ->and($table['deletable'])->toBe($allowAdminChanges);

    if ($allowAdminChanges) {
        expect($row['_deleteUrl'])->toBe(action([FieldsController::class, 'destroy'], ['fieldId' => $field->id]))
            ->and($row['_deleteConfirmMessage'])->toBe('Are you sure you want to delete “Body & Summary”?');
    } else {
        expect($row)->not->toHaveKey('_deleteUrl');
    }
})->with([
    'single site' => [false, true],
    'multiple sites' => [true, true],
    'read-only' => [false, false],
]);

it('inlines field type icons that can’t be fetched by name', function (string $icon): void {
    $fieldType = SvgIconFieldsControllerTestField::class;
    $fieldType::$icon = $icon;
    app(FieldTypes::class)->register($fieldType);
    Fields::saveField($field = Fields::createField([
        'type' => $fieldType,
        'name' => 'Custom Icon',
        'handle' => 'customIcon',
    ]));

    $indexResponse = $this->get(action([FieldsController::class, 'index']))->assertOk();
    $table = collect(flattenUiNodes($indexResponse->inertiaProps('ui.nodes')))->firstWhere('component', 'craft:admin-table')['props'];
    $indexIcon = new Crawler($table['rows'][0]['type']['html'])->filter('craft-icon');

    $editResponse = $this->get(action([FieldsController::class, 'edit'], ['fieldId' => $field->id]))->assertOk();
    $typeField = collect(flattenUiNodes($editResponse->inertiaProps('ui.nodes')))
        ->first(fn (array $node): bool => data_get($node, 'control.path') === ['type']);
    $option = collect(data_get($typeField, 'control.props.options'))->firstWhere('value', $fieldType);

    expect($indexIcon->attr('name'))->toBeNull()
        ->and($indexIcon->filter('svg rect')->count())->toBe(1)
        ->and($option['data'])->not->toHaveKey('icon')
        ->and(new Crawler($option['data']['iconSvg'])->filter('svg rect')->count())->toBe(1);
})->with([
    'SVG file path' => [dirname(__DIR__, 3).'/TestClasses/TestPlugin/src/icon.svg'],
    'SVG markup' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><rect width="24" height="24"/></svg>'],
]);

it('leaves disabled field indicators empty and identifies unavailable field types', function (): void {
    Site::factory()->create();

    Fields::saveField($field = Fields::createField([
        'type' => PlainText::class,
        'name' => 'Unavailable',
        'handle' => 'unavailable',
        'searchable' => false,
        'translationMethod' => 'none',
    ]));
    FieldModel::findOrFail($field->id)->update(['type' => 'Unavailable\\Field']);

    $response = $this->get(action([FieldsController::class, 'index']))->assertOk();
    $row = data_get($response->inertiaProps('ui.nodes'), '0.props.rows.0');

    expect($row['searchable'])->toBeNull()
        ->and($row['translatable'])->toBeNull()
        ->and($row['type'])->toBe('Missing');
});

it('searches, sorts, and paginates fields through the index route', function (array $query, string $expectedHandle, int $total): void {
    Fields::saveField(new PlainText(['name' => 'Article Alpha', 'handle' => 'zebra']));
    Fields::saveField(new PlainText(['name' => 'Article Zulu', 'handle' => 'apple']));
    Fields::saveField(new Number(['name' => 'Craft rating', 'handle' => 'rating']));
    Cms::config()->routing->pageTrigger('p');

    $response = $this->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => 'Ui',
        'X-Inertia-Partial-Data' => 'ui',
    ])->get(action([FieldsController::class, 'index'], ['per_page' => 1, ...$query]))->assertOk();
    $table = $response->assertHeader('X-Inertia', 'true')->json('props.ui.nodes.0.props');
    expect($table['pagination']['total'])->toBe($total)
        ->and($table['rows'])->toHaveCount(1);
    $handle = new Crawler($table['rows'][0]['handle']['html'])->filter('craft-copy-attribute');

    expect($handle->text())->toBe($expectedHandle)
        ->and($table['pagination']['current_page'])->toBe($query['p'] ?? 1)
        ->and($table['pagination']['per_page'])->toBe(1);
})->with([
    'name ascending' => [['search' => 'Article'], 'zebra', 2],
    'name descending' => [['search' => 'Article', 'sort' => [['field' => 'name', 'direction' => 'desc']]], 'apple', 2],
    'handle ascending' => [['search' => 'Article', 'sort' => [['field' => 'handle', 'direction' => 'asc']]], 'apple', 2],
    'handle descending' => [['search' => 'Article', 'sort' => [['field' => 'handle', 'direction' => 'desc']]], 'zebra', 2],
    'handle search' => [['search' => 'zebra'], 'zebra', 1],
    'type display name' => [['search' => 'plain text'], 'zebra', 2],
    'name but not type namespace' => [['search' => 'craft'], 'rating', 1],
    'second page' => [['search' => 'Article', 'p' => 2], 'apple', 2],
]);

it('can create a new field', function (): void {
    $this->get(action([FieldsController::class, 'create']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/fields/Edit')
            ->where('title', 'Create a new field')
            ->where('ui.values.fieldId', null)
            ->where('ui.values.type', PlainText::class)
            ->where('ui.values.oldType', PlainText::class)
            ->where('ui.values.translationMethod', 'none')
            ->where('ui.values.translationKeyFormat', '')
            ->has('supportedTranslationMethods')
            ->where('ui.refreshable', true)
            ->where('ui.nodes', function (Collection $nodes): bool {
                $settings = collect(flattenUiNodes($nodes->all()))->first(
                    fn (array $node): bool => data_get($node, 'props.dependsOn') === ['type'],
                );

                return collect(flattenUiNodes(data_get($settings, 'children', [])))
                    ->contains(fn (array $node): bool => data_get($node, 'control.path.0') === 'settings');
            })
            ->where('submit.method', 'post')
            ->where('refreshUrl', action([FieldsController::class, 'renderUi'])));
});

it('preselects a requested field type when creating', function (mixed $type, string $expectedType): void {
    $this->get(action([FieldsController::class, 'create'], ['type' => $type]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/fields/Edit')
            ->where('ui.values.type', $expectedType));
})->with([
    'selectable type' => [RadioButtons::class, RadioButtons::class],
    'invalid class' => ['Not\\A\\Field', PlainText::class],
    'non-string' => [['array'], PlainText::class],
]);

it('404s when a field isn\'t found', function (): void {
    $this->get(action([FieldsController::class, 'edit'], ['fieldId' => 1]))
        ->assertNotFound();
});

it('can edit a field', function (): void {
    Fields::saveField($field = Fields::createField([
        'type' => PlainText::class,
        'name' => 'My plaintext field',
        'handle' => 'plainText',
    ]));

    $this->get(action([FieldsController::class, 'edit'], ['fieldId' => $field->id]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/fields/Edit')
            ->where('title', 'My plaintext field')
            ->where('ui.values.fieldId', $field->id)
            ->where('ui.values.name', 'My plaintext field')
            ->where('ui.values.handle', 'plainText')
            ->where('ui.values.type', PlainText::class)
            ->where('details', fn ($value) => is_string($value) && $value !== '')
            ->has('ui.values.settings')
            ->has('ui.nodes'));
});

it('renders the edit screen read-only without admin changes', function (): void {
    Fields::saveField($field = Fields::createField([
        'type' => PlainText::class,
        'name' => 'My plaintext field',
        'handle' => 'plainText',
    ]));

    Cms::config()->allowAdminChanges(false);

    $this->get(sprintf('/%s/settings/fields/edit/%d', Cms::config()->routing->cpTrigger, $field->id))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/fields/Edit')
            ->where('refreshUrl', null)
            ->where('ui.refreshable', false)
            ->where('ui.nodes', function (Collection $nodes): bool {
                $controls = collect(flattenUiNodes($nodes->all()))->pluck('control')->filter();

                return $controls->isNotEmpty()
                    && $controls->every(fn (array $control): bool => $control['mode'] === 'readOnly');
            }));
});

it('serves the Ui page to slideout requests', function (?callable $setUp, bool $hasSidebar): void {
    $fieldId = $setUp ? $setUp()->id : null;

    $response = $this->getJson(
        action([FieldsController::class, 'edit'], array_filter(['fieldId' => $fieldId])),
        ['X-Craft-Container-Id' => 'slideout'],
    )
        ->assertOk()
        ->assertJsonPath('inertiaPage', 'settings/fields/Edit')
        ->assertJsonPath('inertiaProps.ui.values.fieldId', $fieldId)
        ->assertJsonPath('inertiaProps.submit.method', 'post')
        ->assertJsonPath('formAttributes.action', action([FieldsController::class, 'store']))
        ->assertJson(fn (AssertableJson $json) => $json
            ->has('inertiaProps.ui.nodes')
            ->etc());

    expect(is_string($response->json('sidebar')))->toBe($hasSidebar);
})->with([
    'new field' => [null, false],
    'existing field' => [function () {
        Fields::saveField($field = Fields::createField([
            'type' => PlainText::class,
            'name' => 'My plaintext field',
            'handle' => 'plainText',
        ]));

        return $field;
    }, true],
]);

it('limits slideout field types to multi-instance fields when requested', function (): void {
    $this->getJson(
        action([FieldsController::class, 'edit'], ['multiInstanceTypesOnly' => 1]),
        ['X-Craft-Container-Id' => 'slideout'],
    )
        ->assertOk()
        ->assertJsonPath('inertiaProps.refreshUrl', action([
            FieldsController::class,
            'renderUi',
        ], ['multiInstanceTypesOnly' => 1]))
        ->assertJsonPath('inertiaProps.ui.nodes', function (array $nodes): bool {
            $typeField = collect($nodes)->first(
                fn (array $node): bool => data_get($node, 'control.path') === ['type'],
            );
            $options = collect(data_get($typeField, 'control.props.options'));

            return $options->isNotEmpty()
                && $options->pluck('value')->every(fn (string $type): bool => $type::isMultiInstance());
        });
});

it('refreshes the complete field UI when its type changes', function (): void {
    $this->postJson(action([FieldsController::class, 'renderUi']), [
        'values' => [
            'fieldId' => null,
            'oldType' => PlainText::class,
            'type' => RadioButtons::class,
            'name' => 'Options',
            'handle' => 'options',
            'searchable' => true,
            'translationMethod' => 'custom',
            'settings' => [],
        ],
        'scope' => [],
    ])
        ->assertOk()
        ->assertJsonPath('ui.scope', [])
        ->assertJsonPath('ui.values.type', RadioButtons::class)
        ->assertJsonPath('ui.values.oldType', RadioButtons::class)
        ->assertJsonPath('ui.values.name', 'Options')
        ->assertJsonPath('ui.values.searchable', true)
        ->assertJsonPath('ui.refreshable', true);
});

it('drops group headings but keeps the options when switching a Dropdown to Radio Buttons', function (): void {
    $scarlet = ['label' => 'Scarlet', 'value' => 'red', 'default' => true];
    $teal = ['label' => 'Teal', 'value' => 'teal', 'default' => false];
    Fields::saveField($field = new Dropdown([
        'name' => 'Ink',
        'handle' => 'ink',
        'options' => [['optgroup' => 'Warm'], $scarlet, ['optgroup' => 'Cool'], $teal],
    ]));

    $values = $this->get(action([FieldsController::class, 'edit'], ['fieldId' => $field->id]))
        ->inertiaProps('ui.values');
    $values['type'] = RadioButtons::class;
    $values['settings']['options'][0]['label'] = '';
    $this->postJson(action([FieldsController::class, 'renderUi']), ['values' => $values, 'scope' => []])
        ->assertOk()
        ->assertJsonCount(2, 'ui.values.settings.options')
        ->assertJsonPath('ui.values.settings.options.0.label', 'Scarlet')
        ->assertJsonPath('ui.values.settings.options.1.label', 'Teal');

    $values['settings'] = [];
    $this->postJson(action([FieldsController::class, 'store']), $values)->assertOk();

    expect(FieldModel::findOrFail($field->id)->settings['options'])->toEqual([$scarlet, $teal]);
});

it('uses the saved field type as the compatibility baseline after refresh', function (): void {
    Fields::saveField($field = Fields::createField([
        'type' => PlainText::class,
        'name' => 'My plaintext field',
        'handle' => 'plainText',
    ]));

    $response = $this->postJson(action([FieldsController::class, 'renderUi']), [
        'values' => [
            'fieldId' => $field->id,
            'oldType' => PlainText::class,
            'type' => Matrix::class,
            'name' => $field->name,
            'handle' => $field->handle,
            'settings' => [],
        ],
        'scope' => [],
    ])->assertOk();
    $typeControl = collect($response->json('ui.nodes'))
        ->first(fn (array $node): bool => data_get($node, 'control.path') === ['type'])['control'];
    $plainTextOption = collect($typeControl['props']['options'])
        ->firstWhere('value', PlainText::class);

    expect($plainTextOption['label'])->toBe(PlainText::displayName());
});

it('renders composite field settings Controls', function (string $type, string $component, string $action, string $htmlFragment): void {
    $field = Fields::createField($type);
    $context = new UiContext(namespace: 'settings');
    $payload = app(UiResolver::class)->resolve($field->settingsUi($context), $context);
    $control = collect($payload->nodes)
        ->first(fn ($node) => $node->control?->component === $component)
        ->control;

    $data = [
        'value' => data_get($payload->values, implode('.', $control->path)),
        'name' => 'settings['.end($control->path).']',
        'disabled' => false,
        ...$control->props,
    ];

    $this->postJson(action([FieldsController::class, $action]), $data)
        ->assertOk()
        ->assertJsonPath('html', fn (string $html): bool => str_contains($html, $htmlFragment));
})->with([
    'field layout designer' => [ContentBlock::class, 'craft:field-layout-designer', 'renderFieldLayoutDesigner', 'field-layout'],
    'grouped entry type manager' => [Matrix::class, 'craft:grouped-entry-type-manager', 'renderGroupedEntryTypeManager', 'craft-entry-type-manager'],
    'condition builder' => [Entries::class, 'craft:condition-builder', 'renderConditionBuilder', 'condition-container'],
]);

it('renders a disabled field layout designer when admin changes are disabled', function (): void {
    Cms::config()->allowAdminChanges(false);

    $this->postJson(action([FieldsController::class, 'renderFieldLayoutDesigner']), [
        'value' => [],
        'elementType' => Entry::class,
        'name' => 'fieldLayout',
        'disabled' => false,
        'customizableTabs' => true,
        'withGeneratedFields' => true,
        'withCardViewDesigner' => true,
    ])->assertOk();
});

it('renders generated fields in the Content tab, when there are tabs', function (bool $withCardViewDesigner): void {
    $html = $this->postJson(action([FieldsController::class, 'renderFieldLayoutDesigner']), [
        'value' => [],
        'elementType' => Entry::class,
        'name' => 'fieldLayout',
        'disabled' => false,
        'customizableTabs' => true,
        'withGeneratedFields' => true,
        'withCardViewDesigner' => $withCardViewDesigner,
    ])->assertOk()->json('html');
    $crawler = new Crawler($html);
    $panels = $crawler->filter('craft-tabs > [slot="panel"]');

    if ($withCardViewDesigner) {
        expect($panels->eq(0)->filter('craft-generated-fields-table')->count())->toBe(1)
            ->and($panels->eq(1)->filter('craft-generated-fields-table')->count())->toBe(0);
    } else {
        expect($panels->count())->toBe(0)
            ->and($crawler->filter('craft-generated-fields-table')->count())->toBe(1);
    }
})->with(['with tabs' => true, 'without tabs' => false]);

it('offers the native alternative text field in asset layout designers', function (array $value): void {
    $html = $this->postJson(action([FieldsController::class, 'renderFieldLayoutDesigner']), [
        'value' => $value,
        'elementType' => Asset::class,
        'name' => 'fieldLayout',
        'disabled' => false,
        'customizableTabs' => true,
        'withGeneratedFields' => true,
        'withCardViewDesigner' => true,
    ])->assertOk()->json('html');
    $crawler = new Crawler($html);
    $availableFields = $crawler->filter('.fld-field-group:not(.hidden) .fld-element:not(.hidden)')
        ->each(fn (Crawler $field): string => json_decode($field->attr('data-config'), true)['type']);

    expect($availableFields)->toContain(AltField::class)
        ->and(json_decode($crawler->filter('[data-config-input]')->attr('value'), true))->not->toHaveKey('type');
})->with([
    'new layout' => [[]],
    'existing layout' => [[
        'tabs' => [[
            'name' => 'Content',
            'elements' => [['type' => AssetTitleField::class]],
        ]],
    ]],
]);

it('renders field layout and generated field values at their root submission paths', function (): void {
    $response = $this->postJson(action([FieldsController::class, 'renderFieldLayoutDesigner']), [
        'value' => [],
        'elementType' => Entry::class,
        'name' => 'fieldLayout',
        'disabled' => false,
        'customizableTabs' => true,
        'withGeneratedFields' => true,
        'withCardViewDesigner' => true,
    ])->assertOk();
    $crawler = new Crawler($response->json('html'));

    $generatedFields = json_decode($crawler->filter('craft-generated-fields-table')->attr('data-payload'), true, flags: JSON_THROW_ON_ERROR);

    expect($crawler->filter('[data-config-input][name="fieldLayout"]'))->toHaveCount(1)
        ->and($generatedFields['nodes'][0]['control']['path'])->toBe(['generatedFields']);
});

it('prefixes the designer’s ids, but not its input names, with the requested id namespace', function (): void {
    $html = $this->postJson(action([FieldsController::class, 'renderFieldLayoutDesigner']), [
        'value' => [],
        'elementType' => Entry::class,
        'name' => 'fieldLayout',
        'disabled' => false,
        'customizableTabs' => true,
        'withGeneratedFields' => true,
        'withCardViewDesigner' => true,
        'idNamespace' => 'slideout-4',
    ])->assertOk()->json('html');
    $crawler = new Crawler($html);
    $ids = $crawler->filter('[id]')->each(fn (Crawler $element): string => $element->attr('id'));
    $labelTargets = $crawler->filter('label[for]')->each(fn (Crawler $label): string => $label->attr('for'));
    $generatedFields = Json::decode($crawler->filter('craft-generated-fields-table')->attr('data-payload'));

    expect($ids)->toContain('slideout-4-thumb-style')
        ->and(array_filter($ids, fn (string $id): bool => ! str_starts_with($id, 'slideout-4-')))->toBe([])
        ->and($labelTargets)->not->toBeEmpty()
        ->and(array_diff($labelTargets, $ids))->toBe([])
        ->and($crawler->filter('[data-config-input][name="fieldLayout"]'))->toHaveCount(1)
        ->and($generatedFields['nodes'][0]['control']['path'])->toBe(['generatedFields']);
});

it('rejects non-condition classes from the condition builder endpoint', function (): void {
    $this->postJson(action([FieldsController::class, 'renderConditionBuilder']), [
        'value' => [],
        'conditionClass' => PlainText::class,
        'queryParams' => [],
        'forProjectConfig' => false,
        'name' => 'settings[selectionCondition]',
        'disabled' => false,
    ])->assertUnprocessable()->assertJsonValidationErrors('conditionClass');
});

it('renders a condition builder without query params', function (): void {
    $this->postJson(action([FieldsController::class, 'renderConditionBuilder']), [
        'value' => [],
        'conditionClass' => ElementCondition::class,
        'queryParams' => [],
        'forProjectConfig' => false,
        'name' => 'settings[condition]',
        'disabled' => false,
    ])
        ->assertOk()
        ->assertJsonPath('html', fn (string $html): bool => str_contains($html, 'condition-container'))
        ->assertJsonPath('html', fn (string $html): bool => str_contains($html, '<craft-condition-builder') && str_contains($html, 'data-name="settings[condition]"'));
});

it('normalizes namespaced condition builder values', function (): void {
    $this->postJson(action([FieldsController::class, 'normalizeConditionBuilder']), [
        'serialized' => http_build_query([
            'settings' => ['selectionCondition' => ['conditionRules' => [['operator' => 'and']]]],
        ]),
        'path' => ['settings', 'selectionCondition'],
    ])->assertOk()->assertJsonPath('value.conditionRules.0.operator', 'and');
});

it('can save a new field', function (): void {
    $currentCount = FieldModel::count();

    $response = $this->postJson(
        action([FieldsController::class, 'store']),
        [
            'type' => PlainText::class,
            'name' => 'My plaintext field',
            'handle' => 'plainText',
        ],
        ['Accept' => 'text/html', 'X-Inertia' => 'true'],
    );

    expect(FieldModel::count())->toBe($currentCount + 1);
    tap(FieldModel::query()->latest('id')->firstOrFail(), function (FieldModel $field): void {
        expect($field->name)->toBe('My plaintext field');
        expect($field->handle)->toBe('plainText');
        expect($field->type)->toBe(PlainText::class);
    });

    $response->assertRedirect(Fields::getFieldByHandle('plainText')->getCpEditUrl());
});

it('can save a new field with settings posted as a url-encoded string', function (): void {
    $this->postJson(action([FieldsController::class, 'store']), [
        'type' => PlainText::class,
        'name' => 'My plaintext field',
        'handle' => 'plainTextViaString',
        'typeSettings' => http_build_query([
            'types' => [
                'CraftCms-Cms-Field-PlainText' => [
                    'placeholder' => 'Type something…',
                    'multiline' => '1',
                ],
            ],
        ]),
    ])->assertOk();

    tap(FieldModel::query()->latest('id')->firstOrFail(), function (FieldModel $field): void {
        expect($field->handle)->toBe('plainTextViaString');
        expect($field->settings['placeholder'])->toBe('Type something…');
        expect($field->settings['multiline'])->toBeTrue();
    });
});

it('rejects scalar settings for the selected field type', function (array $payload): void {
    $this->postJson(action([FieldsController::class, 'store']), [
        'type' => PlainText::class,
        'name' => 'Summary',
        'handle' => 'summary',
        ...$payload,
    ])->assertUnprocessable()->assertJsonValidationErrorFor('settings');
})->with([
    'encoded' => [['typeSettings' => 'types[CraftCms-Cms-Field-PlainText]=invalid']],
    'legacy' => [['types' => ['CraftCms-Cms-Field-PlainText' => 'invalid']]],
]);

it('suggests templates and entry routes for Matrix site destinations', function (): void {
    Route::name('entries.page')->get('entry-page/{slug}', fn (#[CurrentElement] Entry $entry) => null);
    Route::name('users.page')->get('user-page/{slug}', fn (#[CurrentElement] User $user) => null);

    $this->get(action([FieldsController::class, 'create'], ['type' => Matrix::class]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ui.nodes', function (Collection $nodes): bool {
                $table = collect(flattenUiNodes($nodes->all()))->first(
                    fn (array $node): bool => data_get($node, 'control.path') === ['settings', 'siteSettings'],
                );
                $options = collect(data_get($table, 'control.props.columns.destination.options'));
                $routes = collect($options->firstWhere('label', t('Routes'))['options'] ?? [])->pluck('value');

                return data_get($table, 'control.props.columns.destination.type') === 'template'
                    && $options->pluck('label')->all() === [t('Templates'), t('Routes')]
                    && $routes->contains('entries.page')
                    && $routes->doesntContain('users.page');
            }));
});

it('saves only the resolved Matrix site destination while keeping the URI format', function (): void {
    Route::name('entries.nested')->get('nested/{slug}', fn () => null);

    $site = Site::firstOrFail();
    $entryType = EntryType::factory()->withFieldLayout()->create();
    $data = [
        'type' => Matrix::class,
        'name' => 'Routed entries',
        'handle' => 'routedEntries',
        'settings' => [
            'entryTypes' => [$entryType->id],
            'siteSettings' => [$site->uid => [
                'uriFormat' => 'nested/{slug}',
                'destination' => ' entries.nested ',
            ]],
        ],
    ];

    $this->postJson(action([FieldsController::class, 'store']), $data)->assertSuccessful();

    $field = FieldModel::where('handle', 'routedEntries')->firstOrFail();
    expect($field->settings['siteSettings'][$site->uid])->toBe([
        'uriFormat' => 'nested/{slug}',
        'route' => 'entries.nested',
    ]);

    $data['fieldId'] = $field->id;
    $data['settings']['siteSettings'][$site->uid]['destination'] = 'entries/nested';
    $this->postJson(action([FieldsController::class, 'store']), $data)->assertSuccessful();

    expect($field->fresh()->settings['siteSettings'][$site->uid])->toBe([
        'uriFormat' => 'nested/{slug}',
        'template' => 'entries/nested',
    ]);
});

it('saves changed UI groups without resetting untouched settings', function (): void {
    Fields::saveField($field = Fields::createField([
        'type' => PlainText::class,
        'name' => 'My plaintext field',
        'handle' => 'plainText',
        'placeholder' => 'Before',
        'initialRows' => 8,
    ]));

    $this->postJson(action([FieldsController::class, 'store']), [
        'fieldId' => $field->id,
        'type' => PlainText::class,
        'name' => $field->name,
        'handle' => $field->handle,
        'settings' => ['placeholder' => 'After'],
    ])->assertOk();

    $saved = Fields::getFieldById($field->id);

    expect($saved->placeholder)->toBe('After')
        ->and($saved->initialRows)->toBe(8);
});

it('saves complete atomic UI groups', function (): void {
    Fields::saveField($field = Fields::createField([
        'type' => PlainText::class,
        'name' => 'My plaintext field',
        'handle' => 'plainText',
        'charLimit' => 10,
    ]));

    $this->postJson(action([FieldsController::class, 'store']), [
        'fieldId' => $field->id,
        'type' => PlainText::class,
        'name' => $field->name,
        'handle' => $field->handle,
        'settings' => [
            'fieldLimit' => 25,
            'limitUnit' => 'bytes',
        ],
    ])->assertOk();

    $saved = Fields::getFieldById($field->id);

    expect($saved->charLimit)->toBeNull()
        ->and($saved->byteLimit)->toBe(25);
});

it('saves Money amount settings as the edit form shows them', function (): void {
    Fields::saveField($field = Fields::createField([
        'type' => Money::class,
        'name' => 'Price',
        'handle' => 'price',
        'currency' => 'USD',
        'min' => '525',
        'max' => '100000',
    ]));

    $settings = $this->get(action([FieldsController::class, 'edit'], ['fieldId' => $field->id]))
        ->inertiaProps('ui.values.settings');

    $this->postJson(action([FieldsController::class, 'store']), [
        'fieldId' => $field->id,
        'type' => Money::class,
        'name' => $field->name,
        'handle' => $field->handle,
        'settings' => Arr::only($settings, ['min', 'max']),
    ])->assertOk();

    $saved = Fields::getFieldById($field->id);

    expect($saved->min)->toBe(525)
        ->and($saved->max)->toBe(100000)
        ->and($settings['min']['value'])->toBe('5.25');
});

it('refreshes Money amount settings when the currency changes', function (): void {
    $nodes = collect(flattenUiNodes($this->get(action([FieldsController::class, 'create'], ['type' => Money::class]))
        ->inertiaProps('ui.nodes')));

    $currency = $nodes->first(fn (array $node): bool => data_get($node, 'control.path') === ['settings', 'currency']);
    $amounts = $nodes->first(fn (array $node): bool => data_get($node, 'props.dependsOn') === ['settings', 'currency']);
    $amountPaths = collect(flattenUiNodes($amounts['children'] ?? []))->pluck('control.path')->filter()->values()->all();

    expect(data_get($currency, 'control.reactive'))->toBeTrue()
        ->and($amountPaths)->toBe([['settings', 'defaultValue'], ['settings', 'min'], ['settings', 'max']]);
});

it('rejects Money amount settings it can’t read with a validation error', function (array $settings, string $key, string $message): void {
    $this->postJson(action([FieldsController::class, 'store']), [
        'type' => Money::class,
        'name' => 'Price',
        'handle' => 'price',
        'settings' => ['currency' => 'USD', ...$settings],
    ])->assertUnprocessable()->assertJsonValidationErrors([$key => $message]);
})->with([
    'fractional minor units' => [['min' => '5.25'], 'settings.min', 'Min Value is invalid.'],
    'minor units beyond the integer range' => [['min' => 1e20], 'settings.min', 'Min Value is invalid.'],
    'amount beyond the integer range' => [
        ['min' => ['value' => '1000000000000000000', 'locale' => 'en-US'], 'max' => ['value' => '1', 'locale' => 'en-US']],
        'settings.min',
        'Min Value is invalid.',
    ],
    'max below min' => [
        ['min' => ['value' => '5.25', 'locale' => 'en-US'], 'max' => ['value' => '1', 'locale' => 'en-US']],
        'settings.max',
        'Max Value must be no less than $5.25.',
    ],
]);

it('returns UI setting validation errors at their submitted paths', function (): void {
    $this->postJson(action([FieldsController::class, 'store']), [
        'type' => PlainText::class,
        'name' => 'My plaintext field',
        'handle' => 'plainText',
        'settings' => ['initialRows' => 0],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('settings.initialRows');
});

it('returns Markdown link setting errors at the paths their controls post', function (): void {
    $response = $this->postJson(action([FieldsController::class, 'store']), [
        'type' => Markdown::class,
        'name' => 'Body',
        'handle' => 'body',
        'settings' => ['linkSettings' => ['types' => [], 'advancedFields' => ['invalid']]],
    ])->assertUnprocessable();

    expect($response->json('errors'))->toBe([
        'settings.linkSettings.types' => ['The Allowed Link Types field is required.'],
        'settings.linkSettings.advancedFields' => ['Invalid link advanced field.'],
    ]);
});

it('returns saved Markdown link setting errors at their control paths when only other settings change', function (): void {
    Fields::saveField($field = Fields::createField([
        'type' => Markdown::class,
        'name' => 'Body',
        'handle' => 'body',
    ]));
    $model = FieldModel::findOrFail($field->id);
    $model->update(['settings' => [...$model->settings, 'linkSettingsTypes' => ['unavailable']]]);
    Fields::refreshFields();

    $response = $this->postJson(action([FieldsController::class, 'store']), [
        'type' => Markdown::class,
        'fieldId' => $field->id,
        'name' => 'Body',
        'handle' => 'body',
        'settings' => ['placeholder' => 'Write something'],
    ])->assertUnprocessable();

    expect($response->json('errors'))->toBe([
        'settings.linkSettings.types' => ['Invalid link type.'],
    ]);
});

it('rejects number settings that aren’t numbers', function (string $type, array $settings, array $errors): void {
    $currentCount = FieldModel::count();

    $response = $this->postJson(action([FieldsController::class, 'store']), [
        'type' => $type,
        'name' => 'My number field',
        'handle' => 'myNumberField',
        'settings' => $settings,
    ])->assertUnprocessable();

    expect($response->json('errors'))->toBe($errors)
        ->and(FieldModel::count())->toBe($currentCount);
})->with([
    'Range step' => [Range::class, ['step' => 'abc'], ['settings.step' => ['The step field must be a number.']]],
    'Range min and max' => [Range::class, ['min' => 'abc', 'max' => 'def'], [
        'settings.min' => ['The min field must be a number.'],
        'settings.max' => ['The max field must be a number.'],
    ]],
    'Range max below min' => [Range::class, ['min' => '10', 'max' => '5'], ['settings.max' => ['The max field must be greater than or equal to 10.']]],
    'Range step array' => [Range::class, ['step' => ['abc']], ['settings.step' => ['The step field must be a number.']]],
    'Number step' => [Number::class, ['step' => 'abc'], ['settings.step' => ['The step field must be a number.']]],
    'Money default value' => [Money::class, ['defaultValue' => 'abc'], ['settings.defaultValue' => ['The default value field must be a number.']]],
    'Number localized step' => [Number::class, ['step' => ['locale' => 'en', 'value' => 'abc']], ['settings.step' => ['The step field must be a number.']]],
    'Money localized min' => [Money::class, ['min' => ['locale' => 'en', 'value' => 'abc']], ['settings.min' => ['The min field must be a number.']]],
]);

it('saves number settings that are corrected before validation', function (): void {
    Event::listen(FieldSaving::class, fn (FieldSaving $event) => $event->field->step = 2);

    $this->postJson(action([FieldsController::class, 'store']), [
        'type' => Range::class,
        'name' => 'My range field',
        'handle' => 'myRangeField',
        'settings' => ['step' => 'abc'],
    ])->assertOk();

    expect(FieldModel::query()->where('handle', 'myRangeField')->firstOrFail()->settings['step'])->toBe(2);
});

it('keeps host and UI validation errors at their submitted paths', function (): void {
    $this->postJson(action([FieldsController::class, 'store']), [
        'type' => PlainText::class,
        'name' => '',
        'handle' => '',
        'settings' => ['initialRows' => 0],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'handle', 'settings.initialRows'])
        ->assertJsonMissingValidationErrors(['settings.name', 'settings.handle']);
});

it('can delete a field', function (): void {
    Fields::saveField($field = Fields::createField([
        'type' => PlainText::class,
        'name' => 'My plaintext field',
        'handle' => 'plainText',
    ]));

    $currentCount = FieldModel::count();

    $this->deleteJson(action([FieldsController::class, 'destroy'], ['fieldId' => $field->id]))
        ->assertOk();

    expect(FieldModel::count())->toBe($currentCount - 1);
});

it('rejects invalid selection conditions before saving a relation field', function (): void {
    $uid = (string) Str::uuid();
    $this->postJson(action([FieldsController::class, 'store']), [
        'type' => Entries::class,
        'name' => 'Related',
        'handle' => 'related',
        'settings' => ['selectionCondition' => [
            'class' => ElementCondition::class,
            'elementType' => Entry::class,
            'conditionRules' => [['class' => TitleConditionRule::class, 'uid' => $uid, 'operator' => 'invalid']],
        ]],
    ])->assertJsonValidationErrorFor("settings.selectionCondition.$uid.operator");

    expect(FieldModel::where('handle', 'related')->exists())->toBeFalse();
});

it('rejects malformed field settings', function (string $type, array $settings, string $action): void {
    $values = ['type' => $type, 'name' => 'Price', 'handle' => 'price', 'settings' => $settings];
    $this->postJson(action([FieldsController::class, $action]), $action === 'renderUi'
        ? ['values' => $values, 'scope' => []]
        : $values)->assertUnprocessable();
})->with([
    'list for decimals' => [Number::class, ['decimals' => [2]]],
    'unknown propagation method' => [Matrix::class, ['propagationMethod' => 'invalid']],
    'unknown currency' => [Money::class, ['currency' => 'ZZZ']],
])->with(['store', 'renderUi']);

it('rejects invalid table cell configuration before resolving or saving settings', function (string $action, string $errorPath, array $column): void {
    $values = [
        'type' => Table::class,
        'name' => 'Table',
        'handle' => 'table',
        'settings' => ['columns' => [
            'col1' => ['heading' => 'Value', 'handle' => 'value', ...$column],
        ]],
    ];

    $this->postJson(action([FieldsController::class, $action]), $action === 'renderUi'
        ? ['values' => $values, 'scope' => []]
        : $values)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errorPath);

    expect(FieldModel::where('handle', 'table')->exists())->toBeFalse();
})->with([
    'save unavailable type' => ['store', 'settings.columns.col1.type', ['type' => 'Unavailable\\TableCell']],
    'refresh unavailable type' => ['renderUi', 'values.settings.columns.col1.type', ['type' => 'Unavailable\\TableCell']],
    'save invalid settings' => ['store', 'settings.columns.col1.settings', ['type' => 'singleline', 'settings' => 'invalid']],
    'refresh invalid settings' => ['renderUi', 'values.settings.columns.col1.settings', ['type' => 'singleline', 'settings' => 'invalid']],
]);

it('validates plugin cell settings before saving a table field', function (array $settings, bool $valid, string $errorPath): void {
    app(TableCellTypes::class)->register(FieldSettingsTableCell::class);
    $response = $this->postJson(action([FieldsController::class, 'store']), [
        'type' => Table::class,
        'name' => 'Table',
        'handle' => 'table',
        'settings' => ['columns' => [
            'col1' => ['heading' => 'Value', 'handle' => 'value', 'type' => FieldSettingsTableCell::class, ...$settings],
        ]],
    ]);

    if (! $valid) {
        $response->assertUnprocessable()->assertJsonValidationErrors($errorPath);
        expect(FieldModel::where('handle', 'table')->exists())->toBeFalse();

        return;
    }

    $response->assertOk();
    $field = Fields::getFieldByHandle('table');
    expect($field->cellType($field->columns['col1'])->prefix)->toBe('Valid');
})->with([
    'invalid flat settings' => [['prefix' => 'a'], false, 'settings.columns.col1.prefix'],
    'invalid nested settings' => [['settings' => ['prefix' => 'a']], false, 'settings.columns.col1.settings.prefix'],
    'valid nested settings' => [['settings' => ['prefix' => 'Valid']], true, ''],
    'flat settings override nested settings' => [['prefix' => 'Valid', 'settings' => ['prefix' => 'a']], true, ''],
]);

it('refreshes a legacy field settings island without returning the outer field metadata UI', function (): void {
    $response = $this->postJson(action([FieldsController::class, 'renderUi']), [
        'values' => [
            'type' => Table::class,
            'name' => 'Outer field name',
            'settings' => [
                'columns' => ['col1' => ['heading' => 'Status', 'handle' => 'status', 'type' => 'singleline']],
                'defaults' => [['col1' => 'Draft']],
            ],
        ],
        'scope' => [],
        'settingsOnly' => true,
    ])->assertOk()
        ->assertJsonPath('ui.scope', ['settings'])
        ->assertJsonPath('ui.values.settings.columns.col1.heading', 'Status')
        ->assertJsonPath('ui.values.settings.defaults.0.col1', 'Draft');

    expect($response->json('ui.values'))->not->toHaveKey('name');
});

it('retains retired cell types only in unchanged persisted columns', function (string $action, string $scenario, bool $allowed): void {
    RetiredFieldSettingsTableCell::$selectable = true;
    app(TableCellTypes::class)->register(RetiredFieldSettingsTableCell::class);
    $columns = ['col1' => [
        'heading' => 'Value',
        'handle' => 'value',
        'width' => '',
        'type' => RetiredFieldSettingsTableCell::class,
        'settings' => ['prefix' => 'Original'],
    ]];
    expect(Fields::saveField($field = Fields::createField([
        'type' => Table::class,
        'name' => 'Original table',
        'handle' => 'table',
        'columns' => $columns,
    ])))->toBeTrue();
    RetiredFieldSettingsTableCell::$selectable = false;

    $submitted = $columns;
    if ($scenario === 'changed') {
        $submitted['col1']['settings']['prefix'] = 'Changed';
    } elseif ($scenario === 'added') {
        $submitted['col2'] = [...$columns['col1'], 'handle' => 'anotherValue'];
    }
    $values = [
        'type' => Table::class,
        'name' => 'Renamed table',
        'handle' => $scenario === 'new' ? 'newTable' : 'table',
        'settings' => ['columns' => $submitted],
    ];
    if ($scenario !== 'new') {
        $values['fieldId'] = $field->id;
    }

    try {
        $response = $this->postJson(action([FieldsController::class, $action]), $action === 'renderUi'
            ? ['values' => $values, 'scope' => []]
            : $values);
        if (! $allowed) {
            $columnId = $scenario === 'added' ? 'col2' : 'col1';
            $prefix = $action === 'renderUi' ? 'values.settings' : 'settings';
            $response->assertUnprocessable()->assertJsonValidationErrors("{$prefix}.columns.{$columnId}.type");
            expect(Fields::getFieldById($field->id)->columns)->toBe($columns)
                ->and(FieldModel::where('handle', 'newTable')->exists())->toBeFalse();

            return;
        }

        $response->assertOk();
        if ($action === 'renderUi') {
            $response->assertJsonPath('ui.values.settings.columns', $columns);
        } else {
            $saved = Fields::getFieldById($field->id);
            expect($saved->name)->toBe('Renamed table')->and($saved->columns)->toBe($columns);
        }
    } finally {
        RetiredFieldSettingsTableCell::$selectable = true;
    }
})->with(['store', 'renderUi'])->with([
    'unchanged existing column' => ['unchanged', true],
    'changed existing column' => ['changed', false],
    'added column' => ['added', false],
    'new field' => ['new', false],
]);

it('preserves unavailable table configuration while saving unrelated field metadata', function (): void {
    $cellTypes = app(TableCellTypes::class);
    $cellTypes->register(FieldSettingsTableCell::class);
    $columns = [
        'col1' => [
            'heading' => 'Value',
            'handle' => 'value',
            'type' => FieldSettingsTableCell::class,
            'settings' => ['prefix' => 'Original'],
        ],
    ];
    $defaults = [['col1' => 'Saved value']];

    Fields::saveField($field = Fields::createField([
        'type' => Table::class,
        'name' => 'Original table',
        'handle' => 'table',
        'columns' => $columns,
        'defaults' => $defaults,
    ]));
    $cellTypes->remove(FieldSettingsTableCell::class);

    $this->postJson(action([FieldsController::class, 'store']), [
        'fieldId' => $field->id,
        'type' => Table::class,
        'name' => 'Renamed table',
        'handle' => 'table',
        'settings' => [
            'columns' => ['col1' => ['heading' => 'Changed', 'handle' => 'value', 'type' => 'singleline']],
            'defaults' => [],
        ],
    ])->assertOk();

    $saved = Fields::getFieldById($field->id);

    expect($saved->name)->toBe('Renamed table')
        ->and($saved->columns)->toBe($columns)
        ->and($saved->defaults)->toBe($defaults);
});

class FieldSettingsTableCell extends TableCell
{
    public string $prefix = '';

    public function getRules(): array
    {
        return ['prefix' => ['nullable', 'string', 'min:3']];
    }

    public static function displayName(): string
    {
        return 'Field settings cell';
    }
}

class RetiredFieldSettingsTableCell extends FieldSettingsTableCell
{
    public static bool $selectable = true;

    public static function isSelectable(): bool
    {
        return self::$selectable;
    }
}

it('offers entry and layout field rules in component settings', function (string $uid, array $conditionPaths): void {
    Fields::saveField($field = Fields::createField([
        'type' => PlainText::class,
        'name' => 'Condition notes',
        'handle' => 'conditionNotes',
    ]));

    $response = $this->postJson(action([FieldsController::class, 'renderLayoutComponentSettings']), [
        'uid' => $uid,
        'elementType' => Entry::class,
        'layoutConfig' => [
            'tabs' => [[
                'uid' => 'tab-content',
                'name' => 'Content',
                'elements' => [[
                    'uid' => 'field-notes',
                    'type' => CustomField::class,
                    'fieldUid' => $field->uid,
                ]],
            ]],
        ],
    ])->assertOk();

    $builders = collect($response->json('ui.nodes'))
        ->flatMap(fn (array $node) => $node['children'] ?? [])
        ->pluck('control.props.builder', 'control.path.1');

    foreach ($conditionPaths as $path) {
        $builder = $builders[$path];

        expect(array_column($builder['ruleTypes'], 'label'))
            ->toContain('Status', 'Title', 'URI', 'Has URL', 'Condition notes')
            ->and($builder['config']['elementType'])->toBe(Entry::class);
    }
})->with([
    'tab visibility' => ['tab-content', ['elementCondition']],
    'field visibility and editability' => ['field-notes', ['elementCondition', 'elementEditCondition']],
]);

it('returns applied tab settings in the layout config format', function (): void {
    $this->postJson(action([FieldsController::class, 'applyLayoutTabSettings']), [
        'uid' => 'tab-meta',
        'elementType' => Entry::class,
        'layoutConfig' => [
            'tabs' => [
                ['uid' => 'tab-meta', 'name' => 'Meta', 'type' => 'sidebar', 'elements' => []],
            ],
        ],
        'config' => ['uid' => 'tab-meta', 'name' => 'Meta', 'type' => 'sidebar'],
        'settings' => ['name' => 'Meta', 'icon' => 'tags'],
    ])
        ->assertOk()
        // The designer stores this as the tab's config, so the type has to
        // round-trip as its value rather than a serialized enum.
        ->assertJsonPath('config.type', 'sidebar')
        ->assertJsonPath('config.icon', 'tags');
});

it('adds the element type’s mandatory fields to the layout it applies settings in', function (): void {
    $response = $this->postJson(action([FieldsController::class, 'applyLayoutTabSettings']), [
        'uid' => 'tab-content',
        'elementType' => Address::class,
        'layoutConfig' => [
            'tabs' => [[
                'uid' => 'tab-content',
                'name' => 'Content',
                'elements' => [['uid' => 'country', 'type' => CountryCodeField::class]],
            ]],
        ],
        'config' => ['uid' => 'tab-content', 'name' => 'Content'],
    ])->assertOk();

    expect(array_column($response->json('config.elements'), 'type'))
        ->toEqualCanonicalizing([LabelField::class, AddressField::class, CountryCodeField::class]);
});

it('keeps the layout element’s field when its field chip is cleared', function (): void {
    Fields::saveField($field = Fields::createField([
        'type' => PlainText::class,
        'name' => 'Notes',
        'handle' => 'notes',
    ]));
    $elementConfig = ['uid' => 'field-notes', 'type' => CustomField::class, 'fieldUid' => $field->uid];

    $this->postJson(action([FieldsController::class, 'applyLayoutElementSettings']), [
        'uid' => 'field-notes',
        'elementType' => Entry::class,
        'layoutConfig' => ['tabs' => [['uid' => 'tab-content', 'name' => 'Content', 'elements' => [$elementConfig]]]],
        'config' => $elementConfig,
        'settings' => ['fieldId' => null, 'label' => 'Notes label'],
    ])
        ->assertOk()
        ->assertJsonPath('config.fieldUid', $field->uid)
        ->assertJsonPath('config.label', 'Notes label');
});

it('tells the designer when a layout element’s field was deleted', function (): void {
    Fields::saveField($field = Fields::createField([
        'type' => PlainText::class,
        'name' => 'Notes',
        'handle' => 'notes',
    ]));
    Fields::deleteField($field);

    $this->postJson(action([FieldsController::class, 'renderLayoutComponentSettings']), [
        'uid' => 'field-notes',
        'elementType' => Entry::class,
        'layoutConfig' => ['tabs' => [['uid' => 'tab-content', 'name' => 'Content', 'elements' => [[
            'uid' => 'field-notes',
            'type' => CustomField::class,
            'fieldUid' => $field->uid,
        ]]]]],
    ])
        ->assertNotFound()
        ->assertJsonPath('message', 'The field no longer exists.');
});

class SvgIconFieldsControllerTestField extends PlainText
{
    public static string $icon;

    #[Override]
    public static function icon(): string
    {
        return self::$icon;
    }
}
