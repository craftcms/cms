<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset as AssetElement;
use CraftCms\Cms\Asset\Models\Volume as VolumeModel;
use CraftCms\Cms\Cp\Html\FieldHtml;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Jobs\ApplyNewPropagationMethod;
use CraftCms\Cms\Element\Jobs\LocalizeRelations;
use CraftCms\Cms\Element\Jobs\ResaveElements;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Color;
use CraftCms\Cms\Field\Conditions\LightswitchFieldConditionRule;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Elements\ContentBlock as ContentBlockElement;
use CraftCms\Cms\Field\Email;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Events\CompatibleFieldTypesResolving;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\FieldTypes;
use CraftCms\Cms\Field\Lightswitch;
use CraftCms\Cms\Field\Markdown;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\MissingField;
use CraftCms\Cms\Field\Models\Field as FieldModel;
use CraftCms\Cms\Field\NestedEntryFieldTypes;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Table as TableField;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField as CustomFieldElement;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields as FieldsFacade;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Volumes as VolumesFacade;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\DomCrawler\Crawler;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;

beforeEach(function () {
    $this->fields = app(Fields::class);
});

it('is a singleton', function () {
    expect($this->fields)->toBe(app(Fields::class));
    expect($this->fields)->toBe(FieldsFacade::getFacadeRoot());
});

it('can get and set context', function () {
    expect($this->fields->getFieldContext())->toBe('global');
    expect($this->fields->fieldContext)->toBe('global');

    $this->fields->setFieldContext('foo');

    expect($this->fields->getFieldContext())->toBe('foo');
    expect($this->fields->fieldContext)->toBe('foo');
});

it('can get all field types that have content', function () {
    class CustomFieldWithoutContent extends Field
    {
        #[Override]
        public static function dbType(): null
        {
            return null;
        }
    }

    app(FieldTypes::class)->register(CustomFieldWithoutContent::class);

    expect($this->fields->getFieldTypesWithContent())->toContain(PlainText::class);
    expect($this->fields->getFieldTypesWithContent())->not()->toContain(CustomFieldWithoutContent::class);
});

it('can get compatible field types for a given field', function () {
    $plainText = new PlainText;

    expect($this->fields->getCompatibleFieldTypes($plainText))->toContain(PlainText::class);
    expect($this->fields->getCompatibleFieldTypes($plainText))->toContain(Color::class);
    expect($this->fields->getCompatibleFieldTypes($plainText))->not()->toContain(Matrix::class);
    expect($this->fields->getCompatibleFieldTypes($plainText, includeCurrent: false))->not()->toContain(PlainText::class);
});

it('can define additional compatible field types with an event', function () {
    $plainText = new PlainText;

    class CustomCompatibleField extends Field {}

    expect($this->fields->getCompatibleFieldTypes($plainText))->not()->toContain(CustomCompatibleField::class);

    Event::listen(
        CompatibleFieldTypesResolving::class,
        fn (CompatibleFieldTypesResolving $event) => $event->compatibleTypes->add(CustomCompatibleField::class),
    );

    expect($this->fields->getCompatibleFieldTypes($plainText))->toContain(CustomCompatibleField::class);
});

it('can determine if two field types are compatible', function () {
    expect($this->fields->areFieldTypesCompatible(PlainText::class, Color::class))->toBeTrue();
    expect($this->fields->areFieldTypesCompatible(PlainText::class, Matrix::class))->toBeFalse();
});

it('can get nested entry field types', function () {
    class CustomNestedEntryField extends Matrix {}

    expect($this->fields->getNestedEntryFieldTypes())->toContain(Matrix::class);
    expect($this->fields->getNestedEntryFieldTypes())->not()->toContain(CustomNestedEntryField::class);

    app(NestedEntryFieldTypes::class)->register(CustomNestedEntryField::class);

    expect($this->fields->getNestedEntryFieldTypes())->toContain(CustomNestedEntryField::class);
});

it('can get relational field types', function () {
    expect($this->fields->getRelationalFieldTypes())->not()->toContain(PlainText::class);
    expect($this->fields->getRelationalFieldTypes())->toContain(Entries::class);
});

it('can create a field with a config', function () {
    expect($this->fields->createField([
        'type' => PlainText::class,
    ]))->toBeInstanceOf(PlainText::class);
});

it('normalizes translation methods to enums for src fields', function () {
    $field = $this->fields->createField([
        'type' => PlainText::class,
        'translationMethod' => 'site',
    ]);

    expect($field->translationMethod)->toBe('site')
        ->and($field->translationMethodValue)->toBe('site')
        ->and($field->getTranslationDescription(null))->toBe(TranslationMethod::Site->description());
});

it('falls back to the first supported translation method for invalid src field values', function () {
    $field = $this->fields->createField([
        'type' => PlainText::class,
        'translationMethod' => 'invalid',
    ]);

    expect($field->translationMethod)->toBe(TranslationMethod::None->value)
        ->and($field->translationMethodValue)->toBe(TranslationMethod::None->value)
        ->and($field->getTranslationDescription(null))->toBeNull();
});

it('creates a missing field if the field isnt recognized', function () {
    $field = $this->fields->createField([
        'type' => 'some\\unrecognized\\Field',
    ]);

    expect($field)->toBeInstanceOf(MissingField::class);
    expect($field->expectedType)->toBe('some\\unrecognized\\Field');
});

