<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Events\ElementLifecyclePropagated;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Element\Events\ElementSearchIndexUpdating;
use CraftCms\Cms\Element\Exceptions\UnsupportedSiteException;
use CraftCms\Cms\Element\Jobs\PropagateElements;
use CraftCms\Cms\Element\Operations\ElementCanonicalChanges;
use CraftCms\Cms\Element\Operations\ElementDuplicates;
use CraftCms\Cms\Element\Operations\ElementWrites;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Element\Queries\Exceptions\ElementNotFoundException;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Date;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Tests\TestClasses\TestEntryWithAfterValidate;
use CraftCms\Cms\User\Elements\User;
use CraftCms\DependencyAwareCache\Dependency\AnyDependency;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Events\TagsInvalidated;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

class TestSaveElementActionElement extends Element
{
    public bool $beforeSaveCalled = false;

    public bool $afterSaveCalled = false;

    public bool $afterPropagateCalled = false;

    public ?Closure $beforePropagation = null;

    public ?FieldLayout $mockFieldLayout = null;

    public ?string $mockCpEditUrl = null;

    public bool $returnFalseFromBeforeSave = false;

    #[Override]
    public static function displayName(): string
    {
        return 'Test Save Element';
    }

    #[Override]
    public static function find(): ElementQuery
    {
        return new ElementQuery(static::class);
    }

    #[Override]
    public static function hasTitles(): bool
    {
        return true;
    }

    #[Override]
    public static function trackChanges(): bool
    {
        return true;
    }

    #[Override]
    public function getSupportedSites(): array
    {
        return [
            [
                'siteId' => Sites::getPrimarySite()->id,
                'propagate' => true,
                'enabledByDefault' => true,
            ],
        ];
    }

    #[Override]
    public function getFieldLayout(): ?FieldLayout
    {
        return $this->mockFieldLayout ??= new FieldLayout([
            'type' => static::class,
        ]);
    }

    #[Override]
    protected function cpEditUrl(): ?string
    {
        return $this->mockCpEditUrl;
    }

    #[Override]
    public function beforeSave(bool $isNew): bool
    {
        $this->beforeSaveCalled = true;

        if ($this->returnFalseFromBeforeSave) {
            return false;
        }

        return parent::beforeSave($isNew);
    }

    #[Override]
    public function afterSave(bool $isNew): void
    {
        $this->afterSaveCalled = true;

        parent::afterSave($isNew);
    }

    #[Override]
    public function afterPropagate(bool $isNew): void
    {
        $this->afterPropagateCalled = true;
        if ($this->beforePropagation) {
            ($this->beforePropagation)();
        }

        parent::afterPropagate($isNew);
    }
}

class TestLocalizedSaveElementActionElement extends TestSaveElementActionElement
{
    #[Override]
    public static function isLocalized(): bool
    {
        return true;
    }

    #[Override]
    public function getSupportedSites(): array
    {
        return collect(Sites::getAllSites(true))
            ->map(fn ($site) => [
                'siteId' => $site->id,
                'propagate' => true,
                'enabledByDefault' => true,
            ])
            ->all();
    }
}

beforeEach(function (): void {
    actingAs(User::findOne());

    $this->writes = app(ElementWrites::class);
});

function createEntryWithPlainTextField(array $entryAttributes = []): array
{
    $result = EntryModel::factory()
        ->withField('bodyField', PlainText::class)
        ->createElementWithFields($entryAttributes, save: false);

    /** @var Entry $entry */
    $entry = $result->element;
    $field = $result->field('bodyField');
    $fieldLayout = $entry->getFieldLayout();

    return [$entry, $field, $fieldLayout];
}

it('returns false when ElementSaving vetoes the save', function (): void {
    $element = new TestSaveElementActionElement;
    $element->siteId = Sites::getPrimarySite()->id;
    $element->title = 'Blocked element';

    Event::listen(function (ElementSaving $event) use ($element): void {
        if ($event->element !== $element) {
            return;
        }

        $event->isValid = false;
    });

    $afterSaveTriggered = false;
    Event::listen(function (ElementSaved $event) use ($element, &$afterSaveTriggered): void {
        if ($event->element === $element) {
            $afterSaveTriggered = true;
        }
    });

    expect($this->writes->saveElement($element))->toBeFalse()
        ->and($element->id)->toBeNull()
        ->and($element->beforeSaveCalled)->toBeFalse()
        ->and($afterSaveTriggered)->toBeFalse()
        ->and(DB::table(Table::ELEMENTS)->count())->toBe(1);
});

