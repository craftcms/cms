<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Events\ElementsMerged;
use CraftCms\Cms\Element\Operations\ElementDeletions;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Search\Jobs\FindAndReplace;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(User::findOne());

    $this->field = Field::factory()->create([
        'handle' => 'relatedEntries',
        'type' => Entries::class,
    ]);

    $this->fieldLayout = FieldLayout::factory()->forField($this->field)->create();

    $this->section = Section::factory()->create([
        'handle' => 'mergeTestSection',
    ]);

    $this->entryType = EntryType::factory()->create([
        'fieldLayoutId' => $this->fieldLayout->id,
    ]);

    app(Fields::class)->invalidateCaches();
    app(Fields::class)->refreshFields();

    $this->mergedEntryModel = EntryModel::factory()
        ->forSection($this->section)
        ->forEntryType($this->entryType)
        ->title('Merged entry')
        ->create();
    $this->mergedEntryModel->element->update(['fieldLayoutId' => $this->fieldLayout->id]);

    $this->prevailingEntryModel = EntryModel::factory()
        ->forSection($this->section)
        ->forEntryType($this->entryType)
        ->title('Prevailing entry')
        ->create();
    $this->prevailingEntryModel->element->update(['fieldLayoutId' => $this->fieldLayout->id]);

    $this->mergedEntry = entryQuery()->id($this->mergedEntryModel->id)->status(null)->firstOrFail();
    $this->prevailingEntry = entryQuery()->id($this->prevailingEntryModel->id)->status(null)->firstOrFail();
});

function createRelatedEntrySource(Section $section, EntryType $entryType, FieldLayout $fieldLayout): EntryElement
{
    $entryModel = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->create();

    $entryModel->element->update(['fieldLayoutId' => $fieldLayout->id]);

    return entryQuery()->id($entryModel->id)->status(null)->firstOrFail();
}

test('replaces related field values with the prevailing element id', function (): void {
    $source = createRelatedEntrySource($this->section, $this->entryType, $this->fieldLayout);
    $source->setFieldValue('relatedEntries', [$this->mergedEntry->id]);

    app(Elements::class)->saveElement($source);

    Queue::fake();
    Event::fake([ElementsMerged::class]);

    $success = app(ElementDeletions::class)->mergeElements($this->mergedEntry, $this->prevailingEntry);

    $reloadedSource = entryQuery()->id($source->id)->status(null)->firstOrFail();
    $relations = DB::table(Table::RELATIONS)
        ->where('sourceId', $source->id)
        ->where('fieldId', $this->field->id)
        ->orderBy('sortOrder')
        ->pluck('targetId')
        ->all();

    expect($success)->toBeTrue()
        ->and($relations)->toBe([$this->prevailingEntry->id])
        ->and(DB::table(Table::ELEMENTS)->where('id', $this->mergedEntry->id)->value('dateDeleted'))->not->toBeNull();

    Event::assertDispatched(fn (ElementsMerged $event) => $event->mergedElementId === $this->mergedEntry->id
        && $event->prevailingElementId === $this->prevailingEntry->id);
});

test('deduplicates related field values when the prevailing element is already selected', function (): void {
    $source = createRelatedEntrySource($this->section, $this->entryType, $this->fieldLayout);
    $source->setFieldValue('relatedEntries', [$this->mergedEntry->id, $this->prevailingEntry->id]);

    app(Elements::class)->saveElement($source);

    Queue::fake();

    app(ElementDeletions::class)->mergeElements($this->mergedEntry, $this->prevailingEntry);

    $reloadedSource = entryQuery()->id($source->id)->status(null)->firstOrFail();

    expect($reloadedSource->getFieldValue('relatedEntries')->ids())->toBe([$this->prevailingEntry->id]);
});

test('updates remaining relation rows to the prevailing element id', function (): void {
    $source = createRelatedEntrySource($this->section, $this->entryType, $this->fieldLayout);

    DB::table(Table::RELATIONS)->insert([
        'fieldId' => $this->field->id,
        'sourceId' => $source->id,
        'sourceSiteId' => $source->siteId,
        'targetId' => $this->mergedEntry->id,
        'sortOrder' => 1,
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => Str::uuid()->toString(),
    ]);

    Queue::fake();

    app(ElementDeletions::class)->mergeElements($this->mergedEntry, $this->prevailingEntry);

    expect(DB::table(Table::RELATIONS)
        ->where('sourceId', $source->id)
        ->where('fieldId', $this->field->id)
        ->pluck('targetId')
        ->all())->toBe([$this->prevailingEntry->id]);
});