it('can get all fields', function () {
    expect($this->fields->getAllFields())->toBeEmpty();

    $this->fields->saveField($this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Plain Text',
        'handle' => 'plainText',
    ]));

    expect($this->fields->getAllFields())->not()->toBeEmpty();
});

it('can get all fields with or without content', function () {
    $this->fields->saveField($this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Plain Text',
        'handle' => 'plainText',
    ]));

    expect($this->fields->getFieldsWithContent())->not()->toBeEmpty();
    expect($this->fields->getFieldsWithoutContent())->toBeEmpty();

    $this->fields->saveField($this->fields->createField(['type' => Matrix::class, 'name' => 'Blocks', 'handle' => 'blocks']));
    $this->fields->saveField($this->fields->createField(['type' => PlainText::class, 'name' => 'Gone', 'handle' => 'gone']));
    DB::table(Table::FIELDS)->where('handle', 'gone')->update(['type' => 'some\\unrecognized\\Field']);
    $this->fields->refreshFields();

    expect($this->fields->getFieldsWithoutContent()->map(fn ($field) => [$field->handle, $field::class])->values()->all())
        ->toEqualCanonicalizing([['blocks', Matrix::class], ['gone', MissingField::class]]);
});

it('can get fields by type', function () {
    $this->fields->saveField($this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Plain Text',
        'handle' => 'plainText',
    ]));

    expect($this->fields->getFieldsByType(PlainText::class))->toHaveCount(1);
    expect($this->fields->getFieldsByType(Matrix::class))->toBeEmpty();
});

it('can get a field by id, uid and handle', function () {
    $this->fields->saveField($field = $this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Plain Text',
        'handle' => 'plainText',
    ]));

    expect($this->fields->getFieldById($field->id))->toBeInstanceOf(PlainText::class);
    expect($this->fields->getFieldByUid($field->uid))->toBeInstanceOf(PlainText::class);
    expect($this->fields->getFieldByHandle('plainText'))->toBeInstanceOf(PlainText::class);
    expect($this->fields->doesFieldWithHandleExist('plainText'))->toBeTrue();
});

it('can create a field config from a field', function () {
    $field = $this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Plain Text',
        'handle' => 'plainText',
    ]);

    expect($this->fields->createFieldConfig($field))->toBeArray();
    expect($this->fields->createFieldConfig($field))->toBe([
        'name' => 'Plain Text',
        'handle' => 'plainText',
        'instructions' => null,
        'tip' => null,
        'warning' => null,
        'searchable' => false,
        'translationMethod' => 'none',
        'translationKeyFormat' => null,
        'type' => PlainText::class,
        'settings' => [
            'uiMode' => 'normal',
            'placeholder' => null,
            'code' => false,
            'multiline' => false,
            'initialRows' => 4,
            'charLimit' => null,
            'byteLimit' => null,
        ],
    ]);
});

it('can save a field', function () {
    expect(FieldModel::count())->toBe(0);

    expect($this->fields->saveField($this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Plain Text',
        'handle' => 'plainText',
    ])))->toBeTrue();

    expect(FieldModel::count())->toBe(1);
});

it('keeps Table field settings in sync with project config when saved unchanged', function () {
    $columns = [
        'col2' => ['heading' => 'Item', 'handle' => 'item', 'type' => 'singleline'],
        'col1' => ['heading' => 'Notes', 'handle' => 'notes', 'type' => 'multiline', 'width' => '120px'],
    ];
    $submittedColumns = $columns;
    $submittedColumns['col2']['width'] = null;

    $field = $this->fields->createField([
        'type' => TableField::class,
        'name' => 'Items',
        'handle' => 'items',
        'settings' => ['columns' => $submittedColumns],
    ]);

    expect($this->fields->saveField($field))->toBeTrue();

    $path = "fields.$field->uid.settings";
    $config = ProjectConfig::get($path);
    expect(ProjectConfigHelper::unpackAssociativeArrays($config)['columns'])->toBe($columns)
        ->and(FieldModel::findOrFail($field->id)->settings['columns'])->toBe($columns);

    expect($this->fields->saveField($field))->toBeTrue()
        ->and(ProjectConfig::get($path))->toBe($config)
        ->and(FieldModel::findOrFail($field->id)->settings['columns'])->toBe($columns);
});

it('resaves Matrix entries only when the propagation method or URI format changes', function () {
    $field = $this->fields->createField([
        'type' => Matrix::class,
        'name' => 'Blocks',
        'handle' => 'blocks',
    ]);
    $this->fields->saveField($field);

    Queue::fake();

    $this->fields->saveField($this->fields->getFieldById($field->id));

    Queue::assertNothingPushed();

    $field = $this->fields->getFieldById($field->id);
    $field->propagationMethod = PropagationMethod::None;
    $this->fields->saveField($field);

    Queue::assertPushed(ApplyNewPropagationMethod::class);
    Queue::assertNotPushed(ResaveElements::class);

    $field = $this->fields->getFieldById($field->id);
    $field->siteSettings[Sites::getPrimarySite()->uid]['uriFormat'] = 'blocks/{slug}';
    $this->fields->saveField($field);

    Queue::assertPushed(ApplyNewPropagationMethod::class, 1);
    Queue::assertPushed(ResaveElements::class, 1);
});