it('returns false when the element beforeSave hook vetoes the save', function (): void {
    $element = new TestSaveElementActionElement;
    $element->siteId = Sites::getPrimarySite()->id;
    $element->title = 'Blocked by hook';
    $element->propagateAll = true;
    $element->firstSave = true;
    $element->isNewForSite = true;
    $element->returnFalseFromBeforeSave = true;

    expect($this->writes->saveElement($element))->toBeFalse()
        ->and($element->id)->toBeNull()
        ->and($element->beforeSaveCalled)->toBeTrue()
        ->and($element->propagateAll)->toBeTrue()
        ->and($element->firstSave)->toBeTrue()
        ->and($element->isNewForSite)->toBeTrue();
});

it('throws for unsupported sites and resets transient flags', function (): void {
    $element = new TestSaveElementActionElement;
    $element->siteId = Sites::getPrimarySite()->id + 999;
    $element->title = 'Wrong site';
    $element->propagateAll = true;
    $element->firstSave = true;
    $element->isNewForSite = true;

    expect(fn () => $this->writes->saveElement($element))
        ->toThrow(UnsupportedSiteException::class);

    expect($element->id)->toBeNull()
        ->and($element->propagateAll)->toBeTrue()
        ->and($element->firstSave)->toBeTrue()
        ->and($element->isNewForSite)->toBeTrue();
});

it('assigns a default title when validation is skipped and title is invalid', function (): void {
    $entry = EntryModel::factory()->createElement();
    $entry->title = str_repeat('a', 256);

    expect($this->writes->saveElement($entry, runValidation: false))->toBeTrue();

    $savedEntry = entryQuery()->id($entry->id)->firstOrFail();

    expect($savedEntry->title)->toBe("Entry {$entry->id}")
        ->and($savedEntry->errors()->isEmpty())->toBeTrue();
});

it('returns false when validation fails and does not dispatch ElementSaved', function (): void {
    $entry = EntryModel::factory()->createElement();
    $entry->title = str_repeat('a', 256);

    $afterSaveTriggered = false;
    Event::listen(function (ElementSaved $event) use ($entry, &$afterSaveTriggered): void {
        if ($event->element->id === $entry->id) {
            $afterSaveTriggered = true;
        }
    });

    expect($this->writes->saveElement($entry))->toBeFalse()
        ->and($entry->errors()->has('title'))->toBeTrue()
        ->and($afterSaveTriggered)->toBeFalse();
});

it('throws when saving an existing element ID that does not exist', function (): void {
    $element = new TestSaveElementActionElement;
    $element->id = 999999;
    $element->siteId = Sites::getPrimarySite()->id;
    $element->title = 'Missing element';

    expect(fn () => $this->writes->saveElement($element))
        ->toThrow(ElementNotFoundException::class, "No element exists with the ID '999999'");
});

it('persists custom field content and records changed attributes and fields', function (): void {
    [$entry, $field, $fieldLayout] = createEntryWithPlainTextField(['title' => 'Original title']);

    $entry->title = 'Updated title';
    $entry->setFieldValue($field->handle, 'Updated body');

    expect($this->writes->saveElement($entry, updateSearchIndex: false))->toBeTrue();

    $siteSettings = DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $entry->id)
        ->where('siteId', $entry->siteId)
        ->first();

    $content = json_decode((string) $siteSettings->content, true, 512, JSON_THROW_ON_ERROR);
    $layoutElementUid = $fieldLayout->getCustomFieldElements()[0]->uid;

    expect($content[$layoutElementUid])->toBe('Updated body')
        ->and(DB::table(Table::CHANGEDATTRIBUTES)
            ->where('elementId', $entry->id)
            ->where('siteId', $entry->siteId)
            ->where('attribute', 'title')
            ->exists())->toBeTrue()
        ->and(DB::table(Table::CHANGEDFIELDS)
            ->where('elementId', $entry->id)
            ->where('siteId', $entry->siteId)
            ->where('fieldId', $field->id)
            ->where('layoutElementUid', $layoutElementUid)
            ->exists())->toBeTrue();
});

