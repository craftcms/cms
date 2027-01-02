<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Element\Events\ElementFieldLayoutsResolving;
use CraftCms\Cms\Element\Events\ElementInlineAttributeInputHtmlResolving;
use CraftCms\Cms\Element\Events\ElementSourceSortOptionsResolving;
use CraftCms\Cms\Element\Events\ElementSourcesResolving;
use CraftCms\Cms\Element\Events\ElementSourceTableAttributesResolving;
use CraftCms\Cms\Element\Exporters\Raw;
use CraftCms\Cms\Element\Queries\Events\ElementHydrated;
use CraftCms\Cms\Entry\Conditions\SectionConditionRule;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field as FieldModel;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Users;
use CraftCms\Cms\FieldLayout\FieldLayout as FieldLayoutConfig;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Http\Controllers\Elements\ElementIndex\ElementIndexViewStateController;
use CraftCms\Cms\Http\Controllers\StructuresController;
use CraftCms\Cms\Image\Data\ImageTransform;
use CraftCms\Cms\Image\ImageTransformer;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Section\Data\Section as SectionData;
use CraftCms\Cms\Section\Data\SectionSiteSettings as SectionSiteSettingsData;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Structure\Models\Structure;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\Facades\Sections as SectionsFacade;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Structures;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Tests\TestClasses\Field\ModeThumbnailField;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\DomCrawler\Crawler;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function () {
    actingAs(User::find()->one());
    $this->cpTrigger = Cms::config()->routing->cpTrigger;
});

it('includes table-row capabilities for page bulk actions', function () {
    $section = Section::factory()->create();
    $entry = EntryModel::factory()->forSection($section)->title('Capability boundary')->createElement();
    $url = route('craft.cp.content.index', [
        'page' => 'entries',
        'sectionHandle' => $section->handle,
        'viewMode' => 'table',
    ]);

    get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.id', $entry->id)
            ->where('data.0.capabilities.deletable', true)
        );

    Gate::before(fn ($user, string $ability): ?bool => $ability === 'delete' ? false : null);

    get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.id', $entry->id)
            ->where('data.0.capabilities.deletable', false)
        );
});

it('checks each row’s capabilities once for the row and its chip or card', function (string $viewMode, string $htmlKey) {
    $section = Section::factory()->create();
    $denied = EntryModel::factory()->forSection($section)->title('Denied')->createElement();
    $allowed = EntryModel::factory()->forSection($section)->title('Allowed')->createElement();

    Gate::before(fn ($user, string $ability, array $arguments): ?bool => $ability === 'delete' && ($arguments[0]->id ?? null) === $denied->id ? false : null);

    $deleteChecks = [];
    Gate::after(function ($user, string $ability, $result, array $arguments) use (&$deleteChecks): void {
        if ($ability === 'delete' && isset($arguments[0]->id)) {
            $deleteChecks[$arguments[0]->id] = ($deleteChecks[$arguments[0]->id] ?? 0) + 1;
        }
    });

    $rows = collect(get(route('craft.cp.content.index', [
        'page' => 'entries',
        'sectionHandle' => $section->handle,
        'viewMode' => $viewMode,
    ]), ['X-Inertia' => 'true'])->assertOk()->json('props.data'))->keyBy('id');

    $deletable = fn (array $row): bool => $htmlKey === 'title'
        ? new Crawler($row['title'])->filter('craft-chip')->attr('data-deletable') !== null
        : ! empty($row['cardAttributes']['data']['deletable']);

    expect($rows[$denied->id]['capabilities']['deletable'])->toBeFalse()
        ->and($deletable($rows[$denied->id]))->toBeFalse()
        ->and($rows[$allowed->id]['capabilities']['deletable'])->toBeTrue()
        ->and($deletable($rows[$allowed->id]))->toBeTrue()
        ->and($deleteChecks)->toEqual([$denied->id => 1, $allowed->id => 1]);
})->with([
    'table' => ['table', 'title'],
    'cards' => ['cards', 'cardAttributes'],
]);

it('includes the field layout IDs of table rows that can be compared', function () {
    $fixture = EntryModel::factory()
        ->withField('compareText', PlainText::class)
        ->createElementWithFields();
    $entry = $fixture->element;

    get(route('craft.cp.content.index', ['page' => 'entries', 'viewMode' => 'table']))->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.id', $entry->id)
            ->where('data.0.capabilities.comparable', true)
            ->where('data.0.fieldLayoutId', $entry->getFieldLayout()->id)
        );
});

it('leaves the Link column blank for entry types without the field', function () {
    $target = EntryModel::factory()->title('Contact us')->createElement();
    $fixture = EntryModel::factory()
        ->withField('contactLink', Link::class, ['types' => ['entry']], value: [
            'type' => 'entry',
            'value' => "{entry:$target->id@$target->siteId:url}",
        ])
        ->createElementWithFields();
    $column = 'field:'.$fixture->field('contactLink')->uid;

    $rows = collect(get(route('craft.cp.content.index', [
        'page' => 'entries',
        'viewMode' => 'table',
        'columns' => [$column],
    ]), ['X-Inertia' => 'true'])->assertOk()->json('props.data'))->keyBy('id');

    expect($rows[$fixture->element->id][$column])->toContain('Contact us')
        ->and($rows[$target->id][$column])->toBe('');
});

it('shows nested entry authors as read-only when editing a custom source inline', function () {
    $type = EntryType::factory()->create(['hasTitleField' => true]);
    $owner = EntryModel::factory()
        ->withField('blocks', Matrix::class, ['entryTypes' => [$type->id]], value: [
            'new1' => ['type' => $type->handle, 'title' => 'Intro'],
        ])
        ->createElementWithFields()->element;
    $nested = $owner->getFieldValue('blocks')->one();
    $author = User::find()->one();
    EntryModel::findOrFail($nested->id)->authors()->attach($author->id, ['sortOrder' => 1]);

    app(ElementSources::class)->saveSources(EntryElement::class, [[
        'type' => ElementSources::TYPE_CUSTOM,
        'key' => 'custom:mine',
        'label' => 'Mine',
        'condition' => EntryElement::createCondition()->getConfig(),
    ]]);

    $response = get(route('craft.cp.content.index', [
        'page' => 'entries',
        'source' => 'custom:mine',
        'viewMode' => 'table',
        'columns' => ['authors'],
        'editable' => true,
    ]))->assertOk();
    $rows = collect($response->inertiaProps('data'))->keyBy('id');
    expect($rows[$nested->id]['inlineInputHtml']['authors'])->toContain($author->getUiLabel())->not->toContain('authorIds')
        ->and($rows[$owner->id]['inlineInputHtml']['authors'])->toContain('authorIds');
});

it('renders page inline inputs only for explicitly editable table rows the user can save', function () {
    $fixture = EntryModel::factory()
        ->withField('inlineText', PlainText::class, value: 'Before save')
        ->createElementWithFields();
    $entry = $fixture->element;
    $attribute = 'field:'.$fixture->field('inlineText')->uid;
    $url = route('craft.cp.content.index', [
        'page' => 'entries',
        'viewMode' => 'table',
        'columns' => [$attribute],
    ]);

    get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.id', $entry->id)
            ->where('data.0.inlineEditable', true)
            ->missing('data.0.inlineInputHtml')
        );

    get("{$url}&editable=1")->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.id', $entry->id)
            ->where("data.0.inlineInputHtml.{$attribute}", function (string $html) use ($entry): bool {
                $payload = json_decode(
                    new Crawler($html)->filter('craft-inline-attribute-ui')->attr('data-payload'),
                    true,
                    flags: JSON_THROW_ON_ERROR,
                );

                return $payload['scope'] === ['inline', "element-{$entry->id}", 'fields']
                    && $payload['nodes'][0]['control']['path'] === [
                        'inline',
                        "element-{$entry->id}",
                        'fields',
                        'inlineText',
                    ];
            })
        );

    get(route('craft.cp.content.index', [
        'page' => 'entries',
        'viewMode' => 'cards',
        'editable' => true,
    ]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.id', $entry->id)
            ->missing('data.0.inlineEditable')
            ->missing('data.0.inlineInputHtml')
        );

    Gate::before(fn ($user, string $ability): ?bool => $ability === 'save' ? false : null);

    get("{$url}&editable=1")->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.id', $entry->id)
            ->missing('data.0.inlineEditable')
            ->missing('data.0.inlineInputHtml')
        );
});

