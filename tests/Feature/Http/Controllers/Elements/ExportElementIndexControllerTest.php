<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Models\Address as AddressModel;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Conditions\SlugConditionRule;
use CraftCms\Cms\Element\Events\ElementExportersResolving;
use CraftCms\Cms\Element\Exporters\ElementExporter;
use CraftCms\Cms\Element\Exporters\Expanded;
use CraftCms\Cms\Element\Exporters\Raw;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Http\Controllers\Elements\ElementIndex\ExportElementIndexController;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

beforeEach(function () {
    actingAs(User::findOne());

    $this->export = fn (array $payload = []) => post(
        action(ExportElementIndexController::class),
        array_merge([
            'context' => 'index',
            'source' => '*',
            'elementType' => Entry::class,
        ], $payload),
    );
});

it('returns 400 for unsupported exporters', function () {
    ($this->export)([
        'type' => 'App\\MissingExporter',
    ])->assertStatus(400);
});

it('exports only the selected ids when criteria include an id filter', function (string $context) {
    $included = EntryModel::factory()->createElement(['title' => 'Included']);
    EntryModel::factory()->createElement(['title' => 'Excluded']);

    $response = ($this->export)([
        'context' => $context,
        'source' => '__IMP__',
        'type' => Raw::class,
        'format' => 'json',
        'criteria' => [
            'id' => [$included->id],
            'status' => null,
        ],
    ]);

    $response->assertOk();

    $payload = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);

    expect($payload)->toHaveCount(1)
        ->and($payload[0]['id'])->toBe($included->id);
})->with([
    'standalone index' => ['index'],
    'legacy embedded index' => ['embedded-index'],
]);

it('exports the full query with an explicit limit when no ids are selected', function () {
    EntryModel::factory()->createElement(['title' => 'Zulu']);
    EntryModel::factory()->createElement(['title' => 'Alpha']);

    $response = ($this->export)([
        'type' => Raw::class,
        'format' => 'json',
        'criteria' => [
            'limit' => 1,
            'status' => null,
        ],
        'baseCriteria' => ['orderBy' => 'id asc'],
        'sort' => [['field' => 'id', 'direction' => 'desc']],
    ]);

    $response->assertOk();

    $payload = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);

    expect($payload)->toHaveCount(1)
        ->and($payload[0]['title'])->toBe('Alpha');
});

it('keeps embedded exports scoped to the requested owner field', function () {
    $nestedType = EntryType::factory()->withFieldLayout()->create(['hasTitleField' => true]);
    $settings = ['entryTypes' => [$nestedType->id], 'viewMode' => Matrix::VIEW_MODE_INDEX];
    $fixture = EntryModel::factory()
        ->withField('matrixField', Matrix::class, $settings)
        ->withField('otherMatrix', Matrix::class, $settings)
        ->createElementWithFields();
    $owner = $fixture->element;

    foreach ([
        ['matrixField', ['First included', 'Second included']],
        ['otherMatrix', ['Wrong field']],
    ] as [$handle, $titles]) {
        $entries = [];
        $sortOrder = [];

        foreach ($titles as $title) {
            $uid = 'uid:'.Str::uuid();
            $entries[$uid] = ['type' => $nestedType->handle, 'title' => $title];
            $sortOrder[] = $uid;
        }

        $owner->setFieldValueFromRequest($handle, [
            'entries' => $entries,
            'sortOrder' => $sortOrder,
        ]);
        expect(Elements::saveElement($owner))->toBeTrue();
    }

    $owner = Entry::find()->id($owner->id)->one();
    $field = Fields::getFieldById($fixture->field('matrixField')->id);
    $manager = $field->uiControl(new FieldContext(path: 'matrixField', element: $owner))->props()['manager'];
    $response = ($this->export)([
        ...$manager,
        'context' => 'embeddedIndex',
        'source' => '*',
        'baseCriteria' => ['ownerId' => 999999, 'fieldId' => 999999],
        'criteria' => [
            'ownerId' => 999999,
            'fieldId' => 999999,
            'field' => 'otherMatrix',
            'site' => '*',
            'trashed' => true,
        ],
        'type' => Raw::class,
        'format' => 'json',
    ])->assertOk();

    $rows = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
    $titles = array_column($rows, 'title');
    sort($titles);

    expect($titles)->toBe(['First included', 'Second included']);
});