it('only deletes an element’s rows for unsupported sites when there are some', function (): void {
    $unsupportedSite = Site::factory()->create();
    $entry = EntryModel::factory()->createElement();

    $cleanupDeletes = [];
    DB::listen(function ($query) use (&$cleanupDeletes): void {
        if (preg_match('/^\s*delete from [`"]?'.preg_quote(DB::getTablePrefix(), '/').'(elements_sites|searchindex|searchindexqueue)[`"]?\s.*siteId[`"]? not in/i', $query->sql, $match)) {
            $cleanupDeletes[] = $match[1];
        }
    });

    // A delete that matches nothing can take a gap lock on MySQL and deadlock against other transactions
    // inserting rows for new elements
    expect($this->writes->saveElement($entry))->toBeTrue()
        ->and($cleanupDeletes)->toBe([]);

    DB::table(Table::SEARCHINDEXQUEUE)->insert(['elementId' => $entry->id, 'siteId' => $unsupportedSite->id]);

    expect($this->writes->saveElement($entry))->toBeTrue()
        ->and($cleanupDeletes)->toBe([Table::SEARCHINDEXQUEUE])
        ->and(DB::table(Table::SEARCHINDEXQUEUE)
            ->where('elementId', $entry->id)
            ->where('siteId', $unsupportedSite->id)
            ->exists())->toBeFalse();
});

it('queues search index updates for searchable dirty fields', function (): void {
    [$entry, $field] = createEntryWithPlainTextField(['title' => 'Searchable entry']);

    $field->update(['searchable' => true]);
    Fields::invalidateCaches();
    Fields::refreshFields();

    $entry = entryQuery()->id($entry->id)->firstOrFail();
    $entry->updateSearchIndexImmediately = false;
    $entry->setFieldValue($field->handle, 'Search me');

    $beforeUpdateTriggered = false;
    Event::listen(function (ElementSearchIndexUpdating $event) use ($entry, &$beforeUpdateTriggered): void {
        if ($event->element->id === $entry->id) {
            $beforeUpdateTriggered = true;
        }
    });

    Config::set('queue.default', 'null');

    expect($this->writes->saveElement($entry))->toBeTrue()
        ->and($beforeUpdateTriggered)->toBeTrue()
        ->and(DB::table(Table::SEARCHINDEXQUEUE)
            ->where('elementId', $entry->id)
            ->where('siteId', $entry->siteId)
            ->exists())->toBeTrue()
        ->and(DB::table(Table::SEARCHINDEXQUEUE_FIELDS)
            ->where('fieldHandle', $field->handle)
            ->exists())->toBeTrue();
});

it('can cancel search index updates with ElementSearchIndexUpdating', function (): void {
    $entry = EntryModel::factory()->createElement(['title' => 'Before search event']);
    $entry->title = 'Changed title';

    Event::listen(function (ElementSearchIndexUpdating $event) use ($entry): void {
        if ($event->element->id === $entry->id) {
            $event->isValid = false;
        }
    });

    expect($this->writes->saveElement($entry))->toBeTrue()
        ->and(DB::table(Table::SEARCHINDEXQUEUE)
            ->where('elementId', $entry->id)
            ->exists())->toBeFalse();
});

it('fires ElementSaved and marks the element clean after a successful save', function (): void {
    $entry = EntryModel::factory()->createElement(['title' => 'Initial title']);
    $entry->title = 'Saved title';

    Event::fake([ElementSaved::class]);

    expect($this->writes->saveElement($entry, updateSearchIndex: false))->toBeTrue()
        ->and($entry->getDirtyAttributes())->toBeEmpty()
        ->and($entry->getDirtyFields())->toBeEmpty();

    Event::assertDispatched(fn (ElementSaved $event): bool => $event->element->id === $entry->id && $event->isNew === false);
});

it('preserves the caller scenario after save', function (?string $scenario): void {
    $entry = EntryModel::factory()->createElement(['title' => 'Initial title']);

    if ($scenario !== null) {
        $entry->ruleset->useScenario($scenario);
    }

    $entry->title = 'Saved title';

    expect($this->writes->saveElement($entry, updateSearchIndex: false))->toBeTrue()
        ->and($entry->ruleset->getScenario())->toBe($scenario ?? ElementRules::SCENARIO_DEFAULT);
})->with([
    'default scenario' => [null],
    'live scenario' => [ElementRules::SCENARIO_LIVE],
    'essentials scenario' => [ElementRules::SCENARIO_ESSENTIALS],
]);

it('enables the current site when a single-site element is disabled for that site', function (): void {
    $element = new TestSaveElementActionElement;
    $element->siteId = Sites::getPrimarySite()->id;
    $element->title = 'Single-site element';
    $element->enabled = true;
    $element->setEnabledForSite(false);

    expect($this->writes->saveElement($element, updateSearchIndex: false))->toBeTrue()
        ->and($element->enabled)->toBeFalse()
        ->and($element->getEnabledForSite())->toBeTrue();
});