it('namespaces inline input HTML from listeners where the index saves it', function () {
    $entry = EntryModel::factory()->createElement(['slug' => 'before']);

    Event::listen(function (ElementInlineAttributeInputHtmlResolving $event): void {
        if ($event->attribute === 'slug') {
            $event->html = '<input name="slug" id="slug">';
        }
    });

    get(route('craft.cp.content.index', [
        'page' => 'entries',
        'viewMode' => 'table',
        'columns' => ['slug'],
        'editable' => true,
    ]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.id', $entry->id)
            ->where('data.0.inlineInputHtml.slug', fn (string $html): bool => new Crawler($html)->filter('input')->attr('name') === "inline[element-{$entry->id}][slug]")
        );
});

it('selects fit for index tiles and inline cards', function (string $viewMode, string $key, string $mode, int $size) {
    $entry = EntryModel::factory()->withField('thumbnail', ModeThumbnailField::class, value: $mode)
        ->createElementWithFields()->element;
    $layout = $entry->getFieldLayout();
    $layout->thumbSources = ['layoutElement:'.$layout->getCustomFieldElements()[0]->uid];
    expect(Fields::saveLayout($layout))->toBeTrue();

    get("/{$this->cpTrigger}/content/entries?viewMode={$viewMode}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.id', $entry->id)
            ->where("data.0.{$key}", function (string $html) use ($mode, $size) {
                expect($html)->toContainTag('craft-thumbnail', ['mode' => $mode, 'sizes' => "calc({$size}rem/16)"]);

                return true;
            })
        );
})->with([
    'tiles' => ['thumbs', 'thumbHtml', 'fit', 120],
    'inline cards' => ['cards', 'cardThumbHtml', 'fit', 120],
]);

it('preloads the thumbnail indexes for the images that entries’ thumbnails show', function (string $viewMode, string $cardThumbStyle, int $width, array $transforms, int $expectedQueries) {
    $assetIds = createIndexThumbnailImages($width, $transforms);

    $entry = EntryModel::factory()->withField('photo', Assets::class, value: [$assetIds[0]])
        ->createElementWithFields()->element;
    $layout = $entry->getFieldLayout();
    $layout->thumbSources = ['layoutElement:'.$layout->getCustomFieldElements()[0]->uid];
    $layout->setCardThumbStyle($cardThumbStyle);
    expect(Fields::saveLayout($layout))->toBeTrue();

    foreach (array_slice($assetIds, 1) as $assetId) {
        $other = EntryModel::factory()->createElement(['sectionId' => $entry->sectionId, 'typeId' => $entry->typeId]);
        $other->setFieldValue('photo', [$assetId]);
        expect(app(Elements::class)->saveElement($other))->toBeTrue();
    }

    $queries = listenForTransformIndexSelects();

    get(route('craft.cp.content.index', ['page' => 'entries', 'viewMode' => $viewMode]), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonCount(3, 'props.data');

    expect($queries)->toHaveCount($expectedQueries)
        ->and(DB::table(Table::IMAGETRANSFORMINDEX)->count())->toBe(3 * count($transforms));
})->with([
    'table' => ['table', 'normal', 800, [[30, 30, 'fit'], [60, 60, 'fit']], 2],
    'cards with the cover style' => ['cards', 'cover', 400, [[120, 120, 'fit'], [240, 240, 'fit'], [800, 600, 'crop']], 3],
    'cards with the normal style' => ['cards', 'normal', 800, [[120, 120, 'fit'], [240, 240, 'fit']], 2],
]);

it('preloads the cropped thumbnail indexes for users’ photos', function () {
    foreach (createIndexThumbnailImages(800, [[30, 30, 'crop'], [60, 60, 'crop']]) as $photoId) {
        UserModel::factory()->create(['photoId' => $photoId]);
    }

    $queries = listenForTransformIndexSelects();

    get("/{$this->cpTrigger}/users/all?viewMode=table", ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonCount(4, 'props.data');

    expect($queries)->toHaveCount(2)
        ->and(DB::table(Table::IMAGETRANSFORMINDEX)->count())->toBe(6);
});

it('preloads the cropped thumbnail indexes for the user photos that entries’ thumbnails show', function () {
    $userIds = array_map(
        fn (int $photoId): int => UserModel::factory()->create(['photoId' => $photoId])->id,
        createIndexThumbnailImages(800, [[30, 30, 'crop'], [60, 60, 'crop']]),
    );

    $entry = EntryModel::factory()->withField('people', Users::class, value: [$userIds[0]])
        ->createElementWithFields()->element;
    $layout = $entry->getFieldLayout();
    $layout->thumbSources = ['layoutElement:'.$layout->getCustomFieldElements()[0]->uid];
    expect(Fields::saveLayout($layout))->toBeTrue();

    foreach (array_slice($userIds, 1) as $userId) {
        $other = EntryModel::factory()->createElement(['sectionId' => $entry->sectionId, 'typeId' => $entry->typeId]);
        $other->setFieldValue('people', [$userId]);
        expect(app(Elements::class)->saveElement($other))->toBeTrue();
    }

    $queries = listenForTransformIndexSelects();

    get(route('craft.cp.content.index', ['page' => 'entries', 'viewMode' => 'table']), ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonCount(3, 'props.data');

    expect($queries)->toHaveCount(2)
        ->and(DB::table(Table::IMAGETRANSFORMINDEX)->count())->toBe(6);
});

it('tells the placeholders whether the source’s entries have thumbnails', function () {
    $entry = EntryModel::factory()->withField('thumbnail', ModeThumbnailField::class, value: 'fit')
        ->createElementWithFields()->element;
    $url = "/{$this->cpTrigger}/content/entries?viewMode=table";

    get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('cardThumbs', null));

    $layout = $entry->getFieldLayout();
    $layout->thumbSources = ['layoutElement:'.$layout->getCustomFieldElements()[0]->uid];
    $layout->cardThumbAlignment = 'start';
    expect(Fields::saveLayout($layout))->toBeTrue();

    get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('cardThumbs', ['style' => 'normal', 'alignment' => 'start'])
        );
});

it('includes public URLs and only authorized edit URLs in every index view mode', function (string $viewMode, bool $canView) {
    $section = Section::factory()->create();
    $section->siteSettings()->update([
        'hasUrls' => true,
        'uriFormat' => 'news/{slug}',
    ]);
    SectionsFacade::refreshSections();
    $entry = EntryModel::factory()->forSection($section)->createElement([
        'title' => 'Public entry',
        'slug' => 'public-entry',
    ]);

    if (! $canView) {
        Gate::before(fn (CraftUser $user, string $ability, array $arguments): ?bool => $ability === 'view' && ($arguments[0]->id ?? null) === $entry->id ? false : null);
    }

    get(route('craft.cp.content.index', [
        'page' => 'entries',
        'viewMode' => $viewMode,
        'sort' => [['field' => 'title', 'direction' => 'asc']],
    ]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.id', $entry->id)
            ->where('data.0.cpEditUrl', fn (?string $url): bool => $canView
                ? $url !== null && Url::removeParam($url, 'returnUrl') === $entry->getCpEditUrl()
                : $url === null)
            ->where('data.0.viewUrl', 'https://localhost/'.$entry->uri)
            // The title, card, or thumbnail links to the edit page only for someone who may view it.
            ->where('data.0', fn ($row): bool => collect(Arr::dot($row))->contains(
                fn ($value): bool => is_string($value) && str_contains($value, parse_url($entry->getCpEditUrl(), PHP_URL_PATH)),
            ) === $canView)
        );
})->with([
    'authorized table' => ['table', true],
    'authorized cards' => ['cards', true],
    'authorized thumbnails' => ['thumbs', true],
    'unauthorized table' => ['table', false],
    'unauthorized cards' => ['cards', false],
    'unauthorized thumbnails' => ['thumbs', false],
]);

it('returns an Inertia response with elements and pagination', function () {
    EntryModel::factory()->count(3)->create();

    get("/{$this->cpTrigger}/content/entries?viewMode=table")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('content/Index')
            ->has('data')
            ->has('pagination')
            ->has('sort')
            ->has('sources')
        );
});

it('leaves the rows out of a page load that names no view mode until they are requested', function () {
    EntryModel::factory()->count(2)->create();

    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('content/Index')
            ->has('sources')
            ->where('cardThumbs', null)
            ->missing('data')
            ->missing('pagination')
            ->missing('structure')
        );

    get("/{$this->cpTrigger}/content/entries", [
        'X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => 'content/Index',
        'X-Inertia-Partial-Data' => 'data,pagination',
    ])
        ->assertOk()
        ->assertJsonCount(2, 'props.data')
        ->assertJsonPath('props.pagination.total', 2);
});

it('renders a page load that names no view mode for the view state the browser pushed this session', function (array $sourceState, array $expectedQuery, array $requestQuery = []) {
    EntryModel::factory()->count(2)->create();
    $this->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));

    postJson(action(ElementIndexViewStateController::class), [
        'states' => ['elementindex.'.EntryElement::class.'.index' => ['sources' => ['*' => $sourceState]]],
        'all' => true,
    ])->assertNoContent();

    $response = get("/{$this->cpTrigger}/content/entries".($requestQuery !== [] ? '?'.http_build_query($requestQuery) : ''))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('data', 2)
            ->where('viewState.mode', $expectedQuery['viewMode'])
            ->where('pagination.per_page', (int) ($expectedQuery['per_page'] ?? 50))
            ->where('sessionViewStateParams', array_keys(array_diff_key($expectedQuery, $requestQuery)))
        );
    parse_str((string) parse_url($response->viewData('page')['url'], PHP_URL_QUERY), $query);

    expect($query)->toEqual($expectedQuery);
})->with([
    'saved settings' => [
        [
            'mode' => 'cards',
            'thumbSizes' => ['table' => 'lg'],
            'visible' => ['postDate'],
            'sort' => [['field' => 'score', 'direction' => 'desc'], ['field' => 'title', 'direction' => 'desc']],
            'pageSize' => 7,
        ],
        [
            'viewMode' => 'cards',
            'columns' => ['postDate'],
            'sort' => [['field' => 'title', 'direction' => 'desc']],
            'per_page' => '7',
        ],
    ],
    'a mode the source does not offer' => [
        ['mode' => 'structure', 'thumbSizes' => ['table' => 'lg', 'thumbs' => 'xl']],
        ['viewMode' => 'table', 'thumbSize' => 'lg'],
    ],
    'nothing saved for the source' => [
        [],
        ['viewMode' => 'table'],
    ],
    'params the URL names' => [
        ['mode' => 'cards', 'pageSize' => 7],
        ['per_page' => '25', 'viewMode' => 'cards'],
        ['per_page' => '25'],
    ],
]);

it('waits for every view state before rendering page loads for them', function () {
    $this->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));

    postJson(action(ElementIndexViewStateController::class), [
        'states' => ['elementindex.'.EntryElement::class.'.index' => ['sources' => ['*' => ['mode' => 'cards']]]],
    ])->assertNoContent();

    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('craft.currentUser.elementIndexViewStatesSynced', false)
            ->missing('data')
        );
});

