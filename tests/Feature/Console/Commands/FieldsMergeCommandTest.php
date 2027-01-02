<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Entries;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

it('reports the unknown field handle when merging fields', function (): void {
    $this->artisan('craft:fields:merge nope other')
        ->expectsOutputToContain('Invalid field handle: nope')
        ->assertFailed();
});

it('only resaves elements using either relation field before merging', function (): void {
    $first = Entry::factory()->withField('relatedPosts', Entries::class)->createElementWithFields();
    $second = Entry::factory()->withField('relatedNews', Entries::class)->createElementWithFields();
    Entry::factory()->createElement();

    $database = Storage::fake('database');
    $database->makeDirectory('migrations');
    app()->useDatabasePath($database->path(''));

    $saved = [];
    Event::listen(ElementSaving::class, function (ElementSaving $event) use (&$saved): void {
        $saved[] = $event->element->id;
    });

    $this->artisan('craft:fields:merge relatedPosts relatedNews')
        ->expectsConfirmation('Resave them now?', 'yes')
        ->expectsQuestion('Which field should persist?', 'relatedPosts')
        ->assertSuccessful();

    expect($saved)->toEqualCanonicalizing([$first->element->id, $second->element->id]);
});