test('updates structure rows to the prevailing element id', function (): void {
    $structureId = DB::table(Table::STRUCTURES)->insertGetId([
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => Str::uuid()->toString(),
    ]);

    DB::table(Table::STRUCTUREELEMENTS)->insert([
        'elementId' => $this->mergedEntry->id,
        'structureId' => $structureId,
        'lft' => 1,
        'rgt' => 2,
        'level' => 0,
        'uid' => Str::uuid()->toString(),
        'dateCreated' => now(),
        'dateUpdated' => now(),
    ]);

    Queue::fake();

    app(ElementDeletions::class)->mergeElements($this->mergedEntry, $this->prevailingEntry);

    expect(DB::table(Table::STRUCTUREELEMENTS)
        ->where('structureId', $structureId)
        ->pluck('elementId')
        ->all())->toBe([$this->prevailingEntry->id]);
});

test('deletes duplicate structure rows when the prevailing element is already in the structure', function (): void {
    $structureId = DB::table(Table::STRUCTURES)->insertGetId([
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => Str::uuid()->toString(),
    ]);

    DB::table(Table::STRUCTUREELEMENTS)->insert([
        [
            'elementId' => $this->mergedEntry->id,
            'structureId' => $structureId,
            'lft' => 1,
            'rgt' => 2,
            'level' => 0,
            'uid' => Str::uuid()->toString(),
            'dateCreated' => now(),
            'dateUpdated' => now(),
        ],
        [
            'elementId' => $this->prevailingEntry->id,
            'structureId' => $structureId,
            'lft' => 3,
            'rgt' => 4,
            'level' => 0,
            'uid' => Str::uuid()->toString(),
            'dateCreated' => now(),
            'dateUpdated' => now(),
        ],
    ]);

    Queue::fake();

    app(ElementDeletions::class)->mergeElements($this->mergedEntry, $this->prevailingEntry);

    expect(DB::table(Table::STRUCTUREELEMENTS)
        ->where('structureId', $structureId)
        ->count())->toBe(1)
        ->and(DB::table(Table::STRUCTUREELEMENTS)
            ->where('structureId', $structureId)
            ->value('elementId'))->toBe($this->prevailingEntry->id);
});

test('bounds duplicate relation and structure queries', function (): void {
    $sourceEntries = collect([
        createRelatedEntrySource($this->section, $this->entryType, $this->fieldLayout),
        createRelatedEntrySource($this->section, $this->entryType, $this->fieldLayout),
    ]);
    $now = now();

    DB::table(Table::RELATIONS)->insert($sourceEntries->map(fn (EntryElement $source) => [
        'fieldId' => $this->field->id,
        'sourceId' => $source->id,
        'sourceSiteId' => $source->siteId,
        'targetId' => $this->mergedEntry->id,
        'sortOrder' => 1,
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => Str::uuid()->toString(),
    ])->all());

    $structureIds = collect(range(1, 2))->map(fn () => DB::table(Table::STRUCTURES)->insertGetId([
        'dateCreated' => $now,
        'dateUpdated' => $now,
        'uid' => Str::uuid()->toString(),
    ]));

    DB::table(Table::STRUCTUREELEMENTS)->insert($structureIds->map(fn (int $structureId) => [
        'elementId' => $this->mergedEntry->id,
        'structureId' => $structureId,
        'lft' => 1,
        'rgt' => 2,
        'level' => 0,
        'uid' => Str::uuid()->toString(),
        'dateCreated' => $now,
        'dateUpdated' => $now,
    ])->all());

    $duplicateQueryCount = 0;

    DB::listen(function (QueryExecuted $query) use (&$duplicateQueryCount): void {
        if (str_starts_with($query->sql, 'select exists') && (str_contains($query->sql, Table::RELATIONS) || str_contains($query->sql, Table::STRUCTUREELEMENTS))) {
            $duplicateQueryCount++;
        }
    });

    Queue::fake();

    app(ElementDeletions::class)->mergeElements($this->mergedEntry, $this->prevailingEntry);

    expect($duplicateQueryCount)->toBeLessThanOrEqual(2);
});