it('keeps rendering page loads for the view states for as long as the session is active', function () {
    EntryModel::factory()->count(2)->create();
    $this->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $lifetime = (int) config('session.lifetime');

    postJson(action(ElementIndexViewStateController::class), [
        'states' => ['elementindex.'.EntryElement::class.'.index' => ['sources' => ['*' => ['mode' => 'cards']]]],
        'all' => true,
    ])->assertNoContent();
    postJson(action(ElementIndexViewStateController::class), [
        'states' => ['elementindex.'.User::class.'.index' => ['sources' => ['*' => ['mode' => 'cards']]]],
    ])->assertNoContent();

    $this->travel($lifetime - 1)->minutes();
    get("/{$this->cpTrigger}/content/entries")->assertOk();
    $this->travel($lifetime - 1)->minutes();

    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('craft.currentUser.elementIndexViewStatesSynced', true)
            ->where('viewState.mode', 'cards')
            ->has('data', 2)
        );

    // A push renews every view state too.
    $this->travel($lifetime - 1)->minutes();
    postJson(action(ElementIndexViewStateController::class), [
        'states' => ['elementindex.'.EntryElement::class.'.index' => ['sources' => ['*' => ['mode' => 'table']]]],
    ])->assertNoContent();
    $this->travel($lifetime - 1)->minutes();

    // An index not visited in that time keeps its view state.
    Edition::set(Edition::Pro);
    get("/{$this->cpTrigger}/users/all")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('viewState.mode', 'cards'));
});

it('includes the active source exporters in the page payload', function () {
    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('exporters', fn ($exporters) => collect($exporters)->contains(
                fn (array $exporter): bool => $exporter['type'] === Raw::class
                    && $exporter['name'] === 'Raw data (fastest)'
                    && $exporter['formattable'] === true,
            ))
        );
});

it('includes saved unpublished drafts in entry indexes', function () {
    $draft = saveUnpublishedEntryDraft(EntryModel::factory()->createElement());

    get("/{$this->cpTrigger}/content/entries?viewMode=table")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data', fn ($entries) => collect($entries)->contains('id', $draft->id))
        );
});

it('paginates elements via query params', function () {
    EntryModel::factory()->count(5)->create();

    get("/{$this->cpTrigger}/content/entries?".http_build_query(['per_page' => 2, 'page' => 1, 'viewMode' => 'table']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('content/Index')
            ->where('pagination.per_page', 2)
            ->where('pagination.total', 5)
            ->where('pagination.current_page', 1)
        );
});

it('returns page ranges and links without loading entries when only pagination is requested', function () {
    EntryModel::factory()->count(3)->create();

    $entries = [];
    Event::listen(function (ElementHydrated $event) use (&$entries): void {
        if ($event->element instanceof EntryElement) {
            $entries[] = $event->element->id;
        }
    });

    $page = Cms::config()->routing->getPageTriggerParam();
    $url = route('craft.cp.content.index', ['page' => 'entries', 'per_page' => 2]);
    $headers = [
        'X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => 'content/Index',
        'X-Inertia-Partial-Data' => 'pagination',
    ];

    get($url, $headers)
        ->assertOk()
        ->assertJsonPath('props.pagination.total', 3)
        ->assertJsonPath('props.pagination.from', 1)
        ->assertJsonPath('props.pagination.to', 2)
        ->assertJsonPath('props.pagination.next_page_url', "$url&$page=2")
        ->assertJsonMissingPath('props.data');

    get("$url&$page=99", $headers)
        ->assertOk()
        ->assertJsonPath('props.pagination.current_page', 2)
        ->assertJsonPath('props.pagination.from', 3)
        ->assertJsonPath('props.pagination.to', 3)
        ->assertJsonPath('props.pagination.prev_page_url', "$url&$page=1")
        ->assertJsonPath('props.pagination.next_page_url', null);

    get("$url&status=trashed", $headers)
        ->assertOk()
        ->assertJsonPath('props.pagination.total', 0)
        ->assertJsonPath('props.pagination.from', null)
        ->assertJsonPath('props.pagination.to', null);

    expect($entries)->toBeEmpty();
});

it('only resolves the source layouts when a partial reload needs field metadata', function () {
    $fixture = EntryModel::factory()
        ->withField('director', PlainText::class, value: 'Bong')
        ->createElementWithFields();
    $column = 'field:'.$fixture->field('director')->uid;
    $layoutsResolved = false;
    Event::listen(function (ElementFieldLayoutsResolving $event) use (&$layoutsResolved): void {
        if ($event->elementType === EntryElement::class && $event->source === '*') {
            $layoutsResolved = true;
        }
    });

    $url = route('craft.cp.content.index', ['page' => 'entries']);
    $headers = [
        'X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => 'content/Index',
        'X-Inertia-Partial-Data' => 'data,viewState',
    ];
    get($url, $headers)->assertOk()
        ->assertJsonPath('props.data.0.id', $fixture->element->id)
        ->assertJsonStructure(['props' => ['data' => [['postDate']]]]);
    expect($layoutsResolved)->toBeFalse();

    get($url.'?'.http_build_query(['columns' => ['id', $column]]), $headers)->assertOk()
        ->assertJsonPath('props.viewState.tableColumns', ['id', $column])
        ->assertJsonPath("props.data.0.$column", 'Bong');
    expect($layoutsResolved)->toBeTrue();
});

it('selects identity presence with users without separate lookups when rendering entry pages', function (bool $showAuthors) {
    $section = Section::factory()->create();
    $type = EntryType::factory()->create();
    $authors = UserModel::factory()->count(4)->active()->create();

    foreach ([0, 1, 2, 0, 3] as $index => $authorIndex) {
        EntryModel::factory()->forSection($section)->forEntryType($type)
            ->title("Article $index")
            ->create()
            ->authors()->attach($authors[$authorIndex]->id, ['sortOrder' => 1]);
    }

    DB::enableQueryLog();

    get(route('craft.cp.content.index', [
        'page' => 'entries',
        'sectionHandle' => $section->handle,
        'columns' => [$showAuthors ? 'authors' : 'id'],
        'sort' => [['field' => 'title', 'direction' => 'asc']],
        'per_page' => 4,
    ]), [
        'X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => 'content/Index',
        'X-Inertia-Partial-Data' => 'data,pagination',
    ])
        ->assertOk()
        ->assertJsonCount(4, 'props.data');

    $queries = array_values(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], Table::SSO_IDENTITIES)));
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($queries[0]['query'])->toContain('hasSsoIdentity');

    if ($showAuthors) {
        expect($queries[0]['bindings'])->toEqualCanonicalizing($authors->take(3)->modelKeys());
    }
})->with(['visible authors' => true, 'hidden authors' => false]);

it('accepts sort parameters', function () {
    EntryModel::factory()->createElement(['title' => 'Zebra']);
    EntryModel::factory()->createElement(['title' => 'Apple']);

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'sort' => [['field' => 'title', 'direction' => 'asc']],
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('sort.0.field', 'title')
            ->where('sort.0.direction', 'asc')
        );
});

it('defaults to the source’s defaultSort', function () {
    EntryModel::factory()->create();

    // The "All entries" (`*`) source declares `defaultSort: ['postDate', 'desc']`.
    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('sort.0.field', 'postDate')
            ->where('sort.0.direction', 'desc')
        );
});

it('sorts by a custom field in the requested direction', function () {
    $fixture = EntryModel::factory()
        ->withField('director', PlainText::class, value: 'Bong')
        ->createElementWithFields();
    $ids = ['Bong' => $fixture->element->id];

    foreach (['Altman', 'Coppola'] as $director) {
        $entry = EntryModel::factory()
            ->state(['sectionId' => $fixture->element->sectionId, 'typeId' => $fixture->element->typeId])
            ->createElement();
        $entry->setFieldValue('director', $director);
        app(Elements::class)->saveElement($entry);
        $ids[$director] = $entry->id;
    }

    $sortedIds = fn (string $direction) => collect(
        get(route('craft.cp.content.index', [
            'page' => 'entries',
            'viewMode' => 'table',
            'sort' => [['field' => 'field:'.$fixture->field('director')->uid, 'direction' => $direction]],
        ]))->assertOk()->viewData('page')['props']['data'],
    )->pluck('id')->all();

    expect($sortedIds('asc'))->toBe([$ids['Altman'], $ids['Bong'], $ids['Coppola']])
        ->and($sortedIds('desc'))->toBe([$ids['Coppola'], $ids['Bong'], $ids['Altman']]);
});

it('clamps per_page to minimum of 1', function () {
    EntryModel::factory()->create();

    get("/{$this->cpTrigger}/content/entries?per_page=0&viewMode=table")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('pagination.per_page', 1)
        );
});