it('saves a new localized element across all supported sites', function (bool $reentrant): void {
    Site::factory()->create();
    Sites::refreshSites();

    $element = new TestLocalizedSaveElementActionElement;
    $element->siteId = Sites::getPrimarySite()->id;
    $element->title = 'Localized element';
    $element->getFieldLayout()->setGeneratedFields([
        ['uid' => 'generated', 'handle' => 'siteTitle', 'template' => '{{ object.title }} {{ object.siteId }}'],
    ]);
    if ($reentrant) {
        $element->beforePropagation = function () use ($element): void {
            $element->beforePropagation = null;
            $this->writes->saveElement($element, propagate: false, updateSearchIndex: false);
        };
    }

    expect($this->writes->saveElement($element, updateSearchIndex: false))->toBeTrue()
        ->and($element->afterSaveCalled)->toBeTrue()
        ->and($element->afterPropagateCalled)->toBeTrue()
        ->and(DB::table(Table::ELEMENTS_SITES)
            ->where('elementId', $element->id)
            ->count())->toBe(2)
        ->and($element->newSiteIds)->toBeEmpty();

    foreach (DB::table(Table::ELEMENTS_SITES)->where('elementId', $element->id)->get() as $record) {
        expect(json_decode($record->content, true)['generated'])->toBe("Localized element $record->siteId");
    }

    expect(DB::table(Table::ELEMENTS_SITES)->where('elementId', $element->id)->pluck('uid')->unique())
        ->toHaveCount(2)
        ->each->toBeUuid();
})->with(['ordinary' => false, 'reentrant' => true]);

