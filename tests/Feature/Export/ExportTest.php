<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Export\AssetExportSource;
use CraftCms\Cms\Asset\Models\Volume as VolumeModel;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementExporters;
use CraftCms\Cms\Element\Exporters\Expanded;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Export\EntryExportSource;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Export\Data\ExportStep;
use CraftCms\Cms\Export\Enums\ExportMask;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\Formats\Xlsx;
use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\Export\Sources\QueryExportSource;
use CraftCms\Cms\Export\Transformers\BaseExportTransformer;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Email;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field as FieldModel;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\AddressField;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\LatLongField;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\Users\EmailField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Structure\Models\Structure;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Export;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Structures;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Export\UserExportSource;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;

beforeEach(function () {
    actingAs(User::findOne());
});

function exportJson(ExportSource $source, ...$options): array
{
    $stream = fopen('php://memory', 'w+b');
    Export::write($source, 'json', $stream, ...$options);
    rewind($stream);

    return json_decode(stream_get_contents($stream), true, flags: JSON_THROW_ON_ERROR);
}

it('exports authors, parents and related entries by readable keys by default, or by the attribute chosen', function () {
    $structure = Structure::factory()->create();
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create([
        'handle' => 'pages',
        'type' => SectionType::Structure,
        'structureId' => $structure->id,
    ]);
    Sections::refreshSections();
    $related = EntryModel::factory()->createElement(['title' => 'Related']);
    $parent = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => 'Parent']);
    $child = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->withField('relatedEntries', Entries::class, value: [$related->id])
        ->createElementWithFields(['title' => 'Child'])
        ->element;
    Structures::appendToRoot($structure->id, $parent);
    Structures::append($structure->id, $child, $parent);
    $author = User::findOne();
    $child = Entry::find()->id($child->id)->one();
    $child->setAuthorIds([$author->id]);
    expect(Elements::saveElement($child))->toBeTrue();

    $source = new EntryExportSource(['section' => 'pages']);
    $columns = ['title', 'authors', 'parent', 'relatedEntries'];

    expect(exportJson($source, $columns))->toBe([
        ['title' => 'Parent', 'authors' => [], 'parent' => null, 'relatedEntries' => []],
        ['title' => 'Child', 'authors' => [$author->username], 'parent' => 'Parent', 'relatedEntries' => ['Related']],
    ])->and(exportJson($source, $columns, columnSettings: [
        'authors' => ['exportAs' => 'uid'],
        'parent' => ['exportAs' => 'uid'],
        'relatedEntries' => ['exportAs' => 'uid'],
    ])[1])->toBe([
        'title' => 'Child',
        'authors' => [$author->uid],
        'parent' => $parent->uid,
        'relatedEntries' => [$related->uid],
    ]);
});

it('exports unpublished drafts only when they are included', function () {
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'news']);
    Sections::refreshSections();
    EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => 'Published']);
    $draft = new Entry([
        'sectionId' => $section->id,
        'typeId' => $entryType->id,
        'title' => 'Unpublished draft',
    ]);
    expect(app(Drafts::class)->saveElementAsDraft($draft, User::findOne()->id))->toBeTrue();

    expect(exportJson(new EntryExportSource(['section' => 'news']), ['title', 'draft']))
        ->toBe([['title' => 'Published']])
        ->and(exportJson(new EntryExportSource(['section' => 'news', 'includeDrafts' => true, 'orderBy' => 'title desc']), ['title', 'draft']))
        ->toBe([
            ['title' => 'Unpublished draft', 'draft' => true],
            ['title' => 'Published', 'draft' => false],
        ]);
});