it('localizes a saved relation field’s relations only when it becomes translatable', function () {
    $field = $this->fields->createField([
        'type' => Entries::class,
        'name' => 'Related',
        'handle' => 'related',
    ]);
    $this->fields->saveField($field);
    $this->fields->refreshFields();

    Queue::fake();

    $field = $this->fields->getFieldById($field->id);
    $this->fields->saveField($field);

    expect($field->localizeRelations())->toBeFalse();
    Queue::assertNotPushed(LocalizeRelations::class);

    $field->translationMethod = TranslationMethod::Site->value;
    $this->fields->saveField($field);

    expect($field->localizeRelations())->toBeTrue();
    Queue::assertPushed(LocalizeRelations::class, 1);
});

it('saves the sensitive setting to project config and the fields table', function () {
    $field = $this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Phone',
        'handle' => 'phone',
        'sensitive' => true,
        'exportMask' => Field::EXPORT_MASK_HASH,
    ]);
    $this->fields->saveField($field);

    expect(ProjectConfig::get("fields.$field->uid.sensitive"))->toBeTrue()
        ->and(ProjectConfig::get("fields.$field->uid.exportMask"))->toBe('hash')
        ->and(FieldModel::where('uid', $field->uid)->value('sensitive'))->toBeTrue()
        ->and(FieldModel::where('uid', $field->uid)->value('exportMask'))->toBe('hash');

    $this->fields->refreshFields();
    $field = $this->fields->getFieldByHandle('phone');
    expect($field->sensitive)->toBeTrue()
        ->and($field->exportMask)->toBe('hash');

    $field->sensitive = false;
    $this->fields->saveField($field);

    expect(ProjectConfig::get("fields.$field->uid"))->not->toHaveKey('sensitive')
        ->and(ProjectConfig::get("fields.$field->uid"))->not->toHaveKey('exportMask')
        ->and(FieldModel::where('uid', $field->uid)->value('sensitive'))->toBeFalse();
});

it('marks new Email fields as sensitive but keeps one that was turned off', function () {
    $field = $this->fields->createField([
        'type' => Email::class,
        'name' => 'Contact Email',
        'handle' => 'contactEmail',
    ]);
    expect($field->sensitive)->toBeTrue();

    $field->sensitive = false;
    $this->fields->saveField($field);
    $this->fields->refreshFields();

    expect($this->fields->getFieldByHandle('contactEmail')->sensitive)->toBeFalse();
});

it('only accepts export masks that the field type offers', function () {
    $email = $this->fields->createField([
        'type' => Email::class,
        'name' => 'Contact Email',
        'handle' => 'contactEmail',
        'exportMask' => Addresses::EXPORT_MASK_KEEP_REGION,
    ]);
    $addresses = $this->fields->createField([
        'type' => Addresses::class,
        'name' => 'Addresses',
        'handle' => 'addresses',
        'exportMask' => Addresses::EXPORT_MASK_KEEP_REGION,
    ]);

    expect($this->fields->saveField($email))->toBeFalse()
        ->and($email->errors()->has('exportMask'))->toBeTrue()
        ->and($this->fields->saveField($addresses))->toBeTrue()
        ->and($addresses->sensitive)->toBeTrue();
});

it('rejects export masks longer than the column holds', function () {
    $field = new class(['name' => 'Notes', 'handle' => 'notes', 'sensitive' => true, 'exportMask' => str_repeat('m', 33)]) extends PlainText
    {
        public static function exportMasks(): array
        {
            return [...parent::exportMasks(), ['label' => 'Long', 'info' => '', 'value' => str_repeat('m', 33)]];
        }
    };

    expect($field->validate())->toBeFalse()
        ->and($field->errors()->has('exportMask'))->toBeTrue();
});

it('only offers Redact and Hash for maskable fields', function () {
    $saved = fn (string $type, string $handle, string $mask) => $this->fields->saveField($this->fields->createField([
        'type' => $type,
        'name' => $handle,
        'handle' => $handle.ucfirst($mask),
        'sensitive' => true,
        'exportMask' => $mask,
    ]));

    expect($saved(PlainText::class, 'notes', Field::EXPORT_MASK_REDACT))->toBeTrue()
        ->and($saved(Email::class, 'contactEmail', Field::EXPORT_MASK_HASH))->toBeTrue()
        ->and($saved(Number::class, 'age', Field::EXPORT_MASK_REDACT))->toBeFalse()
        ->and($saved(Number::class, 'age', Field::EXPORT_MASK_HASH))->toBeFalse()
        ->and($saved(Lightswitch::class, 'optedIn', Field::EXPORT_MASK_HASH))->toBeFalse();
});

