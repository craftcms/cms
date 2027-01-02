<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Entries as EntriesField;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\Money;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Http\Controllers\Entries\StoreEntryController;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\Workflow\Models\Workflow;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Money\Currency;
use Money\Money as MoneyLibrary;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

function createFieldLayoutConfig(Field|FieldInterface $field, bool $required = false): array
{
    return [
        'tabs' => [
            [
                'uid' => Str::uuid()->toString(),
                'name' => 'Content',
                'elements' => [
                    [
                        'uid' => Str::uuid()->toString(),
                        'type' => CustomField::class,
                        'fieldUid' => $field->uid,
                        'required' => $required,
                    ],
                ],
            ],
        ],
    ];
}

function createStoreEntryMatrixEntryType(Field $field): EntryType
{
    return EntryType::factory()
        ->withField($field)
        ->create([
            'name' => 'Matrix Block',
            'handle' => 'matrixBlock',
            'hasTitleField' => true,
        ]);
}

function createContentBlockSettings(Field $field): array
{
    $layoutUid = Str::uuid()->toString();

    return [
        'fieldLayouts' => [
            $layoutUid => createFieldLayoutConfig($field),
        ],
    ];
}

beforeEach(function (): void {
    $this->user = User::factory()->admin()->create();
    actingAs($this->user);

    $this->entryType = EntryType::factory()->create();
    $this->section = Section::factory()->withEntryTypes($this->entryType)->create([
        'handle' => 'blog',
    ]);
});

it('requires login', function (): void {
    Auth::logout();

    post(action(StoreEntryController::class))
        ->assertUnauthorized();
});

it('requires sectionId when creating a new entry', function (): void {
    post(action(StoreEntryController::class), [
        // missing sectionId
    ])->assertInvalid(['sectionId']);
});

it('can create a new entry', function (): void {
    $data = [
        'sectionId' => $this->section->id,
        'title' => 'My New Entry',
        'slug' => 'my-new-entry',
        'enabled' => true,
    ];

    post(action(StoreEntryController::class), $data)
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    assertDatabaseHas('elements_sites', [
        'slug' => 'my-new-entry',
    ]);

    // Check elements table for title
    $entry = Entry::find()->slug('my-new-entry')->status(null)->one();
    expect($entry)->not->toBeNull()
        ->and($entry->title)->toBe('My New Entry')
        ->and($entry->sectionId)->toBe($this->section->id)
        ->and($entry->authorId)->toBe($this->user->id);
});

it('saves Table field values with a handleless row heading column', function (): void {
    $field = Field::factory()->create([
        'handle' => 'hours',
        'type' => Table::class,
        'settings' => [
            'columns' => [
                'col1' => ['heading' => '', 'type' => 'heading'],
                'col2' => ['heading' => 'Opening time', 'handle' => 'opensAt', 'type' => 'singleline'],
            ],
            'defaults' => [['col1' => 'Monday']],
        ],
    ]);
    $layout = FieldLayout::factory()->forField($field)->create();
    $this->entryType->update(['fieldLayoutId' => $layout->id]);
    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    $response = postJson(action(StoreEntryController::class), [
        'sectionId' => $this->section->id,
        'title' => 'Opening hours',
        'fields' => ['hours' => [['col2' => '08:30']]],
    ])->assertOk();

    $entry = Entry::find()->id($response->json('id'))->status(null)->one();
    expect($entry->getFieldValue('hours'))->toEqual([
        ['col1' => 'Monday', 'col2' => '08:30', 'opensAt' => '08:30'],
    ]);
});

it('can update an existing entry', function (): void {
    $entryModel = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->create();

    post(action(StoreEntryController::class), [
        'entryId' => (string) $entryModel->id,
        'title' => 'Updated Title',
    ])->assertRedirect();

    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    expect($entry->title)->toBe('Updated Title');
});

it('validates all stored authors when no author params are posted', function (): void {
    $this->section->update(['maxAuthors' => 3]);
    Sections::refreshSections();
    $authorIds = User::factory()->count(3)->create()->pluck('id')->all();
    $entry = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->createElement();
    $entry->setAuthorIds($authorIds);
    Elements::saveElement($entry);

    $this->section->update(['maxAuthors' => 2]);
    Sections::refreshSections();

    postJson(action(StoreEntryController::class), [
        'entryId' => $entry->id,
    ])->assertBadRequest()->assertJsonPath('errors.authorIds.0', 'Up to 2 authors are allowed.');

    expect(Entry::find()->id($entry->id)->status(null)->one()->getAuthorIds())->toBe($authorIds);
});