it('exports only the user columns the source declares and the user field layout adds, removing sensitive data unless it’s unmasked', function () {
    $all = [
        'id', 'uid', 'status', 'enabled', 'dateCreated', 'dateUpdated',
        'username', 'email', 'firstName', 'lastName', 'groups', 'admin', 'lastLoginDate', 'addresses',
        'fullName',
    ];

    $source = fn () => new UserExportSource(['orderBy' => 'id asc', 'limit' => 1]);
    $masked = exportJson($source())[0];
    $unmasked = exportJson($source(), masks: array_fill_keys($all, 'none'))[0];
    $notAllowed = exportJson($source(), masks: array_fill_keys($all, 'none'), allowUnmasked: false)[0];

    expect(array_keys($masked))->toBe($all)
        ->and($masked['email'])->toBeNull()
        ->and($masked['username'])->toBe(User::findOne()->username)
        ->and($unmasked['email'])->toBe(User::find()->orderBy('id asc')->one()->email)
        ->and(array_keys($notAllowed))->toBe($all)
        ->and($notAllowed['email'])->toBeNull();
});

it('exports one column per handle using each entry type’s field and export method', function () {
    $notes = FieldModel::factory()->create(['type' => PlainText::class, 'handle' => 'notes']);
    $short = FieldModel::factory()->create(['type' => PlainText::class, 'handle' => 'shortCode', 'settings' => ['charLimit' => 4]]);
    $related = FieldModel::factory()->create(['type' => Entries::class, 'handle' => 'related']);
    $target = EntryModel::factory()->createElement(['title' => 'Related']);
    $types = [];
    foreach ([$notes, $short, $notes] as $i => $field) {
        $types[] = EntryType::factory()->withFieldLayout(FieldLayoutModel::factory()->withContentTab([
            new CustomField(config: ['fieldUid' => $field->uid, 'handle' => 'notes', 'sensitive' => $i !== 2, 'exportMask' => $i === 0 ? 'remove' : 'redact']),
            new CustomField(config: ['fieldUid' => $related->uid]),
        ]))->create();
    }
    $section = Section::factory()->withEntryTypes(...$types)->create(['handle' => 'orders']);
    Fields::refreshFields();
    Sections::refreshSections();
    foreach ($types as $type) {
        $entry = EntryModel::factory()->forSection($section)->forEntryType($type)->createElement();
        $entry->setFieldValues(['notes' => 'AB12', 'related' => [$target->id]]);
        expect(Elements::saveElement($entry))->toBeTrue();
    }

    $source = new EntryExportSource(['section' => 'orders', 'orderBy' => 'id asc']);
    expect(exportJson($source, ['notes']))->toBe([['notes' => null], ['notes' => 'XXXX'], ['notes' => 'AB12']]);
    $uid = EntryTypes::getEntryTypeById($types[0]->id)->getFieldLayout()->uid;
    $masks = ['notes' => [$uid => 'none']];
    expect(exportJson($source, ['notes'], masks: $masks))->toBe([['notes' => 'AB12'], ['notes' => 'XXXX'], ['notes' => 'AB12']])
        ->and(exportJson($source, ['notes'], masks: $masks, allowUnmasked: false)[0]['notes'])->toBeNull();

    $index = EntryExportSource::forQuery($source->query(), EntryExportSource::class, Entry::fieldLayouts("section:$section->uid"));
    $step = new ExportStep($index, columns: [['key' => 'related', 'layouts' => [$uid => ['settings' => ['exportAs' => 'uid']]]]]);
    expect(exportJson($index, ['notes', 'related'], columnSettings: $step->columnSettings()))->toBe([
        ['notes' => null, 'related' => [$target->uid]],
        ['notes' => 'XXXX', 'related' => ['Related']],
        ['notes' => 'AB12', 'related' => ['Related']],
    ]);
});

