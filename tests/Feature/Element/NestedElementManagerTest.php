<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address as AddressElement;
use CraftCms\Cms\Address\Models\Address as AddressModel;
use CraftCms\Cms\Auth\SessionAuth;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Actions\Delete;
use CraftCms\Cms\Element\Actions\Duplicate;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\NestedElementManager;
use CraftCms\Cms\Element\Queries\AddressQuery;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\FieldLayoutCompiler;
use CraftCms\Cms\Section\Models\Section as SectionModel;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Ui\Controls\NestedElements;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\DomCrawler\Crawler;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(User::findOne());
});

class TestPluginNestedElement extends AddressElement {}

function createMatrixEntryType(): EntryTypeModel
{
    return EntryTypeModel::factory()
        ->withFieldLayout()
        ->create([
            'name' => 'Block',
            'handle' => 'block',
            'hasTitleField' => true,
        ]);
}

function createMatrixOwnerFixture(array $fieldSettings = []): array
{
    $entryType = createMatrixEntryType();
    $ownerType = createMatrixEntryType();
    $section = SectionModel::factory()->withEntryTypes($ownerType, $entryType)->create();
    $result = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->withField('matrixField', Matrix::class, [...$fieldSettings, 'entryTypes' => [$entryType->id]])
        ->createElementWithFields();

    Sections::refreshSections();

    /** @var Matrix $field */
    $field = Fields::getFieldById($result->field('matrixField')->id);

    return [
        'owner' => EntryElement::find()->id($result->element->id)->one(),
        'field' => $field,
        'entryType' => $entryType,
        'ownerType' => $ownerType,
        'section' => $section,
        'manager' => createMatrixManager($field),
    ];
}

function createMatrixNestedEntry(EntryElement $owner, Matrix $field, EntryTypeModel $entryType, int $sortOrder, string $title, ?SectionModel $section = null): EntryElement
{
    // Nested owners (e.g. a Matrix block used as the owner of a further-nested Matrix field)
    // have no sectionId of their own, so the section must be passed in explicitly for them.
    $section ??= SectionModel::query()->findOrFail($owner->sectionId);
    $section->entryTypes()->syncWithoutDetaching([$entryType->id => ['sortOrder' => 2]]);

    $entry = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->title($title)
        ->createElement([
            'fieldId' => $field->id,
            'primaryOwnerId' => $owner->id,
        ]);

    DB::table(Table::ENTRIES)
        ->where('id', $entry->id)
        ->update(['sectionId' => null]);

    DB::table(Table::ELEMENTS_OWNERS)->insert([
        'elementId' => $entry->id,
        'ownerId' => $owner->id,
        'sortOrder' => $sortOrder,
    ]);

    Sections::refreshSections();

    return EntryElement::find()->id($entry->id)->status(null)->one();
}

function nestedOwnerSortOrders(int $ownerId): array
{
    return DB::table(Table::ELEMENTS_OWNERS)
        ->where('ownerId', $ownerId)
        ->orderBy('sortOrder')
        ->pluck('sortOrder', 'elementId')
        ->map(fn (mixed $sortOrder): int => (int) $sortOrder)
        ->all();
}

function createMatrixManager(Matrix $field): NestedElementManager
{
    return new NestedElementManager(
        EntryElement::class,
        fn (ElementInterface $owner) => createMatrixQuery($field, $owner),
        [
            'field' => $field,
            'criteria' => [
                'fieldId' => $field->id,
            ],
            'propagationMethod' => $field->propagationMethod,
            'propagationKeyFormat' => $field->propagationKeyFormat,
        ],
    );
}

function createMatrixQuery(Matrix $field, ?ElementInterface $owner): EntryQuery
{
    $query = EntryElement::find()
        ->fieldId($field->id)
        ->siteId($owner->siteId ?? null);

    if ($owner && $owner->id) {
        $query->ownerId = $owner->id;
        $query->primaryOwnerId = $owner->id;

        if ($owner->getIsRevision()) {
            $query
                ->revisions(null)
                ->trashed(null);
        }
    } else {
        $query->id = false;
    }

    return $query;
}

it('saves matrix nested entries in collection order and deletes detached entries', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'manager' => $manager] = createMatrixOwnerFixture();

    $first = createMatrixNestedEntry($owner, $field, $entryType, 1, 'First');
    $second = createMatrixNestedEntry($owner, $field, $entryType, 2, 'Second');

    $query = createMatrixQuery($field, $owner);
    $query->setResultOverride([$second, $first]);
    $owner->setFieldValue($field->handle, $query);

    $manager->maintainNestedElements($owner, false);

    expect(nestedOwnerSortOrders($owner->id))->toBe([
        $second->id => 1,
        $first->id => 2,
    ]);

    $owner = EntryElement::find()->id($owner->id)->one();
    $second = EntryElement::find()->id($second->id)->status(null)->one();

    $query = createMatrixQuery($field, $owner);
    $query->setResultOverride([$second]);
    $owner->setFieldValue($field->handle, $query);

    $manager->maintainNestedElements($owner, false);

    expect(nestedOwnerSortOrders($owner->id))->toBe([
        $second->id => 1,
        $first->id => 2,
    ])
        ->and(DB::table(Table::ELEMENTS_OWNERS)
            ->where('ownerId', $owner->id)
            ->where('elementId', $second->id)
            ->value('sortOrder'))
        ->toBe(1)
        ->and(DB::table(Table::ELEMENTS)->where('id', $first->id)->value('dateDeleted'))->not->toBeNull()
        ->and(DB::table(Table::ELEMENTS)->where('id', $second->id)->value('dateDeleted'))->toBeNull();
});

it('duplicates matrix nested entries between owners', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'ownerType' => $ownerType, 'section' => $section, 'manager' => $manager] = createMatrixOwnerFixture();

    $nested = createMatrixNestedEntry($owner, $field, $entryType, 1, 'Canonical block');
    $target = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->createElement();
    $query = createMatrixQuery($field, $owner);
    $query->setResultOverride([$nested]);
    $owner->setFieldValue($field->handle, $query);

    $manager->duplicateNestedElements($owner, $target);

    $targetNestedId = DB::table(Table::ELEMENTS_OWNERS)
        ->where('ownerId', $target->id)
        ->value('elementId');

    /** @var EntryElement $targetNested */
    $targetNested = EntryElement::find()
        ->id($targetNestedId)
        ->status(null)
        ->one();

    expect($targetNested)->not->toBeNull()
        ->and($targetNested->id)->not->toBe($nested->id)
        ->and($targetNested->getPrimaryOwnerId())->toBe($target->id)
        ->and($targetNested->fieldId)->toBe($field->id)
        ->and(DB::table(Table::ELEMENTS_OWNERS)
            ->where('ownerId', $target->id)
            ->where('elementId', $targetNested->id)
            ->value('sortOrder'))
        ->toBe(1);
});

it('creates matrix nested revisions for a target owner', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'ownerType' => $ownerType, 'section' => $section, 'manager' => $manager] = createMatrixOwnerFixture();

    $nested = createMatrixNestedEntry($owner, $field, $entryType, 1, 'Revision block');
    $target = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->createElement();

    $method = new ReflectionMethod($manager, 'createRevisions');
    $method->invoke($manager, $owner, $target);

    $revisionNestedId = DB::table(Table::ELEMENTS_OWNERS)
        ->where('ownerId', $target->id)
        ->value('elementId');

    /** @var EntryElement $revisionNested */
    $revisionNested = EntryElement::find()
        ->revisions()
        ->id($revisionNestedId)
        ->status(null)
        ->one();

    expect($revisionNested)->not->toBeNull()
        ->and($revisionNested->getCanonicalId())->toBe($nested->id)
        ->and($revisionNested->getPrimaryOwnerId())->toBe($target->id)
        ->and(DB::table(Table::ELEMENTS_OWNERS)
            ->where('ownerId', $target->id)
            ->where('elementId', $revisionNested->id)
            ->value('sortOrder'))
        ->toBe(1)
        ->and($revisionNested->revisionId)
        ->not->toBeNull()
        ->and(DB::table(Table::REVISIONS)->where('id', $revisionNested->revisionId)->exists())
        ->toBeTrue();
});

function nestedRevisionIds(int $ownerId): array
{
    return DB::table(Table::ELEMENTS_OWNERS)
        ->where('ownerId', $ownerId)
        ->orderBy('sortOrder')
        ->pluck('elementId')
        ->map(fn (mixed $id): int => (int) $id)
        ->all();
}