it('saves posted authorIds in order', function (): void {
    $this->section->update(['maxAuthors' => 3]);
    Sections::refreshSections();
    $entry = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->createElement();
    $entry->setAuthorIds([$this->user->id]);
    Elements::saveElement($entry);
    [$first, $second] = User::factory()->count(2)->admin()->create()->pluck('id')->all();

    postJson(action(StoreEntryController::class), [
        'entryId' => $entry->id,
        'authorIds' => [$second, $first],
    ])->assertOk();

    expect(Entry::find()->id($entry->id)->status(null)->one()->getAuthorIds())->toBe([$second, $first]);
});

it('clears authors when an empty authorIds value is posted', function (): void {
    $this->section->update(['minAuthors' => 0, 'maxAuthors' => 3]);
    Sections::refreshSections();
    $entry = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->createElement();
    $entry->setAuthorIds([$this->user->id]);
    Elements::saveElement($entry);

    postJson(action(StoreEntryController::class), [
        'entryId' => $entry->id,
        'authorIds' => '',
    ])->assertOk();

    expect(Entry::find()->id($entry->id)->status(null)->one()->getAuthorIds())->toBe([]);
});

it('saves canonical workflow changes as a draft', function (): void {
    $workflow = Workflow::query()->create([
        'name' => 'Editorial workflow',
        'uid' => Str::uuid7()->toString(),
    ]);
    $this->section->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();
    $entry = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->createElement([
        'title' => 'Canonical Title',
    ]);

    $response = postJson(action(StoreEntryController::class), [
        'entryId' => $entry->id,
        'title' => 'Draft Title',
    ])->assertOk();

    /** @var Entry $draft */
    $draft = Entry::find()->draftOf($entry->id)->drafts()->status(null)->one();
    expect(Entry::find()->id($entry->id)->status(null)->one()->title)->toBe('Canonical Title')
        ->and($draft->title)->toBe('Draft Title')
        ->and($draft->isProvisionalDraft)->toBeFalse()
        ->and($response->json('id'))->toBe($draft->id);
});

it('creates disabled workflow entries without requiring review', function (): void {
    $workflow = Workflow::query()->create([
        'name' => 'Editorial workflow',
        'uid' => Str::uuid7()->toString(),
    ]);
    $this->section->update(['workflowId' => $workflow->id]);
    Sections::refreshSections();

    $response = postJson(action(StoreEntryController::class), [
        'sectionId' => $this->section->id,
        'typeId' => $this->entryType->id,
        'title' => 'Disabled Entry',
        'slug' => 'disabled-entry',
        'enabled' => false,
    ])->assertOk();

    /** @var Entry $entry */
    $entry = Entry::find()->id($response->json('id'))->status(null)->one();
    expect($entry->getIsCanonical())->toBeTrue()
        ->and($entry->enabled)->toBeFalse()
        ->and(Entry::find()->draftOf($entry->id)->drafts()->status(null)->count())->toBe(0);
});