it('empties a custom field that its field layout marks as sensitive data', function () {
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'orders']);
    Sections::refreshSections();
    $entry = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->withField('notes', PlainText::class, value: 'Ring the bell twice')
        ->createElementWithFields(['title' => 'Order'])
        ->element;
    $source = fn () => new EntryExportSource(['section' => 'orders']);

    expect(exportJson($source(), ['title', 'notes']))->toBe([['title' => 'Order', 'notes' => 'Ring the bell twice']]);

    $fieldLayout = $entry->getFieldLayout();
    $fieldLayout->getCustomFieldElements()[0]->sensitive = true;
    expect(Fields::saveLayout($fieldLayout))->toBeTrue();
    Fields::invalidateCaches();
    EntryTypes::refreshEntryTypes();

    expect(exportJson($source(), ['title', 'notes']))->toBe([['title' => 'Order', 'notes' => null]]);
});

it('masks a sensitive field with its “On export” choice unless the export picks another mask its field type offers', function () {
    $notes = FieldModel::factory()->create(['handle' => 'notes', 'type' => PlainText::class, 'sensitive' => true, 'exportMask' => 'redact']);
    $code = FieldModel::factory()->create(['handle' => 'code', 'type' => PlainText::class, 'sensitive' => true, 'exportMask' => 'redact', 'settings' => ['charLimit' => 4]]);
    $contact = FieldModel::factory()->create(['handle' => 'contact', 'type' => Email::class, 'sensitive' => true, 'exportMask' => 'redact']);
    $count = FieldModel::factory()->create(['handle' => 'count', 'type' => Number::class, 'sensitive' => true]);
    $entryType = EntryType::factory()->withFieldLayout(FieldLayoutModel::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $notes->uid]),
        new CustomField(config: ['fieldUid' => $code->uid]),
        new CustomField(config: ['fieldUid' => $contact->uid]),
        new CustomField(config: ['fieldUid' => $count->uid]),
    ]))->create();
    $section = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'orders']);
    Fields::refreshFields();
    Sections::refreshSections();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => 'Order']);
    $entry->setFieldValues(['notes' => 'Ring the bell twice', 'code' => 'AB12', 'contact' => 'jo@example.com', 'count' => 3]);
    expect(Elements::saveElement($entry))->toBeTrue();
    $export = fn (array $masks = []) => exportJson(new EntryExportSource(['section' => 'orders']), ['notes', 'code', 'contact', 'count'], masks: $masks)[0];
    $appKey = app(Encrypter::class)->getKey();
    $hash = fn (string $value): string => hash_hmac('sha256', $value, hash_hkdf('sha256', $appKey, strlen($appKey), 'craft-export-mask'));

    // each field masks its values as its “On export” setting describes, so they still fit the field
    expect($export())->toBe(['notes' => '[REDACTED]', 'code' => 'XXXX', 'contact' => 'redacted@example.invalid', 'count' => null])
        ->and($export(['notes' => 'hash', 'code' => 'hash', 'contact' => 'hash']))->toBe([
            'notes' => $hash('Ring the bell twice'),
            'code' => substr($hash('AB12'), 0, 4),
            'contact' => $hash('jo@example.com').'@example.invalid',
            'count' => null,
        ])
        ->and($export(['notes' => 'none', 'code' => 'none', 'contact' => 'none', 'count' => 'none']))->toBe(['notes' => 'Ring the bell twice', 'code' => 'AB12', 'contact' => 'jo@example.com', 'count' => 3])
        // Number fields don't offer Hash, so the column gets its default
        ->and($export(['count' => 'hash'])['count'])->toBeNull();
});

