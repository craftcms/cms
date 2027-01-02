<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\Events\ElementsEagerLoading;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Element\Queries\Events\ElementsHydrated;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(User::findOne());
    request()->attributes->set('isCpRequest', false);
    TemplateMode::set(TemplateMode::Site);

    $field = Field::factory()->create([
        'handle' => 'entriesField',
        'type' => Entries::class,
    ]);

    $fieldLayout = FieldLayout::factory()->forField($field)->create();

    $section = Section::factory()->create([
        'handle' => 'blog',
    ]);
    Sections::refreshSections();

    $entryType = EntryType::factory()->create([
        'fieldLayoutId' => $fieldLayout->id,
    ]);

    app(Fields::class)->invalidateCaches();
    app(Fields::class)->refreshFields();

    $entryModels = EntryModel::factory(10)->forSection($section)->forEntryType($entryType)->create();

    foreach ($entryModels as $model) {
        $model->element->update([
            'fieldLayoutId' => $fieldLayout->id,
        ]);

        $relatedEntry = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($entryType)
            ->create();

        $entryElement = entryQuery()->id($model->id)->firstOrFail();
        $entryElement->title = 'Test entry '.$model->id;
        $entryElement->setFieldValue('entriesField', [$relatedEntry->id]);
        Elements::saveElement($entryElement);
    }

    ElementCaches::invalidateAll();

    $this->entryModels = $entryModels;
});

test('with loads relations once when creating results', function (string $mode): void {
    $entry = entryQuery()->id($this->entryModels->first()->id)->first();
    expect($entry->entriesField)->toBeInstanceOf(ElementQuery::class);
    $relatedId = $entry->entriesField->ids()[0];
    $row = (object) entryQuery()->id($entry->id)->asArray()->first();
    $expectedId = $mode === 'provisional'
        ? app(Drafts::class)->createDraft($entry, auth()->id(), provisional: true)->id
        : $entry->id;
    $query = entryQuery()->id($entry->id)->with($mode === 'nested' ? 'entriesField.authors as writers' : 'entriesField');
    if ($mode === 'override') {
        $query->setResultOverride([$entry]);
    }

    Event::fake([ElementsEagerLoading::class]);
    $hydratedRelations = [];
    Event::listen(ElementsHydrated::class, function (ElementsHydrated $event) use (&$hydratedRelations): void {
        foreach ($event->elements as $element) {
            if ($element->hasEagerLoadedElements('entriesField')) {
                $hydratedRelations[$element->id] = $element->entriesField;
            }
        }
    });
    DB::enableQueryLog();
    DB::flushQueryLog();

    $result = match ($mode) {
        'hydrate' => $query->hydrate([$row])[0],
        'getModels' => $query->getModels()[0],
        'cursor' => $query->cursor()->first(),
        'provisional' => $query->withProvisionalDrafts()->first(),
        default => $query->first(),
    };

    expect($result->id)->toBe($expectedId)
        ->and($result->entriesField)->toBeInstanceOf(ElementCollection::class)
        ->and($result->entriesField->pluck('id')->all())->toBe([$relatedId]);
    Event::assertDispatchedTimes(ElementsEagerLoading::class, $mode === 'nested' ? 2 : 1);
    expect(collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'postDate') && in_array($relatedId, $query['bindings'], true)))->toHaveCount(1);
    if (! in_array($mode, ['override', 'cursor'], true)) {
        expect($hydratedRelations[$expectedId])->toBe($result->entriesField);
    }
    if ($mode === 'nested') {
        Event::assertDispatched(fn (ElementsEagerLoading $event) => $event->with[0]->alias === 'writers');
        $queries = DB::getQueryLog();
        $result->entriesField->first()->getAuthors();
        expect(DB::getQueryLog())->toBe($queries);
    }
})->with(['get', 'getModels', 'hydrate', 'override', 'cursor', 'provisional', 'nested']);