it('preserves the save exception when the database has rolled back the entire transaction', function (): void {
    $element = new TestSaveElementActionElement;
    $element->siteId = Sites::getPrimarySite()->id;
    $element->title = 'Aborted save';
    $failure = new RuntimeException('The database aborted the save transaction');
    $element->beforePropagation = function () use ($failure): void {
        DB::connection()->getPdo()->rollBack();

        throw $failure;
    };

    $caught = null;
    try {
        $this->writes->saveElement($element, updateSearchIndex: false);
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught?->getMessage())->toBe($failure->getMessage())
        ->and($caught)->toBe($failure)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('stores generated field values after save', function (): void {
    $listeners = count(Event::getListeners(ElementLifecyclePropagated::class));
    $element = new TestSaveElementActionElement;
    $element->siteId = Sites::getPrimarySite()->id;
    $element->title = 'Generated element';
    $element->mockFieldLayout = new FieldLayout([
        'type' => TestSaveElementActionElement::class,
    ]);
    $element->mockFieldLayout->setGeneratedFields([
        [
            'uid' => 'generated-field-uid',
            'name' => 'Generated Field',
            'handle' => 'generatedField',
            'template' => '{{ object.title }}',
        ],
    ]);
    $element->setDirtyAttributes(['title']);

    expect($this->writes->saveElement($element, updateSearchIndex: false))->toBeTrue()
        ->and($element->getGeneratedFieldValues())->toBe(['generatedField' => 'Generated element']);

    $content = DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $element->id)
        ->where('siteId', $element->siteId)
        ->value('content');

    expect(json_decode((string) $content, true, 512, JSON_THROW_ON_ERROR))
        ->toMatchArray(['generated-field-uid' => 'Generated element']);

    $element->title = 'Rolled back';
    $element->beforePropagation = fn () => throw new RuntimeException('Propagation failed');
    expect(fn () => $this->writes->saveElement($element, updateSearchIndex: false))
        ->toThrow(RuntimeException::class, 'Propagation failed');
    expect(DB::table(Table::ELEMENTS_SITES)->where('id', $element->siteSettingsId)->value('content'))
        ->toBe($content);

    $latest = TestSaveElementActionElement::find()->id($element->id)->one();
    $latest->mockFieldLayout = clone $element->mockFieldLayout;
    $latest->mockFieldLayout->setGeneratedFields([
        ['uid' => 'generated-field-uid', 'handle' => 'latestValue', 'template' => 'Updated {{ object.title }}'],
    ]);
    Event::listen(ElementLifecyclePropagated::class, function ($event) use ($latest): void {
        expect($event->element)->toBe($latest)
            ->and($latest->getGeneratedFieldValues())->toBe(['latestValue' => 'Updated Generated element']);
    });

    expect($this->writes->saveElement($latest, updateSearchIndex: false))->toBeTrue()
        ->and(Event::getListeners(ElementLifecyclePropagated::class))->toHaveCount($listeners + 1);
});

it('formats dates that generated fields print in the site’s locale', function (): void {
    Sites::getPrimarySite()->setLanguage('de');
    $entry = EntryModel::factory()
        ->withField('startDate', Date::class, ['showTime' => true])
        ->withField('day', Date::class, ['showTime' => false])
        ->withField('endDate', Date::class)
        ->createElementWithFields()->element;
    $entry->getFieldLayout()->setGeneratedFields([[
        'uid' => 'generated',
        'handle' => 'dates',
        'template' => '{startDate} | {day} | {postDate} | {startDate|date("Y")} | [{endDate}]',
    ]]);
    $entry->postDate = new DateTime('2026-03-04 05:06:00');
    $entry->setFieldValue('startDate', new DateTime('2026-10-09 10:00:00'));
    $entry->setFieldValue('day', new DateTime('2027-02-28'));

    expect($this->writes->saveElement($entry, updateSearchIndex: false))->toBeTrue()
        ->and($entry->getGeneratedFieldValues()['dates'])
        ->toBe('09.10.2026, 10:00 PDT | 28.02.2027 | 04.03.2026, 05:06 | 2026 | []');
});

it('completes nested generated values across localized saves, duplicates, and merges', function (): void {
    $secondary = Site::factory()->create();
    Sites::refreshSites();
    $blockType = EntryType::factory()->create(['hasTitleField' => true]);
    $matrix = Field::factory()->create([
        'handle' => 'blocks', 'type' => Matrix::class, 'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $type = EntryType::factory()->withFieldLayout(FieldLayoutModel::factory()->forField($matrix))->create();
    $section = Section::factory()->withEntryTypes($type)->withSites($secondary)->create([
        'propagationMethod' => PropagationMethod::All, 'enableVersioning' => false,
    ]);
    $entry = EntryModel::factory()->forSection($section)->forEntryType($type)->createElement(['title' => 'Original']);
    $layout = $entry->getFieldLayout();
    $layout->setGeneratedFields([
        ['uid' => 'generated', 'handle' => 'summary', 'template' => '{{ object.title }} {{ object.siteId }} {{ object.blocks.count() }}'],
    ]);
    Fields::saveLayout($layout);
    $uid = (string) str()->uuid();
    $entry->setFieldValueFromRequest('blocks', [
        'entries' => ["uid:$uid" => ['type' => $blockType->handle, 'title' => 'Block', 'enabled' => true]],
        'sortOrder' => [$uid],
    ]);
    expect($this->writes->saveElement($entry))->toBeTrue();
    $duplicate = app(ElementDuplicates::class)->duplicateElement($entry);

    foreach ([$entry, $duplicate] as $element) {
        $records = DB::table(Table::ELEMENTS_SITES)->where('elementId', $element->id)->get();
        expect($records)->toHaveCount(2);
        foreach ($records as $record) {
            expect(json_decode($record->content, true)['generated'])->toBe("Original $record->siteId 1");
        }
    }

    $draft = app(Drafts::class)->createDraft($entry, User::findOne()->id);
    foreach ($entry->getLocalizedQuery()->siteId('*')->all() as $localized) {
        $localized->title = 'Updated';
        $this->writes->saveElement($localized, propagate: false);
    }
    app(ElementCanonicalChanges::class)->mergeCanonicalChanges($draft);

    foreach (DB::table(Table::ELEMENTS_SITES)->where('elementId', $draft->id)->get() as $record) {
        expect(json_decode($record->content, true)['generated'])->toBe("Updated $record->siteId 1");
    }
});

it('returns false when an afterValidate hook adds errors during save validation', function (): void {
    $baseEntry = EntryModel::factory()->createElement(['title' => 'Existing entry']);

    $entry = new TestEntryWithAfterValidate;
    $entry->id = $baseEntry->id;
    $entry->siteId = $baseEntry->siteId;
    $entry->siteSettingsId = $baseEntry->siteSettingsId;
    $entry->sectionId = $baseEntry->sectionId;
    $entry->typeId = $baseEntry->typeId;
    $entry->fieldLayoutId = $baseEntry->fieldLayoutId;
    $entry->enabled = $baseEntry->enabled;
    $entry->slug = $baseEntry->slug;
    $entry->uri = $baseEntry->uri;
    $entry->postDate = $baseEntry->postDate;
    $entry->dateCreated = $baseEntry->dateCreated;
    $entry->dateUpdated = $baseEntry->dateUpdated;
    $entry->title = 'Updated entry';

    expect($this->writes->saveElement($entry))->toBeFalse()
        ->and($entry->afterValidateCalled)->toBeTrue()
        ->and($entry->errors()->has('customError'))->toBeTrue()
        ->and(entryQuery()->id($baseEntry->id)->firstOrFail()->title)->toBe('Existing entry');
});

it('keeps missing field values on every site when the element is saved', function (bool $saveContent): void {
    $secondSite = Site::factory()->create();
    Sites::refreshSites();

    $entryType = EntryType::factory()->withFieldLayout()->create(['hasTitleField' => true]);
    $section = Section::factory()->withEntryTypes($entryType)->create();
    SectionSiteSettings::factory()->create([
        'sectionId' => $section->id,
        'siteId' => $secondSite->id,
        'hasUrls' => true,
    ]);
    Sections::refreshSections();

    $result = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->withField('body', PlainText::class, value: '<p>English body</p>')
        ->createElementWithFields();
    $entryId = $result->element->id;

    DB::table(Table::FIELDS)->where('handle', 'body')->update(['translationMethod' => 'site']);
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $secondSiteEntry = Entry::find()->id($entryId)->siteId($secondSite->id)->status(null)->one();
    $secondSiteEntry->setFieldValue('body', '<p>Corps français</p>');
    expect($this->writes->saveElement($secondSiteEntry, updateSearchIndex: false))->toBeTrue();

    DB::table(Table::FIELDS)->where('handle', 'body')->update(['type' => 'Plugin\\Fields\\Uninstalled']);
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $entry = Entry::find()->id($entryId)->siteId(Sites::getPrimarySite()->id)->status(null)->one();
    expect($this->writes->saveElement($entry, updateSearchIndex: false, saveContent: $saveContent))->toBeTrue();

    $layoutElementUid = $entry->getFieldLayout()->getCustomFieldElements()[0]->uid;
    $bodyBySite = DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $entryId)
        ->pluck('content', 'siteId')
        ->map(fn (?string $content) => json_decode((string) $content, true)[$layoutElementUid] ?? null)
        ->all();

    expect($bodyBySite)->toBe([
        Sites::getPrimarySite()->id => '<p>English body</p>',
        $secondSite->id => '<p>Corps français</p>',
    ]);
})->with(['changed content only' => false, 'all content' => true]);

it('invalidates each cache tag once per save, including the revisions it creates', function (): void {
    actingAs(User::findOne());

    $section = Section::factory()->create(['enableVersioning' => true]);
    $entry = Entry::find()->id(EntryModel::factory()->forSection($section)->create()->id)->status(null)->one();

    $invalidations = [];
    Event::listen(TagsInvalidated::class, function (TagsInvalidated $event) use (&$invalidations): void {
        $invalidations[] = (array) $event->tags;
    });

    $this->travel(1)->minutes();
    $entry->title = 'Changed';

    expect(app(ElementWrites::class)->saveElement($entry))->toBeTrue();

    $revisionIds = Entry::find()->revisionOf($entry)->status(null)->ids();

    expect($revisionIds)->toHaveCount(2)
        ->and($invalidations)->toHaveCount(1)
        ->and($invalidations[0])->toEqualCanonicalizing([
            'element::'.Entry::class.'::*',
            "element::$entry->id",
            "element::$revisionIds[0]",
            "element::$revisionIds[1]",
            'element::'.Entry::class.'::revisions',
            'element::'.Entry::class."::entryType:$entry->typeId",
            'element::'.Entry::class."::section:$section->id",
        ]);
});

it('invalidates a save’s caches before ElementSaved fires, so its listeners read fresh cached queries', function (): void {
    $entry = EntryModel::factory()->createElement(['title' => 'Old title']);

    expect(Entry::find()->id($entry->id)->cache()->one()->title)->toBe('Old title');

    $invalidated = [];
    Event::listen(TagsInvalidated::class, function (TagsInvalidated $event) use (&$invalidated): void {
        array_push($invalidated, ...(array) $event->tags);
    });

    $titlesInListener = [];
    $invalidatedInListener = [];
    Event::listen(function (ElementSaved $event) use ($entry, &$titlesInListener, &$invalidated, &$invalidatedInListener): void {
        if ($event->element->id === $entry->id) {
            $titlesInListener[] = Entry::find()->id($entry->id)->cache()->one()->title;
            $invalidatedInListener[] = in_array("element::$entry->id", $invalidated, true);
        }
    });

    $entry->title = 'New title';

    expect(app(ElementWrites::class)->saveElement($entry))->toBeTrue()
        ->and($titlesInListener)->toBe(['New title'])
        ->and($invalidatedInListener)->toBe([true])
        ->and(Entry::find()->id($entry->id)->cache()->one()->title)->toBe('New title');
});

it('invalidates a save’s caches once an enclosing transaction commits', function (): void {
    $entry = EntryModel::factory()->createElement(['title' => 'Old title']);
    $outerLevel = DB::transactionLevel();

    $invalidations = [];
    Event::listen(TagsInvalidated::class, function (TagsInvalidated $event) use (&$invalidations): void {
        $invalidations[] = ['level' => DB::transactionLevel(), 'tags' => (array) $event->tags];
    });

    DB::beginTransaction();
    $entry->title = 'New title';

    expect(app(ElementWrites::class)->saveElement($entry))->toBeTrue()
        ->and($invalidations)->toBe([]);

    DB::commit();

    expect($invalidations)->toHaveCount(1)
        ->and($invalidations[0]['level'])->toBe($outerLevel)
        ->and($invalidations[0]['tags'])->toContain("element::$entry->id");
});

it('bypasses queries cached with a composite dependency while any tags are pending', function (): void {
    $entry = EntryModel::factory()->createElement(['title' => 'Old title']);
    $cachedTitle = fn (): string => Entry::find()->id($entry->id)
        ->cache(3600, new AnyDependency([new TagDependency(['element::'.User::class])]))
        ->one()->title;

    expect($cachedTitle())->toBe('Old title');

    DB::beginTransaction();
    DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->update(['title' => 'New title']);
    app(ElementCaches::class)->invalidateForElementType(User::class);

    expect($cachedTitle())->toBe('New title');

    DB::rollBack();
});

it('keeps a save’s caches pending when an enclosing transaction rolls back', function (): void {
    $entry = EntryModel::factory()->createElement(['title' => 'Old title']);
    $cachedTitle = fn (): string => Entry::find()->id($entry->id)->cache()->one()->title;

    expect($cachedTitle())->toBe('Old title');

    $invalidated = [];
    Event::listen(TagsInvalidated::class, function (TagsInvalidated $event) use (&$invalidated): void {
        array_push($invalidated, ...(array) $event->tags);
    });

    DB::beginTransaction();
    $entry->title = 'New title';

    expect(app(ElementWrites::class)->saveElement($entry))->toBeTrue()
        ->and($cachedTitle())->toBe('New title')
        ->and($invalidated)->toBe([]);

    DB::rollBack();

    expect($cachedTitle())->toBe('Old title')
        ->and($invalidated)->toBe([]);

    app()->terminate();

    expect($invalidated)->toContain("element::$entry->id");
});

it('invalidates each element’s caches before its ElementSaved fires during bulk resaves', function (): void {
    $entries = [
        EntryModel::factory()->createElement(),
        EntryModel::factory()->createElement(),
    ];
    $ids = array_map(fn (Entry $entry) => $entry->id, $entries);

    $invalidated = [];
    Event::listen(TagsInvalidated::class, function (TagsInvalidated $event) use (&$invalidated): void {
        array_push($invalidated, ...(array) $event->tags);
    });

    $invalidatedInListeners = [];
    Event::listen(function (ElementSaved $event) use ($ids, &$invalidated, &$invalidatedInListeners): void {
        if (in_array($event->element->id, $ids, true)) {
            $invalidatedInListeners[$event->element->id] = in_array("element::{$event->element->id}", $invalidated, true);
        }
    });

    app(ElementWrites::class)->resaveElements(Entry::find()->id($ids));

    expect($invalidatedInListeners)->toEqual(array_fill_keys($ids, true));
});

dataset('archived or trashed entries', [
    'archived' => function (Entry $entry): Entry {
        $entry->archived = true;
        expect(app(ElementWrites::class)->saveElement($entry, propagate: false))->toBeTrue();

        return $entry;
    },
    'trashed' => function (Entry $entry): Entry {
        Elements::deleteElement($entry);

        return Entry::find()->id($entry->id)->trashed()->one();
    },
]);

function createEntryInTwoSites(): array
{
    $otherSite = Site::factory()->create();
    Sites::refreshSites();
    $entryType = EntryType::factory()->create(['titleTranslationMethod' => TranslationMethod::None->value]);
    $section = Section::factory()->withEntryTypes($entryType)->withSites($otherSite)->create();
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => 'Original']);
    expect(app(ElementWrites::class)->saveElement($entry))->toBeTrue();

    return [$entry, $otherSite->id];
}