// #22349: creating an owner revision called Revisions::createRevision() for every nested element,
// which took a lock and looked up its latest revision one element at a time, even though nearly
// all of them hadn't changed since then.
it('reuses unchanged nested revisions without calling createRevision() for them', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'ownerType' => $ownerType, 'section' => $section, 'manager' => $manager] = createMatrixOwnerFixture();

    $nested = [
        createMatrixNestedEntry($owner, $field, $entryType, 1, 'First'),
        createMatrixNestedEntry($owner, $field, $entryType, 2, 'Second'),
        createMatrixNestedEntry($owner, $field, $entryType, 3, 'Third'),
    ];
    $createTarget = fn () => EntryModel::factory()->forSection($section)->forEntryType($ownerType)->createElement();
    $method = new ReflectionMethod($manager, 'createRevisions');

    $target1 = $createTarget();
    $method->invoke($manager, $owner, $target1);
    $before = nestedRevisionIds($target1->id);
    expect($before)->toHaveCount(3);

    $this->travel(2)->seconds();
    $nested[1]->title = 'Second, changed';
    expect(app(Elements::class)->saveElement($nested[1]))->toBeTrue();

    // An orphaned revision row with a higher number mustn't keep the latest intact revision from being reused
    DB::table(Table::REVISIONS)->insert(['canonicalId' => $nested[0]->id, 'num' => 99]);

    $calls = new ArrayObject;
    app()->instance(Revisions::class, new readonly class(app(Elements::class), $calls) extends Revisions
    {
        public function __construct(Elements $elements, private ArrayObject $calls)
        {
            parent::__construct($elements);
        }

        public function createRevision(ElementInterface $canonical, ?int $creatorId = null, ?string $notes = null, array $newAttributes = [], bool $force = false): int
        {
            $this->calls[] = $canonical->id;

            return parent::createRevision($canonical, $creatorId, $notes, $newAttributes, $force);
        }
    });

    $target2 = $createTarget();
    $method->invoke($manager, $owner, $target2);
    $after = nestedRevisionIds($target2->id);

    expect($calls->getArrayCopy())->toBe([$nested[1]->id])
        ->and([$after[0], $after[2]])->toBe([$before[0], $before[2]])
        ->and($after[1])->not->toBe($before[1])
        ->and(EntryElement::find()->id($after)->revisions()->status(null)->fixedOrder()->pluck('title')->all())
        ->toBe(['First', 'Second, changed', 'Third']);
});

it('creates a new nested revision when the latest one is missing data', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'ownerType' => $ownerType, 'section' => $section, 'manager' => $manager] = createMatrixOwnerFixture();

    createMatrixNestedEntry($owner, $field, $entryType, 1, 'First');
    $createTarget = fn () => EntryModel::factory()->forSection($section)->forEntryType($ownerType)->createElement();
    $method = new ReflectionMethod($manager, 'createRevisions');

    $target1 = $createTarget();
    $method->invoke($manager, $owner, $target1);
    [$revisionId] = nestedRevisionIds($target1->id);

    // The nested revision lost its content in the owner's site, so it can't be reused
    DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $revisionId)
        ->where('siteId', $owner->siteId)
        ->delete();

    $target2 = $createTarget();
    $method->invoke($manager, $owner, $target2);
    $after = nestedRevisionIds($target2->id);

    expect($after)->toHaveCount(1)
        ->and($after[0])->not->toBe($revisionId);
});

it('saves nested provisional draft ownership for derivative and primary owners', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType] = createMatrixOwnerFixture();

    $nested = createMatrixNestedEntry($owner, $field, $entryType, 1, 'Canonical block');
    $ownerDraft = app(Drafts::class)->createDraft($owner, auth()->id(), provisional: true);
    $nestedDraft = app(Drafts::class)->createDraft(
        $nested,
        auth()->id(),
        name: 'Nested provisional draft',
        newAttributes: [
            'ownerId' => $ownerDraft->id,
            'primaryOwnerId' => $owner->id,
        ],
        provisional: true,
    );

    $ownership = DB::table(Table::ELEMENTS_OWNERS)
        ->where('elementId', $nestedDraft->id)
        ->pluck('sortOrder', 'ownerId')
        ->map(fn (mixed $sortOrder): int => (int) $sortOrder)
        ->all();

    expect(array_keys($ownership))->toEqualCanonicalizing([$owner->id, $ownerDraft->id])
        ->and($ownership[$owner->id])->toBe(1)
        ->and($ownership[$ownerDraft->id])->toBe(1)
        ->and(EntryElement::find()
            ->id($nestedDraft->id)
            ->ownerId($owner->id)
            ->primaryOwnerId($owner->id)
            ->drafts()
            ->provisionalDrafts()
            ->status(null)
            ->one())
        ->not->toBeNull()
        ->and(EntryElement::find()
            ->id($nestedDraft->id)
            ->ownerId($ownerDraft->id)
            ->primaryOwnerId($owner->id)
            ->drafts()
            ->provisionalDrafts()
            ->status(null)
            ->one())
        ->not->toBeNull();
});

it('preserves canonical ancestry when preparing a shared element for a deeply-derived owner', function (): void {
    ['owner' => $canonicalOwner, 'field' => $field, 'entryType' => $entryType, 'ownerType' => $ownerType, 'section' => $section] = createMatrixOwnerFixture();
    $nested = createMatrixNestedEntry($canonicalOwner, $field, $entryType, 1, 'Shared block');
    $owners = [$canonicalOwner];

    foreach (range(1, 3) as $level) {
        $owner = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($ownerType)
            ->createElement();
        DB::table(Table::ELEMENTS)
            ->where('id', $owner->id)
            ->update(['canonicalId' => array_last($owners)->id]);
        $owners[] = EntryElement::find()->id($owner->id)->status(null)->one();
    }

    $derivedOwner = array_last($owners);
    DB::table(Table::ELEMENTS_OWNERS)->insert([
        'elementId' => $nested->id,
        'ownerId' => $derivedOwner->id,
        'sortOrder' => 1,
    ]);

    $prepared = NestedElementManager::prepareElementForOwner($nested, $derivedOwner);

    expect($prepared->id)->not->toBe($nested->id)
        ->and($prepared->getCanonicalId())->toBe($nested->id)
        ->and($prepared->getPrimaryOwnerId())->toBe($derivedOwner->id)
        ->and($prepared->getOwnerId())->toBe($derivedOwner->id);
});

it('opens an owner draft’s copy of a nested entry from its edit URL', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType] = createMatrixOwnerFixture();
    $nested = createMatrixNestedEntry($owner, $field, $entryType, 1, 'Live title');
    $draft = app(Drafts::class)->createDraft($owner, auth()->id());
    $shared = EntryElement::find()->fieldId($field->id)->ownerId($draft->id)->status(null)->one();

    $copy = NestedElementManager::prepareElementForOwner($shared, $draft);
    $copy->title = 'Draft title';
    $copy->slug = 'draft-slug';
    expect(app(Elements::class)->saveElement($copy))->toBeTrue();

    $url = $copy->getCpEditUrl();
    $props = $this->get($url)->assertOk()->viewData('page')['props'];

    expect($copy->getCanonicalId())->toBe($nested->id)
        ->and($url)->toEndWith("/edit/{$copy->id}-draft-slug")
        ->and($props['elementId'])->toBe($copy->id)
        ->and($props['title'])->toBe('Draft title');
});

it('provides native index data and authorizes reordering', function (): void {
    $user = UserModel::factory()->createElement();
    $manager = $user->getAddressManager();

    $data = $manager->getIndexData($user, ['sortable' => true]);

    expect($data)->not->toBeNull()
        ->and($data['mode'])->toBe('index')
        ->and($data['ownerId'])->toBe($user->id)
        ->and($data['elementType'])->toBe(AddressElement::class)
        ->and($data['attribute'])->toBe('addresses')
        ->and($data['indexSettings']['static'])->toBeFalse()
        ->and($data['indexSettings'])->not->toHaveKey('actions');

    expect(SessionAuth::checkAuthorization("reorderNestedElements::{$user->id}::addresses"))->toBeTrue();
});

it('normalizes creation and paste entry type data for manager data payloads', function (string $method): void {
    $user = UserModel::factory()->createElement();
    $manager = $user->getAddressManager();
    $data = $manager->{$method}($user, [
        'createButtonLabel' => 'New address',
        'createAttributes' => ['typeId' => 17],
        'pasteableData' => [
            'attribute' => 'entryTypeId',
            'values' => ['17', 23],
        ],
    ]);

    expect($data['createAttributes'])->toBe([[
        'label' => 'New address',
        'attributes' => ['typeId' => 17],
    ]])
        ->and($data['pasteableData'])->toBe(['attribute' => 'entryTypeId', 'values' => ['17', 23]])
        ->and($data)->not->toHaveKey('pasteableEntryTypeIds');
})->with([
    'cards data' => 'getCardsData',
    'index data' => 'getIndexData',
]);