it('keeps only the country and region of addresses when an Addresses field is set to', function () {
    $entry = EntryModel::factory()
        ->withField('addresses', Addresses::class)
        ->createElementWithFields(['title' => 'Customer'])
        ->element;
    $field = Fields::getFieldByHandle('addresses');
    $field->sensitive = true;
    $field->exportMask = Addresses::EXPORT_MASK_KEEP_REGION;
    expect(Fields::saveField($field))->toBeTrue();
    Fields::invalidateCaches();
    EntryTypes::refreshEntryTypes();
    $entry = Entry::find()->id($entry->id)->one();
    $uid = 'uid:'.Str::uuid();
    $entry->setFieldValueFromRequest('addresses', [
        'entries' => [$uid => ['type' => 'address', 'title' => 'Home', 'countryCode' => 'US', 'address' => ['addressLine1' => '1 Elm St.', 'locality' => 'Portland', 'administrativeArea' => 'OR', 'postalCode' => '97201']]],
        'sortOrder' => [$uid],
    ]);
    expect(Elements::saveElement($entry))->toBeTrue();
    $export = fn (array $masks = []) => exportJson(new EntryExportSource(['section' => $entry->getSection()->handle]), ['addresses'], masks: $masks)[0]['addresses'];

    // unmasking the field still masks what each address's own layout marks as sensitive data
    expect($export())->toBe([['countryCode' => 'US', 'administrativeArea' => 'OR']])
        ->and($export(['addresses' => 'none'])[0])->toMatchArray(['title' => 'Home', 'countryCode' => 'US', 'addressLine1' => null, 'locality' => null, 'postalCode' => null]);
});

it('masks columns before a transformer sees them, and hashes a value the same way in every export', function () {
    UserModel::factory()->createElement(['username' => 'jo', 'email' => 'jo@example.com', 'fullName' => 'Jo Bloggs']);
    $seen = [];
    $transformer = new class($seen) extends BaseExportTransformer
    {
        public function __construct(private array &$seen) {}

        public function transform(array $row, mixed $item, ExportSource $source): array
        {
            $this->seen[] = $row;

            // a transformer can rename keys, so masking by key after it would miss these
            return ['contact' => $row['email'], 'name' => $row['fullName'], 'login' => $row['username']];
        }
    };
    $export = fn () => exportJson(
        new UserExportSource(['orderBy' => 'id desc', 'limit' => 1]),
        ['username', 'email', 'fullName', 'lastName'],
        transformer: $transformer,
        masks: ['email' => 'hash', 'fullName' => 'redact', 'username' => 'hash'],
    );
    $appKey = app(Encrypter::class)->getKey();
    $hash = fn (string $value): string => hash_hmac('sha256', $value, hash_hkdf('sha256', $appKey, strlen($appKey), 'craft-export-mask'));

    $first = $export();

    expect($seen[0])->toBe(['username' => $hash('jo'), 'email' => $hash('jo@example.com').'@example.invalid', 'fullName' => ExportMask::REDACTED, 'lastName' => null])
        ->and($first)->toBe([['contact' => $hash('jo@example.com').'@example.invalid', 'name' => ExportMask::REDACTED, 'login' => $hash('jo')]])
        ->and($export())->toBe($first);
});

it('lets a transformer reshape rows, and takes the headers from its rows', function () {
    EntryModel::factory()->createElement(['title' => 'Hello', 'slug' => 'hello']);
    $transformer = new class extends BaseExportTransformer
    {
        public function transform(array $row, mixed $item, ExportSource $source): array
        {
            return ['heading' => strtoupper($row['title']), 'link' => "/blog/{$item->slug}"];
        }
    };
    $stream = fopen('php://memory', 'w+b');

    Export::write(new EntryExportSource, 'csv', $stream, ['title'], transformer: $transformer);
    rewind($stream);

    expect(stream_get_contents($stream))->toBe("heading,link\nHELLO,/blog/hello\n");
});

it('exports a query builder with the keys of its first row as columns', function () {
    DB::table(Table::SYSTEMMESSAGES)->insert([
        ['language' => 'en-US', 'key' => 'welcome', 'subject' => 'Hi', 'body' => 'Welcome', 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => 'a'],
        ['language' => 'en-US', 'key' => 'goodbye', 'subject' => 'Bye', 'body' => 'Farewell', 'dateCreated' => now(), 'dateUpdated' => now(), 'uid' => 'b'],
    ]);

    $source = new QueryExportSource(fn () => DB::table(Table::SYSTEMMESSAGES)->select(['key', 'subject'])->orderBy('key'));

    expect(exportJson($source))->toBe([
        ['key' => 'goodbye', 'subject' => 'Bye'],
        ['key' => 'welcome', 'subject' => 'Hi'],
    ]);
});

