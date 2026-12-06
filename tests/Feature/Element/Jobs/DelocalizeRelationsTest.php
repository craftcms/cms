<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Events\ElementCachesInvalidated;
use CraftCms\Cms\Element\Jobs\DelocalizeRelations;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->primarySite = Sites::getPrimarySite();
    $this->secondarySite = Site::factory()->create(['groupId' => $this->primarySite->groupId]);
    Sites::refreshSites();

    $this->field = Field::factory()->create([
        'handle' => 'relatedEntries',
        'type' => Entries::class,
        'translationMethod' => 'site',
    ]);

    $this->insertRelation = function (int $sourceId, ?int $siteId, int $targetId): void {
        $now = now();

        DB::table(Table::RELATIONS)->insert([
            'fieldId' => $this->field->id,
            'sourceId' => $sourceId,
            'sourceSiteId' => $siteId,
            'targetId' => $targetId,
            'sortOrder' => 1,
            'uid' => Str::uuid(),
            'dateCreated' => $now,
            'dateUpdated' => $now,
        ]);
    };

    $this->relations = fn () => DB::table(Table::RELATIONS)
        ->where('fieldId', $this->field->id)
        ->orderBy('sourceId')
        ->get(['sourceId', 'sourceSiteId', 'targetId'])
        ->map(fn (object $row) => (array) $row)
        ->all();
});

it('keeps one set of relations per source when the field stops localizing them', function () {
    $entry = Entry::factory()->create();
    SectionSiteSettings::factory()->create([
        'sectionId' => $entry->sectionId,
        'siteId' => $this->secondarySite->id,
    ]);
    $source = entryQuery()->id($entry->id)->status(null)->one();
    $source->setEnabledForSite([$this->primarySite->id => true, $this->secondarySite->id => true]);
    expect(Elements::saveElement($source))->toBeTrue();

    $secondarySiteSource = Entry::factory()->create();
    DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $secondarySiteSource->id)
        ->update(['siteId' => $this->secondarySite->id]);

    $primaryTarget = Entry::factory()->create();
    $secondaryTarget = Entry::factory()->create();

    ($this->insertRelation)($source->id, $this->secondarySite->id, $secondaryTarget->id);
    ($this->insertRelation)($source->id, $this->primarySite->id, $primaryTarget->id);
    ($this->insertRelation)($secondarySiteSource->id, $this->secondarySite->id, $secondaryTarget->id);

    Fields::refreshFields();
    $field = Fields::getFieldById($this->field->id);
    $field->translationMethod = 'none';
    expect(Fields::saveField($field))->toBeTrue(Json::encode($field->errors()->toArray()));

    expect(($this->relations)())->toBe([
        ['sourceId' => $source->id, 'sourceSiteId' => null, 'targetId' => $primaryTarget->id],
        ['sourceId' => $secondarySiteSource->id, 'sourceSiteId' => null, 'targetId' => $secondaryTarget->id],
    ]);

    foreach ([$this->primarySite, $this->secondarySite] as $site) {
        expect(entryQuery()->siteId($site->id)->status(null)->relatedTo($primaryTarget->id)->ids())->toBe([$source->id])
            ->and(entryQuery()->siteId($site->id)->status(null)->relatedTo($secondaryTarget->id)->ids())
            ->toBe($site === $this->secondarySite ? [$secondarySiteSource->id] : []);
    }
});

it('keeps relations saved globally since the field stopped localizing them', function () {
    $source = Entry::factory()->create();
    $oldTarget = Entry::factory()->create();
    $newTarget = Entry::factory()->create();

    ($this->insertRelation)($source->id, $this->primarySite->id, $oldTarget->id);
    ($this->insertRelation)($source->id, $this->secondarySite->id, $oldTarget->id);
    ($this->insertRelation)($source->id, null, $newTarget->id);
    $this->field->update(['translationMethod' => 'none']);

    new DelocalizeRelations(fieldId: $this->field->id)->handle();

    expect(($this->relations)())->toBe([
        ['sourceId' => $source->id, 'sourceSiteId' => null, 'targetId' => $newTarget->id],
    ]);
});

it('gives every site the kept field value when the field stops localizing its relations', function () {
    [$source, $primaryTarget] = createSourceWithSiteValues($this->field, $this->primarySite, $this->secondarySite);

    $field = Fields::getFieldById($this->field->id);
    $field->translationMethod = 'none';
    expect(Fields::saveField($field))->toBeTrue(Json::encode($field->errors()->toArray()));

    foreach ([$this->primarySite, $this->secondarySite] as $site) {
        expect(entryQuery()->siteId($site->id)->id($source->id)->status(null)->one()->getFieldValue('relatedEntries')->ids())
            ->toBe([$primaryTarget->id]);
    }

    expect(Json::decode(DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $source->id)
        ->where('siteId', $this->secondarySite->id)
        ->value('content'))[GENERATED_FIELD_UID])->toBe($primaryTarget->title);
});

it('keeps relations cleared since the field stopped localizing them', function () {
    [$source] = createSourceWithSiteValues($this->field, $this->primarySite, $this->secondarySite);

    Queue::fake();
    $field = Fields::getFieldById($this->field->id);
    $field->translationMethod = 'none';
    expect(Fields::saveField($field))->toBeTrue(Json::encode($field->errors()->toArray()));
    Fields::invalidateCaches();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $secondarySiteSource = entryQuery()->siteId($this->secondarySite->id)->id($source->id)->status(null)->one();
    $secondarySiteSource->setFieldValue('relatedEntries', []);
    expect(Elements::saveElement($secondarySiteSource))->toBeTrue();

    new DelocalizeRelations(fieldId: $this->field->id)->handle();

    expect(DB::table(Table::RELATIONS)->where('sourceId', $source->id)->exists())->toBeFalse()
        ->and(entryQuery()->siteId($this->primarySite->id)->id($source->id)->status(null)->one()->getFieldValue('relatedEntries')->ids())
        ->toBe([]);
});

it('leaves relations alone when the field is translatable again', function () {
    $source = Entry::factory()->create();
    $primaryTarget = Entry::factory()->create();
    $secondaryTarget = Entry::factory()->create();

    ($this->insertRelation)($source->id, $this->primarySite->id, $primaryTarget->id);
    ($this->insertRelation)($source->id, $this->secondarySite->id, $secondaryTarget->id);

    new DelocalizeRelations(fieldId: $this->field->id)->handle();

    expect(($this->relations)())->toBe([
        ['sourceId' => $source->id, 'sourceSiteId' => $this->primarySite->id, 'targetId' => $primaryTarget->id],
        ['sourceId' => $source->id, 'sourceSiteId' => $this->secondarySite->id, 'targetId' => $secondaryTarget->id],
    ]);
});

it('invalidates element caches and reindexes sources whose values come from their relations', function () {
    $this->field->update(['searchable' => true]);
    [$source, $primaryTarget] = createSourceWithSiteValues($this->field, $this->primarySite, $this->secondarySite);

    DB::table(Table::ELEMENTS_SITES)->where('elementId', $source->id)->update(['content' => null]);
    $this->field->update(['translationMethod' => 'none']);
    Fields::invalidateCaches();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    Event::fake([ElementCachesInvalidated::class]);
    new DelocalizeRelations(fieldId: $this->field->id)->handle();

    Event::assertDispatched(ElementCachesInvalidated::class);
    expect(DB::table(Table::SEARCHINDEX)
        ->where('elementId', $source->id)
        ->where('fieldId', $this->field->id)
        ->where('siteId', $this->secondarySite->id)
        ->value('keywords'))->toContain(Str::lower($primaryTarget->title));
});