it('lets field layouts override a custom field’s export method', function () {
    $this->fields->saveField($this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Notes',
        'handle' => 'notes',
        'sensitive' => true,
        'exportMask' => Field::EXPORT_MASK_HASH,
    ]));
    $this->fields->saveField($this->fields->createField([
        'type' => Number::class,
        'name' => 'Age',
        'handle' => 'age',
        'sensitive' => true,
    ]));
    $element = fn (string $handle, array $config = []) => new CustomFieldElement($this->fields->getFieldByHandle($handle), $config);

    $inherited = $element('notes', ['exportMask' => '']);
    $overridden = $element('notes', ['exportMask' => Field::EXPORT_MASK_REDACT]);
    // Kept, so the layout doesn’t follow the field if its Export Method changes later
    $pinned = $element('notes', ['exportMask' => Field::EXPORT_MASK_HASH]);
    $unoffered = $element('age', ['exportMask' => Field::EXPORT_MASK_HASH]);

    expect(array_column($inherited->exportMasks(), 'value'))->toBe(['remove', 'redact', 'hash'])
        ->and($inherited->exportMask())->toBe('hash')
        ->and($inherited->toArray())->not->toHaveKey('exportMask')
        ->and($overridden->exportMask())->toBe('redact')
        ->and($overridden->getField()->exportMask)->toBe('redact')
        ->and($overridden->toArray()['exportMask'])->toBe('redact')
        ->and($pinned->toArray()['exportMask'])->toBe('hash')
        ->and(array_column($unoffered->exportMasks(), 'value'))->toBe(['remove'])
        ->and($unoffered->exportMask())->toBe('remove')
        ->and($unoffered->getField()->exportMask)->toBe('remove');
});

it('redacts and hashes values that pass the field’s own validation', function (string $type, array $config, string $value, string $redacted, string $hashed, ?int $hashLength, string $hashSuffix) {
    $field = $this->fields->createField(['type' => $type, 'name' => 'Masked', 'handle' => 'masked', ...$config]);
    $passes = fn (mixed $masked) => Validator::make(['masked' => $masked], ['masked' => $field->getElementRules(new EntryElement)])->passes();
    $appKey = app(Encrypter::class)->getKey();
    $hash = substr(hash_hmac('sha256', $hashed, hash_hkdf('sha256', $appKey, strlen($appKey), 'craft-export-mask')), 0, $hashLength).$hashSuffix;

    expect($passes($value))->toBeTrue()
        ->and($field->redactValue($value, null))->toBe($redacted)
        ->and($passes($redacted))->toBeTrue()
        ->and($field->hashValue($value, null))->toBe($hash)
        ->and($passes($hash))->toBeTrue()
        ->and($field->redactValue(null, null))->toBeNull()
        ->and($field->hashValue('', null))->toBe('');
})->with([
    'Email' => [Email::class, [], 'jo@example.com', 'redacted@example.invalid', 'jo@example.com', null, '@example.invalid'],
    'Email with a punycode domain' => [Email::class, [], 'jo@xn--bcher-kva.example', 'redacted@example.invalid', 'jo@bücher.example', null, '@example.invalid'],
    'Plain Text' => [PlainText::class, [], 'Jo Smith', '[REDACTED]', 'Jo Smith', null, ''],
    'Plain Text with a character limit' => [PlainText::class, ['charLimit' => 20], 'Jo Smith', '[REDACTED]', 'Jo Smith', 20, ''],
    'Plain Text with a byte limit shorter than [REDACTED]' => [PlainText::class, ['byteLimit' => 8], 'Jo Smith', 'XXXXXXXX', 'Jo Smith', 8, ''],
    'Markdown with character and byte limits' => [Markdown::class, ['charLimit' => 5, 'byteLimit' => 100], '*Jo*', 'XXXXX', '*Jo*', 5, ''],
    'Markdown with an HTML sanitizer input limit' => [Markdown::class, ['htmlSanitizerInputLimit' => 12], 'Jo', 'XXXX', 'Jo', 4, ''],
]);

it('rejects a field handle that another field in the same context uses', function () {
    $this->fields->saveField($existing = $this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Plain Text',
        'handle' => 'plainText',
    ]));

    $duplicate = $this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Other Plain Text',
        'handle' => 'plainText',
    ]);

    $resaved = $this->fields->createField([
        'type' => PlainText::class,
        'id' => $existing->id,
        'uid' => $existing->uid,
        'name' => 'Renamed Plain Text',
        'handle' => 'plainText',
    ]);

    $otherContext = $this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Plain Text',
        'handle' => 'plainText',
        'context' => 'matrixBlockType:'.Str::uuid(),
    ]);

    expect($this->fields->saveField($duplicate))->toBeFalse()
        ->and($duplicate->errors()->has('handle'))->toBeTrue()
        ->and($this->fields->saveField($resaved))->toBeTrue()
        ->and($this->fields->saveField($otherContext))->toBeTrue()
        ->and(FieldModel::count())->toBe(2);
});

it('saves a field’s default tip and warning', function () {
    $this->fields->saveField($this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Plain Text',
        'handle' => 'plainText',
        'tip' => 'A tip.',
        'warning' => 'A warning.',
    ]));

    $record = FieldModel::firstOrFail();

    expect($record->tip)->toBe('A tip.')
        ->and($record->warning)->toBe('A warning.');
});

it('preps a field for saving', function () {
    $field = $this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Plain Text',
        'handle' => 'plainText',
    ]);

    expect($field->uid)->toBeNull();

    $this->fields->prepFieldForSave($field);

    expect($field->uid)->not()->toBeNull();
});