it('provides card content and owner-scoped actions for native cards', function (): void {
    $user = UserModel::factory()->createElement();
    $address = AddressModel::factory()->createElement([
        'primaryOwnerId' => $user->id,
    ]);

    DB::table(Table::ELEMENTS_OWNERS)->insert([
        'elementId' => $address->id,
        'ownerId' => $user->id,
        'sortOrder' => 1,
    ]);

    $manager = $user->getAddressManager();
    $data = $manager->getCardsData($user, ['showInGrid' => true]);

    expect($data)->not->toBeNull()
        ->and($data['mode'])->toBe('cards')
        ->and($data['ownerId'])->toBe($user->id)
        ->and($data['elementType'])->toBe(AddressElement::class)
        ->and($data['showInGrid'])->toBeTrue()
        ->and($data['elements'])->toHaveCount(1);

    $card = json_decode(json_encode($data['elements'][0], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    expect($card['id'])->toBe($address->id)
        ->and($card['actionMenuItems'])->toBeArray()
        ->and($card['cardAttributes'])->toBeArray()
        ->and($card['cardHeaderHtml'])->toBeString()
        ->and($card['cardActionsHtml'])->toBeString()
        ->and($card['cardContentHtml'])->not->toBe('')
        // The thumb is provided separately for a card component's thumbnail
        // slot; the content part omits it.
        ->and($card['cardContentHtml'])->not->toContain('thumb')
        ->and($card['cardThumbHtml'])->toBeString()
        ->and($card['thumbAlignment'])->toBeIn(['start', 'end']);
    $cardActionsHtml = html_entity_decode($card['cardActionsHtml']);
    expect($cardActionsHtml)->toContain('elements/duplicate', 'nested-elements/delete');
});

it('provides an editor action url for editable nested element cards', function (): void {
    $fixture = createMatrixOwnerFixture();
    $entry = createMatrixNestedEntry(
        $fixture['owner'],
        $fixture['field'],
        $fixture['entryType'],
        1,
        'Nested entry',
    );
    $data = $fixture['manager']->getCardsData($fixture['owner']);
    $editUrl = $data['elements'][0]->editUrl;
    parse_str((string) parse_url($editUrl, PHP_URL_QUERY), $editQuery);

    expect(parse_url($editUrl, PHP_URL_PATH))->toBe(sprintf(
        '/%s/%s/elements/edit',
        Cms::config()->routing->cpTrigger,
        Cms::config()->routing->actionTrigger,
    ))
        ->and($editQuery)->toMatchArray([
            'elementId' => (string) $entry->id,
            'siteId' => (string) $entry->siteId,
            'fieldId' => (string) $fixture['field']->id,
            'ownerId' => (string) $fixture['owner']->id,
        ]);
});

it('passes Matrix content to the native control in HTML forms', function (string $viewMode, ControlMode $mode): void {
    $fixture = createMatrixOwnerFixture(['viewMode' => $viewMode]);
    $entry = createMatrixNestedEntry($fixture['owner'], $fixture['field'], $fixture['entryType'], 1, 'Nested entry');
    $owner = EntryElement::find()->id($fixture['owner']->id)->one();

    $payload = app(FieldLayoutCompiler::class)->compile(
        $owner->getFieldLayout(),
        $owner,
        new UiContext(namespace: ['editor'], mode: $mode),
    );
    $host = new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('craft-nested-elements-control');
    $control = json_decode($host->attr('data-control'), true, flags: JSON_THROW_ON_ERROR);
    $elements = $viewMode === Matrix::VIEW_MODE_INDEX ? $control['props']['index']['initial']['data'] : $control['props']['cards'];

    expect($control['path'])->toBe(['editor', 'fields', 'matrixField'])
        ->and($control['props']['viewMode'])->toBe($viewMode)
        ->and($elements)->toHaveCount(1)
        ->and($elements[0]['id'])->toBe($entry->id)
        ->and(json_encode($elements[0], JSON_THROW_ON_ERROR))->toContain('Nested entry')
        ->and($host->filter('input[name="editor[fields][matrixField]"][disabled]')->count())->toBe($mode === ControlMode::Editable ? 1 : 0);
})->with([
    'cards' => Matrix::VIEW_MODE_CARDS,
    'cards grid' => Matrix::VIEW_MODE_CARDS_GRID,
    'index' => Matrix::VIEW_MODE_INDEX,
])->with([ControlMode::Editable, ControlMode::ReadOnly]);

it('sends the same card menu each time the card is rendered', function (): void {
    $user = UserModel::factory()->createElement();
    $address = AddressModel::factory()->createElement([
        'primaryOwnerId' => $user->id,
    ]);

    DB::table(Table::ELEMENTS_OWNERS)->insert([
        'elementId' => $address->id,
        'ownerId' => $user->id,
        'sortOrder' => 1,
    ]);

    $menu = fn (): array => $user->getAddressManager()->getCardsData($user, [
        'sortable' => true,
        'canPaste' => true,
        'nestedActionEvents' => true,
    ])['elements'][0]->actionMenuItems;

    expect($first = $menu())->not->toBeEmpty()
        ->and($menu())->toBe($first);
});

it('provides permitted card menu events for the hosting field', function (bool $showInGrid, bool $static, bool $authorized): void {
    $user = UserModel::factory()->createElement();
    $address = AddressModel::factory()->createElement([
        'primaryOwnerId' => $user->id,
    ]);

    DB::table(Table::ELEMENTS_OWNERS)->insert([
        'elementId' => $address->id,
        'ownerId' => $user->id,
        'sortOrder' => 1,
    ]);

    if (! $authorized) {
        actingAs(UserModel::factory()->createElement(['admin' => false]));
    }

    $manager = $user->getAddressManager();
    $data = $manager->getCardsData($user, [
        'showInGrid' => $showInGrid,
        'static' => $static,
        'sortable' => true,
        'canPaste' => true,
        'nestedActionEvents' => true,
    ]);
    $actions = collect($data['elements'][0]->actionMenuItems)
        ->filter(fn (array $item): bool => ($item['action']['name'] ?? null) === 'craft:nested-element-action')
        ->values();
    $elementActions = $actions
        ->filter(fn (array $item): bool => ($item['action']['detail']['action'] ?? null) === 'element-action')
        ->keyBy('action.detail.item.key');
    $nestedActions = $actions
        ->reject(fn (array $item): bool => ($item['action']['detail']['action'] ?? null) === 'element-action')
        ->keyBy('action.detail.action');

    if (! $authorized) {
        expect($elementActions)->toBeEmpty()
            ->and($nestedActions)->toBeEmpty();

        return;
    }

    if ($static) {
        expect($elementActions->keys()->all())->toBe(['copy'])
            ->and($nestedActions)->toBeEmpty();

        return;
    }

    expect($elementActions->keys()->all())->toEqualCanonicalizing(['copy', Duplicate::class, Delete::class])
        ->and($nestedActions->keys()->all())->toEqualCanonicalizing(['move-forward', 'move-backward', 'paste']);

    foreach ($elementActions as $actionClass => $item) {
        expect($item['action']['type'])->toBe('event')
            ->and($item['action']['name'])->toBe('craft:nested-element-action')
            ->and($item['action']['detail']['action'])->toBe('element-action')
            ->and($item['action']['detail']['elementId'])->toBe($address->id)
            ->and($item['action']['detail']['item']['key'])->toBe($actionClass);
    }

    expect($elementActions['copy']['action']['detail']['item']['action']['detail']['elements'])->toBe([[
        'type' => AddressElement::class,
        'id' => $address->id,
        'siteId' => $address->siteId,
        'ownerId' => $user->id,
        'fieldId' => null,
        'draftId' => null,
        'revisionId' => null,
    ]]);

    expect($nestedActions['move-forward']['label'])->toBe($showInGrid ? 'Move forward' : 'Move up')
        ->and($nestedActions['move-backward']['label'])->toBe($showInGrid ? 'Move backward' : 'Move down')
        ->and($elementActions[Delete::class]['variant'])->toBe('danger');
})->with([
    'cards' => [false, false, true],
    'card grid' => [true, false, true],
    'static' => [false, true, true],
    'unauthorized' => [false, false, false],
]);

it('builds a shared nested elements control for attribute-backed owners', function (string $viewMode): void {
    $user = UserModel::factory()->createElement();

    $control = $user->getAddressManager()->uiControl('addresses', $user, $viewMode, [
        'showInGrid' => true,
        'canCreate' => true,
    ]);
    $props = $control->props();

    expect($control)->toBeInstanceOf(NestedElements::class)
        ->and($props['viewMode'])->toBe($viewMode)
        ->and($props['unavailableMessage'])->toBeNull()
        ->and($props['manager']['elementType'])->toBe(AddressElement::class)
        ->and($props['manager']['ownerId'])->toBe($user->id)
        ->and($props['manager']['attribute'])->toBe('addresses')
        ->and($props['manager']['canCreate'])->toBeTrue()
        ->and($props['manager'])->not->toHaveKeys(['elements', 'indexSettings', 'pasteableEntryTypeIds']);

    if ($viewMode === 'index') {
        expect($props['index'])->toHaveKeys(['indexSettings', 'initial'])
            ->and($props['index']['initial'])->toHaveKeys(['data', 'pagination']);
    } else {
        expect($props)->not->toHaveKey('index')
            ->and($props['cards'])->toBe([]);
    }
})->with([
    'cards' => 'cards',
    'card grid' => 'cards-grid',
    'index' => 'index',
]);

it('builds the shared control for plugin nested element types', function (): void {
    $user = UserModel::factory()->createElement();
    $manager = new NestedElementManager(
        TestPluginNestedElement::class,
        fn (ElementInterface $owner) => AddressElement::find()->id(false),
        [
            'attribute' => 'pluginItems',
            'valueGetter' => fn (ElementInterface $owner) => AddressElement::find()->id(false),
        ],
    );

    $control = $manager->uiControl('pluginItems', $user, 'cards', ['canCreate' => true]);

    expect($control)->toBeInstanceOf(NestedElements::class)
        ->and($control->component())->toBe('craft:nested-elements')
        ->and($control->props()['manager'])->toMatchArray([
            'elementType' => TestPluginNestedElement::class,
            'attribute' => 'pluginItems',
            'canCreate' => true,
        ]);
});

it('explains why a nested elements control is unavailable for unsaved owners', function (): void {
    $user = UserModel::factory()->createElement();

    $props = $user->getAddressManager()->uiControl('addresses', new User, 'cards')->props();

    expect($props['manager'])->toBeNull()
        ->and($props['cards'])->toBe([])
        ->and($props['unavailableMessage'])->toBe('Addresses can only be created after the user has been saved.');
});

it('returns no index or cards data for unsaved owners', function (): void {
    $user = UserModel::factory()->createElement();

    expect($user->getAddressManager()->getIndexData(new User))->toBeNull()
        ->and($user->getAddressManager()->getIndexData(null))->toBeNull()
        ->and($user->getAddressManager()->getCardsData(new User))->toBeNull()
        ->and($user->getAddressManager()->getCardsData(null))->toBeNull();
});

it('deletes and restores attribute-backed user addresses with owner state', function (): void {
    $user = UserModel::factory()->createElement();
    $address = AddressModel::factory()->createElement([
        'primaryOwnerId' => $user->id,
    ]);

    DB::table(Table::ELEMENTS_OWNERS)->insert([
        'elementId' => $address->id,
        'ownerId' => $user->id,
        'sortOrder' => 1,
    ]);

    $user->getAddressManager()->deleteNestedElements($user);

    expect((bool) DB::table(Table::ELEMENTS)->where('id', $address->id)->value('deletedWithOwner'))->toBeTrue()
        ->and(DB::table(Table::ELEMENTS)->where('id', $address->id)->value('dateDeleted'))->not->toBeNull();

    $user->getAddressManager()->restoreNestedElements($user);

    /** @var AddressElement $restoredAddress */
    $restoredAddress = AddressElement::find()
        ->id($address->id)
        ->status(null)
        ->one();

    expect($restoredAddress)->not->toBeNull()
        ->and(DB::table(Table::ELEMENTS)->where('id', $address->id)->value('deletedWithOwner'))->toBeNull()
        ->and(DB::table(Table::ELEMENTS)->where('id', $address->id)->value('dateDeleted'))->toBeNull();
});

it('applies draft-owned field addresses to canonical entries', function (): void {
    $entryType = EntryTypeModel::factory()->withFieldLayout()->create();
    $section = SectionModel::factory()->withEntryTypes($entryType)->create();
    $result = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->withField('addressesField', Addresses::class)
        ->createElementWithFields();

    Sections::refreshSections();

    /** @var Addresses $field */
    $field = Fields::getFieldById($result->field('addressesField')->id);
    /** @var EntryElement $entry */
    $entry = EntryElement::find()->id($result->element->id)->one();
    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), provisional: true);

    $address = AddressModel::factory()
        ->withOwnedElement($draft, 1)
        ->createElement([
            'fieldId' => $field->id,
            'countryCode' => 'US',
            'addressLine1' => '123 Main St',
        ]);

    app(Drafts::class)->applyDraft($draft);

    /** @var EntryElement $canonical */
    $canonical = EntryElement::find()->id($entry->id)->one();
    $addresses = $canonical->getFieldValue($field->handle)->status(null)->all();

    expect($addresses)->toHaveCount(1)
        ->and($addresses[0]->id)->not->toBe($address->id)
        ->and($addresses[0]->getPrimaryOwnerId())->toBe($canonical->id)
        ->and($addresses[0]->addressLine1)->toBe('123 Main St');

    expect(AddressElement::find()->id($address->id)->drafts(null)->status(null)->one())->toBeNull();
});