it('scopes the list to the current page or explicitly selected source', function (string $indexPage, ?string $source, int $total) {
    $a = Section::factory()->create(['type' => SectionType::Channel]);
    $b = Section::factory()->create(['type' => SectionType::Channel]);

    EntryModel::factory()->forSection($a)->create();
    EntryModel::factory()->forSection($b)->count(3)->create();

    app(ProjectConfig::class)->set(ProjectConfig::PATH_ELEMENT_SOURCES.'.'.EntryElement::class, [
        ['type' => ElementSources::TYPE_NATIVE, 'key' => '*', 'page' => 'First'],
        ['type' => ElementSources::TYPE_NATIVE, 'key' => "section:$a->uid", 'page' => 'First'],
        ['type' => ElementSources::TYPE_NATIVE, 'key' => "section:$b->uid", 'page' => 'Second'],
    ]);

    get("/{$this->cpTrigger}/content/$indexPage?".http_build_query([
        'source' => $source === 'first' ? "section:$a->uid" : $source,
        'viewMode' => 'cards',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('pagination.total', $total)
            ->has('data', $total)
            ->where('source.key', $source === 'first' ? "section:$a->uid" : "section:$b->uid")
        );
})->with([
    'explicit' => ['first', 'first', 1],
    'second page fallback' => ['second', 'missing', 3],
    'explicit outside page' => ['second', 'first', 1],
]);

it('sends a page that names no source to the source it shows', function () {
    $a = Section::factory()->create(['type' => SectionType::Channel]);
    $b = Section::factory()->create(['type' => SectionType::Channel]);

    app(ProjectConfig::class)->set(ProjectConfig::PATH_ELEMENT_SOURCES.'.'.EntryElement::class, [
        ['type' => ElementSources::TYPE_NATIVE, 'key' => '*', 'page' => 'First'],
        ['type' => ElementSources::TYPE_NATIVE, 'key' => "section:$a->uid", 'page' => 'First'],
        ['type' => ElementSources::TYPE_HEADING, 'key' => 'heading:1', 'heading' => 'Channels', 'page' => 'Second'],
        ['type' => ElementSources::TYPE_NATIVE, 'key' => "section:$b->uid", 'page' => 'Second'],
    ]);

    // The nav links the section by its own path, so landing there highlights
    // it rather than the page's item. The heading before it isn't a source.
    get("/{$this->cpTrigger}/content/second?viewMode=cards")
        ->assertRedirectContains("/{$this->cpTrigger}/content/second/{$b->handle}?viewMode=cards");

    // “All entries” shares the page's own URL, so there's nowhere to go.
    get("/{$this->cpTrigger}/content/first")->assertOk();
});

it('sends a page with no source the user can open to the first page', function (?string $pageName, string $pageSlug, array $missingSlugs) {
    $section = Section::factory()->create(['type' => SectionType::Channel]);

    if ($pageName !== null) {
        app(ProjectConfig::class)->set(ProjectConfig::PATH_ELEMENT_SOURCES.'.'.EntryElement::class, [
            ['type' => ElementSources::TYPE_NATIVE, 'key' => '*', 'page' => $pageName],
            ['type' => ElementSources::TYPE_NATIVE, 'key' => "section:$section->uid", 'page' => $pageName],
            ['type' => ElementSources::TYPE_HEADING, 'key' => 'heading:1', 'heading' => 'Channels', 'page' => 'Second'],
        ]);
    }

    get("/{$this->cpTrigger}/content/$pageSlug")->assertOk();

    foreach ($missingSlugs as $missingSlug) {
        get("/{$this->cpTrigger}/content/$missingSlug?search=foo")->assertRedirect(cp_url("content/$pageSlug").'?search=foo');
        get("/{$this->cpTrigger}/content/$missingSlug/{$section->handle}?search=foo")->assertRedirect(cp_url("content/$pageSlug/{$section->handle}").'?search=foo');
    }
})->with([
    'no pages' => [null, 'entries', ['nope']],
    'named page' => ['First', 'first', ['nope', 'entries', 'second']],
    'numeric page' => ['2026', '2026', ['nope', 'entries', 'second']],
]);

it('sends a page to the source it shows, whatever its name', function (string $name) {
    $section = Section::factory()->create(['type' => SectionType::Channel]);

    app(ProjectConfig::class)->set(ProjectConfig::PATH_ELEMENT_SOURCES.'.'.EntryElement::class, [
        ['type' => ElementSources::TYPE_NATIVE, 'key' => "section:$section->uid", 'page' => $name],
        ['type' => ElementSources::TYPE_NATIVE, 'key' => '*', 'page' => 'Other'],
    ]);

    $pageUrl = get("/{$this->cpTrigger}/content")->assertRedirect()->headers->get('Location');

    get(encodeUrl($pageUrl))->assertRedirectContains("/{$section->handle}");
})->with([
    'non-Latin' => ['Αναρτήσεις'],
    'accented' => ['Événements'],
    'at sign' => ['Q @ A'],
]);

it('shows a non-Latin page whose first source shares its URL', function () {
    app(ProjectConfig::class)->set(ProjectConfig::PATH_ELEMENT_SOURCES.'.'.EntryElement::class, [
        ['type' => ElementSources::TYPE_NATIVE, 'key' => '*', 'page' => 'Αναρτήσεις'],
    ]);

    get(encodeUrl("/{$this->cpTrigger}/content/αναρτήσεις"))->assertOk();
});

/**
 * Percent-encodes a URL's non-ASCII characters, as browsers do before requesting it.
 */
function encodeUrl(string $url): string
{
    return (string) preg_replace_callback('/[^\x21-\x7e]+/', fn (array $match): string => rawurlencode($match[0]), $url);
}

/**
 * Decrypts the `returnUrl` param an index added to an element's edit URL.
 */
function editReturnUrl(string $editUrl): ?string
{
    parse_str((string) parse_url(html_entity_decode($editUrl), PHP_URL_QUERY), $query);

    return isset($query['returnUrl']) ? Crypt::decrypt($query['returnUrl']) : null;
}

it('sends the editor back to the source it was opened from', function (Closure $source) {
    $section = Section::factory()->create();
    $entry = EntryModel::factory()->forSection($section)->createElement(['title' => 'Hello']);
    [$path, $query] = $source($section);
    $indexUrl = url("/{$this->cpTrigger}/{$path}").($query ? '?'.http_build_query($query) : '');

    get($indexUrl)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.id', $entry->id)
            ->where('data.0.cpEditUrl', fn (string $url): bool => editReturnUrl($url) === $indexUrl)
            ->where('data.0.title', fn (string $html): bool => preg_match('/<CpLink class="label-link" href="([^"]+)"/', $html, $match) === 1
                && editReturnUrl($match[1]) === $indexUrl)
        );
})->with([
    'section' => fn (Section $section): array => ["content/entries/{$section->handle}", ['viewMode' => 'table']],
    'custom source' => function () {
        app(ElementSources::class)->saveSources(EntryElement::class, [
            ['type' => ElementSources::TYPE_NATIVE, 'key' => '*'],
            [
                'type' => ElementSources::TYPE_CUSTOM,
                'key' => 'custom:mine',
                'label' => 'Mine',
                'condition' => EntryElement::createCondition()->getConfig(),
            ],
        ]);

        return ['content/entries', ['source' => 'custom:mine', 'viewMode' => 'table']];
    },
]);

it('orders a structure source by its structure rather than a literal column', function () {
    $structure = Structure::factory()->create();
    $section = Section::factory()->create([
        'type' => SectionType::Structure,
        'structureId' => $structure->id,
    ]);

    $a = EntryModel::factory()->forSection($section)->create();
    $b = EntryModel::factory()->forSection($section)->create();
    $c = EntryModel::factory()->forSection($section)->create();

    foreach ([$c, $a, $b] as $entry) {
        Structures::appendToRoot($structure->id, EntryElement::find()->id($entry->id)->one());
    }

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'viewMode' => 'cards',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('source.structureId', $structure->id)
            ->where('sort.0.field', 'structure')
            ->where('structure.id', $structure->id)
            ->where('viewModes', fn ($modes) => collect($modes)->contains(
                fn (array $mode): bool => $mode['mode'] === 'structure' && $mode['structuresOnly'] === true,
            ))
            ->where('sortOptions', fn ($options) => collect($options)->contains(
                fn (array $option): bool => $option === [
                    'label' => 'Structure',
                    'value' => 'structure',
                    'defaultDir' => 'asc',
                ],
            ))
            ->where('pagination.total', 3)
            ->where('data.0.id', $c->id)
            ->where('data.1.id', $a->id)
            ->where('data.2.id', $b->id)
        );
});

it('emits a level and descendant flag per row in structure mode', function () {
    $structure = Structure::factory()->create();
    $section = Section::factory()->create([
        'type' => SectionType::Structure,
        'structureId' => $structure->id,
    ]);

    $parent = EntryModel::factory()->forSection($section)->create();
    $child = EntryModel::factory()->forSection($section)->create();

    $parentElement = EntryElement::find()->id($parent->id)->one();
    Structures::appendToRoot($structure->id, $parentElement);
    Structures::append($structure->id, EntryElement::find()->id($child->id)->one(), $parentElement);

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'viewMode' => 'structure',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.id', $parent->id)
            ->where('data.0.level', 1)
            ->where('data.0.hasDescendants', true)
            ->where('data.1.id', $child->id)
            ->where('data.1.level', 2)
            ->where('data.1.hasDescendants', false)
            ->where('data.0.siteId', $parentElement->siteId)
            ->where('data.0.label', $parentElement->getUiLabel())
            ->where('structure.maxLevels', null)
        );
});

it('renders the ancestors and drafts columns in structure mode as in table mode', function (string $viewMode) {
    $structure = Structure::factory()->create();
    $section = Section::factory()->create([
        'type' => SectionType::Structure,
        'structureId' => $structure->id,
    ]);

    $parent = EntryModel::factory()->forSection($section)->title('Ancestor entry')->create();
    $child = EntryModel::factory()->forSection($section)->create();

    $parentElement = EntryElement::find()->id($parent->id)->one();
    $childElement = EntryElement::find()->id($child->id)->one();
    Structures::appendToRoot($structure->id, $parentElement);
    Structures::append($structure->id, $childElement, $parentElement);
    app(Drafts::class)->createDraft($childElement, auth()->id(), 'Pending rework');

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'viewMode' => $viewMode,
        'sort' => [['field' => 'structure', 'direction' => 'asc']],
        'columns' => ['ancestors', 'drafts'],
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.1.id', $child->id)
            ->where('data.1.ancestors', fn (string $html): bool => str_contains($html, 'Ancestor entry'))
            ->where('data.1.drafts', fn (string $html): bool => str_contains($html, 'Pending rework'))
        );
})->with(['structure', 'table']);

it('sends a plain-text label for every row in flat table mode', function () {
    $entry = EntryModel::factory()->createElement(['title' => 'Homepage']);

    get("/{$this->cpTrigger}/content/entries?viewMode=table")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.label', $entry->getUiLabel())
        );
});