test('with skips eager loading for array and empty results', function (bool $empty): void {
    Event::fake([ElementsEagerLoading::class]);
    $query = entryQuery()->id($empty ? 0 : $this->entryModels->first()->id)->with('entriesField');

    expect($empty ? $query->all() : $query->asArray()->first())->toBeArray();
    Event::assertNotDispatched(ElementsEagerLoading::class);
})->with([false, true]);

test('andWith', function (): void {
    $result = entryQuery()->id($this->entryModels->first()->id)->andWith('entriesField')->first();

    expect($result->entriesField)->toBeInstanceOf(ElementCollection::class);
});

test('andWith supports criteria tuples', function (): void {
    $result = entryQuery()->id($this->entryModels->first()->id)->andWith(['entriesField', ['status' => null]])->first();

    expect($result->entriesField)->toBeInstanceOf(ElementCollection::class);
});

test('andWith eager loads entry authors for hydrated query results', function (): void {
    $author = CraftCms\Cms\User\Models\User::factory()->createElement(['fullName' => 'Indexed Author']);
    $entry = entryQuery()->id($this->entryModels->first()->id)->firstOrFail();

    DB::table(Table::ENTRIES_AUTHORS)->where('entryId', $entry->id)->delete();

    DB::table(Table::ENTRIES_AUTHORS)->insert([
        'entryId' => $entry->id,
        'authorId' => $author->id,
        'sortOrder' => 1,
    ]);

    $result = entryQuery()
        ->id($entry->id)
        ->andWith(['authors', ['status' => null]])
        ->firstOrFail();

    expect($result->getAuthors())->toHaveCount(1)
        ->and($result->getAuthors()[0]->id)->toBe($author->id);
});

test('relation queries eagerly load automatically', function (): void {
    $results = entryQuery()->section('blog')->get();

    $queryCountWithoutAutomaticEagerLoading = 0;
    $queryCountWithAutomaticEagerLoading = 0;

    DB::listen(function ($query) use (&$queryCountWithoutAutomaticEagerLoading, &$queryCountWithAutomaticEagerLoading): void {
        $queryCountWithoutAutomaticEagerLoading++;
        $queryCountWithAutomaticEagerLoading++;
    });

    foreach ($results as $result) {
        $result->entriesField->eagerly(false)->all();
    }

    $queryCountWithoutAutomaticEagerLoadingResults = $queryCountWithoutAutomaticEagerLoading;

    $results = entryQuery()->section('blog')->get();

    $queryCountWithAutomaticEagerLoading = 0;

    foreach ($results as $result) {
        $result->entriesField->all();
    }

    expect($queryCountWithAutomaticEagerLoading)->toBeLessThan($queryCountWithoutAutomaticEagerLoadingResults);
});

test('automatic eager loading can be disabled globally and explicitly enabled per query', function (): void {
    Cms::config()->autoEagerLoadElements = false;

    try {
        $results = entryQuery()->section('blog')->get();
        $eagerLoadingEvents = 0;
        Event::listen(ElementsEagerLoading::class, function () use (&$eagerLoadingEvents): void {
            $eagerLoadingEvents++;
        });

        foreach ($results as $result) {
            $result->entriesField->first();
        }

        expect($eagerLoadingEvents)->toBe(0);

        $results = entryQuery()->section('blog')->get();

        foreach ($results as $result) {
            $result->entriesField->eagerly()->first();
        }

        expect($eagerLoadingEvents)->toBe(1);
    } finally {
        Cms::config()->autoEagerLoadElements = true;
    }
});

test('automatic eager loading is disabled in control panel contexts', function (string $context): void {
    match ($context) {
        'request' => request()->attributes->set('isCpRequest', true),
        'template mode' => TemplateMode::set(TemplateMode::Cp),
    };

    $results = entryQuery()->section('blog')->get();
    $eagerLoadingEvents = 0;
    Event::listen(ElementsEagerLoading::class, function () use (&$eagerLoadingEvents): void {
        $eagerLoadingEvents++;
    });

    foreach ($results as $result) {
        $result->entriesField->first();
    }

    expect($eagerLoadingEvents)->toBe(0);

    $results = entryQuery()->section('blog')->get();

    foreach ($results as $result) {
        $result->entriesField->eagerly()->first();
    }

    expect($eagerLoadingEvents)->toBe(1);
})->with(['request', 'template mode']);