it('loads field addresses for a revision queried on its own', function (): void {
    $entryType = EntryTypeModel::factory()->withFieldLayout()->create();
    $section = SectionModel::factory()->withEntryTypes($entryType)->create();
    $result = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->withField('addressesField', Addresses::class)
        ->createElementWithFields();

    Sections::refreshSections();

    /** @var Addresses $field */
    $field = Fields::getFieldById($result->field('addressesField')->id);
    /** @var EntryElement $entry */
    $entry = EntryElement::find()->id($result->element->id)->one();
    AddressModel::factory()
        ->withOwnedElement($entry, 1)
        ->createElement([
            'fieldId' => $field->id,
            'countryCode' => 'US',
            'addressLine1' => '123 Main St',
        ]);

    $revisionId = app(Revisions::class)->createRevision(EntryElement::find()->id($entry->id)->one(), force: true);
    $revision = EntryElement::find()->id($revisionId)->revisions()->status(null)->one();
    $addresses = $revision->getFieldValue($field->handle)->status(null)->all();

    expect($addresses)->toHaveCount(1)
        ->and($addresses[0]->getIsRevision())->toBeTrue()
        ->and($addresses[0]->addressLine1)->toBe('123 Main St');
});

it('scopes field addresses to their draft owner', function (): void {
    $entryType = EntryTypeModel::factory()->withFieldLayout()->create();
    $section = SectionModel::factory()->withEntryTypes($entryType)->create();
    $firstResult = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->withField('addressesField', Addresses::class)
        ->createElementWithFields();

    Sections::refreshSections();

    /** @var Addresses $field */
    $field = Fields::getFieldById($firstResult->field('addressesField')->id);
    /** @var EntryElement $firstEntry */
    $firstEntry = EntryElement::find()->id($firstResult->element->id)->one();
    /** @var EntryElement $firstDraft */
    $firstDraft = app(Drafts::class)->createDraft($firstEntry, auth()->id(), provisional: true);
    $secondEntry = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->createElement();
    /** @var EntryElement $secondDraft */
    $secondDraft = app(Drafts::class)->createDraft($secondEntry, auth()->id(), provisional: true);

    AddressModel::factory()
        ->withOwnedElement($firstDraft, 1)
        ->createElement([
            'fieldId' => $field->id,
            'countryCode' => 'US',
            'addressLine1' => '123 Main St',
        ]);

    $firstAddresses = $firstDraft->getFieldValue($field->handle)->status(null)->all();
    $secondAddresses = $secondDraft->getFieldValue($field->handle)->status(null)->all();

    expect($firstAddresses)->toHaveCount(1)
        ->and($secondAddresses)->toHaveCount(0);
});

it('returns blank ui labels for titleless nested entries with empty ui label formats', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType] = createMatrixOwnerFixture();

    $entryType->update([
        'hasTitleField' => false,
        'titleFormat' => null,
        'uiLabelFormat' => '',
    ]);
    app(EntryTypes::class)->refreshEntryTypes();
    $field->setEntryTypes([$entryType->id]);

    $entry = createMatrixNestedEntry($owner, $field, $entryType, 1, 'Nested title');

    expect($entry->getUiLabel())->toBe('');
});

it('eager-loads matrix entries for the requested source owner', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'ownerType' => $ownerType, 'section' => $section] = createMatrixOwnerFixture();

    $firstNested = createMatrixNestedEntry($owner, $field, $entryType, 1, 'First owner block');
    $secondOwner = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->createElement();
    createMatrixNestedEntry($secondOwner, $field, $entryType, 1, 'Second owner block');

    app(Elements::class)->eagerLoadElements(EntryElement::class, [$owner, $secondOwner], [$field->handle]);

    $eagerLoaded = $owner->getFieldValue($field->handle)->all();

    expect($eagerLoaded)->toHaveCount(1)
        ->and($eagerLoaded[0]->id)->toBe($firstNested->id)
        ->and($eagerLoaded[0]->getPrimaryOwnerId())->toBe($owner->id);
});