it('refuses download responses with more xlsx rows than the limit, but not csv ones', function () {
    $source = fn () => new QueryExportSource(fn () => array_map(fn (int $id) => ['id' => $id], range(1, Xlsx::ROW_LIMIT + 1)));

    expect(fn () => Export::response($source(), 'xlsx'))->toThrow(OverflowException::class)
        ->and(Export::response($source(), 'csv')->getStatusCode())->toBe(200);
});

it('exports the entries of a section to a file from the command line', function () {
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'news']);
    Sections::refreshSections();
    EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => '=Breaking']);
    EntryModel::factory()->createElement(['title' => 'Elsewhere']);
    $path = sys_get_temp_dir().'/export-command-test.csv';

    artisan('craft:export:entries', [
        '--section' => 'news',
        '--columns' => 'title,section',
        '--output' => $path,
        '--no-interaction' => true,
    ])->assertSuccessful();

    expect(file_get_contents($path))->toBe("Title,Section\n\"\t=Breaking\",news\n");
    File::delete($path);
});

it('masks each nested entry’s sensitive fields as their own settings say, keeping the Matrix column and the rest of each entry', function () {
    $phone = FieldModel::factory()->create(['handle' => 'phone', 'type' => Email::class, 'exportMask' => 'redact']);
    $count = FieldModel::factory()->create(['handle' => 'count', 'type' => Number::class, 'sensitive' => true, 'exportMask' => 'remove']);
    $note = FieldModel::factory()->create(['handle' => 'note', 'type' => PlainText::class]);
    $code = FieldModel::factory()->create(['handle' => 'code', 'type' => PlainText::class, 'sensitive' => true, 'exportMask' => 'redact']);
    $nestedType = EntryType::factory()->withFieldLayout(FieldLayoutModel::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $phone->uid, 'sensitive' => true]),
        // the layout's Export Method wins over the field's
        new CustomField(config: ['fieldUid' => $code->uid, 'exportMask' => 'hash']),
        new CustomField(config: ['fieldUid' => $count->uid]),
        new CustomField(config: ['fieldUid' => $note->uid]),
    ]))->create(['handle' => 'contact']);
    $owner = EntryModel::factory()
        ->withField('blocks', Matrix::class, ['entryTypes' => [$nestedType->id]])
        ->createElementWithFields(['title' => 'Owner'])
        ->element;
    $uid = 'uid:'.Str::uuid();
    $owner->setFieldValueFromRequest('blocks', [
        'entries' => [$uid => ['type' => 'contact', 'title' => 'Office', 'fields' => ['phone' => 'office@example.com', 'code' => 'AB12', 'count' => 3, 'note' => 'Call after 5']]],
        'sortOrder' => [$uid],
    ]);
    expect(Elements::saveElement($owner))->toBeTrue();
    $source = fn () => new EntryExportSource(['section' => $owner->getSection()->handle]);
    $fields = fn (array $masks = [], bool $allowUnmasked = true) => exportJson($source(), ['title', 'blocks'], masks: $masks, allowUnmasked: $allowUnmasked)[0]['blocks'][0]['fields'];
    $appKey = app(Encrypter::class)->getKey();
    $masked = [
        'phone' => 'redacted@example.invalid',
        'code' => hash_hmac('sha256', 'AB12', hash_hkdf('sha256', $appKey, strlen($appKey), 'craft-export-mask')),
        'count' => null,
        'note' => 'Call after 5',
    ];

    expect($source()->columns(['blocks'])[0]->masks)->toBe([['label' => 'Use each field’s setting', 'value' => 'eachField']])
        ->and($fields())->toBe($masked)
        // the column offers no mask of its own for the nested fields to inherit
        ->and($fields(['blocks' => 'hash']))->toBe($masked)
        ->and($fields(['blocks' => 'none']))->toBe(['phone' => 'office@example.com', 'code' => 'AB12', 'count' => 3, 'note' => 'Call after 5'])
        ->and($fields(['blocks' => 'none'], allowUnmasked: false))->toBe($masked);

    $response = app(ElementExporters::class)->export(app(ElementExporters::class)->createExporter(Expanded::class, Entry::class), Entry::find()->id($owner->id), 'json');
    ob_start();
    $response->sendContent();
    $expanded = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);

    expect($expanded[0]['blocks'][0]['fields'])->toBe($masked);

    // a sensitive Matrix field is removed, and its nested entries still mask their own fields when it's unmasked
    $fieldLayout = $owner->getFieldLayout();
    $fieldLayout->getCustomFieldElements()[0]->sensitive = true;
    expect(Fields::saveLayout($fieldLayout))->toBeTrue();
    Fields::invalidateCaches();
    EntryTypes::refreshEntryTypes();

    expect(exportJson($source(), ['title', 'blocks'])[0]['blocks'])->toBeNull()
        ->and($fields(['blocks' => 'none']))->toBe($masked);
});

