<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Search\Jobs\UpdateSearchIndex;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Support\Facades\DB;

it('can be instantiated with element type only', function (): void {
    $job = new UpdateSearchIndex(
        elementType: EntryElement::class,
    );

    expect($job->elementType)->toBe(EntryElement::class)
        ->and($job->elementId)->toBeNull()
        ->and($job->siteId)->toBe('*')
        ->and($job->fieldHandles)->toBeNull()
        ->and($job->queued)->toBeFalse();
});

it('provides a description', function (): void {
    $job = new UpdateSearchIndex(
        elementType: EntryElement::class,
    );

    $description = $job->getDescription();

    expect($description)->toContain('search');
});

it('can execute on entries', function (): void {
    $entries = Entry::factory()->count(2)->create();

    DB::table(Table::SEARCHINDEX)
        ->whereIn('elementId', $entries->pluck('id'))
        ->delete();

    $job = new UpdateSearchIndex(
        elementType: EntryElement::class,
    );

    $job->handle();

    expect(DB::table(Table::SEARCHINDEX)
        ->whereIn('elementId', $entries->pluck('id'))
        ->distinct()
        ->count('elementId'))->toBe($entries->count());
});

it('can execute queued updates on the sync queue', function (): void {
    $entry = Entry::factory()->create();
    $siteId = Sites::getCurrentSite()->id;

    DB::table(Table::SEARCHINDEX)
        ->where('elementId', $entry->id)
        ->delete();

    $jobId = DB::table(Table::SEARCHINDEXQUEUE)->insertGetId([
        'elementId' => $entry->id,
        'siteId' => $siteId,
        'reserved' => false,
    ]);

    dispatch_sync(new UpdateSearchIndex(
        elementType: EntryElement::class,
        elementId: $entry->id,
        siteId: $siteId,
        queued: true,
    ));

    expect(DB::table(Table::SEARCHINDEX)
        ->where('elementId', $entry->id)
        ->exists())->toBeTrue()
        ->and(DB::table(Table::SEARCHINDEXQUEUE)
            ->where('id', $jobId)
            ->exists())->toBeFalse();
});

it('throws exception when queued with non-int element id', function (): void {
    $job = new UpdateSearchIndex(
        elementType: EntryElement::class,
        elementId: [1, 2, 3],
        siteId: 1,
        queued: true,
    );

    expect(fn () => $job->handle())->toThrow(InvalidArgumentException::class);
});

it('throws exception when queued with non-int site id', function (): void {
    $job = new UpdateSearchIndex(
        elementType: EntryElement::class,
        elementId: 1,
        siteId: '*',
        queued: true,
    );

    expect(fn () => $job->handle())->toThrow(InvalidArgumentException::class);
});