it('clears existing plain text field values', function (): void {
    $field = Field::factory()->create([
        'name' => 'Body Field',
        'handle' => 'bodyField',
        'type' => PlainText::class,
    ]);

    $fieldLayout = FieldLayout::create([
        'type' => Entry::class,
        'config' => createFieldLayoutConfig($field),
    ]);

    $this->entryType->update(['fieldLayoutId' => $fieldLayout->id]);

    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    $entryModel = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->create();
    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    $entry->setFieldValue($field->handle, 'Existing value');
    Elements::saveElement($entry);

    post(action(StoreEntryController::class), [
        'entryId' => $entryModel->id,
        'fields' => [
            'bodyField' => '',
        ],
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    expect($entry->getFieldValue('bodyField'))->toBeNull();
});

it('clears existing entries field values', function (): void {
    $targetEntry = EntryModel::factory()->create();
    $field = Field::factory()->create([
        'name' => 'Related Entries',
        'handle' => 'relatedEntries',
        'type' => EntriesField::class,
    ]);

    $fieldLayout = FieldLayout::create([
        'type' => Entry::class,
        'config' => createFieldLayoutConfig($field),
    ]);

    $this->entryType->update(['fieldLayoutId' => $fieldLayout->id]);

    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    $entryModel = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->create();
    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    $entry->setFieldValue($field->handle, [$targetEntry->id]);
    Elements::saveElement($entry);

    post(action(StoreEntryController::class), [
        'entryId' => $entryModel->id,
        'fields' => [
            'relatedEntries' => '',
        ],
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    expect($entry->getFieldValue('relatedEntries')->ids())->toBe([]);
});

it('clears existing native entry attributes', function (): void {
    $entryModel = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->create([
        'expiryDate' => now()->addDay(),
    ]);

    post(action(StoreEntryController::class), [
        'entryId' => $entryModel->id,
        'expiryDate' => '',
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    expect($entry->expiryDate)->toBeNull();
});

it('rejects dates it can’t parse instead of clearing them', function (string $attribute, string|array $value, bool $hasExpiryDate = true): void {
    $postDate = new DateTime('2020-01-01 10:00:30');
    $expiryDate = $hasExpiryDate ? new DateTime('2030-01-01 10:00:30') : null;
    $entryModel = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->create([
        'postDate' => $postDate,
        'expiryDate' => $expiryDate,
    ]);

    post(action(StoreEntryController::class), [
        'entryId' => $entryModel->id,
        'enabled' => true,
        $attribute => $value,
    ])->assertInvalid([$attribute => 'must be a valid date']);

    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    expect($entry->postDate->getTimestamp())->toBe($postDate->getTimestamp())
        ->and($entry->expiryDate?->getTimestamp())->toBe($expiryDate?->getTimestamp());
})->with([
    'expiry date' => ['expiryDate', 'bogus'],
    'expiry date that wasn’t set' => ['expiryDate', 'bogus', false],
    'post date' => ['postDate', 'bogus'],
    'post date from the date picker' => ['postDate', ['date' => 'bogus', 'time' => '10:00 AM', 'timezone' => 'UTC']],
]);

it('only reports dates it can’t parse when validating those dates', function (): void {
    $entryModel = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->create();
    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    $entry->setAttributesFromRequest(['expiryDate' => 'bogus']);

    expect($entry->validate(['title']))->toBeTrue()
        ->and($entry->validate(['expiryDate']))->toBeFalse()
        ->and($entry->errors()->get('expiryDate'))->toBe(['The Expiry Date field must be a valid date.']);
});

it('rejects Number field values that aren’t numbers instead of casting them', function (string|array $value): void {
    $field = Field::factory()->create(['handle' => 'weight', 'type' => Number::class, 'settings' => ['decimals' => 2]]);
    $fieldLayout = FieldLayout::create(['type' => Entry::class, 'config' => createFieldLayoutConfig($field)]);
    $this->entryType->update(['fieldLayoutId' => $fieldLayout->id]);

    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    $entryModel = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->create();
    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    $entry->setFieldValue('weight', 5.5);
    Elements::saveElement($entry);

    post(action(StoreEntryController::class), [
        'entryId' => $entryModel->id,
        'fields' => ['weight' => $value],
    ])->assertInvalid(['weight' => 'must be a number']);

    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    expect($entry->getFieldValue('weight'))->toBe(5.5);
})->with([
    'letters' => ['abc'],
    'a number followed by a unit' => ['12.75kg'],
    'letters with a locale' => [['locale' => 'en-US', 'value' => 'abc']],
]);

it('opens, saves and queries Number field values outside the integer range', function (): void {
    $field = Field::factory()->create(['handle' => 'amount', 'type' => Number::class, 'settings' => ['min' => null]]);
    $fieldLayout = FieldLayout::create(['type' => Entry::class, 'config' => createFieldLayoutConfig($field)]);
    $this->entryType->update(['handle' => 'article', 'fieldLayoutId' => $fieldLayout->id]);

    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    $entryModel = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->create();
    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    $entry->setFieldValue('amount', 1e25);
    expect(Elements::saveElement($entry))->toBeTrue();

    get($entry->getCpEditUrl())->assertOk();

    post(action(StoreEntryController::class), [
        'entryId' => $entryModel->id,
        'fields' => ['amount' => '-20000000000000000000000000'],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    // MySQL’s JSON parser can be one bit off for floats this large
    expect($entry->getFieldValue('amount'))->toEqualWithDelta(-2.0e25, 1e10);

    $result = app(Gql::class)->executeQuery(
        new GqlSchema(['name' => 'Public', 'uid' => Str::uuid()->toString(), 'scope' => [
            "sections.{$this->section->uid}:read",
            'sites.'.Sites::getPrimarySite()->uid.':read',
        ]]),
        '{ entries(section: "blog") { ... on article_Entry { amount } } }',
    );

    expect($result['data']['entries'][0]['amount'])->toEqualWithDelta(-2.0e25, 1e10);
});

it('rejects Money field values that aren’t amounts instead of failing', function (array $value): void {
    $field = Field::factory()->create(['handle' => 'price', 'type' => Money::class, 'settings' => ['currency' => 'USD']]);
    $fieldLayout = FieldLayout::create(['type' => Entry::class, 'config' => createFieldLayoutConfig($field)]);
    $this->entryType->update(['fieldLayoutId' => $fieldLayout->id]);

    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    $entryModel = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->create();
    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    $entry->setFieldValue('price', new MoneyLibrary(550, new Currency('USD')));
    Elements::saveElement($entry);

    post(action(StoreEntryController::class), [
        'entryId' => $entryModel->id,
        'fields' => ['price' => $value],
    ])->assertInvalid(['price' => 'must be a number']);

    $entry = Entry::find()->id($entryModel->id)->status(null)->one();
    expect($entry->getFieldValue('price')?->getAmount())->toBe('550');
})->with([
    'letters' => [['value' => 'abc']],
    'a number followed by text' => [['value' => '12.75 USD']],
    'letters with a locale' => [['locale' => 'en-US', 'value' => 'abc']],
    'an array' => [['value' => ['foo' => 'abc']]],
    'an empty array' => [['value' => []]],
]);

it('can duplicate an entry', function (bool $enabled, bool $postedEnabled, bool $provisional, bool $json, bool $uriConflict): void {
    $field = Field::factory()->create(['handle' => 'bodyField', 'type' => PlainText::class]);
    $layout = FieldLayout::create(['type' => Entry::class, 'config' => createFieldLayoutConfig($field)]);
    $this->entryType->update(['fieldLayoutId' => $layout->id]);
    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    if ($uriConflict) {
        SectionSiteSettings::where('sectionId', $this->section->id)->update(['hasUrls' => true, 'uriFormat' => 'fixed-uri']);
    }

    $source = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->createElement([
        'title' => 'Original title',
        'slug' => 'original-slug',
    ]);
    $source->enabled = $enabled;
    $source->setFieldValue('bodyField', 'Original body');
    expect(Elements::saveElement($source))->toBeTrue();

    if ($provisional) {
        $draft = app(Drafts::class)->createDraft($source, $this->user->id);
        $draft->isProvisionalDraft = true;
        $draft->setFieldValue('bodyField', 'Draft body');
        expect(Elements::saveElement($draft))->toBeTrue();
    }

    $data = [
        'entryId' => $source->id,
        'duplicate' => true,
        'provisional' => $provisional,
        'title' => 'Copy title',
        'slug' => 'copy-slug',
        'enabled' => $postedEnabled,
        'fields' => ['bodyField' => 'Copy body'],
        'redirect' => Crypt::encrypt('/entries/{id}'),
    ];
    $response = $json ? postJson(action(StoreEntryController::class), $data) : post(action(StoreEntryController::class), $data, ['Accept' => 'text/html']);
    if ($json) {
        $response->assertOk();
    }
    $copy = Entry::find()->status(null)->id(['not', $source->id])->one();

    expect($copy)->not->toBeNull();
    expect($copy->title)->toBe('Copy title');
    expect($copy->slug)->toBe('copy-slug');
    expect($copy->enabled)->toBe($uriConflict ? false : $postedEnabled);
    expect($copy->getFieldValue('bodyField'))->toBe('Copy body');
    expect(Entry::find()->status(null)->count())->toBe(2);

    if ($json) {
        $response->assertOk()->assertJsonPath('id', $copy->id)->assertJsonPath('modelId', $copy->id)
            ->assertJsonPath('redirect', '/entries/'.$copy->id);
    } else {
        $response->assertRedirect('/entries/'.$copy->id)->assertSessionHas('modelId', $copy->id);
    }

    $original = Entry::find()->id($source->id)->status(null)->one();
    expect($original->title)->toBe('Original title');
    expect($original->slug)->toBe('original-slug');
    expect($original->enabled)->toBe($enabled);
    expect($original->getFieldValue('bodyField'))->toBe('Original body');

    if ($provisional) {
        $originalDraft = Entry::find()->provisionalDrafts()->id($draft->id)->status(null)->one();
        expect($originalDraft->isProvisionalDraft)->toBeTrue();
        expect($originalDraft->getFieldValue('bodyField'))->toBe('Draft body');
        expect($copy->draftId)->toBeNull();
        expect($copy->isProvisionalDraft)->toBeFalse();
    }
})->with([
    'disable copy' => [true, false, false, true, false],
    'enable copy' => [false, true, false, true, false],
    'redirect to copy' => [true, false, false, false, false],
    'provisional source' => [true, false, true, true, false],
    'URI conflict keeps copy disabled' => [true, true, false, true, true],
]);

it('omits the edit URL when a site author without control panel access fails to save an entry', function (): void {
    $author = User::factory()->withPermissions([
        "viewEntries:{$this->section->uid}",
        "createEntries:{$this->section->uid}",
        "saveEntries:{$this->section->uid}",
    ])->createElement();
    actingAs($author);
    $entry = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->createElement();
    $entry->setAuthorIds([$author->id]);
    expect(Elements::saveElement($entry))->toBeTrue();

    postJson(action(StoreEntryController::class), [
        'entryId' => $entry->id,
        'title' => '',
    ])->assertBadRequest()
        ->assertJsonValidationErrors('title')
        ->assertJsonPath('entry.id', $entry->id)
        ->assertJsonMissingPath('entry.cpEditUrl');
});

it('returns the correct entry when duplication or saving fails', function (bool $duringDuplication, bool $json): void {
    $source = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->createElement([
        'title' => 'Original title',
    ]);
    $failedEntry = null;
    Event::listen(ElementSaving::class, function (ElementSaving $event) use ($duringDuplication, &$failedEntry): void {
        if (! $event->element instanceof Entry || $event->element->title !== ($duringDuplication ? 'Original title' : 'Copy title')) {
            return;
        }

        $failedEntry = $event->element;
        $event->element->errors()->add('title', 'Save rejected');
        $event->isValid = false;
    });

    $data = [
        'entryId' => $source->id,
        'duplicate' => true,
        'title' => 'Copy title',
        'entryVariable' => Crypt::encrypt('editedEntry'),
    ];
    $response = $json ? postJson(action(StoreEntryController::class), $data) : post(action(StoreEntryController::class), $data, ['Accept' => 'text/html']);
    expect($failedEntry)->not->toBeNull();
    $modelName = $duringDuplication ? ($json ? 'model' : 'entry') : 'editedEntry';
    $expectedId = $duringDuplication && ! $json ? $source->id : $failedEntry->id;

    if ($json) {
        $response->assertBadRequest()->assertJsonPath('modelName', $modelName)
            ->assertJsonPath($modelName.'.id', $expectedId)->assertJsonPath('errors.title', ['Save rejected']);
    } else {
        $response->assertRedirect()->assertSessionHas($modelName.'.id', $expectedId)->assertSessionHasErrors('title');
    }

    expect(Entry::find()->id($source->id)->status(null)->one()->title)->toBe('Original title');
    expect(Entry::find()->status(null)->count())->toBe($duringDuplication ? 1 : 2);
    if (! $duringDuplication) {
        expect($failedEntry->id)->not->toBe($source->id);
        expect(Entry::find()->id($failedEntry->id)->status(null)->one()->title)->toBe('Original title');
    }
})->with([true, false])->with([true, false]);

it('only duplicates entries for users who can create and save entries in the section', function (array $permissions, bool $canDuplicate, bool $json, mixed $duplicate): void {
    $author = User::factory()->withPermissions(array_map(
        fn (string $permission) => "$permission:{$this->section->uid}",
        ['viewEntries', ...$permissions],
    ))->createElement();
    actingAs($author);

    $source = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->createElement([
        'title' => 'Original title',
    ]);
    $source->setAuthorIds([$author->id]);
    expect(Elements::saveElement($source))->toBeTrue();

    $data = [
        'entryId' => $source->id,
        'duplicate' => $duplicate,
        'title' => 'Copy title',
    ];
    $response = $json ? postJson(action(StoreEntryController::class), $data) : post(action(StoreEntryController::class), $data);

    if ($canDuplicate) {
        $json ? $response->assertOk() : $response->assertRedirect();
        expect(Entry::find()->status(null)->id(['not', $source->id])->one()?->title)->toBe('Copy title');
    } else {
        $response->assertForbidden();
        expect(Entry::find()->status(null)->ids())->toBe([$source->id]);
    }

    expect(Entry::find()->id($source->id)->status(null)->one()->title)->toBe('Original title');
})->with([
    'can create and save' => [['createEntries', 'saveEntries'], true],
    'cannot create' => [['saveEntries'], false],
    'cannot save' => [['createEntries'], false],
])->with([
    'JSON true' => [true, true],
    'JSON 1' => [true, 1],
    'form 1' => [false, '1'],
]);

it('does not duplicate entries the user cannot view', function (): void {
    $peer = User::factory()->createElement();
    $source = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->createElement([
        'title' => 'Peer title',
    ]);
    $source->setAuthorIds([$peer->id]);
    expect(Elements::saveElement($source))->toBeTrue();

    $user = User::factory()->withPermissions(array_map(
        fn (string $permission) => "$permission:{$this->section->uid}",
        ['viewEntries', 'createEntries', 'saveEntries'],
    ))->createElement();
    actingAs($user);

    postJson(action(StoreEntryController::class), [
        'entryId' => $source->id,
        'duplicate' => true,
        'authorIds' => [$user->id],
    ])->assertForbidden();

    expect(Entry::find()->status(null)->ids())->toBe([$source->id]);
});

it('handles provisional drafts', function (): void {
    // 1. Create a live entry
    $entryModel = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->create();

    // 2. Create a provisional draft for this entry
    $liveEntry = Entry::find()->id($entryModel->id)->status(null)->one();
    $draft = app(Drafts::class)->createDraft($liveEntry, $this->user->id);
    $draft->isProvisionalDraft = true;
    Elements::saveElement($draft);

    expect($draft->isProvisionalDraft)->toBeTrue();

    // Save the LIVE entry
    post(action(StoreEntryController::class), [
        'entryId' => $entryModel->id,
        'title' => 'Updated Live Entry',
    ])->assertRedirect();

    // The provisional draft should be gone
    $draftCheck = Entry::find()->drafts(true)->id($draft->id)->one();
    expect($draftCheck)->toBeNull();
});

it('returns JSON response', function (): void {
    $data = [
        'sectionId' => $this->section->id,
        'title' => 'JSON Entry',
        'slug' => 'json-entry',
        'enabled' => true,
    ];

    postJson(action(StoreEntryController::class), $data)
        ->assertOk()
        ->assertJsonStructure([
            'id',
            'title',
            'slug',
            'dateCreated',
            'dateUpdated',
        ])
        ->assertJsonFragment([
            'title' => 'JSON Entry',
            'slug' => 'json-entry',
        ]);
});

it('does not save while the same element is being saved elsewhere', function (): void {
    $entryModel = EntryModel::factory()->forSection($this->section)->forEntryType($this->entryType)->create();

    $lock = Cache::lock("element:{$entryModel->id}", 15);
    expect($lock->get())->toBeTrue();

    try {
        $this->withoutExceptionHandling();
        $this->expectException(LockTimeoutException::class);

        post(action(StoreEntryController::class), [
            'entryId' => $entryModel->id,
            'title' => 'Locked Entry Update',
        ]);
    } finally {
        $lock->release();
    }
});

it('handles 404 for missing entry', function (): void {
    post(action(StoreEntryController::class), [
        'entryId' => 999999,
        'title' => 'Ghost Entry',
    ])->assertNotFound();
});

it('persists nested matrix field values when creating an entry', function (): void {
    $innerField = Field::factory()->create([
        'name' => 'Inner Text',
        'handle' => 'innerText',
        'type' => PlainText::class,
    ]);

    $matrixEntryType = createStoreEntryMatrixEntryType($innerField);
    $matrixField = Field::factory()->create([
        'name' => 'Matrix Field',
        'handle' => 'matrixField',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$matrixEntryType->id]],
    ]);

    $fieldLayout = FieldLayout::create([
        'type' => Entry::class,
        'config' => createFieldLayoutConfig($matrixField),
    ]);

    $this->entryType->update(['fieldLayoutId' => $fieldLayout->id]);

    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    $blockUid = Str::uuid()->toString();

    post(action(StoreEntryController::class), [
        'sectionId' => $this->section->id,
        'title' => 'Matrix Entry',
        'slug' => 'matrix-entry',
        'fields' => [
            'matrixField' => [
                'entries' => [
                    "uid:$blockUid" => [
                        'type' => $matrixEntryType->handle,
                        'title' => 'Block 1',
                        'enabled' => true,
                        'fields' => [
                            'innerText' => 'Nested matrix value',
                        ],
                    ],
                ],
                'sortOrder' => [$blockUid],
            ],
        ],
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $entry = Entry::find()->slug('matrix-entry')->status(null)->one();
    $matrixEntry = $entry->getFieldValue('matrixField')->status(null)->one();

    expect($entry->getFieldValue('matrixField')->getResultOverride())->toBeNull();

    expect($entry)->not->toBeNull()
        ->and($matrixEntry)->not->toBeNull()
        ->and($matrixEntry->getFieldValue('innerText'))->toBe('Nested matrix value');
});

it('persists nested content block field values when creating an entry', function (): void {
    $innerField = Field::factory()->create([
        'name' => 'Inner Text',
        'handle' => 'innerText',
        'type' => PlainText::class,
    ]);

    $contentBlockField = Fields::createField([
        'name' => 'Content Block',
        'handle' => 'contentBlock',
        'type' => ContentBlock::class,
        'settings' => createContentBlockSettings($innerField),
    ]);

    expect(Fields::saveField($contentBlockField))->toBeTrue();

    $fieldLayout = FieldLayout::create([
        'type' => Entry::class,
        'config' => createFieldLayoutConfig($contentBlockField),
    ]);

    $this->entryType->update(['fieldLayoutId' => $fieldLayout->id]);

    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    post(action(StoreEntryController::class), [
        'sectionId' => $this->section->id,
        'title' => 'Content Block Entry',
        'slug' => 'content-block-entry',
        'fields' => [
            'contentBlock' => [
                'fields' => [
                    'innerText' => 'Nested content block value',
                ],
            ],
        ],
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $entry = Entry::find()->slug('content-block-entry')->status(null)->one();
    $contentBlock = $entry->getFieldValue('contentBlock');
    $innerLayoutField = $contentBlock->getFieldLayout()->getFieldByHandle('innerText');

    expect($entry)->not->toBeNull()
        ->and($contentBlock->id)->not->toBeNull()
        ->and($innerLayoutField)->not->toBeNull()
        ->and($contentBlock->getFieldValue('innerText'))->toBe('Nested content block value');
});

it('persists asset field values when creating an entry', function (): void {
    $asset = AssetModel::factory()->createElement();

    $assetsField = Field::factory()->create([
        'name' => 'Asset Field',
        'handle' => 'assetField',
        'type' => Assets::class,
    ]);

    $fieldLayout = FieldLayout::create([
        'type' => Entry::class,
        'config' => createFieldLayoutConfig($assetsField),
    ]);

    $this->entryType->update(['fieldLayoutId' => $fieldLayout->id]);

    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    post(action(StoreEntryController::class), [
        'sectionId' => $this->section->id,
        'title' => 'Asset Entry',
        'slug' => 'asset-entry',
        'fields' => [
            'assetField' => [$asset->id],
        ],
    ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $entry = Entry::find()->slug('asset-entry')->status(null)->one();
    $relatedAssetIds = $entry->getFieldValue('assetField')->ids();

    expect($entry)->not->toBeNull()
        ->and($relatedAssetIds)->toBe([$asset->id]);
});