it('updates the other site’s copy of an archived or trashed entry', function (Closure $leaveEntry, Closure $updateOtherSite): void {
    [$entry, $otherSiteId] = createEntryInTwoSites();

    $entry = $leaveEntry($entry);
    $entry->title = 'Changed';
    $updateOtherSite($entry, $otherSiteId);

    expect(DB::table(Table::ELEMENTS_SITES)->where(['elementId' => $entry->id, 'siteId' => $otherSiteId])->pluck('title')->all())
        ->toBe(['Changed']);
})->with('archived or trashed entries')->with([
    'saved' => function (Entry $entry): void {
        expect(app(ElementWrites::class)->saveElement($entry))->toBeTrue();
    },
    'propagated' => function (Entry $entry, int $siteId): void {
        app(ElementWrites::class)->propagateElement($entry, $siteId);
    },
]);

it('propagates an archived or trashed entry in bulk', function (Closure $leaveEntry): void {
    [$entry, $otherSiteId] = createEntryInTwoSites();
    $siteRows = fn () => DB::table(Table::ELEMENTS_SITES)->where(['elementId' => $entry->id, 'siteId' => $otherSiteId]);
    $siteSettingsId = $siteRows()->value('id');

    $entry = $leaveEntry($entry);
    $criteria = ['id' => $entry->id, 'status' => null, 'archived' => $entry->archived, 'trashed' => null];
    $this->writes->propagateElements(Entry::find()->id($entry->id)->status(null)->archived($entry->archived)->trashed(null), $otherSiteId);
    new PropagateElements(elementType: Entry::class, criteria: $criteria, siteId: $otherSiteId)->handle();

    expect($siteRows()->pluck('id')->all())->toBe([$siteSettingsId]);

    $siteRows()->delete();
    $this->writes->propagateElements(Entry::find()->id($entry->id)->status(null)->archived($entry->archived)->trashed(null), $otherSiteId);

    expect($siteRows()->count())->toBe(1);
})->with('archived or trashed entries');