it('can delete a field by id', function () {
    expect(FieldModel::count())->toBe(0);

    expect($this->fields->saveField($field = $this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Plain Text',
        'handle' => 'plainText',
    ])))->toBeTrue();

    expect(FieldModel::count())->toBe(1);

    $this->fields->deleteFieldById($field->id);

    expect(FieldModel::count())->toBe(0);
});

it('can delete a field', function () {
    expect(FieldModel::count())->toBe(0);

    expect($this->fields->saveField($field = $this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Plain Text',
        'handle' => 'plainText',
    ])))->toBeTrue();

    expect(FieldModel::count())->toBe(1);

    $this->fields->deleteField($field);

    expect(FieldModel::count())->toBe(0);
});

it('can hard delete a field layout by id', function () {
    $field = FieldModel::factory()->create([
        'name' => 'Plain Text',
        'handle' => 'plainTextLayoutField',
        'type' => PlainText::class,
    ]);
    FieldsFacade::refreshFields();

    $layout = FieldLayout::make(EntryElement::class)
        ->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab) => $tab->add(CustomFieldElement::make($field->handle)));

    expect($this->fields->saveLayout($layout))->toBeTrue();

    expect($this->fields->getLayoutById($layout->id))->not()->toBeNull();

    expect($this->fields->deleteLayoutById($layout->id, hardDelete: true))->toBeTrue();

    expect(FieldLayoutModel::withTrashed()->find($layout->id))->toBeNull()
        ->and($this->fields->getLayoutById($layout->id))->toBeNull();
});

it('leaves saved field layouts alone when deleting an unsaved layout', function (bool $hardDelete) {
    $savedLayout = FieldLayout::make(EntryElement::class);
    $this->fields->saveLayout($savedLayout);

    $this->fields->deleteLayout(FieldLayout::make(EntryElement::class), $hardDelete);

    expect(FieldLayoutModel::find($savedLayout->id))->not()->toBeNull();
})->with(['soft delete' => false, 'hard delete' => true]);

it('rejects saving a content block field whose nested layout references itself', function () {
    $fieldUid = (string) Str::uuid();

    $field = $this->fields->createField([
        'type' => ContentBlock::class,
        'name' => 'Recursive Block',
        'handle' => 'recursiveBlock',
        'uid' => $fieldUid,
        'settings' => [
            'viewMode' => 'grouped',
            'fieldLayouts' => [
                (string) Str::uuid() => [
                    'tabs' => [[
                        'uid' => (string) Str::uuid(),
                        'elements' => [[
                            'type' => CustomFieldElement::class,
                            'uid' => (string) Str::uuid(),
                            'width' => 100,
                            'required' => false,
                            'fieldUid' => $fieldUid,
                        ]],
                    ]],
                ],
            ],
        ],
    ]);

    expect($this->fields->saveField($field))->toBeFalse()
        ->and($field->errors()->first('fieldLayout'))->toBe('Including a Content Block field recursively is not allowed.')
        ->and(FieldModel::count())->toBe(0);
});

it('rejects re-saving a content block field with its own layout element added', function () {
    $field = $this->fields->createField([
        'type' => ContentBlock::class,
        'name' => 'Recursive Block',
        'handle' => 'recursiveBlock',
    ]);

    expect($this->fields->saveField($field))->toBeTrue();

    $field->setFieldLayouts([
        (string) Str::uuid() => [
            'tabs' => [[
                'uid' => (string) Str::uuid(),
                'elements' => [[
                    'type' => CustomFieldElement::class,
                    'uid' => (string) Str::uuid(),
                    'fieldUid' => $field->uid,
                ]],
            ]],
        ],
    ]);

    expect($this->fields->saveField($field))->toBeFalse()
        ->and($field->errors()->first('fieldLayout'))->toBe('Including a Content Block field recursively is not allowed.');
});

it('allows nesting a different content block field', function () {
    $innerField = $this->fields->createField([
        'type' => ContentBlock::class,
        'name' => 'Inner Block',
        'handle' => 'innerBlock',
    ]);

    expect($this->fields->saveField($innerField))->toBeTrue();

    $outerField = $this->fields->createField([
        'type' => ContentBlock::class,
        'name' => 'Outer Block',
        'handle' => 'outerBlock',
        'settings' => [
            'fieldLayouts' => [
                (string) Str::uuid() => [
                    'tabs' => [[
                        'uid' => (string) Str::uuid(),
                        'elements' => [[
                            'type' => CustomFieldElement::class,
                            'uid' => (string) Str::uuid(),
                            'fieldUid' => $innerField->uid,
                        ]],
                    ]],
                ],
            ],
        ],
    ]);

    expect($this->fields->saveField($outerField))->toBeTrue()
        ->and(FieldModel::count())->toBe(2);
});