test('automatic eager loading keeps limited and complete results separate', function (): void {
    $sourceModels = $this->entryModels->take(2);

    foreach ($sourceModels as $sourceModel) {
        $source = entryQuery()->id($sourceModel->id)->firstOrFail();
        $relatedIds = $source->entriesField->eagerly(false)->ids();
        $additionalRelated = EntryModel::factory()
            ->forSection($sourceModel->section)
            ->forEntryType($sourceModel->entryType)
            ->create();

        $source->setFieldValue('entriesField', [...$relatedIds, $additionalRelated->id]);
        Elements::saveElement($source);
    }

    ElementCaches::invalidateAll();

    $sources = entryQuery()
        ->id($sourceModels->pluck('id')->all())
        ->fixedOrder()
        ->all();

    expect($sources[0]->entriesField->one())->not->toBeNull()
        ->and($sources[1]->entriesField->all())->toHaveCount(2);
});

test('automatic eager loading keeps different criteria separate', function (): void {
    $sources = entryQuery()
        ->id($this->entryModels->take(2)->pluck('id')->all())
        ->fixedOrder()
        ->all();

    expect($sources[0]->entriesField->title('Does not exist')->all())->toBe([])
        ->and($sources[1]->entriesField->all())->toHaveCount(1);
});

test('automatic eager loading falls back for direct query builder changes', function (string $mode): void {
    $sources = entryQuery()
        ->id($this->entryModels->take(2)->pluck('id')->all())
        ->fixedOrder()
        ->all();
    $query = $sources[0]->entriesField;

    match ($mode) {
        'where' => $query->where('elements.id', -1),
        'orderBy' => $query->orderByDesc('elements.id'),
        'limit' => $query->limit(1),
        'callback' => $query->beforeQuery(fn (ElementQuery $query) => $query->where('elements.id', -1)),
    };

    $eagerLoadingEvents = 0;
    Event::listen(ElementsEagerLoading::class, function () use (&$eagerLoadingEvents): void {
        $eagerLoadingEvents++;
    });

    expect($query->all())->toHaveCount(in_array($mode, ['where', 'callback'], true) ? 0 : 1)
        ->and($eagerLoadingEvents)->toBe(0);
})->with(['where', 'orderBy', 'limit', 'callback']);

test('automatic eager loading preserves result overrides', function (): void {
    $sources = entryQuery()
        ->id($this->entryModels->take(2)->pluck('id')->all())
        ->fixedOrder()
        ->all();
    $query = $sources[0]->entriesField;
    $related = (clone $query)->eagerly(false)->one();
    $query->setResultOverride([$related]);
    $eagerLoadingEvents = 0;
    Event::listen(ElementsEagerLoading::class, function () use (&$eagerLoadingEvents): void {
        $eagerLoadingEvents++;
    });

    expect($query->all())->toBe([$related])
        ->and($eagerLoadingEvents)->toBe(0);
});

test('automatic eager loading preserves array results', function (): void {
    $sources = entryQuery()
        ->id($this->entryModels->take(2)->pluck('id')->all())
        ->fixedOrder()
        ->all();
    $eagerLoadingEvents = 0;
    Event::listen(ElementsEagerLoading::class, function () use (&$eagerLoadingEvents): void {
        $eagerLoadingEvents++;
    });

    $related = $sources[0]->entriesField->asArray()->all();

    expect($related)->not->toBeEmpty()
        ->and($related[0])->toBeArray()
        ->and($eagerLoadingEvents)->toBe(0);
});

