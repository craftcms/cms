<?php

use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Support\Facades\Elements;

dataset('falsy-ref-values', [
    0,
    '0',
]);

it('can query entries by ref', function (): void {
    $entry = Entry::factory()->create();

    $element = Elements::getElementById($entry->id);

    expect(entryQuery()->count())->toBe(1);
    expect(entryQuery()->ref($entry->slug)->count())->toBe(1);
    expect(entryQuery()->ref("{$element->section->handle}/{$element->slug}")->count())->toBe(1);
});

it('matches any of several section/slug refs', function (): void {
    $first = Elements::getElementById(Entry::factory()->create()->id);
    $second = Elements::getElementById(Entry::factory()->create()->id);
    $third = Elements::getElementById(Entry::factory()->create()->id);

    $ids = entryQuery()
        ->ref([
            "{$first->section->handle}/{$first->slug}",
            "{$second->section->handle}/{$second->slug}",
            "{$second->section->handle}/{$third->slug}",
        ])
        ->ids();

    expect($ids)->toEqualCanonicalizing([$first->id, $second->id]);
});

it('treats falsy refs as explicit filters', function (mixed $ref): void {
    $matchingEntry = Entry::factory()->slug('0')->create();
    Entry::factory()->slug('other-entry')->create();

    expect(entryQuery()->count())->toBe(2);
    expect(entryQuery()->ref($ref)->count())->toBe(1);
    expect(entryQuery()->ref($ref)->one()?->id)->toBe($matchingEntry->id);
})->with('falsy-ref-values');