it('keeps the other site’s content in revisions of an archived or trashed entry', function (Closure $leaveEntry): void {
    $otherSite = Site::factory()->create();
    Sites::refreshSites();
    $entryType = EntryType::factory()->create(['titleTranslationMethod' => TranslationMethod::Site->value]);
    $section = Section::factory()->withEntryTypes($entryType)->withSites($otherSite)->create(['enableVersioning' => true]);
    $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => 'Primary']);
    expect($this->writes->saveElement($entry))->toBeTrue();

    $otherSiteEntry = Entry::find()->id($entry->id)->siteId($otherSite->id)->one();
    $otherSiteEntry->title = 'Other site';
    expect($this->writes->saveElement($otherSiteEntry))->toBeTrue();

    DB::table(Table::ELEMENTS)
        ->where('canonicalId', $entry->id)
        ->whereNotNull('revisionId')
        ->update(['dateCreated' => '2000-01-01 00:00:00']);

    $entry = $leaveEntry(Entry::find()->id($entry->id)->one());
    $entry->title = 'Primary changed';
    expect($this->writes->saveElement($entry))->toBeTrue();

    $revisionId = DB::table(Table::ELEMENTS)
        ->where('canonicalId', $entry->id)
        ->whereNotNull('revisionId')
        ->max('id');

    expect(DB::table(Table::ELEMENTS_SITES)->where(['elementId' => $revisionId, 'siteId' => $otherSite->id])->value('title'))
        ->toBe('Other site');
})->with('archived or trashed entries');

it('updates the other site’s copy when it’s disabled for its site', function (): void {
    [$entry, $otherSiteId] = createEntryInTwoSites();
    $entry->setEnabledForSite([Sites::getPrimarySite()->id => true, $otherSiteId => false]);
    expect($this->writes->saveElement($entry))->toBeTrue();

    $entry->title = 'Changed';
    expect($this->writes->saveElement($entry))->toBeTrue();

    $siteRows = DB::table(Table::ELEMENTS_SITES)->where(['elementId' => $entry->id, 'siteId' => $otherSiteId])->get();
    expect($siteRows)->toHaveCount(1)
        ->and($siteRows[0]->title)->toBe('Changed')
        ->and((bool) $siteRows[0]->enabled)->toBeFalse();
});

it('updates the other site’s copy when propagating an entry with an unsaved archived state', function (): void {
    [$entry, $otherSiteId] = createEntryInTwoSites();

    $entry->archived = true;
    $entry->title = 'Changed';
    $this->writes->propagateElement($entry, $otherSiteId);

    expect(DB::table(Table::ELEMENTS_SITES)->where(['elementId' => $entry->id, 'siteId' => $otherSiteId])->pluck('title')->all())
        ->toBe(['Changed']);
});
