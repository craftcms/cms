<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;

beforeEach(function (): void {
    $field = Field::factory()->create([
        'handle' => 'myEntries',
        'type' => Entries::class,
    ]);
    FieldLayout::factory()->forField($field)->create(['type' => User::class]);
    app(Fields::class)->invalidateCaches();
    app(Fields::class)->refreshFields();

    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create();
    $this->secondSite = Site::factory()->create();
    Sites::refreshSites();
    SectionSiteSettings::factory()->create([
        'sectionId' => $section->id,
        'siteId' => $this->secondSite->id,
        'hasUrls' => true,
    ]);
    Sections::refreshSections();

    $entry = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->createElement(['title' => 'Primary title']);
    $entry->propagateAll = true;
    Elements::saveElement($entry);
    $entryId = $entry->id;
    $secondSiteEntry = Entry::find()->id($entryId)->siteId($this->secondSite->id)->status(null)->firstOrFail();
    $secondSiteEntry->title = 'Second title';
    Elements::saveElement($secondSiteEntry);

    $user = User::findOne();
    $user->setFieldValue('myEntries', [$entryId]);
    Elements::saveElement($user);
    $this->userId = $user->id;
});

it('relates elements from the current site to non-localized sources', function (bool $eagerLoad): void {
    Sites::setCurrentSite($this->secondSite->id);

    $query = User::find()->id($this->userId);
    if ($eagerLoad) {
        $query->with('myEntries');
    }

    expect($query->firstOrFail()->myEntries->one()?->title)->toBe('Second title');
})->with([
    'lazy' => false,
    'eager' => true,
]);