it('maps Matrix entries by owner while preserving field boundaries and sort order', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'ownerType' => $ownerType, 'section' => $section] = createMatrixOwnerFixture();

    $last = createMatrixNestedEntry($owner, $field, $entryType, 2, 'Last block');
    $first = createMatrixNestedEntry($owner, $field, $entryType, 1, 'First block');
    $otherField = Field::factory()->create(['type' => Matrix::class, 'settings' => ['entryTypes' => [$entryType->id]]]);
    Fields::refreshFields();
    createMatrixNestedEntry($owner, Fields::getFieldById($otherField->id), $entryType, 3, 'Other field block');
    $otherOwner = EntryModel::factory()->forSection($section)->forEntryType($ownerType)->createElement();
    createMatrixNestedEntry($otherOwner, $field, $entryType, 1, 'Other owner block');
    $emptyOwners = EntryModel::factory()->forSection($section)->forEntryType($ownerType)->count(49)->create();
    $sourceElements = EntryElement::find()->id([$owner->id, ...$emptyOwners->modelKeys()])->all();

    DB::enableQueryLog();
    DB::flushQueryLog();

    $map = $field->getEagerLoadingMap($sourceElements);
    $query = DB::getQueryLog()[0];

    DB::disableQueryLog();

    expect($map['map'])->toBe([
        ['source' => $owner->id, 'target' => $first->id],
        ['source' => $owner->id, 'target' => $last->id],
    ])->and($field->getEagerLoadingMap([])['map'])->toBe([]);

    if (DB::isSqlite()) {
        $plan = DB::select('EXPLAIN QUERY PLAN '.$query['query'], $query['bindings']);

        expect($plan[0]->detail)->toContain(Schema::indexName(Table::ELEMENTS_OWNERS, ['ownerId']));
    }
});

it('creates eager-loaded field addresses with the requested source owner', function (): void {
    $entryType = EntryTypeModel::factory()->withFieldLayout()->create();
    $section = SectionModel::factory()->withEntryTypes($entryType)->create();
    $firstResult = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->withField('addressesField', Addresses::class)
        ->createElementWithFields();

    Sections::refreshSections();

    /** @var Addresses $field */
    $field = Fields::getFieldById($firstResult->field('addressesField')->id);
    /** @var EntryElement $firstEntry */
    $firstEntry = EntryElement::find()->id($firstResult->element->id)->one();
    $address = AddressModel::factory()
        ->withOwnedElement($firstEntry, 1)
        ->createElement([
            'fieldId' => $field->id,
            'countryCode' => 'US',
            'addressLine1' => '123 Main St',
        ]);
    $map = $field->getEagerLoadingMap([$firstEntry]);
    $query = Mockery::mock(AddressQuery::class);
    $result = [
        'id' => $address->id,
        'siteId' => $firstEntry->siteId,
    ];

    $query->shouldReceive('owner')
        ->once()
        ->with($firstEntry)
        ->andReturnSelf();
    $query->shouldReceive('createElement')
        ->once()
        ->with($result)
        ->andReturn($address);

    $created = $map['createElement']($query, $result, $firstEntry);

    expect($created)->toBe($address);
});

// Regression coverage ported from craftcms/cms commit 2df11c4b (NestedElementManager tests).
// Guards a set of historical bugs; each is annotated with what it exercises in this codebase.

it('reports translatability for Custom propagation without throwing when no key format is set', function (): void {
    $manager = new NestedElementManager(
        AddressElement::class,
        fn () => AddressElement::find(),
        [
            'attribute' => 'addresses',
            'propagationMethod' => PropagationMethod::Custom,
            'propagationKeyFormat' => null,
        ],
    );

    $owner = UserModel::factory()->createElement();

    expect($manager->getIsTranslatable($owner))->toBeTrue()
        ->and($manager->getIsTranslatable())->toBeTrue();
});

it('includes nested entry field content in search keywords', function (): void {
    $textFieldModel = Field::factory()->create([
        'name' => 'Text',
        'handle' => 'nemText',
        'type' => PlainText::class,
        'searchable' => true,
    ]);
    $entryType = EntryTypeModel::factory()
        ->withField($textFieldModel)
        ->create(['name' => 'Block', 'handle' => 'block', 'hasTitleField' => true]);
    $ownerType = createMatrixEntryType();
    $section = SectionModel::factory()->withEntryTypes($ownerType, $entryType)->create();
    $result = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->withField('matrixField', Matrix::class, ['entryTypes' => [$entryType->id]])
        ->createElementWithFields();

    Sections::refreshSections();
    Fields::refreshFields();

    /** @var Matrix $field */
    $field = Fields::getFieldById($result->field('matrixField')->id);
    $owner = EntryElement::find()->id($result->element->id)->one();

    $nested = createMatrixNestedEntry($owner, $field, $entryType, 1, 'Block', $section);
    $nested->setFieldValue('nemText', 'FindThisUniqueString');
    app(Elements::class)->saveElement($nested);

    $manager = createMatrixManager($field);
    $keywords = $manager->getSearchKeywords($owner);

    expect($keywords)->toContain('FindThisUniqueString');
});

it('keeps a deleted nested entry deleted after resaving the owner with no changes', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'manager' => $manager] = createMatrixOwnerFixture();

    $nested = createMatrixNestedEntry($owner, $field, $entryType, 1, 'Only block');

    $query = createMatrixQuery($field, $owner);
    $query->setResultOverride([]);
    $owner->setFieldValue($field->handle, $query);
    $manager->maintainNestedElements($owner, false);

    expect(DB::table(Table::ELEMENTS)->where('id', $nested->id)->value('dateDeleted'))->not->toBeNull();

    // Resave again with the same already-fetched empty result. Guards the intent of the historical
    // "!$query->getCachedResult() treats an already-fetched empty array as unfetched" fix; in this
    // port both the query layer's own null-check (getModels()) and this class's `$elements !== null`
    // check are already strict, so reverting the local check alone doesn't reproduce a failure here -
    // this is general coverage for "deleted stays deleted", not a proof of one specific line.
    $owner2 = EntryElement::find()->id($owner->id)->one();
    $query2 = createMatrixQuery($field, $owner2);
    $query2->setResultOverride([]);
    $owner2->setFieldValue($field->handle, $query2);
    $manager->maintainNestedElements($owner2, false);

    expect(DB::table(Table::ELEMENTS)->where('id', $nested->id)->value('dateDeleted'))->not->toBeNull();
});

it('keeps a newly created unsaved nested draft when the owner is saved with an unchanged value', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType] = createMatrixOwnerFixture();

    $nested = new EntryElement([
        'typeId' => $entryType->id,
        'fieldId' => $field->id,
        'siteId' => $owner->siteId,
    ]);
    $nested->setOwnerId($owner->id);
    $nested->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
    expect(app(Drafts::class)->saveElementAsDraft($nested, markAsSaved: false))->toBeTrue();

    $owner = EntryElement::find()->id($owner->id)->one();
    $owner->setFieldValueFromRequest($field->handle, '*');

    expect(app(Elements::class)->saveElement($owner))->toBeTrue()
        ->and(DB::table(Table::ELEMENTS)->where('id', $nested->id)->exists())->toBeTrue();
});

it('keeps a new nested entry owned when added while the owner is resaving', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'manager' => $manager] = createMatrixOwnerFixture();

    $existing = createMatrixNestedEntry($owner, $field, $entryType, 1, 'Original block');

    $new = new EntryElement([
        'fieldId' => $field->id,
        'typeId' => $entryType->id,
        'title' => 'Added during resave',
        'siteId' => $owner->siteId,
    ]);

    $query = createMatrixQuery($field, $owner);
    $query->setResultOverride([$existing, $new]);
    $owner->setFieldValue($field->handle, $query);
    $owner->resaving = true;

    $manager->maintainNestedElements($owner, false);

    $added = EntryElement::find()
        ->fieldId($field->id)
        ->ownerId($owner->id)
        ->title('Added during resave')
        ->status(null)
        ->one();

    expect($added)->not->toBeNull()
        ->and(DB::table(Table::ELEMENTS_OWNERS)
            ->where('elementId', $added->id)
            ->where('ownerId', $owner->id)
            ->exists())
        ->toBeTrue();
});

// General coverage for order-preserving duplication (historically fixed by e5d6cd8/3b0ede5).
// sortOrder is derived from more than one place in this port's duplicateNestedElements(), so
// blanking the explicit `sortOrder` attribute alone didn't reproduce a failure here.
it('preserves nested entry sort order across three duplicated entries', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'ownerType' => $ownerType, 'section' => $section, 'manager' => $manager] = createMatrixOwnerFixture();

    $first = createMatrixNestedEntry($owner, $field, $entryType, 1, 'First');
    $second = createMatrixNestedEntry($owner, $field, $entryType, 2, 'Second');
    $third = createMatrixNestedEntry($owner, $field, $entryType, 3, 'Third');

    $target = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->createElement();

    $query = createMatrixQuery($field, $owner);
    $query->setResultOverride([$first, $second, $third]);
    $owner->setFieldValue($field->handle, $query);

    $manager->duplicateNestedElements($owner, $target);

    $duplicated = EntryElement::find()
        ->fieldId($field->id)
        ->ownerId($target->id)
        ->status(null)
        ->orderBy(['elements_owners.sortOrder' => SORT_ASC])
        ->all();

    expect($duplicated)->toHaveCount(3)
        ->and(array_map(fn (EntryElement $e) => $e->title, $duplicated))->toBe(['First', 'Second', 'Third']);
});