it('exports the trashed nested entries an embedded index lists', function () {
    $nestedType = EntryType::factory()->withFieldLayout()->create(['hasTitleField' => true]);
    $fixture = EntryModel::factory()
        ->withField('matrixField', Matrix::class, ['entryTypes' => [$nestedType->id], 'viewMode' => Matrix::VIEW_MODE_INDEX])
        ->createElementWithFields();
    $owner = $fixture->element;
    [$kept, $trashed] = ['uid:'.Str::uuid(), 'uid:'.Str::uuid()];
    $owner->setFieldValueFromRequest('matrixField', [
        'entries' => [
            $kept => ['type' => $nestedType->handle, 'title' => 'Kept'],
            $trashed => ['type' => $nestedType->handle, 'title' => 'Trashed'],
        ],
        'sortOrder' => [$kept, $trashed],
    ]);
    expect(Elements::saveElement($owner))->toBeTrue();
    $owner = Entry::find()->id($owner->id)->one();
    Elements::deleteElement($owner->getFieldValue('matrixField')->title('Trashed')->one());
    $field = Fields::getFieldById($fixture->field('matrixField')->id);
    $manager = $field->uiControl(new FieldContext(path: 'matrixField', element: $owner))->props()['manager'];

    $response = ($this->export)([
        ...$manager,
        'context' => 'embeddedIndex',
        'source' => '__IMP__',
        'criteria' => ['status' => 'trashed'],
        'type' => Raw::class,
        'format' => 'json',
    ])->assertOk();

    $rows = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);

    expect(array_column($rows, 'title'))->toBe(['Trashed']);
});

it('leaves users’ remember tokens out of raw exports', function () {
    $admin = UserModel::findOrFail(User::findOne()->id);
    $admin->setRememberToken($token = Str::random(60));
    $admin->save();

    actingAs(UserModel::factory()->active()->withPermissions(['accessCp'])->create());

    $response = ($this->export)([
        'elementType' => User::class,
        'type' => Raw::class,
        'format' => 'json',
    ])->assertOk();

    $content = $response->streamedContent();
    $rows = json_decode($content, true, flags: JSON_THROW_ON_ERROR);

    expect(array_column($rows, 'id'))->toContain($admin->id)
        ->and($content)->not->toContain($token);
});

it('returns download responses for each supported formattable format', function (string $format, string $contentType, string $exporterClass) {
    EntryModel::factory()->createElement(['title' => 'Export me']);

    $response = ($this->export)([
        'type' => $exporterClass,
        'format' => $format,
    ]);

    $response->assertOk();

    expect($response->headers->get('content-disposition'))->toContain(".$format")
        ->and($response->headers->get('content-type'))->toContain($contentType)
        ->and($response->streamedContent())->not->toBe('');
})->with([
    'csv' => ['csv', 'text/csv', Raw::class],
    'xlsx' => ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', Raw::class],
    'json' => ['json', 'application/json', Raw::class],
    'xml' => ['xml', 'application/xml', Expanded::class],
    'yaml' => ['yaml', 'application/x-yaml', Raw::class],
]);

it('exports no elements as a valid xlsx workbook and an empty csv file', function () {
    $payload = [
        'type' => Raw::class,
        'criteria' => ['id' => [999999], 'status' => null],
    ];

    $xlsx = ($this->export)([...$payload, 'format' => 'xlsx'])->assertOk()->streamedContent();
    $path = tempnam(sys_get_temp_dir(), 'export');
    file_put_contents($path, $xlsx);

    try {
        $spreadsheet = (new XlsxReader)->load($path);
    } finally {
        File::delete($path);
    }

    expect($spreadsheet->getSheetCount())->toBe(1)
        ->and($spreadsheet->getActiveSheet()->getHighestDataRow())->toBe(1)
        ->and($spreadsheet->getActiveSheet()->getCell('A1')->getValue())->toBeNull()
        ->and(($this->export)([...$payload, 'format' => 'csv'])->assertOk()->streamedContent())->toBe('');
});