test('automatic eager loading preserves custom selected columns', function (): void {
    $sources = entryQuery()
        ->id($this->entryModels->take(2)->pluck('id')->all())
        ->fixedOrder()
        ->all();
    $eagerLoadingEvents = 0;
    Event::listen(ElementsEagerLoading::class, function () use (&$eagerLoadingEvents): void {
        $eagerLoadingEvents++;
    });

    $related = $sources[0]->entriesField->all(['elements.id', 'elements_sites.siteId']);

    expect($related)->not->toBeEmpty()
        ->and($eagerLoadingEvents)->toBe(0);
});

test('automatic eager loading applies after-query callbacks', function (): void {
    $sources = entryQuery()
        ->id($this->entryModels->take(2)->pluck('id')->all())
        ->fixedOrder()
        ->all();
    $afterQueryCalls = 0;

    $related = $sources[0]->entriesField
        ->afterQuery(function ($result) use (&$afterQueryCalls) {
            $afterQueryCalls++;

            return $result;
        })
        ->one();

    expect($related)->not->toBeNull()
        ->and($afterQueryCalls)->toBe(1);
});

test('automatic eager loading applies limits to each source', function (): void {
    $sources = entryQuery()
        ->id($this->entryModels->take(2)->pluck('id')->all())
        ->fixedOrder()
        ->all();

    $relatedIds = collect($sources)
        ->map(fn (Entry $source) => $source->entriesField->one()?->id)
        ->all();

    expect($relatedIds)->not->toContain(null)
        ->and(array_unique($relatedIds))->toHaveCount(2);
});

test('automatic eager loading keeps counts and elements separate', function (): void {
    $sources = entryQuery()
        ->id($this->entryModels->take(2)->pluck('id')->all())
        ->fixedOrder()
        ->all();

    expect($sources[0]->entriesField->count())->toBe(1)
        ->and($sources[1]->entriesField->all())->toHaveCount(1);
});

test('automatic eager loading stores empty results for the cohort', function (): void {
    $sourceModels = $this->entryModels->take(2);
    $sourceWithoutRelations = entryQuery()->id($sourceModels->last()->id)->firstOrFail();
    $sourceWithoutRelations->setFieldValue('entriesField', []);
    Elements::saveElement($sourceWithoutRelations);
    ElementCaches::invalidateAll();

    $sources = entryQuery()
        ->id($sourceModels->pluck('id')->all())
        ->fixedOrder()
        ->all();
    $eagerLoadingEvents = 0;
    Event::listen(ElementsEagerLoading::class, function () use (&$eagerLoadingEvents): void {
        $eagerLoadingEvents++;
    });

    expect($sources[0]->entriesField->all())->toHaveCount(1)
        ->and($sources[1]->entriesField->all())->toBe([])
        ->and($eagerLoadingEvents)->toBe(1);
});

test('automatic eager loading skips single-element cohorts', function (): void {
    $source = entryQuery()->id($this->entryModels->first()->id)->firstOrFail();
    $eagerLoadingEvents = 0;
    Event::listen(ElementsEagerLoading::class, function () use (&$eagerLoadingEvents): void {
        $eagerLoadingEvents++;
    });

    expect($source->entriesField->all())->toHaveCount(1)
        ->and($eagerLoadingEvents)->toBe(0);
});

/**
 * Propagates an entry from the `blog` section and the entry its `entriesField` relates to into a second site, where
 * the related entry has a different title.
 *
 * @return array{0: Entry, 1: Entry, 2: Site}
 */
function eagerlyMultiSiteFixture(Entry $source): array
{
    $related = $source->entriesField->firstOrFail();
    $primaryLanguage = Sites::getPrimarySite()->language;

    $secondSite = Site::factory()->create(['language' => $primaryLanguage === 'de-DE' ? 'fr-FR' : 'de-DE']);
    Sites::refreshSites();
    SectionSiteSettings::factory()->create([
        'sectionId' => $source->sectionId,
        'siteId' => $secondSite->id,
    ]);
    Sections::refreshSections();

    foreach ([$related, $source] as $element) {
        $element->propagateAll = true;
        Elements::saveElement($element);
    }

    $related->title = 'Related, first site';
    Elements::saveElement($related);
    $secondSiteRelated = entryQuery()->id($related->id)->siteId($secondSite->id)->status(null)->firstOrFail();
    $secondSiteRelated->title = 'Related, second site';
    Elements::saveElement($secondSiteRelated);

    return [$source, $secondSiteRelated, $secondSite];
}