it('ignores in-memory unsaved elements without an id when duplicating', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'ownerType' => $ownerType, 'section' => $section, 'manager' => $manager] = createMatrixOwnerFixture();

    $saved = createMatrixNestedEntry($owner, $field, $entryType, 1, 'Saved block');

    $unsaved = new EntryElement([
        'fieldId' => $field->id,
        'typeId' => $entryType->id,
    ]);
    expect($unsaved->id)->toBeNull();

    $target = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->createElement();

    $query = createMatrixQuery($field, $owner);
    $query->setResultOverride([$saved, $unsaved]);
    $owner->setFieldValue($field->handle, $query);

    $manager->duplicateNestedElements($owner, $target);

    $duplicated = EntryElement::find()
        ->fieldId($field->id)
        ->ownerId($target->id)
        ->status(null)
        ->all();

    expect($duplicated)->toHaveCount(1)
        ->and($duplicated[0]->title)->toBe('Saved block');
});

// Models the historical "repeatedly editing a nested element inside a draft, then applying the
// draft, churns the nested element's canonical ID" bug class (2-level-nested Matrix, matching the
// original report). This reproduces the scenario end-to-end; it's general regression coverage for
// the bug class rather than a proof that reverting any single line breaks it.
it('keeps the same canonical id after repeatedly editing a nested draft entry then applying it', function (): void {
    // Leaf block entry type (used for the innermost, 2nd-level nested entry).
    $leafEntryType = createMatrixEntryType();

    // Inner Matrix field + the entry type that owns it (used for the 1st-level nested entry).
    $innerFieldModel = Field::factory()->create([
        'name' => 'Inner Matrix',
        'handle' => 'innerMatrix',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$leafEntryType->id]],
    ]);
    $middleEntryType = EntryTypeModel::factory()
        ->withField($innerFieldModel)
        ->create(['name' => 'BlockWithInner', 'handle' => 'blockWithInner', 'hasTitleField' => true]);

    $ownerType = createMatrixEntryType();
    $section = SectionModel::factory()->withEntryTypes($ownerType, $middleEntryType, $leafEntryType)->create();

    $result = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->withField('matrixField', Matrix::class, ['entryTypes' => [$middleEntryType->id]])
        ->createElementWithFields();

    Sections::refreshSections();
    Fields::refreshFields();

    /** @var Matrix $field */
    $field = Fields::getFieldById($result->field('matrixField')->id);
    /** @var Matrix $innerField */
    $innerField = Fields::getFieldById($innerFieldModel->id);
    $owner = EntryElement::find()->id($result->element->id)->one();

    $blockA = createMatrixNestedEntry($owner, $field, $middleEntryType, 1, 'A', $section);
    $blockB = createMatrixNestedEntry($blockA, $innerField, $leafEntryType, 1, 'v1', $section);
    $originalNestedId = $blockB->id;

    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft($owner, auth()->id());
    $draftBlockA = EntryElement::find()->fieldId($field->id)->ownerId($draft->id)->status(null)->one();

    $draftBlockB = EntryElement::find()->fieldId($innerField->id)->ownerId($draftBlockA->id)->status(null)->one();
    $draftBlockA->setFieldValue('innerMatrix', [
        $draftBlockB->id => ['title' => 'v2'],
    ]);
    app(Elements::class)->saveElement($draftBlockA);

    $draftBlockB = EntryElement::find()->fieldId($innerField->id)->ownerId($draftBlockA->id)->status(null)->one();
    $draftBlockA->setFieldValue('innerMatrix', [
        $draftBlockB->id => ['title' => 'v3'],
    ]);
    app(Elements::class)->saveElement($draftBlockA);

    app(Drafts::class)->applyDraft($draft);

    $owner = EntryElement::find()->id($owner->id)->one();
    $finalBlockA = EntryElement::find()->fieldId($field->id)->ownerId($owner->id)->status(null)->one();
    $finalBlockB = EntryElement::find()->fieldId($innerField->id)->ownerId($finalBlockA->id)->status(null)->one();

    expect($finalBlockB->id)->toBe($originalNestedId)
        ->and($finalBlockB->title)->toBe('v3');
});

it('keeps a Matrix entry in both sites when saved after its owner is archived', function (): void {
    ['owner' => $owner, 'section' => $section] = createMatrixOwnerFixture(['propagationMethod' => 'all']);
    $secondSite = Site::factory()->create();
    Sites::refreshSites();
    SectionSiteSettings::factory()->create([
        'sectionId' => $section->id,
        'siteId' => $secondSite->id,
        'dateCreated' => $section->dateCreated,
        'dateUpdated' => $section->dateUpdated,
    ]);
    Sections::refreshSections();

    $elements = app(Elements::class);
    $owner->setFieldValue('matrixField', ['new1' => ['type' => 'block', 'title' => 'Block']]);
    expect($elements->saveElement($owner))->toBeTrue();
    $owner->archived = true;
    expect($elements->saveElement($owner))->toBeTrue();

    $block = EntryElement::find()->ownerId($owner->id)->status(null)->one();
    $siteIds = fn (): array => EntryElement::find()
        ->id($block->id)
        ->site('*')
        ->status(null)
        ->pluck('elements_sites.siteId')
        ->all();
    expect($siteIds())->toEqualCanonicalizing([$owner->siteId, $secondSite->id]);

    $block->title = 'Updated';
    expect($elements->saveElement($block))->toBeTrue();
    expect($siteIds())->toEqualCanonicalizing([$owner->siteId, $secondSite->id]);
});

it('duplicates nested entries into a new site without losing existing site content', function (): void {
    // A more restrictive propagation method than the owner's is required to exercise the
    // "other sites" duplication branch in NestedElementManager::saveNestedElements().
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'section' => $section, 'manager' => $manager] = createMatrixOwnerFixture(['propagationMethod' => 'none']);

    $secondSite = Site::factory()->create();
    Sites::refreshSites();
    SectionSiteSettings::factory()->create([
        'sectionId' => $section->id,
        'siteId' => $secondSite->id,
        'hasUrls' => true,
        'dateCreated' => $section->dateCreated,
        'dateUpdated' => $section->dateUpdated,
    ]);
    Sections::refreshSections();

    $nested = createMatrixNestedEntry($owner, $field, $entryType, 1, 'Default site content');

    app(Elements::class)->propagateElement($owner, $secondSite->id);

    $ownerInNewSite = EntryElement::find()->id($owner->id)->siteId($secondSite->id)->status(null)->one();
    expect($ownerInNewSite)->not->toBeNull();

    // Mark the new site as newly added on the default-site owner - this is what tells
    // NestedElementManager::saveNestedElements() to duplicate the field's content into it.
    // The manager needs a field instance resolved through the owner's field layout (so
    // `layoutElement` is populated) rather than a bare `Fields::getFieldById()` lookup, since
    // `propagateRequired()` dereferences it unconditionally in the "other sites" branch.
    $layoutField = $owner->getFieldLayout()->getFieldByHandle($field->handle);
    $manager = createMatrixManager($layoutField);

    $owner->newSiteIds = [$secondSite->id];
    $query = createMatrixQuery($field, $owner);
    $query->setResultOverride([$nested]);
    $owner->setFieldValue($field->handle, $query);
    $owner->setDirtyFields([$field->handle]);
    $manager->maintainNestedElements($owner, false);

    $defaultSiteNested = EntryElement::find()->fieldId($field->id)->ownerId($owner->id)->siteId($owner->siteId)->status(null)->all();
    $newSiteNested = EntryElement::find()->fieldId($field->id)->ownerId($ownerInNewSite->id)->siteId($secondSite->id)->status(null)->all();

    expect($defaultSiteNested)->toHaveCount(1)
        ->and($defaultSiteNested[0]->title)->toBe('Default site content')
        ->and($newSiteNested)->toHaveCount(1)
        ->and($newSiteNested[0]->title)->toBe('Default site content')
        ->and($newSiteNested[0]->id)->not->toBe($defaultSiteNested[0]->id);
});