it('uses the entry root tag for xml exports', function () {
    EntryModel::factory()->createElement(['title' => 'Export me']);

    $response = ($this->export)([
        'type' => Raw::class,
        'format' => 'xml',
    ]);

    $response->assertOk();

    expect($response->streamedContent())->toContain('<entries>');
});

it('returns raw string responses for non formattable exporters', function () {
    $exporter = new class extends ElementExporter
    {
        public static function isFormattable(): bool
        {
            return false;
        }

        public static function displayName(): string
        {
            return 'String export';
        }

        public function export(ElementQueryInterface $query): mixed
        {
            return 'plain export';
        }
    };

    Event::listen(function (ElementExportersResolving $event) use ($exporter) {
        if ($event->elementType === Entry::class) {
            $event->exporters[] = clone $exporter;
        }
    });

    $response = ($this->export)([
        'type' => $exporter::class,
    ]);

    $response->assertOk();

    expect($response->headers->get('content-type'))->toContain('application/octet-stream')
        ->and($response->getContent())->toBe('plain export');
});

it('returns streamed responses for non formattable stream exporters', function () {
    $exporter = new class extends ElementExporter
    {
        public static function isFormattable(): bool
        {
            return false;
        }

        public static function displayName(): string
        {
            return 'Stream export';
        }

        public function export(ElementQueryInterface $query): mixed
        {
            return function (): iterable {
                yield 'streamed';
            };
        }
    };

    Event::listen(function (ElementExportersResolving $event) use ($exporter) {
        if ($event->elementType === Entry::class) {
            $event->exporters[] = clone $exporter;
        }
    });

    $response = ($this->export)([
        'type' => $exporter::class,
    ]);

    $response->assertOk();

    expect($response->streamedContent())->toBe('streamed');
});

it('exports the visible columns in the order the index shows them, skipping ones that have no export column', function () {
    $entry = EntryModel::factory()->createElement(['title' => 'Visible', 'slug' => 'visible']);

    $response = ($this->export)([
        'type' => 'visible',
        'format' => 'csv',
        'columns' => ['title', 'link', 'icon', 'slug'],
        'criteria' => ['status' => null],
    ])->assertOk();

    expect($response->headers->get('content-disposition'))->toContain('all-entries-export-')
        ->and($response->streamedContent())->toBe("Title,URL,Slug\nVisible,https://localhost/{$entry->uri},visible\n");
});

it('names the file after the source the index lists unchanged, or the element type when the index narrows it, with today’s date', function (string $type, array $payload, string $filename) {
    $this->travelTo('2026-03-04 12:00:00');
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create(['name' => 'Blog Posts', 'handle' => 'blogPosts']);
    Sections::refreshSections();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => 'Hello']);

    $response = ($this->export)(array_replace_recursive([
        'source' => "section:$section->uid",
        'type' => $type,
        'format' => 'json',
        'criteria' => ['status' => null, 'search' => ''],
    ], $payload, isset($payload['criteria']['id']) ? ['criteria' => ['id' => [$entry->id]]] : []))->assertOk();

    expect($response->headers->get('content-disposition'))->toBe("attachment; filename=$filename");
})->with([
    'unchanged source' => ['visible', [], 'blog-posts-export-2026-03-04.json'],
    'selected elements' => ['all', ['criteria' => ['id' => []]], 'blog-posts-export-2026-03-04.json'],
    'legacy exporter' => [Raw::class, [], 'blog-posts-export-2026-03-04.json'],
    'search' => ['visible', ['criteria' => ['search' => 'Hello']], 'entries-export-2026-03-04.json'],
    'status' => ['all', ['criteria' => ['status' => 'live']], 'entries-export-2026-03-04.json'],
    'filter' => [Raw::class, ['condition' => [
        'class' => ElementCondition::class,
        'elementType' => Entry::class,
        'conditionRules' => [['class' => SlugConditionRule::class, 'operator' => '!=', 'value' => 'x']],
    ]], 'entries-export-2026-03-04.json'],
]);

it('exports all of the entry source’s columns', function () {
    $entry = EntryModel::factory()->createElement(['title' => 'Everything']);

    $response = ($this->export)([
        'type' => 'all',
        'format' => 'json',
        'criteria' => ['status' => null],
    ])->assertOk();

    $rows = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'id' => $entry->id,
            'title' => 'Everything',
            'section' => $entry->getSection()->handle,
            'authors' => [],
        ]);
});