it('renders title chips at the requested thumbnail size, in a chip size to suit', function (?string $thumbSize, ?string $expectedThumbSize, string $expectedSize) {
    EntryModel::factory()->createElement(['title' => 'Homepage']);

    get(route('craft.cp.content.index', array_filter([
        'page' => 'entries',
        'viewMode' => 'table',
        'thumbSize' => $thumbSize,
    ])))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.title', function (string $html) use ($expectedThumbSize, $expectedSize) {
                $chip = new Crawler($html)->filter('craft-chip');
                expect([$chip->attr('thumb-size'), $chip->attr('size')])->toBe([$expectedThumbSize, $expectedSize]);

                return true;
            })
        );
})->with([
    'default' => [null, 'sm', 'small'],
    'md' => ['md', 'md', 'medium'],
    'lg' => ['lg', 'lg', 'large'],
    // Table rows stop at a card's thumbnail size.
    'xl' => ['xl', 'sm', 'small'],
    'unknown' => ['huge', 'sm', 'small'],
]);

it('renders tile thumbnails at the requested size', function (?string $thumbSize, int $size) {
    $entry = EntryModel::factory()->withField('thumbnail', ModeThumbnailField::class, value: 'fit')
        ->createElementWithFields()->element;
    $layout = $entry->getFieldLayout();
    $layout->thumbSources = ['layoutElement:'.$layout->getCustomFieldElements()[0]->uid];
    expect(Fields::saveLayout($layout))->toBeTrue();

    get(route('craft.cp.content.index', array_filter([
        'page' => 'entries',
        'viewMode' => 'thumbs',
        'thumbSize' => $thumbSize,
    ])))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.thumbHtml', function (string $html) use ($size) {
                expect($html)->toContainTag('craft-thumbnail', ['sizes' => "calc({$size}rem/16)"]);

                return true;
            })
        );
})->with([
    'default' => [null, 120],
    'sm' => ['sm', 26],
    '2xl' => ['2xl', 240],
]);

it('sends a plain-text label alongside the card HTML in cards view mode', function () {
    $entry = EntryModel::factory()->createElement(['title' => 'Homepage']);

    get("/{$this->cpTrigger}/content/entries?viewMode=cards")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.label', $entry->getUiLabel())
        );
});

it('sends the Untitled fallback text when an entry has no title', function () {
    $type = EntryType::factory()->create(['hasTitleField' => false]);
    $entry = EntryModel::factory()->forEntryType($type)->createElement(['title' => '']);

    get("/{$this->cpTrigger}/content/entries?viewMode=table")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.label', $entry->getUiLabel())
            ->where('data.0.label', fn (string $label): bool => str_contains($label, 'Untitled'))
        );
});

it('authorizes structure moves once the structure index has loaded', function () {
    $structure = Structure::factory()->create();
    $section = Section::factory()->create([
        'type' => SectionType::Structure,
        'structureId' => $structure->id,
    ]);

    $a = EntryModel::factory()->forSection($section)->create();
    $b = EntryModel::factory()->forSection($section)->create();

    foreach ([$a, $b] as $entry) {
        Structures::appendToRoot($structure->id, EntryElement::find()->id($entry->id)->one());
    }

    $moveRequest = [
        'structureId' => $structure->id,
        'elementId' => $a->id,
        'siteId' => Sites::getPrimarySite()->id,
        'prevId' => $b->id,
    ];

    postJson(action([StructuresController::class, 'moveElement']), $moveRequest)->assertForbidden();

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'viewMode' => 'structure',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('structure.editable', true));

    postJson(action([StructuresController::class, 'moveElement']), $moveRequest)->assertOk();

    expect(EntryElement::find()->structureId($structure->id)->orderBy('lft')->ids())
        ->toBe([$b->id, $a->id]);
});

it('drops the toggle from a parent once its visible children are gone', function (bool $collapsed) {
    $structure = Structure::factory()->create();
    $section = Section::factory()->create([
        'type' => SectionType::Structure,
        'structureId' => $structure->id,
    ]);

    [$parent, $child, $disabled] = EntryModel::factory()->forSection($section)->count(3)->create()->all();
    $find = fn (EntryModel $entry): ElementInterface|array|null => EntryElement::find()->id($entry->id)->status(null)->one();

    Structures::appendToRoot($structure->id, $find($parent));
    Structures::append($structure->id, $find($child), $find($parent));
    Structures::append($structure->id, $find($disabled), $find($parent));

    // The disabled child keeps the parent's nested-set bounds wide while the
    // index filters it out, and moving the last visible child out leaves the
    // parent with nothing to expand.
    $disabled->element->update(['enabled' => false]);
    Structures::moveAfter($structure->id, $find($child), $find($parent));

    $bounds = DB::table(Table::STRUCTUREELEMENTS)->where('elementId', $parent->id)->first();
    expect($bounds->rgt - $bounds->lft)->toBeGreaterThan(1);

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'status' => 'enabled',
        'viewMode' => 'structure',
        'collapsedElementIds' => $collapsed ? [$parent->id] : [],
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.id', $parent->id)
            ->where('data.0.hasDescendants', false)
        );
})->with(['expanded' => false, 'collapsed' => true]);

it('keeps the toggle on a collapsed parent with visible children', function () {
    $structure = Structure::factory()->create();
    $section = Section::factory()->create([
        'type' => SectionType::Structure,
        'structureId' => $structure->id,
    ]);

    [$parent, $child] = EntryModel::factory()->forSection($section)->count(2)->create()->all();
    $parentElement = EntryElement::find()->id($parent->id)->one();

    Structures::appendToRoot($structure->id, $parentElement);
    Structures::append($structure->id, EntryElement::find()->id($child->id)->one(), $parentElement);

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'viewMode' => 'structure',
        'collapsedElementIds' => [$parent->id],
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->count('data', 1)
            ->where('data.0.hasDescendants', true)
        );
});

it('excludes the descendants of collapsed elements in structure mode', function () {
    $structure = Structure::factory()->create();
    $section = Section::factory()->create([
        'type' => SectionType::Structure,
        'structureId' => $structure->id,
    ]);

    $parent = EntryModel::factory()->forSection($section)->create();
    $child = EntryModel::factory()->forSection($section)->create();

    $parentElement = EntryElement::find()->id($parent->id)->one();
    Structures::appendToRoot($structure->id, $parentElement);
    Structures::append($structure->id, EntryElement::find()->id($child->id)->one(), $parentElement);

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'viewMode' => 'structure',
        'collapsedElementIds' => [$parent->id],
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->count('data', 1)
            ->where('data.0.id', $parent->id)
            ->where('pagination.total', 1)
        );
});

it('keeps a flat table unfiltered when collapsed ids are sent outside structure mode', function () {
    $structure = Structure::factory()->create();
    $section = Section::factory()->create([
        'type' => SectionType::Structure,
        'structureId' => $structure->id,
    ]);

    $parent = EntryModel::factory()->forSection($section)->create();
    $child = EntryModel::factory()->forSection($section)->create();

    $parentElement = EntryElement::find()->id($parent->id)->one();
    Structures::appendToRoot($structure->id, $parentElement);
    Structures::append($structure->id, EntryElement::find()->id($child->id)->one(), $parentElement);

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'viewMode' => 'cards',
        'collapsedElementIds' => [$parent->id],
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('pagination.total', 2)
        );
});

it('shows disabled entries by default, matching Craft 5 status handling', function () {
    // The index must default to *all* statuses (Craft 5 seeds
    // baseCriteria.status = null on every load), so a disabled entry still
    // shows up — otherwise a disabled Single vanishes from its source.
    $section = Section::factory()->create(['type' => SectionType::Channel]);

    $entry = EntryModel::factory()->forSection($section)->create();
    // Globally disable the element (elements.enabled = false) while leaving the
    // per-site row enabled — the exact shape of a disabled Single.
    $entry->element->update(['enabled' => false]);

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'viewMode' => 'cards',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('pagination.total', 1)
        );
});

it('narrows to a specific status when one is requested', function () {
    $section = Section::factory()->create(['type' => SectionType::Channel]);

    EntryModel::factory()->forSection($section)->create();
    $disabled = EntryModel::factory()->forSection($section)->create();
    $disabled->element->update(['enabled' => false]);

    // Explicitly asking for enabled entries must exclude the disabled one.
    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'status' => 'enabled',
        'viewMode' => 'cards',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('pagination.total', 1)
        );
});

it('leaves unpublished drafts out of a specific status', function () {
    $section = Section::factory()->create(['type' => SectionType::Channel]);
    $entry = EntryModel::factory()->forSection($section)->createElement();
    saveUnpublishedEntryDraft($entry);

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'status' => 'enabled',
        'viewMode' => 'table',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('pagination.total', 1)
            ->where('data.0.id', $entry->id)
        );
});

it('lists trashed entries, unlinked, with only Restore and Delete permanently on offer', function () {
    $section = Section::factory()->create(['type' => SectionType::Channel]);
    EntryModel::factory()->forSection($section)->create();
    $trashed = EntryModel::factory()->forSection($section)->createElement();
    app(Elements::class)->deleteElement($trashed);

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'status' => 'trashed',
        'viewMode' => 'table',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('statusOptions', fn ($options): bool => collect($options)->pluck('value')->take(-2)->values()->all() === ['drafts', 'trashed'])
            ->where('statusMenuValue', 'trashed')
            ->where('status', '')
            ->where('trashed', true)
            ->where('pagination.total', 1)
            ->where('data.0.id', $trashed->id)
            ->where('data.0.cpEditUrl', null)
            ->where('actions', fn ($actions): bool => collect($actions)->pluck('label')->all() === ['Restore', 'Delete permanently'])
        );
});