test('dispatches find and replace jobs for entry reference tags', function (): void {
    Queue::fake();

    app(ElementDeletions::class)->mergeElements($this->mergedEntry, $this->prevailingEntry);

    Queue::assertPushed(FindAndReplace::class, fn (FindAndReplace $job) => $job->find === '{entry:'.$this->mergedEntry->id.':'
        && $job->replace === '{entry:'.$this->prevailingEntry->id.':'
        && $job->afterCommit === true);

    Queue::assertPushed(FindAndReplace::class, fn (FindAndReplace $job) => $job->find === '{entry:'.$this->mergedEntry->id.'}'
        && $job->replace === '{entry:'.$this->prevailingEntry->id.'}'
        && $job->afterCommit === true);

    Queue::assertPushed(FindAndReplace::class, 2);
});

test('queries unique related elements when a relation source site id is null', function (): void {
    $secondSite = Site::factory()->create();
    Sites::refreshSites();

    $sourceModel = EntryModel::factory()
        ->forSection($this->section)
        ->forEntryType($this->entryType)
        ->create();
    $sourceModel->element->update(['fieldLayoutId' => $this->fieldLayout->id]);
    $sourceModel->element->siteSettings()->create(['siteId' => $secondSite->id]);
    $sourceModel->section->siteSettings()->create(['siteId' => $secondSite->id]);

    DB::table(Table::RELATIONS)->insert([
        'fieldId' => $this->field->id,
        'sourceId' => $sourceModel->id,
        'sourceSiteId' => null,
        'targetId' => $this->mergedEntry->id,
        'sortOrder' => 1,
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => Str::uuid()->toString(),
    ]);

    Queue::fake();

    app(ElementDeletions::class)->mergeElements($this->mergedEntry, $this->prevailingEntry);

    expect(DB::table(Table::RELATIONS)
        ->where('sourceId', $sourceModel->id)
        ->where('fieldId', $this->field->id)
        ->value('targetId'))->toBe($this->prevailingEntry->id);
});

test('updates child URIs in every site when the prevailing element takes over a structure node', function (): void {
    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $pagesSection = createSectionWithUriFormats(SectionType::Structure, $this->entryType, [
        $primarySiteId => 'pages/{slug}',
        $otherSiteId => "{parent.uri ?? 'pages'}/{slug}",
    ]);
    $newsSection = createSectionWithUriFormats(SectionType::Channel, $this->entryType, [
        $primarySiteId => 'news/{slug}',
        $otherSiteId => 'news/{slug}',
    ]);
    $siteIds = [$otherSiteId, $primarySiteId];
    $mergedParent = saveEntryWithSlug($pagesSection, $this->entryType, 'old-parent', $siteIds);
    $child = saveEntryWithSlug($pagesSection, $this->entryType, 'child', $siteIds, $mergedParent->id);
    $grandchild = saveEntryWithSlug($pagesSection, $this->entryType, 'grandchild', $siteIds, $child->id);
    $prevailing = saveEntryWithSlug($newsSection, $this->entryType, 'new-parent', $siteIds);

    expect(elementUri($grandchild->id, $otherSiteId))->toBe('pages/old-parent/child/grandchild');

    expect(app(ElementDeletions::class)->mergeElements(
        entryQuery()->id($mergedParent->id)->siteId($primarySiteId)->one(),
        entryQuery()->id($prevailing->id)->siteId($primarySiteId)->one(),
    ))->toBeTrue()
        ->and(entryQuery()->id($child->id)->siteId($primarySiteId)->one()->getParent()?->id)->toBe($prevailing->id)
        ->and(elementUri($child->id, $primarySiteId))->toBe('pages/child')
        ->and(elementUri($child->id, $otherSiteId))->toBe('news/new-parent/child')
        ->and(elementUri($grandchild->id, $otherSiteId))->toBe('news/new-parent/child/grandchild');
});
