<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Jobs\LocalizeRelations;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('provides a description', function () {
    $job = new LocalizeRelations(fieldId: 1);

    $description = $job->getDescription();

    expect($description)->toContain('Localizing relations');
});

it('leaves global relations for other fields untouched', function () {
    $field = Field::factory()->create(['translationMethod' => 'site']);
    $otherField = Field::factory()->create();
    $now = now();

    $otherRelationId = DB::table(Table::RELATIONS)->insertGetId([
        'fieldId' => $otherField->id,
        'sourceId' => Entry::factory()->create()->id,
        'sourceSiteId' => null,
        'targetId' => Entry::factory()->create()->id,
        'sortOrder' => 1,
        'uid' => Str::uuid(),
        'dateCreated' => $now,
        'dateUpdated' => $now,
    ]);

    new LocalizeRelations(fieldId: $field->id)->handle();

    expect(DB::table(Table::RELATIONS)->where('fieldId', $otherField->id)->pluck('sourceSiteId', 'id')->all())
        ->toBe([$otherRelationId => null]);
});

it('can be retried after localizing a relation fails', function () {
    $field = Field::factory()->create(['translationMethod' => 'site']);
    $source = Entry::factory()->create();
    $target = Entry::factory()->create();
    $primarySite = Sites::getPrimarySite();
    $secondarySite = Site::factory()->create([
        'groupId' => $primarySite->groupId,
        'sortOrder' => 0,
    ]);
    $relationUid = Str::uuid();
    $now = now();

    DB::table(Table::RELATIONS)->insert([
        'fieldId' => $field->id,
        'sourceId' => $source->id,
        'sourceSiteId' => null,
        'targetId' => $target->id,
        'sortOrder' => 1,
        'uid' => $relationUid,
        'dateCreated' => $now,
        'dateUpdated' => $now,
    ]);

    $conflictingRelationId = DB::table(Table::RELATIONS)->insertGetId([
        'fieldId' => $field->id,
        'sourceId' => $source->id,
        'sourceSiteId' => $secondarySite->id,
        'targetId' => $target->id,
        'sortOrder' => 1,
        'uid' => Str::uuid(),
        'dateCreated' => $now,
        'dateUpdated' => $now,
    ]);

    $job = new LocalizeRelations(fieldId: $field->id);

    expect(fn () => $job->handle())->toThrow(QueryException::class);

    expect(DB::table(Table::RELATIONS)
        ->where('fieldId', $field->id)
        ->whereNull('sourceSiteId')
        ->exists())->toBeTrue();

    DB::table(Table::RELATIONS)->where('id', $conflictingRelationId)->delete();

    $job->handle();

    expect(DB::table(Table::RELATIONS)
        ->where('uid', $relationUid)
        ->value('sourceSiteId'))->toBe($primarySite->id);

    expect(DB::table(Table::RELATIONS)
        ->where('fieldId', $field->id)
        ->where('sourceId', $source->id)
        ->where('targetId', $target->id)
        ->orderBy('sourceSiteId')
        ->pluck('sourceSiteId')
        ->all())->toBe(Sites::getAllSiteIds()->sort()->values()->all());
});

it('keeps other sites’ relations when a source is saved before its relations are localized', function () {
    $primarySite = Sites::getPrimarySite();
    $secondarySite = Site::factory()->create(['groupId' => $primarySite->groupId]);
    Sites::refreshSites();
    $field = Field::factory()->create([
        'handle' => 'relatedEntries',
        'type' => Entries::class,
        'translationMethod' => 'site',
    ]);
    [$source, $primaryTarget, $secondaryTarget] = createSourceWithSiteValues($field, $primarySite, $secondarySite);

    DB::table(Table::RELATIONS)->where('sourceId', $source->id)->where('sourceSiteId', $secondarySite->id)->delete();
    DB::table(Table::RELATIONS)->where('sourceId', $source->id)->update(['sourceSiteId' => null]);

    $secondarySiteSource = entryQuery()->siteId($secondarySite->id)->id($source->id)->status(null)->one();
    $secondarySiteSource->setFieldValue('relatedEntries', [$secondaryTarget->id]);
    expect(Elements::saveElement($secondarySiteSource))->toBeTrue();

    expect(DB::table(Table::RELATIONS)
        ->where('sourceId', $source->id)
        ->orderBy('sourceSiteId')
        ->get(['sourceSiteId', 'targetId'])
        ->map(fn (object $row) => (array) $row)
        ->all())->toBe([
            ['sourceSiteId' => $primarySite->id, 'targetId' => $primaryTarget->id],
            ['sourceSiteId' => $secondarySite->id, 'targetId' => $secondaryTarget->id],
        ])
        ->and(entryQuery()->siteId($primarySite->id)->status(null)->relatedTo($primaryTarget->id)->ids())->toBe([$source->id]);
});