it('lists drafts of published entries when Drafts is selected', function () {
    $section = Section::factory()->create(['type' => SectionType::Channel]);
    $entry = EntryModel::factory()->forSection($section)->createElement();
    $draft = app(Drafts::class)->createDraft($entry, auth()->id(), 'Rework');

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'status' => 'drafts',
        'viewMode' => 'table',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('drafts', true)
            ->where('pagination.total', 1)
            ->where('data.0.id', $draft->id)
        );
});

it('falls back from structure view while listing drafts or trashed entries', function () {
    $structure = Structure::factory()->create();
    $section = Section::factory()->create([
        'type' => SectionType::Structure,
        'structureId' => $structure->id,
    ]);
    $entry = EntryModel::factory()->forSection($section)->create();
    Structures::appendToRoot($structure->id, EntryElement::find()->id($entry->id)->one());

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
        'status' => 'drafts',
        'viewMode' => 'structure',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('viewState.mode', 'table')
            ->where('viewModes', fn ($modes) => collect($modes)->doesntContain('mode', 'structure'))
        );
});

it('shows a single that was auto-created on section save', function () {
    // Save a Single section through the service, which auto-creates its lone
    // entry via ensureSingleEntry() — the real path a single goes through.
    SectionsFacade::saveSection($section = new SectionData([
        'name' => 'About',
        'handle' => 'about',
        'type' => SectionType::Single,
        'entryTypes' => [EntryType::factory()->create()->id],
        'siteSettings' => [
            new SectionSiteSettingsData([
                'siteId' => Sites::getCurrentSite()->id,
            ]),
        ],
    ]));

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:$section->uid",
        'viewMode' => 'cards',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('pagination.total', 1)
        );
});

it('narrows results with a search term', function () {
    $section = Section::factory()->create();
    EntryModel::factory()->forSection($section)->indexed()->createElement(['title' => 'Needle entry']);
    EntryModel::factory()->forSection($section)->indexed()->createElement(['title' => 'Haystack entry']);

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'search' => 'Needle',
        'viewMode' => 'table',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('pagination.total', 1)
            ->where('search', 'Needle')
        );
});

it('clamps out-of-range page numbers to the last page', function () {
    EntryModel::factory()->count(3)->create();

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'per_page' => 2,
        Cms::config()->routing->getPageTriggerParam() => 99,
        'viewMode' => 'table',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('pagination.current_page', 2)
            ->where('pagination.last_page', 2)
            ->count('data', 1)
        );
});

it('serializes bulk action items for the active source', function () {
    $section = Section::factory()->create();
    EntryModel::factory()->forSection($section)->create();

    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('actions')
        );
});

it('offers Move to as the section picker on a section source', function () {
    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create();
    Section::factory()->withEntryTypes($entryType)->create();
    EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement();

    get(route('craft.cp.content.index', [
        'page' => 'entries',
        'sectionHandle' => $section->handle,
        'viewMode' => 'table',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data.0.capabilities.movable', true)
            ->where('actions', function ($actions) use ($section): bool {
                $move = collect($actions)->firstWhere('key', 'move-to-section');

                return $move !== null
                    && ! isset($move['disabled'])
                    && $move['selectionAttribute'] === 'movable'
                    && $move['action']['type'] === 'event'
                    && $move['action']['name'] === 'entries:move-to-section'
                    && $move['action']['detail']['currentSectionUid'] === $section->uid
                    && $move['action']['detail']['siteId'] === Sites::getPrimarySite()->id;
            })
        );
});

it('selects the source for a section-handle URL', function () {
    $section = Section::factory()->create(['handle' => 'blog']);

    get("/{$this->cpTrigger}/content/entries/blog")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('source.key', "section:{$section->uid}")
        );
});

it('renders only the default columns unless specific columns are requested', function () {
    EntryModel::factory()->create();

    // `slug` is a valid column but not among the entry defaults.
    get("/{$this->cpTrigger}/content/entries?viewMode=table")
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('data.0.title')
            ->missing('data.0.slug')
        );

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'columns' => ['slug'],
        'viewMode' => 'table',
    ]))
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('data.0.title')
            ->has('data.0.slug')
        );
});

it('ignores unknown requested columns', function () {
    EntryModel::factory()->create();

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'columns' => ['nope', 'slug'],
        'viewMode' => 'table',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('data.0.slug')
            ->missing('data.0.nope')
        );
});

it('serializes sort options with string values and default directions', function () {
    get("/{$this->cpTrigger}/content/entries")
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('sortOptions')
            ->where('sortOptions', fn ($options): bool => collect($options)->isNotEmpty()
                && collect($options)->pluck('value')->contains('title')
                && collect($options)->pluck('value')->contains('postDate')
                && collect($options)->every(
                    fn ($option): bool => is_string($option['value'])
                        && $option['value'] !== ''
                        && in_array($option['defaultDir'], ['asc', 'desc'], true)
                ))
        );
});

it('offers only the fields of the sections All entries lists', function () {
    $field = fn (string $handle) => FieldModel::factory()->create(['name' => Str::title($handle), 'handle' => $handle, 'type' => PlainText::class]);
    $layout = fn (FieldModel $field, array ...$instances) => FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $field->uid]),
        ...array_map(fn (array $config): CustomField => new CustomField(config: $config), $instances),
    ]);
    $summary = $field('summary');
    $heading = $field('heading');
    // Both sections use this field, but only Heading renames it, which gives that instance a column of its own
    $shared = $field('shared');
    $posts = Section::factory()->withEntryTypes(EntryType::factory()->withFieldLayout($layout($summary,
        ['fieldUid' => $shared->uid],
    ))->create())->create();
    Section::factory()->withEntryTypes(EntryType::factory()->withFieldLayout($layout($heading,
        ['fieldUid' => $shared->uid, 'handle' => 'privateText', 'label' => 'Private text'],
    ))->create())->create();
    // An entry type without a layout, which shouldn't take unsaved plugin layouts with it
    Section::factory()->withEntryTypes(EntryType::factory()->create())->create();
    $listenerField = $field('listener');
    $pluginLayout = FieldLayoutConfig::createFromConfig(['type' => EntryElement::class, ...$layout($field('plugin'))->make()->config]);
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    // A plugin adds a layout to All entries, and a column it makes a default
    Event::listen(function (ElementFieldLayoutsResolving $event) use ($pluginLayout): void {
        if ($event->elementType === EntryElement::class && $event->source === '*') {
            $event->fieldLayouts[] = $pluginLayout;
        }
    });
    Event::listen(function (ElementSourceTableAttributesResolving $event) use ($listenerField): void {
        $event->attributes['pluginColumn'] = ['label' => 'Plugin column'];
        $event->attributes["field:$listenerField->uid"] = ['label' => 'Listener'];
    });
    // Its column and sort option for a field that's in no layout stay too
    Event::listen(function (ElementSourceSortOptionsResolving $event) use ($listenerField): void {
        $event->sortOptions->push(['label' => 'Listener', 'orderBy' => 'elements.id', 'attribute' => "field:$listenerField->uid"]);
    });
    app(ProjectConfig::class)->set(sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCES, EntryElement::class), [
        ['type' => ElementSources::TYPE_NATIVE, 'key' => '*', 'tableAttributes' => ['pluginColumn', "field:$summary->uid", "field:$heading->uid"]],
    ]);

    actingAs(UserModel::factory()->withPermissions(['accessCp', "viewEntries:$posts->uid"])->createElement());
    // Console requests can edit every section
    new ReflectionProperty(app(), 'isRunningInConsole')->setValue(app(), false);

    $labels = fn ($options) => collect($options)->pluck('label')->intersect(['Summary', 'Heading', 'Plugin', 'Shared', 'Private text', 'Listener'])->sort()->values()->all();

    get(route('craft.cp.content.index', ['page' => 'entries']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('sortOptions', fn ($options): bool => $labels($options) === ['Listener', 'Plugin', 'Shared', 'Summary'])
            ->where('tableColumns', fn ($columns): bool => $labels($columns) === ['Listener', 'Plugin', 'Shared', 'Summary'])
            ->where('defaultTableColumns', ['pluginColumn', "field:$summary->uid"])
        );
});

it('offers a renamed field instance column on All entries when a listed section shares it', function () {
    $field = FieldModel::factory()->create(['name' => 'Shared', 'handle' => 'shared', 'type' => PlainText::class]);
    $section = fn () => Section::factory()->withEntryTypes(EntryType::factory()->withFieldLayout(FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $field->uid, 'handle' => 'sharedText', 'label' => 'Shared text']),
    ]))->create())->create();
    // The column takes its key from the unlisted section's instance, which comes first
    $section();
    $listed = $section();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    actingAs(UserModel::factory()->withPermissions(['accessCp', "viewEntries:$listed->uid"])->createElement());
    // Console requests can edit every section
    new ReflectionProperty(app(), 'isRunningInConsole')->setValue(app(), false);

    get(route('craft.cp.content.index', ['page' => 'entries']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('tableColumns', fn ($columns): bool => collect($columns)->where('label', 'Shared text')->count() === 1)
            ->where('sortOptions', fn ($options) => collect($options)->where('label', 'Shared text')->isNotEmpty())
        );
});

it('labels a field with its own name where a layout hides its label', function () {
    $field = FieldModel::factory()->create(['name' => 'Plain Text', 'handle' => 'plainText', 'type' => PlainText::class]);
    $section = fn (?string $label) => Section::factory()->withEntryTypes(EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([
            new CustomField(config: ['fieldUid' => $field->uid, 'label' => $label]),
        ]))
        ->create())->create();
    $hidden = $section('__blank__');
    $section('Summary');
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    get(route('craft.cp.content.index', ['page' => 'entries', 'sectionHandle' => $hidden->handle]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('sortOptions', fn ($options): bool => collect($options)->firstWhere('value', "field:$field->uid")['label'] === 'Plain Text')
        );

    // Its layouts label it differently, so the All entries column goes by the field's name
    get(route('craft.cp.content.index', ['page' => 'entries']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('tableColumns', fn ($columns): bool => collect($columns)->firstWhere('value', "field:$field->uid")['label'] === 'Plain Text')
        );
});

it('serializes tableColumns as a list, unpolluted by the legacy context shape', function () {
    // PrepareElementSourcesVariables puts an assoc-keyed `tableColumns` into
    // the hook context; a recursive merge with the view model's list would
    // interleave them into a JSON object and break the Vue column controls.
    EntryModel::factory()->create();

    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('tableColumns', function ($columns) {
                $columns = collect($columns)->all();

                return array_is_list($columns)
                    && collect($columns)->every(fn ($column): bool => isset($column['label'], $column['value']));
            })
        );
});