/**
 * Returns the given entry in every site, ordered by site ID.
 *
 * @return list<Entry>
 */
function eagerlyEntryInAllSites(int $id): array
{
    return entryQuery()->id($id)->site('*')->orderBy('elements_sites.siteId')->collect()->values()->all();
}

test('eagerly loads related elements of each source element’s site', function (Closure $modify, array $expected): void {
    [$source, , $secondSite] = eagerlyMultiSiteFixture(entryQuery()->id($this->entryModels->first()->id)->firstOrFail());
    $firstSite = Sites::getSiteById($source->siteId);
    $secondSite = Sites::getSiteById($secondSite->id);

    $titles = array_map(
        fn (Entry $entry) => $modify($entry->entriesField, $firstSite, $secondSite)->one()?->title,
        eagerlyEntryInAllSites($source->id),
    );

    expect($titles)->toBe($expected);
})->with([
    'eagerly()' => [
        fn ($query) => $query->eagerly(),
        ['Related, first site', 'Related, second site'],
    ],
    'eagerly() with an alias' => [
        fn ($query) => $query->eagerly('relatedInEachSite'),
        ['Related, first site', 'Related, second site'],
    ],
    'automatically' => [
        fn ($query) => $query,
        ['Related, first site', 'Related, second site'],
    ],
    'siteId() of the first source element’s site' => [
        fn ($query, $firstSite) => $query->eagerly()->siteId($firstSite->id),
        ['Related, first site', 'Related, first site'],
    ],
    'siteId() of another site' => [
        fn ($query, $firstSite, $secondSite) => $query->eagerly()->siteId($secondSite->id),
        ['Related, second site', 'Related, second site'],
    ],
    'site() of the first source element’s site' => [
        fn ($query, $firstSite) => $query->eagerly()->site($firstSite),
        ['Related, first site', 'Related, first site'],
    ],
    'language() of the first source element’s site' => [
        fn ($query, $firstSite) => $query->eagerly()->language($firstSite->language),
        ['Related, first site', 'Related, first site'],
    ],
    'siteId property set to another site' => [
        function ($query, $firstSite, $secondSite) {
            $query->eagerly()->siteId = $secondSite->id;

            return $query;
        },
        ['Related, second site', 'Related, second site'],
    ],
]);

test('eagerly counts related elements in each source element’s site', function (): void {
    [$source, $secondSiteRelated] = eagerlyMultiSiteFixture(entryQuery()->id($this->entryModels->first()->id)->firstOrFail());
    $secondSiteRelated->setEnabledForSite(false);
    Elements::saveElement($secondSiteRelated);

    $sources = eagerlyEntryInAllSites($source->id);

    expect(array_map(fn (Entry $entry) => $entry->entriesField->eagerly()->count(), $sources))->toBe([1, 0])
        ->and(array_map(fn (Entry $entry) => $entry->entriesField->eagerly()->exists(), eagerlyEntryInAllSites($source->id)))->toBe([true, false]);
});

test('eagerly keeps a relation field’s target site for every source element', function (): void {
    [$source, , $secondSite] = eagerlyMultiSiteFixture(entryQuery()->id($this->entryModels->first()->id)->firstOrFail());
    $field = Field::where('handle', 'entriesField')->firstOrFail();
    $field->settings = [...($field->settings ?? []), 'targetSiteId' => $secondSite->uid];
    $field->save();
    app(Fields::class)->invalidateCaches();
    app(Fields::class)->refreshFields();
    app(EntryTypes::class)->refreshEntryTypes();
    expect(app(Fields::class)->getFieldByHandle('entriesField')->targetSiteId)->toBe($secondSite->uid);

    $titles = array_map(
        fn (Entry $entry) => $entry->entriesField->eagerly()->one()?->title,
        eagerlyEntryInAllSites($source->id),
    );

    expect($titles)->toBe(['Related, second site', 'Related, second site']);
});