it('keeps other sites’ nested entries in required fields when merging canonical changes and applying a draft', function (): void {
    ['owner' => $owner, 'field' => $field, 'section' => $section] = createMatrixOwnerFixture(['propagationMethod' => 'none']);
    $owner->getFieldLayout()->getFieldByHandle($field->handle)->layoutElement->required = true;

    $secondSite = Site::factory()->create();
    Sites::refreshSites();
    SectionSiteSettings::factory()->create([
        'sectionId' => $section->id,
        'siteId' => $secondSite->id,
        'hasUrls' => true,
        'dateCreated' => $section->dateCreated,
        'dateUpdated' => $section->dateUpdated,
    ]);
    Sections::refreshSections();
    app(Elements::class)->propagateElement($owner, $secondSite->id);

    $elements = app(Elements::class);
    $drafts = app(Drafts::class);
    $ownerInSite = fn (int $siteId, ?int $id = null): EntryElement => EntryElement::find()
        ->id($id ?? $owner->id)
        ->siteId($siteId)
        ->drafts($id !== null)
        ->provisionalDrafts($id !== null ? true : null)
        ->status(null)
        ->one();
    $nestedEntries = fn (EntryElement $element): array => EntryElement::find()
        ->fieldId($field->id)
        ->ownerId($element->id)
        ->siteId($element->siteId)
        ->status(null)
        ->drafts(null)
        ->all();
    $saveBlock = function (int $siteId, string $title) use ($ownerInSite, $elements, $field): void {
        $element = $ownerInSite($siteId);
        $element->setFieldValue($field->handle, ['new1' => ['type' => 'block', 'title' => $title]]);
        expect($elements->saveElement($element))->toBeTrue();
    };

    $saveBlock($owner->siteId, 'Site 1 block');
    $saveBlock($secondSite->id, 'Site 2 block');
    $draft = $drafts->createDraft($ownerInSite($owner->siteId), User::findOne()->id, provisional: true);

    // Replace the other site’s block on the canonical entry after the draft was created
    $this->travel(2)->seconds();
    $saveBlock($secondSite->id, 'New site 2 block');
    [$site2Block] = $nestedEntries($ownerInSite($secondSite->id));

    $elements->mergeCanonicalChanges($ownerInSite($owner->siteId, $draft->id));
    $draftSite2Blocks = $nestedEntries($ownerInSite($secondSite->id, $draft->id));

    expect($draftSite2Blocks)->toHaveCount(1)
        ->and($draftSite2Blocks[0]->id)->toBe($site2Block->id);

    $drafts->applyDraft($ownerInSite($owner->siteId, $draft->id));
    $site2Blocks = $nestedEntries($ownerInSite($secondSite->id));

    expect($site2Blocks)->toHaveCount(1)
        ->and($site2Blocks[0]->id)->toBe($site2Block->id)
        ->and($site2Blocks[0]->title)->toBe('New site 2 block');
});

it('restores a nested entry when reverting to an old revision without an integrity error', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType, 'manager' => $manager] = createMatrixOwnerFixture();

    createMatrixNestedEntry($owner, $field, $entryType, 1, 'Revision 1 content');

    // The nested entry is added straight to the database, so the owner’s dateUpdated is untouched.
    // If the section has versioning enabled it already has a revision from its initial save — taken
    // before the nested entry existed — and createRevision() would hand that one back rather than
    // snapshot the current state. Force a revision so the snapshot always contains the nested entry.
    $revisionId = app(Revisions::class)->createRevision($owner, force: true);
    $v1 = EntryElement::find()->id($revisionId)->revisions()->status(null)->one();
    expect($v1)->not->toBeNull();

    // Remove the nested block and save again, creating a second state without it
    $query = createMatrixQuery($field, $owner);
    $query->setResultOverride([]);
    $owner->setFieldValue($field->handle, $query);
    $manager->maintainNestedElements($owner, false);

    // Reverting to the first revision must not throw, and must bring the nested block back
    app(Revisions::class)->revertToRevision($v1, auth()->id());

    $owner = EntryElement::find()->id($owner->id)->one();
    $restoredNested = EntryElement::find()->fieldId($field->id)->ownerId($owner->id)->status(null)->all();

    expect($restoredNested)->toHaveCount(1)
        ->and($restoredNested[0]->title)->toBe('Revision 1 content');
});

it('doesn’t add a nested entry restored by a revert to a draft created while it was trashed', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType] = createMatrixOwnerFixture();
    $elements = app(Elements::class);

    $owner->setFieldValueFromRequest($field->handle, [
        'entries' => [
            'new1' => ['type' => $entryType->handle, 'title' => 'A'],
            'new2' => ['type' => $entryType->handle, 'title' => 'B'],
        ],
        'sortOrder' => ['new1', 'new2'],
    ]);
    expect($elements->saveElement($owner))->toBeTrue();

    [, $blockB] = EntryElement::find()->fieldId($field->id)->ownerId($owner->id)->status(null)->ids();
    $revisionId = app(Revisions::class)->createRevision(EntryElement::find()->id($owner->id)->one(), force: true);

    // Remove A, which trashes it but keeps its placement
    $this->travel(2)->seconds();
    $owner = EntryElement::find()->id($owner->id)->one();
    $owner->setFieldValueFromRequest($field->handle, ['entries' => [$blockB => []], 'sortOrder' => [$blockB]]);
    expect($elements->saveElement($owner))->toBeTrue();

    $this->travel(2)->seconds();
    $draft = app(Drafts::class)->createDraft(EntryElement::find()->id($owner->id)->one(), auth()->id(), 'Draft');
    $draft->setFieldValueFromRequest($field->handle, [
        'entries' => [$blockB => ['type' => $entryType->handle, 'title' => 'B draft']],
        'sortOrder' => [$blockB],
    ]);
    expect($elements->saveElement($draft))->toBeTrue();

    $this->travel(2)->seconds();
    app(Revisions::class)->revertToRevision(EntryElement::find()->id($revisionId)->revisions()->status(null)->one(), auth()->id());

    expect(EntryElement::find()->fieldId($field->id)->ownerId($owner->id)->status(null)->pluck('title')->all())
        ->toBe(['A', 'B'])
        ->and(EntryElement::find()->fieldId($field->id)->ownerId($draft->id)->drafts(null)->status(null)->pluck('title')->all())
        ->toBe(['B draft']);
});

it('keeps nested entries when saving a draft as a new draft', function (): void {
    ['owner' => $owner, 'field' => $field, 'entryType' => $entryType] = createMatrixOwnerFixture();

    $canonicalShared = createMatrixNestedEntry($owner, $field, $entryType, 1, 'Shared');
    $canonicalEdited = createMatrixNestedEntry($owner, $field, $entryType, 2, 'Original');
    $owner = EntryElement::find()->id($owner->id)->one();

    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft($owner, auth()->id());
    $draft->setFieldValue($field->handle, [
        $canonicalShared->id => [],
        $canonicalEdited->id => ['type' => $entryType->handle, 'title' => 'Edited'],
        'new1' => ['type' => $entryType->handle, 'title' => 'Added'],
    ]);
    expect(app(Elements::class)->saveElement($draft))->toBeTrue();

    $draft = EntryElement::find()->id($draft->id)->drafts()->status(null)->one();
    $draftAdded = EntryElement::find()->fieldId($field->id)->ownerId($draft->id)->status(null)->all()[2];

    // What the “Save as a new draft” action does
    /** @var EntryElement $newDraft */
    $newDraft = app(Elements::class)->duplicateElement($draft, [
        'isProvisionalDraft' => false,
        'draftId' => $draft->draftId,
    ], copyModifiedFields: true);

    // Discard the source draft so nothing it owns can leak into the new draft
    app(Elements::class)->deleteElement($draft, true);

    $newDraft = EntryElement::find()->id($newDraft->id)->drafts()->status(null)->one();
    $newNested = EntryElement::find()->fieldId($field->id)->ownerId($newDraft->id)->status(null)->all();

    expect($newDraft->getCanonicalId())->toBe($owner->id)
        ->and(array_map(fn (EntryElement $entry) => $entry->title, $newNested))->toBe(['Shared', 'Edited', 'Added'])
        // Unmodified nested entries stay shared with the canonical owner
        ->and($newNested[0]->id)->toBe($canonicalShared->id)
        // Modified ones belong to the new draft, still derived from the canonical nested entry
        ->and($newNested[1]->getPrimaryOwnerId())->toBe($newDraft->id)
        ->and($newNested[1]->getCanonicalId())->toBe($canonicalEdited->id)
        // Entries added in the source draft must not point back at the source draft’s copies
        ->and($newNested[2]->getPrimaryOwnerId())->toBe($newDraft->id)
        ->and($newNested[2]->getCanonicalId())->not->toBe($draftAdded->id);

    app(Drafts::class)->applyDraft($newDraft);

    $finalNested = EntryElement::find()->fieldId($field->id)->ownerId($owner->id)->status(null)->all();

    expect(array_map(fn (EntryElement $entry) => $entry->title, $finalNested))->toBe(['Shared', 'Edited', 'Added'])
        ->and($finalNested[0]->id)->toBe($canonicalShared->id)
        ->and($finalNested[1]->id)->toBe($canonicalEdited->id);
});