it('exports the addresses an Addresses field index lists, with a column for each address part', function () {
    $fixture = EntryModel::factory()
        ->withField('officeAddresses', Addresses::class, ['viewMode' => Addresses::VIEW_MODE_INDEX])
        ->createElementWithFields();
    $owner = Entry::find()->id($fixture->element->id)->one();
    $field = Fields::getFieldById($fixture->field('officeAddresses')->id);
    AddressModel::factory()->withOwnedElement($owner, 1)->createElement([
        'fieldId' => $field->id,
        'countryCode' => 'PL',
        'addressLine1' => 'ul. Długa 1',
        'locality' => 'Gdańsk',
    ]);
    $manager = $field->uiControl(new FieldContext(path: 'officeAddresses', element: $owner))->props()['manager'];

    $response = ($this->export)([
        ...$manager,
        'context' => 'embeddedIndex',
        'source' => '*',
        'type' => 'all',
        'format' => 'json',
        // address fields hold sensitive data
        'includeSensitiveData' => true,
    ])->assertOk();

    $rows = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'countryCode' => 'PL',
            'addressLine1' => 'ul. Długa 1',
            'locality' => 'Gdańsk',
        ]);
});

it('removes sensitive data from the legacy exporters’ rows, and from rows a plugin exporter writes itself, unless someone who can export it asks', function (string $type, array $permissions, bool $include, bool $expectEmail) {
    UserModel::factory()->createElement(['username' => 'jo', 'email' => 'jo@example.com']);
    actingAs(UserModel::factory()->withPermissions(['accessCp', 'editUsers', ...$permissions])->createElement());
    $selfWriting = new class extends ElementExporter
    {
        public static function isFormattable(): bool
        {
            return false;
        }

        public function export(ElementQueryInterface $query): mixed
        {
            return json_encode(array_map($this->removeSensitiveData(...), $query->asArray()->all()));
        }
    };
    Event::listen(function (ElementExportersResolving $event) use ($selfWriting) {
        if ($event->elementType === User::class) {
            $event->exporters[] = clone $selfWriting;
        }
    });

    $response = ($this->export)([
        'elementType' => User::class,
        'type' => $type === 'self-writing' ? $selfWriting::class : $type,
        'format' => 'json',
        'criteria' => ['status' => null, 'search' => 'jo@example.com'],
        'includeSensitiveData' => $include,
    ])->assertOk();
    $content = $type === 'self-writing' ? $response->getContent() : $response->streamedContent();
    $rows = json_decode($content, true, flags: JSON_THROW_ON_ERROR);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['username'])->toBe('jo')
        ->and($rows[0])->toHaveKey('email')
        ->and($rows[0]['email'])->toBe($expectEmail ? 'jo@example.com' : null)
        ->and(str_contains($content, 'jo@example.com'))->toBe($expectEmail);
})->with([
    'raw' => [Raw::class, [], false, false],
    'raw, asked but can’t' => [Raw::class, [], true, false],
    'raw, asked and can' => [Raw::class, ['exportSensitiveData'], true, true],
    'expanded' => [Expanded::class, [], false, false],
    'expanded, asked and can' => [Expanded::class, ['exportSensitiveData'], true, true],
    'plugin exporter writing its own file' => ['self-writing', [], false, false],
]);

it('removes a custom field its layout marks as sensitive from the raw exporter’s content', function () {
    $entry = EntryModel::factory()
        ->withField('notes', PlainText::class, value: 'Ring the bell twice')
        ->createElementWithFields(['title' => 'Order'])
        ->element;
    $fieldLayout = $entry->getFieldLayout();
    $fieldLayout->getCustomFieldElements()[0]->sensitive = true;
    expect(Fields::saveLayout($fieldLayout))->toBeTrue();
    Fields::invalidateCaches();

    $response = ($this->export)([
        'type' => Raw::class,
        'format' => 'json',
        'criteria' => ['id' => [$entry->id], 'status' => null],
    ])->assertOk();

    expect($response->streamedContent())->not->toContain('Ring the bell twice')
        ->toContain('Order');
});