test('eagerly loads nested entries of each owner’s site', function (): void {
    $blockType = EntryType::factory()->create(['handle' => 'siteBlock', 'hasTitleField' => true]);
    $matrixField = Field::factory()->create([
        'handle' => 'siteMatrix',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $ownerModel = EntryModel::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($matrixField))
        ->create();
    app(Fields::class)->invalidateCaches();
    app(Fields::class)->refreshFields();

    $secondSite = Site::factory()->create();
    Sites::refreshSites();
    SectionSiteSettings::factory()->create([
        'sectionId' => $ownerModel->sectionId,
        'siteId' => $secondSite->id,
    ]);
    Sections::refreshSections();

    $owner = entryQuery()->id($ownerModel->id)->status(null)->firstOrFail();
    $owner->propagateAll = true;
    $owner->setFieldValueFromRequest('siteMatrix', [
        'entries' => ['new1' => ['type' => $blockType->handle, 'title' => 'Nested, first site']],
        'sortOrder' => ['new1'],
    ]);
    Elements::saveElement($owner);

    $secondSiteBlock = entryQuery()->ownerId($owner->id)->fieldId($matrixField->id)->siteId($secondSite->id)->status(null)->firstOrFail();
    $secondSiteBlock->title = 'Nested, second site';
    Elements::saveElement($secondSiteBlock);

    $titles = fn (bool $eagerly) => entryQuery()
        ->id($owner->id)
        ->site('*')
        ->status(null)
        ->orderBy('elements_sites.siteId')
        ->collect()
        ->map(fn (Entry $entry) => ($eagerly ? $entry->siteMatrix->eagerly() : $entry->siteMatrix)->status(null)->one()?->title)
        ->all();

    expect($titles(true))->toBe(['Nested, first site', 'Nested, second site'])
        ->and($titles(false))->toBe(['Nested, first site', 'Nested, second site']);
});

test('eagerly lazy loads nested entry fields for each owner', function (): void {
    $nestedEntryType = EntryType::factory()
        ->withFieldLayout()
        ->create([
            'name' => 'Nested Block',
            'handle' => 'nestedBlock',
            'hasTitleField' => true,
        ]);

    $ownerEntryType = EntryType::factory()
        ->withFieldLayout()
        ->create([
            'name' => 'Owner',
            'handle' => 'owner',
            'hasTitleField' => true,
        ]);

    $section = Section::factory()
        ->withEntryTypes($ownerEntryType, $nestedEntryType)
        ->create([
            'handle' => 'matrixBlog',
        ]);

    $firstOwnerResult = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerEntryType)
        ->withField('matrixField', Matrix::class, ['entryTypes' => [$nestedEntryType->id]])
        ->createElementWithFields(['title' => 'Owner A']);

    $field = app(Fields::class)->getFieldById($firstOwnerResult->field('matrixField')->id);
    $firstOwner = entryQuery()->id($firstOwnerResult->element->id)->one();
    $secondOwner = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($ownerEntryType)
        ->createElement(['title' => 'Owner B']);

    DB::table(Table::ELEMENTS)
        ->where('id', $secondOwner->id)
        ->update(['fieldLayoutId' => $firstOwner->fieldLayoutId]);

    $createNestedEntry = function (Entry $owner, string $title) use ($field, $nestedEntryType, $section): void {
        $entry = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($nestedEntryType)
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
            'sortOrder' => 1,
        ]);
    };

    $createNestedEntry($firstOwner, 'First nested block');
    $createNestedEntry($secondOwner, 'Second nested block');

    $owners = entryQuery()
        ->section('matrixBlog')
        ->typeId($ownerEntryType->id)
        ->status(null)
        ->orderBy('elements.id')
        ->all();

    $nestedTitles = collect($owners)
        ->map(fn ($owner) => $owner->matrixField->one()?->title)
        ->all();

    expect($nestedTitles)->toBe([
        'First nested block',
        'Second nested block',
    ]);
});