it('keeps doubly-nested edits when saving a draft as a new draft', function (): void {
    $leafEntryType = createMatrixEntryType();
    $innerFieldModel = Field::factory()->create([
        'name' => 'Inner Matrix',
        'handle' => 'innerMatrix',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$leafEntryType->id]],
    ]);
    $middleEntryType = EntryTypeModel::factory()
        ->withField($innerFieldModel)
        ->create(['name' => 'BlockWithInner', 'handle' => 'blockWithInner', 'hasTitleField' => true]);
    $ownerType = createMatrixEntryType();
    $section = SectionModel::factory()->withEntryTypes($ownerType, $middleEntryType, $leafEntryType)->create();

    $result = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->withField('matrixField', Matrix::class, ['entryTypes' => [$middleEntryType->id]])
        ->createElementWithFields();

    Sections::refreshSections();
    Fields::refreshFields();

    /** @var Matrix $field */
    $field = Fields::getFieldById($result->field('matrixField')->id);
    /** @var Matrix $innerField */
    $innerField = Fields::getFieldById($innerFieldModel->id);
    $owner = EntryElement::find()->id($result->element->id)->one();

    $blockA = createMatrixNestedEntry($owner, $field, $middleEntryType, 1, 'A', $section);
    $originalInnerId = createMatrixNestedEntry($blockA, $innerField, $leafEntryType, 1, 'v1', $section)->id;

    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft($owner, auth()->id());
    $draftBlockA = EntryElement::find()->fieldId($field->id)->ownerId($draft->id)->status(null)->one();
    $draft->setFieldValue($field->handle, [
        $draftBlockA->id => [
            'type' => $middleEntryType->handle,
            'fields' => [
                'innerMatrix' => [
                    $originalInnerId => ['type' => $leafEntryType->handle, 'title' => 'v2'],
                ],
            ],
        ],
    ]);
    expect(app(Elements::class)->saveElement($draft))->toBeTrue();
    $draft = EntryElement::find()->id($draft->id)->drafts()->status(null)->one();

    /** @var EntryElement $newDraft */
    $newDraft = app(Elements::class)->duplicateElement($draft, [
        'isProvisionalDraft' => false,
        'draftId' => $draft->draftId,
    ], copyModifiedFields: true);
    app(Elements::class)->deleteElement($draft, true);

    $newDraft = EntryElement::find()->id($newDraft->id)->drafts()->status(null)->one();
    app(Drafts::class)->applyDraft($newDraft);

    $finalBlockA = EntryElement::find()->fieldId($field->id)->ownerId($owner->id)->status(null)->one();
    $finalInner = EntryElement::find()->fieldId($innerField->id)->ownerId($finalBlockA->id)->status(null)->all();

    expect($finalInner)->toHaveCount(1)
        ->and($finalInner[0]->title)->toBe('v2')
        ->and($finalInner[0]->id)->toBe($originalInnerId);
});

it('keeps nested elements added to the canonical owner in the second its draft was created', function (bool $mergeDraft): void {
    $this->freezeSecond();
    $usAddress = ['title' => 'Address', 'countryCode' => 'US', 'administrativeArea' => 'NY', 'locality' => 'New York', 'postalCode' => '10001'];

    $entryType = createMatrixEntryType();
    $ownerType = createMatrixEntryType();
    $section = SectionModel::factory()->withEntryTypes($ownerType, $entryType)->create();
    $result = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->withField('matrixField', Matrix::class, ['entryTypes' => [$entryType->id]])
        ->withField('addressesField', Addresses::class)
        ->createElementWithFields();

    Sections::refreshSections();

    /** @var Matrix $matrix */
    $matrix = Fields::getFieldById($result->field('matrixField')->id);
    $owner = EntryElement::find()->id($result->element->id)->one();
    $owner->setFieldValue('matrixField', [
        'new1' => ['type' => $entryType->handle, 'title' => 'Original'],
        'new2' => ['type' => $entryType->handle, 'title' => 'Removed'],
    ]);
    $owner->setFieldValue('addressesField', [
        'new1' => [...$usAddress, 'addressLine1' => 'Original address'],
    ]);
    expect(app(Elements::class)->saveElement($owner))->toBeTrue();
    [$edited, $removed] = $owner->getFieldValue('matrixField')->status(null)->all();
    $address = $owner->getFieldValue('addressesField')->status(null)->one();

    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft($owner, auth()->id());
    // The draft edits a block and an address, and removes a block that existed when the draft was created
    $draft->setFieldValue('matrixField', [
        $edited->id => ['type' => $entryType->handle, 'title' => 'Edited'],
    ]);
    $draft->setFieldValue('addressesField', [
        $address->id => [...$usAddress, 'addressLine1' => 'Edited address'],
    ]);
    expect(app(Elements::class)->saveElement($draft))->toBeTrue();

    if ($mergeDraft) {
        // Opening the draft merges canonical changes into it
        app(Elements::class)->mergeCanonicalChanges($draft);
    }

    // Someone adds a block and an address to the live entry in the same second
    $owner = EntryElement::find()->id($owner->id)->one();
    $owner->setFieldValue('matrixField', [
        $edited->id => [],
        $removed->id => [],
        'new1' => ['type' => $entryType->handle, 'title' => 'Live addition'],
    ]);
    $owner->setFieldValue('addressesField', [
        $address->id => [],
        'new1' => [...$usAddress, 'addressLine1' => 'Live address'],
    ]);
    expect(app(Elements::class)->saveElement($owner))->toBeTrue();

    $draft = EntryElement::find()->id($draft->id)->drafts()->status(null)->one();
    app(Drafts::class)->applyDraft($draft);

    $owner = EntryElement::find()->id($owner->id)->one();

    expect($owner->getFieldValue('matrixField')->status(null)->collect()->map(fn (EntryElement $entry) => $entry->title)->all())
        ->toBe(['Edited', 'Live addition'])
        ->and($owner->getFieldValue('addressesField')->status(null)->collect()->map(fn (AddressElement $address) => $address->addressLine1)->all())
        ->toBe(['Edited address', 'Live address']);
})->with([
    'unmerged draft' => [false],
    'draft merged in that second' => [true],
]);

it('keeps doubly-nested entries added live in the second a draft was merged', function (): void {
    $this->freezeSecond();

    $leafEntryType = createMatrixEntryType();
    $innerFieldModel = Field::factory()->create([
        'name' => 'Inner Matrix',
        'handle' => 'innerMatrix',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$leafEntryType->id]],
    ]);
    $middleEntryType = EntryTypeModel::factory()
        ->withField($innerFieldModel)
        ->create(['name' => 'BlockWithInner', 'handle' => 'blockWithInner', 'hasTitleField' => true]);
    $ownerType = createMatrixEntryType();
    $section = SectionModel::factory()->withEntryTypes($ownerType, $middleEntryType, $leafEntryType)->create();
    $result = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerType)
        ->withField('matrixField', Matrix::class, ['entryTypes' => [$middleEntryType->id]])
        ->createElementWithFields();

    Sections::refreshSections();
    Fields::refreshFields();

    $owner = EntryElement::find()->id($result->element->id)->one();
    $owner->setFieldValue('matrixField', [
        'new1' => [
            'type' => $middleEntryType->handle,
            'title' => 'A',
            'fields' => ['innerMatrix' => ['new1' => ['type' => $leafEntryType->handle, 'title' => 'v1']]],
        ],
    ]);
    expect(app(Elements::class)->saveElement($owner))->toBeTrue();
    $blockA = $owner->getFieldValue('matrixField')->status(null)->one();
    $inner = $blockA->getFieldValue('innerMatrix')->status(null)->one();

    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft($owner, auth()->id());
    $draft->setFieldValue('matrixField', [
        $blockA->id => [
            'type' => $middleEntryType->handle,
            'fields' => ['innerMatrix' => [$inner->id => ['type' => $leafEntryType->handle, 'title' => 'v2']]],
        ],
    ]);
    expect(app(Elements::class)->saveElement($draft))->toBeTrue();
    app(Elements::class)->mergeCanonicalChanges(EntryElement::find()->id($draft->id)->drafts()->status(null)->one());

    // Someone adds an inner entry to the live block in the same second
    $blockA = EntryElement::find()->id($blockA->id)->status(null)->one();
    $blockA->setFieldValue('innerMatrix', [
        $inner->id => [],
        'new1' => ['type' => $leafEntryType->handle, 'title' => 'Live addition'],
    ]);
    expect(app(Elements::class)->saveElement($blockA))->toBeTrue();

    app(Drafts::class)->applyDraft(EntryElement::find()->id($draft->id)->drafts()->status(null)->one());

    $finalBlockA = EntryElement::find()->fieldId($blockA->fieldId)->ownerId($owner->id)->status(null)->one();

    expect($finalBlockA->getFieldValue('innerMatrix')->status(null)->collect()->map(fn (EntryElement $entry) => $entry->title)->all())
        ->toBe(['v2', 'Live addition']);
});