it('can find field usages and render provider links', function (bool $unresolved) {
    actingAs(User::findOne());
    $fieldModel = FieldModel::factory()->create(['type' => PlainText::class]);
    $this->fields->refreshFields();
    $field = $this->fields->getFieldById($fieldModel->id);
    expect($this->fields->findFieldUsages($field))->toBeEmpty();
    expect(app(FieldHtml::class)->metadataHtml($field))->toContain('<i>No usages</i>');

    $links = [];
    foreach (['Zulu', 'Alpha & Beta'] as $name) {
        $type = EntryType::factory()->withFieldLayout(FieldLayoutModel::factory()->forField($fieldModel))->create(['name' => $name]);
        EntryTypes::refreshEntryTypes();
        $links[$name] = EntryTypes::getEntryTypeById($type->id)->getCpEditUrl();
    }
    if ($unresolved) {
        FieldLayoutModel::factory()->forField($fieldModel)->create();
    }
    $this->fields->refreshFields();

    expect($this->fields->findFieldUsages($field))->toHaveCount($unresolved ? 3 : 2);
    $html = app(FieldHtml::class)->metadataHtml($field);
    $crawler = new Crawler($html);
    $labels = ['Alpha & Beta', 'Zulu'];
    if ($unresolved) {
        $labels[] = '1 entry field layout';
    }

    expect($crawler->filter('li')->each(fn (Crawler $item) => $item->text()))->toBe($labels)
        ->and($crawler->filter('li a')->extract(['href']))->toBe([$links['Alpha & Beta'], $links['Zulu']])
        ->and($html)->toContain('Alpha &amp; Beta');
})->with([false, true]);

it('links field usages in asset volume layouts to their volumes', function () {
    actingAs(User::findOne());
    $fieldModel = FieldModel::factory()->create(['type' => PlainText::class]);
    $layout = FieldLayoutModel::factory()->forField($fieldModel)->create(['type' => AssetElement::class]);
    $volume = VolumeModel::factory()->create(['name' => 'Images', 'fieldLayoutId' => $layout->id]);
    VolumesFacade::reset();
    $this->fields->refreshFields();
    $field = $this->fields->getFieldById($fieldModel->id);

    $crawler = new Crawler(app(FieldHtml::class)->metadataHtml($field));

    expect($crawler->filter('li')->each(fn (Crawler $item) => $item->text()))->toBe(['Images'])
        ->and($crawler->filter('li a')->extract(['href']))->toBe([VolumesFacade::getVolumeById($volume->id)->getCpEditUrl()]);
});

it('can merge fields', function () {
    $this->fields->saveField($this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Persisting Text',
        'handle' => 'persistingText',
    ]));

    $this->fields->saveField($this->fields->createField([
        'type' => PlainText::class,
        'name' => 'Outgoing Text',
        'handle' => 'outgoingText',
        'sensitive' => true,
        'exportMask' => Field::EXPORT_MASK_HASH,
    ]));

    $persistingField = $this->fields->getFieldByHandle('persistingText');
    $outgoingField = $this->fields->getFieldByHandle('outgoingText');

    $layoutModel = FieldLayoutModel::factory()
        ->forField(FieldModel::firstWhere('handle', 'outgoingText'))
        ->create();

    EntryType::factory()->create([
        'fieldLayoutId' => $layoutModel->id,
    ]);

    $warmLayout = $this->fields->getLayoutById($layoutModel->id);
    expect($warmLayout->getFieldByHandle('outgoingText')->uid)->toBe($outgoingField->uid);

    $migrationPath = null;

    try {
        $result = $this->fields->merge($persistingField, $outgoingField);
        $migrationPath = $result->migrationPath;

        $layout = $this->fields->getLayoutById($layoutModel->id);
        $layoutElement = $layout->getCustomFieldElements()[0];

        expect($warmLayout->getFieldByHandle('outgoingText')->uid)->toBe($persistingField->uid)
            ->and($warmLayout->getFieldByUid($outgoingField->uid))->toBeNull();

        expect($result->updatedLayouts)->toBe(1)
            ->and($this->fields->getFieldByHandle('outgoingText'))->toBeNull()
            ->and($layoutElement->getFieldUid())->toBe($persistingField->uid)
            ->and($layoutElement->sensitive)->toBeTrue('The layout lost the outgoing field’s sensitive-data mark.')
            ->and($layoutElement->exportMask())->toBe('hash', 'The layout lost the outgoing field’s export method.')
            ->and($migrationPath)->toBeFile()
            ->and(DB::table(Table::MIGRATIONS)->where('migration', basename((string) $migrationPath, '.php'))->exists())->toBeTrue();
    } finally {
        if ($migrationPath) {
            File::delete($migrationPath);
        }
    }
});

it('doesn’t auto-merge fields whose sensitive-data settings differ', function () {
    foreach (['plainPhone' => false, 'sensitivePhone' => true] as $handle => $sensitive) {
        $this->fields->saveField($this->fields->createField([
            'type' => PlainText::class,
            'name' => $handle,
            'handle' => $handle,
            'sensitive' => $sensitive,
        ]));
    }

    artisan('craft:fields:auto-merge')
        ->expectsOutputToContain('No fields with identical settings could be found.')
        ->assertSuccessful();
});