it('renders title cells as element chips carrying the CP element metadata', function () {
    // The Vue index identifies an element from the DOM by the `element` class
    // and these `data-` attributes — double-click-to-edit reads `data-cp-url`
    // and gates on `data-editable`/`data-trashed`. Only `elementChipHtml()`
    // emits them; the generic `chipHtml()` does not, and swapping back to it
    // silently breaks every element interaction on the index.
    EntryModel::factory()->createElement(['title' => 'Hello']);

    get("/{$this->cpTrigger}/content/entries?viewMode=table")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data', function ($rows) {
                $title = (string) (collect($rows)->first()['title'] ?? '');

                return preg_match('/class="[^"]*\belement\b/', $title) === 1
                    && str_contains($title, 'data-cp-url=')
                    && str_contains($title, 'data-editable');
            })
        );
});

it('links only the title chip’s label, not the whole chip', function () {
    $entry = EntryModel::factory()->createElement(['title' => 'Hello']);

    get("/{$this->cpTrigger}/content/entries?viewMode=table")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('data', function ($rows) use ($entry) {
                $title = trim((string) (collect($rows)->first()['title'] ?? ''));

                return str_starts_with($title, '<craft-chip')
                    && preg_match('/<CpLink class="label-link" href="([^"]+)" bare>/', $title, $match) === 1
                    && Url::removeParam(html_entity_decode($match[1]), 'returnUrl') === $entry->getCpEditUrl();
            })
        );
});

it('crumbs the “all entries” source by name on the bare index', function () {
    // The bare index opens on the “all entries” source, which gets a crumb of
    // its own — and, being what the index itself shows, is addressed by the
    // index's own URL rather than a `?source=*` query. A section gives the
    // page a second source, so there's a choice to name.
    Section::factory()->create();

    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->count('crumbs', 2)
            ->where('crumbs.0.label', 'Entries')
            ->where('crumbs.0.href', fn ($href): bool => str_ends_with((string) $href, "/{$this->cpTrigger}/content/entries"))
            ->where('crumbs.1.label', 'All entries')
            ->where('crumbs.1.href', null)
        );
});

it('leaves out the source crumb on a page with only one source', function () {
    $section = Section::factory()->create(['name' => 'Team', 'handle' => 'team']);
    app(ProjectConfig::class)->set(ProjectConfig::PATH_ELEMENT_SOURCES.'.'.EntryElement::class, [
        ['type' => ElementSources::TYPE_NATIVE, 'key' => '*', 'page' => 'Entries'],
        ['type' => ElementSources::TYPE_NATIVE, 'key' => "section:$section->uid", 'page' => 'Team'],
    ]);
    $entry = EntryModel::factory()->forSection($section)->createElement(['title' => 'Maria']);

    // The page crumb already names it: “Team”, not “Team › Team”.
    get("/{$this->cpTrigger}/content/team/team")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->count('crumbs', 1)
            ->where('crumbs.0.label', 'Team')
        );

    expect(array_map(fn (ActionItem|array $crumb): mixed => $crumb['label'], EntryElement::find()->id($entry->id)->one()->getCrumbs()))->toBe(['Team']);
});

it('adds an unlinked section crumb whose switcher links the section’s own index URL', function () {
    $section = Section::factory()->create(['name' => 'Blog', 'handle' => 'blog']);
    Section::factory()->create(['name' => 'News', 'handle' => 'news']);

    get("/{$this->cpTrigger}/content/entries/{$section->handle}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->count('crumbs', 2)
            ->where('crumbs.0.label', 'Entries')
            ->where('crumbs.1.label', 'Blog')
            ->where('crumbs.1.href', null)
            // The same URL Section::getCpIndexUri() hands the rest of the CP,
            // not a `?source=` query — the switcher shouldn't link a section by
            // a different URL than the sidebar and the edit screen do.
            ->where('crumbs.1.items', fn ($actions): bool => str_ends_with(
                (string) collect($actions)
                    ->flatMap(fn (array $action): array => $action['type'] === 'group' ? $action['items'] : [$action])
                    ->firstWhere('label', 'Blog')['href'],
                "/{$this->cpTrigger}/content/entries/blog",
            ))
        );
});

it('resolves the section crumb from a ?source= query too', function () {
    // How the sidebar navigates: same screen, source in the query rather than
    // the path.
    $section = Section::factory()->create(['name' => 'Blog', 'handle' => 'blog']);

    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$section->uid}",
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->count('crumbs', 2)
            ->where('crumbs.1.label', 'Blog')
        );
});

it('hangs a source switcher off the section crumb', function () {
    Section::factory()->create(['name' => 'Blog', 'handle' => 'blog']);
    Section::factory()->create(['name' => 'News', 'handle' => 'news']);

    get("/{$this->cpTrigger}/content/entries/blog")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('crumbs.1.items', function ($actions) {
                $actions = collect($actions);

                $choices = $actions->flatMap(
                    fn (array $action): array => $action['type'] === 'group' ? $action['items'] : [$action],
                );

                // Link action items, with exactly the current one flagged —
                // the shape Breadcrumbs.vue feeds to its ActionMenu.
                return $choices->pluck('label')->contains('Blog')
                    && $choices->pluck('label')->contains('News')
                    // The bare index is reachable from the menu too.
                    && $choices->pluck('label')->contains('All entries')
                    && $choices->every(fn ($action): bool => $action['type'] === 'link' && ! empty($action['href']))
                    && $choices->where('selected', true)->pluck('label')->all() === ['Blog'];
            })
        );
});

it('gives the source crumb the same list the sources sidebar shows', function () {
    Section::factory()->create(['name' => 'Blog', 'handle' => 'blog']);
    Section::factory()->create(['name' => 'News', 'handle' => 'news']);

    get("/{$this->cpTrigger}/content/entries/blog")
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) {
            /** @var array<int, array<string, mixed>> $sources */
            $sources = $page->toArray()['props']['sources'];
            /** @var array<int, array<string, mixed>> $actions */
            $actions = $page->toArray()['props']['crumbs'][1]['items'];

            // The switcher and the sidebar are the same list in two places, so
            // the headings and their order have to survive into the menu —
            // they used to be dropped, leaving an ungrouped run of sources
            // next to a grouped sidebar.
            $outline = fn (array $list): array => collect($list)
                ->flatMap(fn (array $entry): array => match ($entry['type']) {
                    'heading', 'group' => ['# '.($entry['heading'] ?? '')],
                    default => [$entry['label']],
                })
                ->all();

            $menuOutline = collect($actions)
                ->flatMap(fn (array $action): array => $action['type'] === 'group'
                    ? ['# '.$action['heading'], ...collect($action['items'])->pluck('label')->all()]
                    : [$action['label']])
                ->all();

            expect($menuOutline)->toBe($outline($sources));
        });
});

it('titles the screen after the selected source', function () {
    $section = Section::factory()->create(['name' => 'Blog', 'handle' => 'blog']);

    // The bare index is showing “all entries”, and says so.
    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('title', 'All entries'));

    // A section index is named for the section, not the screen — the screen is
    // already named by the crumb above it.
    get("/{$this->cpTrigger}/content/entries/{$section->handle}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('title', 'Blog')
            ->where('crumbs.0.label', 'Entries')
        );
});

it('scopes the index to the primary site by default', function () {
    $primary = Sites::getCurrentSite();
    $other = Site::factory()->create();

    // Sections are created on the primary site; only the second one is also
    // turned on for the other site.
    $primaryOnly = Section::factory()->create(['type' => SectionType::Channel]);
    $bothSites = Section::factory()->withSites($other)->create(['type' => SectionType::Channel]);

    EntryModel::factory()->forSection($primaryOnly)->create();
    EntryModel::factory()->forSection($bothSites)->count(3)->create();

    get("/{$this->cpTrigger}/content/entries?viewMode=cards")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('siteId', $primary->id)
            ->where('pagination.total', 4)
            ->where('sources', fn ($sources) => collect($sources)->pluck('key')
                ->contains("section:{$primaryOnly->uid}"))
        );
});

it('scopes the index to the site named in the query', function () {
    $other = Site::factory()->create();

    $primaryOnly = Section::factory()->create(['type' => SectionType::Channel]);
    $bothSites = Section::factory()->withSites($other)->create(['type' => SectionType::Channel]);

    EntryModel::factory()->forSection($primaryOnly)->createElement();
    EntryModel::factory()->forSection($bothSites)->createElement();

    // The other site never had the first section, so its source is gone from
    // the list — and the query is scoped to that site too, so the entries,
    // which these factories only ever create on the primary site, are gone
    // with it. Unscoped, this index would still be showing both of them.
    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'site' => $other->handle,
        'viewMode' => 'cards',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('siteId', $other->id)
            ->where('pagination.total', 0)
            ->where('sources', fn ($sources) => collect($sources)->pluck('key')
                ->contains("section:{$bothSites->uid}"))
            ->where('sources', fn ($sources) => collect($sources)->pluck('key')
                ->doesntContain("section:{$primaryOnly->uid}"))
        );
});