it('masks native fields with values that pass their validation, so the export can be imported again', function () {
    UserModel::factory()->createElement(['username' => 'jo', 'email' => 'jo@example.com', 'fullName' => 'Jo Bloggs']);
    $columns = ['username', 'email', 'fullName'];
    $export = fn (string $mask) => exportJson(new UserExportSource(['orderBy' => 'id desc', 'limit' => 1]), $columns, masks: array_fill_keys($columns, $mask))[0];
    $appKey = app(Encrypter::class)->getKey();
    $hash = fn (string $value): string => hash_hmac('sha256', $value, hash_hkdf('sha256', $appKey, strlen($appKey), 'craft-export-mask'));

    expect($export('redact'))->toBe(['username' => ExportMask::REDACTED, 'email' => 'redacted@example.invalid', 'fullName' => ExportMask::REDACTED])
        ->and($export('hash'))->toBe(['username' => $hash('jo'), 'email' => $hash('jo@example.com').'@example.invalid', 'fullName' => $hash('Jo Bloggs')]);

    foreach (['redact', 'hash'] as $mask) {
        $user = new User($export($mask));

        expect($user->validate($columns))->toBeTrue($mask.': '.json_encode($user->errors()->toArray()));
    }

    // the layout's Export Method is the column's default
    $fieldLayout = Users::getFieldLayout();
    $fieldLayout->getFirstElementByType(EmailField::class)->exportMask = 'redact';
    expect(Users::saveLayout($fieldLayout))->toBeTrue();
    expect(exportJson(new UserExportSource(['orderBy' => 'id desc', 'limit' => 1]), ['email'])[0]['email'])->toBe('redacted@example.invalid');

    // address lines take any text, but coordinates must be numbers, so they can only be removed
    expect(array_column((new AddressField)->exportMasks(), 'value'))->toBe(['remove', 'redact', 'hash'])
        ->and(array_column((new LatLongField)->exportMasks(), 'value'))->toBe(['remove']);
});