it('drops the outgoing field’s relations that the persisting field already has when merging relation fields', function () {
    $createField = function (string $handle): Entries {
        $field = $this->fields->createField(['type' => Entries::class, 'name' => $handle, 'handle' => $handle]);
        $this->fields->saveField($field);

        return $field;
    };
    $persistingField = $createField('persistingEntries');
    $outgoingField = $createField('outgoingEntries');

    [$sourceId, $sharedTargetId, $localizedTargetId, $outgoingOnlyTargetId] = EntryModel::factory()->count(4)->create()->pluck('id')->all();
    $siteId = Sites::getPrimarySite()->id;

    $relate = function (Entries $field, int $targetId, ?int $sourceSiteId) use ($sourceId): void {
        DB::table(Table::RELATIONS)->insert([
            'fieldId' => $field->id,
            'sourceId' => $sourceId,
            'sourceSiteId' => $sourceSiteId,
            'targetId' => $targetId,
            'sortOrder' => 1,
            'dateCreated' => now(),
            'dateUpdated' => now(),
            'uid' => Str::uuid()->toString(),
        ]);
    };

    foreach ([$persistingField, $outgoingField] as $field) {
        $relate($field, $sharedTargetId, null);
        $relate($field, $localizedTargetId, $siteId);
    }
    $relate($outgoingField, $outgoingOnlyTargetId, null);

    $persistingField->afterMergeFrom($outgoingField);

    $rows = DB::table(Table::RELATIONS)
        ->where('sourceId', $sourceId)
        ->orderBy('targetId')
        ->get(['fieldId', 'sourceSiteId', 'targetId'])
        ->map(fn (object $row) => [(int) $row->fieldId, $row->sourceSiteId === null ? null : (int) $row->sourceSiteId, (int) $row->targetId])
        ->all();

    expect($rows)->toBe([
        [$persistingField->id, null, $sharedTargetId],
        [$persistingField->id, $siteId, $localizedTargetId],
        [$persistingField->id, null, $outgoingOnlyTargetId],
    ]);
});

it('points merged fields’ condition rules and Content Block layouts at the persisting field', function () {
    $lightswitch = function (string $handle): Lightswitch {
        $field = $this->fields->createField(['type' => Lightswitch::class, 'name' => $handle, 'handle' => $handle]);
        $this->fields->saveField($field);

        return $field;
    };
    $persistingField = $lightswitch('persistingToggle');
    $outgoingField = $lightswitch('outgoingToggle');
    $conditionalField = $lightswitch('conditionalToggle');

    $layoutUid = (string) Str::uuid();
    $outgoingElementUid = (string) Str::uuid();
    $contentBlockField = $this->fields->createField([
        'type' => ContentBlock::class,
        'name' => 'Block',
        'handle' => 'block',
        'settings' => [
            'fieldLayouts' => [
                $layoutUid => [
                    'tabs' => [[
                        'uid' => (string) Str::uuid(),
                        'name' => 'Content',
                        'elements' => [
                            [
                                'type' => CustomFieldElement::class,
                                'uid' => $outgoingElementUid,
                                'fieldUid' => $outgoingField->uid,
                            ],
                            [
                                'type' => CustomFieldElement::class,
                                'uid' => (string) Str::uuid(),
                                'fieldUid' => $conditionalField->uid,
                                'elementCondition' => [
                                    'class' => ElementCondition::class,
                                    'elementType' => ContentBlockElement::class,
                                    'conditionRules' => [[
                                        'class' => LightswitchFieldConditionRule::class,
                                        'uid' => (string) Str::uuid(),
                                        'fieldUid' => $outgoingField->uid,
                                        'layoutElementUid' => $outgoingElementUid,
                                        'value' => true,
                                    ]],
                                ],
                            ],
                        ],
                    ]],
                ],
            ],
        ],
    ]);
    expect($this->fields->saveField($contentBlockField))->toBeTrue();

    $migrationPath = null;

    try {
        $migrationPath = $this->fields->merge($persistingField, $outgoingField)->migrationPath;

        $savedLayout = $this->fields->getFieldById($contentBlockField->id)->getFieldLayout()->getConfig();
        $settings = ProjectConfigHelper::unpackAssociativeArrays(
            ProjectConfig::get("fields.$contentBlockField->uid.settings"),
        );

        foreach (['saved layout' => $savedLayout, 'project config' => $settings['fieldLayouts'][$layoutUid] ?? null] as $source => $config) {
            $elements = $config['tabs'][0]['elements'] ?? [];

            expect(array_column($elements, 'fieldUid'))
                ->toBe([$persistingField->uid, $conditionalField->uid], "The $source still references the outgoing field.")
                ->and($elements[1]['elementCondition']['conditionRules']['rules'][0]['fieldUid'] ?? null)
                ->toBe($persistingField->uid, "The $source has a condition rule that still references the outgoing field.")
                ->and(array_filter($elements, fn (array $element) => array_key_exists('oldFieldUid', $element)))
                ->toBeEmpty("The $source still stores oldFieldUid.");
        }
    } finally {
        if ($migrationPath) {
            File::delete($migrationPath);
        }
    }
});

it('returns laravel-style pagination metadata for table data', function () {
    foreach (range(1, 3) as $index) {
        $this->fields->saveField($this->fields->createField([
            'type' => PlainText::class,
            'name' => "Plain Text {$index}",
            'handle' => "plainText{$index}",
        ]));
    }

    [$pagination] = $this->fields->getTableData(2, 2, null, 'name', SORT_ASC);

    expect($pagination)
        ->toMatchArray([
            'total' => 3,
            'per_page' => 2,
            'current_page' => 2,
            'last_page' => 2,
            'from' => 3,
            'to' => 3,
        ])
        ->and($pagination['prev_page_url'])->toContain('page=1')
        ->and($pagination['next_page_url'])->toBeNull();
});