it('falls back off a source that the requested site hides', function () {
    $other = Site::factory()->create();
    $primaryOnly = Section::factory()->create(['type' => SectionType::Channel]);
    Section::factory()->withSites($other)->create(['type' => SectionType::Channel]);

    // The source is asked for by name, but it doesn't exist on that site, so
    // the index resolves a visible one rather than listing nothing.
    get("/{$this->cpTrigger}/content/entries?".http_build_query([
        'source' => "section:{$primaryOnly->uid}",
        'site' => $other->handle,
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('source.key', fn (string $key): bool => $key !== "section:{$primaryOnly->uid}")
        );
});

it('leads the crumbs with a shared site switcher on a multi-site install', function () {
    $primary = Sites::getCurrentSite();
    // Same group as the primary site, so the switcher lists the sites flat
    // rather than grouped, and sorted after it.
    $other = Site::factory()->create([
        'groupId' => $primary->groupId,
        'sortOrder' => 99,
    ]);

    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            // Shared chrome rather than one of the index's own crumbs, so it
            // leads the trail on every screen and not just this one.
            ->where('craft.siteCrumb.id', 'site-crumb')
            ->where('craft.siteCrumb.label', $primary->name)
            ->where('craft.siteCrumb.items', fn ($items): bool => collect($items)->pluck('label')->all() === [
                $primary->name,
                $other->name,
            ])
            // A crumb with a URL has its menu rebuilt from that URL's nav
            // level, which would swap these sites out for the main navigation.
            ->where('craft.siteCrumb.href', null)
            // The client fetches `<name>.svg` straight from the icon assets
            // with none of PHP's alias map, so the name has to be a real file
            // — `world` is the Craft 5 alias and 404s in the browser. (The
            // Font Awesome icons aren't copied into cms-assets on CI, so this
            // checks against the icon names `scripts/copyicons.php` copies.)
            ->where('craft.siteCrumb.icon', fn (string $icon): bool => in_array($icon, [
                'earth-africa',
                'earth-americas',
                'earth-asia',
                'earth-europe',
                'earth-oceania',
            ], true))
            // The index still names itself.
            ->where('crumbs.0.label', 'Entries')
        );
});

it('points each site switcher option at the page you are on', function () {
    // Same group as the primary site, so the switcher lists the sites flat
    // rather than grouped, and sorted after it.
    $other = Site::factory()->create([
        'groupId' => Sites::getPrimarySite()->groupId,
        'sortOrder' => 99,
    ]);
    $section = Section::factory()->create(['handle' => 'blog']);

    get("/{$this->cpTrigger}/content/entries/{$section->handle}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('craft.siteCrumb.items', function ($items) use ($other) {
                $hrefs = collect($items)->pluck('href');

                // Switching sites stays put rather than dropping you back on
                // the index root.
                expect($hrefs)->each->toContain('/content/entries/blog');
                expect($hrefs->last())->toContain("site={$other->handle}");

                return true;
            })
        );
});

it('offers no site switcher on a screen no site scopes', function () {
    Site::factory()->create();

    // Craft 5 draws its site crumb on element index, element edit and globals
    // screens alone — the CP chrome itself has no site selector.
    get("/{$this->cpTrigger}/dashboard")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('craft.siteCrumb', null));
});

it('offers no site switcher on an index whose elements are not localized', function () {
    Site::factory()->create();

    // Users aren't localized, so there is no site to scope the index to.
    // (The bare users index redirects to the source it shows.)
    get("/{$this->cpTrigger}/users/all")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('craft.siteCrumb', null));
});

it('leaves the crumbs alone on a single-site install', function () {
    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('crumbs.0.label', 'Entries')
            ->where('sites', [])
        );
});

it('lists only the new site’s sources in the navigation after a switch', function () {
    $other = Site::factory()->create();

    $primaryOnly = Section::factory()->create(['name' => 'Primary only', 'handle' => 'primary-only']);
    $bothSites = Section::factory()->withSites($other)->create(['name' => 'Both sites', 'handle' => 'both-sites']);

    get("/{$this->cpTrigger}/content/entries?site={$other->handle}")
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($primaryOnly, $bothSites) {
            $entries = collect($page->toArray()['props']['craft']['nav'])
                ->flatMap(fn (array $item): array => $item['group'] ? $item['subnav'] : [$item])
                ->firstWhere('label', 'Entries');

            // The nav is the sources sidebar on an index page, so it has to
            // agree with the index about which sources the site has.
            $labels = collect($entries['subnav'])
                ->flatMap(fn (array $item): array => $item['group']
                    ? collect($item['subnav'])->pluck('label')->all()
                    : [$item['label']]);

            expect($labels)->toContain($bothSites->name)
                ->and($labels)->not->toContain($primaryOnly->name);

            return true;
        });
});

it('keeps every source in the navigation on a single-site install', function () {
    $section = Section::factory()->create(['name' => 'Blog', 'handle' => 'blog']);

    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($section) {
            $entries = collect($page->toArray()['props']['craft']['nav'])
                ->flatMap(fn (array $item): array => $item['group'] ? $item['subnav'] : [$item])
                ->firstWhere('label', 'Entries');

            $labels = collect($entries['subnav'])
                ->flatMap(fn (array $item): array => $item['group']
                    ? collect($item['subnav'])->pluck('label')->all()
                    : [$item['label']]);

            expect($labels)->toContain($section->name);

            return true;
        });
});

it('links a custom source limited to one section by its key, not the section’s URL', function () {
    Section::factory()->create(['type' => SectionType::Single, 'handle' => 'home']);
    $siteSettings = Section::factory()->create(['type' => SectionType::Single, 'handle' => 'siteSettings']);

    $condition = EntryElement::createCondition();
    $rule = $condition->createConditionRule(SectionConditionRule::class);
    $rule->operator = 'in';
    $rule->values = [$siteSettings->uid];
    $condition->addConditionRule($rule);

    app(ElementSources::class)->saveSources(EntryElement::class, [
        ['type' => ElementSources::TYPE_NATIVE, 'key' => '*'],
        [
            'type' => ElementSources::TYPE_CUSTOM,
            'key' => 'custom:settings',
            'label' => 'Settings',
            'condition' => $condition->getConfig(),
        ],
    ]);

    $expected = Url::cpUrl('content/entries', ['source' => 'custom:settings']);

    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($expected) {
            $props = $page->toArray()['props'];
            $sidebar = collect($props['craft']['nav'])
                ->flatMap(fn (array $item): array => $item['group'] ? $item['subnav'] : [$item])
                ->firstWhere('label', 'Entries')['subnav'];

            foreach ([$sidebar, $props['sourceNavItems']] as $items) {
                $item = collect($items)
                    ->flatMap(fn (array $item): array => $item['group'] ? $item['subnav'] : [$item])
                    ->firstWhere('label', 'Settings');

                expect($item['href'])->toBe($expected);
            }

            return true;
        });
});

it('carries a source’s status and badge count into its navigation entry', function () {
    $section = Section::factory()->create(['name' => 'Blog', 'handle' => 'blog']);

    Event::listen(function (ElementSourcesResolving $event) use ($section) {
        if ($event->elementType !== EntryElement::class) {
            return;
        }

        $event->sources = collect($event->sources)
            ->map(fn (array $source): array => ($source['key'] ?? null) === "section:$section->uid"
                ? [...$source, 'status' => 'green', 'badgeCount' => 4]
                : $source)
            ->all();
    });

    get("/{$this->cpTrigger}/content/entries")
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) {
            $items = collect($page->toArray()['props']['sourceNavItems'])
                ->flatMap(fn (array $item): array => $item['group'] ? $item['subnav'] : [$item])
                ->keyBy('label');

            expect($items['Blog'])->toMatchArray(['status' => 'green', 'badgeCount' => 4])
                ->and($items['All entries'])->toMatchArray(['status' => null, 'badgeCount' => 0]);

            return true;
        });
});

function saveUnpublishedEntryDraft(EntryElement $sibling): EntryElement
{
    $draft = app(EntryElement::class);
    $draft->siteId = $sibling->siteId;
    $draft->sectionId = $sibling->sectionId;
    $draft->typeId = $sibling->typeId;
    $draft->title = 'Awaiting Review';
    $draft->slug = 'awaiting-review';
    $draft->setAuthorIds([auth()->id()]);
    app(Drafts::class)->saveElementAsDraft($draft, auth()->id());

    return $draft;
}

/**
 * @param  list<array{int, int, string}>  $transforms  The widths, heights, and modes of the transform indexes each image already has
 * @return list<int> The images' asset IDs
 */
function createIndexThumbnailImages(int $width, array $transforms): array
{
    Queue::fake();
    config()->set('filesystems.disks.test-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/content-index-controller-test/test-disk'),
    ]);
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = Folders::getRootFolderByVolumeId($volume->id);
    $imageTransformer = new ImageTransformer;

    return array_map(function (int $number) use ($volume, $folder, $width, $transforms, $imageTransformer): int {
        $asset = Asset::factory()->createElement([
            'volumeId' => $volume->id,
            'folderId' => $folder->id,
            'filename' => "image-{$number}.jpg",
            'width' => $width,
            'height' => $width * 3 / 4,
            'dateModified' => now()->subMinute(),
        ]);

        foreach ($transforms as [$transformWidth, $transformHeight, $mode]) {
            $imageTransformer->getTransformIndex($asset, new ImageTransform(['width' => $transformWidth, 'height' => $transformHeight, 'mode' => $mode]));
        }

        return $asset->id;
    }, range(1, 3));
}

/**
 * @return ArrayObject<int, QueryExecuted> The transform index lookups made from now on
 */
function listenForTransformIndexSelects(): ArrayObject
{
    $queries = new ArrayObject;
    DB::listen(function (QueryExecuted $query) use ($queries): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, Table::IMAGETRANSFORMINDEX)) {
            $queries[] = $query;
        }
    });

    return $queries;
}
