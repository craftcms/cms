<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Sections;

use function Pest\Laravel\artisan;

it('refuses to merge an entry type into itself', function (): void {
    $entryTypes = app(EntryTypes::class);
    $entryType = EntryType::factory()->create(['handle' => 'article']);
    $section = Section::factory()->withEntryTypes($entryType)->create(['type' => SectionType::Channel]);
    $entryTypes->saveEntryType($entryTypes->getEntryTypeById($entryType->id));
    Sections::saveSection(Sections::getSectionById($section->id));

    artisan('craft:entry-types:merge', ['handleA' => 'article', 'handleB' => 'article', '--no-interaction' => true])
        ->expectsOutputToContain('Can’t merge an entry type into itself')
        ->assertFailed();

    $entryTypes->refreshEntryTypes();

    expect($entryTypes->getEntryTypeByHandle('article'))->not->toBeNull()
        ->and(Sections::getSectionById($section->id)->getEntryTypes())->toHaveCount(1);
});