it('counts each saved layout that includes a field once in table data', function () {
    $fieldModel = FieldModel::factory()->create(['type' => PlainText::class]);
    $unusedFieldModel = FieldModel::factory()->create(['type' => PlainText::class]);
    $element = fn (FieldModel $field, ?string $handle = null) => [
        'type' => CustomFieldElement::class,
        'uid' => Str::uuid()->toString(),
        'fieldUid' => $field->uid,
        'handle' => $handle,
    ];
    $config = fn (array ...$tabs) => ['tabs' => array_map(fn (array $elements) => ['name' => 'Tab', 'elements' => $elements], $tabs)];

    // Twice in one layout, once in a layout without a provider, and once in a deleted layout
    FieldLayoutModel::factory()->create(['config' => $config([$element($fieldModel)], [$element($fieldModel, 'again')])]);
    FieldLayoutModel::factory()->create(['type' => AssetElement::class, 'config' => $config([$element($fieldModel)])]);
    FieldLayoutModel::factory()->create(['config' => $config([$element($fieldModel), $element($unusedFieldModel)])])->delete();
    $this->fields->refreshFields();

    [, $tableData] = $this->fields->getTableData(1, 100, null);
    $usages = array_column($tableData, 'usages', 'id');

    expect($usages[$fieldModel->id])->toBe('2 layouts')
        ->and($usages[$unusedFieldModel->id])->toBeNull();
});

test('field layouts', function () {
    $field = FieldModel::factory()->create([
        'name' => 'Plain Text',
        'handle' => 'plainTextLayoutField',
        'type' => PlainText::class,
    ]);
    FieldsFacade::refreshFields();

    $layout = FieldLayout::make(EntryElement::class)
        ->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab) => $tab->add(CustomFieldElement::make($field->handle)));

    expect($this->fields->saveLayout($layout))->toBeTrue()
        ->and($layout->id)->toBeInt()
        ->and($this->fields->getLayoutById($layout->id)?->uid)->toBe($layout->uid)
        ->and($this->fields->getLayoutByUid($layout->uid)?->id)->toBe($layout->id)
        ->and($this->fields->getLayoutByType(EntryElement::class, false)?->id)->toBe($layout->id);

    $layout
        ->removeTab(FieldLayout::defaultTabName())
        ->tab('Updated', fn (FieldLayoutTab $tab) => $tab->add(CustomFieldElement::make($field->handle)));

    expect($this->fields->saveLayout($layout))->toBeTrue();

    $savedLayout = $this->fields->getLayoutById($layout->id);

    expect($savedLayout?->getTabs())->toHaveCount(1)
        ->and($savedLayout?->getTab('Updated'))->toBeInstanceOf(FieldLayoutTab::class);
});

test('an element type without a saved layout gets the same layout element UIDs in every request', function () {
    $uids = fn (Fields $fields): array => collect($fields->getLayoutByType(User::class)->getTabs())
        ->flatMap(fn (FieldLayoutTab $tab) => $tab->getElements())
        ->pluck('uid')
        ->all();

    expect($this->fields->getLayoutByType(User::class, false))->toBeNull()
        ->and($uids($this->fields))->not->toBeEmpty()->each->toBeString()
        // A new instance has nothing cached, like the next request.
        ->and($uids(app()->build(Fields::class)))->toBe($uids($this->fields));
});

it('knows the field handles that saved layouts give fields', function () {
    $field = FieldModel::factory()->create([
        'name' => 'Plain Text',
        'handle' => 'plainTextHandleSource',
        'type' => PlainText::class,
    ]);

    FieldLayoutModel::create([
        'uid' => (string) Str::uuid(),
        'type' => EntryElement::class,
        'config' => [
            'tabs' => [[
                'uid' => (string) Str::uuid(),
                'name' => 'Content',
                'elements' => [
                    [
                        'type' => CustomFieldElement::class,
                        'uid' => (string) Str::uuid(),
                        'fieldUid' => $field->uid,
                        'handle' => 'renamedPlainText',
                    ],
                    [
                        'type' => CustomFieldElement::class,
                        'uid' => (string) Str::uuid(),
                        'fieldUid' => (string) Str::uuid(),
                        'handle' => 'missingFieldHandle',
                    ],
                ],
            ]],
            'generatedFields' => [[
                'uid' => (string) Str::uuid(),
                'name' => 'Summary',
                'handle' => 'generatedSummary',
                'template' => '{title}',
            ]],
        ],
    ]);
    $this->fields->invalidateCaches();

    expect($this->fields->isFieldHandle('plainTextHandleSource'))->toBeTrue()
        ->and($this->fields->isFieldHandle('renamedPlainText'))->toBeTrue()
        ->and($this->fields->isFieldHandle('missingFieldHandle'))->toBeFalse()
        ->and($this->fields->isFieldHandle('generatedSummary'))->toBeFalse()
        ->and($this->fields->isGeneratedFieldHandle('generatedSummary'))->toBeTrue()
        ->and($this->fields->isGeneratedFieldHandle('renamedPlainText'))->toBeFalse();
});