it('exports only the nested fields a plan chooses, as it chooses, at any depth', function () {
    $secret = FieldModel::factory()->create(['handle' => 'secret', 'type' => PlainText::class, 'sensitive' => true, 'exportMask' => 'remove']);
    $memo = FieldModel::factory()->create(['handle' => 'memo', 'type' => PlainText::class]);
    $detailType = EntryType::factory()->withFieldLayout(FieldLayoutModel::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $secret->uid]),
        new CustomField(config: ['fieldUid' => $memo->uid]),
    ]))->create(['handle' => 'detail']);
    $details = FieldModel::factory()->create(['handle' => 'details', 'type' => Matrix::class, 'settings' => ['entryTypes' => [$detailType->id]]]);
    $note = FieldModel::factory()->create(['handle' => 'note', 'type' => PlainText::class]);
    $links = FieldModel::factory()->create(['handle' => 'links', 'type' => Entries::class]);
    $contactType = EntryType::factory()->withFieldLayout(FieldLayoutModel::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $note->uid]),
        new CustomField(config: ['fieldUid' => $links->uid]),
        new CustomField(config: ['fieldUid' => $details->uid]),
    ]))->create(['handle' => 'contact']);
    $linked = EntryModel::factory()->createElement(['title' => 'Linked']);
    $owner = EntryModel::factory()
        ->withField('blocks', Matrix::class, ['entryTypes' => [$contactType->id]])
        ->createElementWithFields(['title' => 'Owner'])
        ->element;
    $uid = 'uid:'.Str::uuid();
    $detailUid = 'uid:'.Str::uuid();
    $owner->setFieldValueFromRequest('blocks', [
        'entries' => [$uid => ['type' => 'contact', 'title' => 'Office', 'fields' => [
            'note' => 'Call after 5',
            'links' => [$linked->id],
            'details' => [
                'entries' => [$detailUid => ['type' => 'detail', 'title' => 'Entrance', 'fields' => ['secret' => 'AB12', 'memo' => 'Back door']]],
                'sortOrder' => [$detailUid],
            ],
        ]]],
        'sortOrder' => [$uid],
    ]);
    expect(Elements::saveElement($owner))->toBeTrue();

    $source = fn () => new EntryExportSource(['section' => $owner->getSection()->handle]);
    $blocks = $source()->columns(['blocks'])[0];
    $contactLayout = array_key_first($blocks->nestedLayouts);
    $detailsColumn = array_find(EntryExportSource::layoutColumns($blocks->nestedLayouts[$contactLayout]['layout']), fn ($column) => $column->key === 'details');
    $detailLayout = array_key_first($detailsColumn->nestedLayouts);
    $fields = fn (array $nested, bool $allowUnmasked = true) => exportJson($source(), ['blocks'], columnSettings: ['blocks' => [ExportColumn::NESTED => $nested]], allowUnmasked: $allowUnmasked)[0]['blocks'][0]['fields'];
    $nested = [$contactLayout => ['columnMode' => 'chosen', 'columns' => [
        ['key' => 'links', 'settings' => ['exportAs' => 'uid']],
        ['key' => 'details', 'nested' => [$detailLayout => ['columnMode' => 'all', 'columns' => [['key' => 'secret', 'mask' => 'none']]]]],
    ]]];

    expect($blocks->nestedLayouts[$contactLayout]['label'])->toBe($contactType->name)
        ->and(array_keys($fields([])))->toBe(['note', 'links', 'details'])
        ->and($fields([])['links'])->toBe(['Linked'])
        ->and($fields([])['details'][0]['fields'])->toBe(['secret' => null, 'memo' => 'Back door'])
        ->and(array_keys($fields($nested)))->toBe(['links', 'details'])
        ->and($fields($nested)['links'])->toBe([$linked->uid])
        ->and($fields($nested)['details'][0]['fields'])->toBe(['secret' => 'AB12', 'memo' => 'Back door'])
        ->and($fields($nested, allowUnmasked: false)['details'][0]['fields'])->toBe(['secret' => null, 'memo' => 'Back door']);
});

it('names asset volumes’ field layouts after the volumes, not their handles', function () {
    $volumes = collect(['Blog Images' => 'blogImages', 'Team Photos' => 'teamPhotos'])->map(fn (string $handle, string $name) => VolumeModel::factory()->create([
        'name' => $name,
        'handle' => $handle,
        'fieldLayoutId' => FieldLayoutModel::factory()->create(['type' => Asset::class])->id,
    ]));
    app(Volumes::class)->reset();

    $names = new AssetExportSource()->layoutNames();

    expect(array_values(array_intersect_key($names, array_flip($volumes->map(fn ($volume) => app(Volumes::class)->getVolumeById($volume->id)->getFieldLayout()->uid)->all()))))
        ->toEqualCanonicalizing(['Blog Images', 'Team Photos']);
});
