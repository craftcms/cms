<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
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
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

test('non-localized relation changes are recorded in UTC for every site', function () {
    $field = Field::factory()->create(['handle' => 'relatedEntries', 'type' => Entries::class]);
    app(Fields::class)->invalidateCaches();
    app(Fields::class)->refreshFields();

    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create();
    $secondSite = Site::factory()->create();
    Sites::refreshSites();
    SectionSiteSettings::factory()->create(['sectionId' => $section->id, 'siteId' => $secondSite->id]);
    Sections::refreshSections();

    $entryId = EntryModel::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->withFieldLayout(FieldLayout::factory()->forField($field))
        ->enabledForSites($secondSite)
        ->create()
        ->id;

    Date::setTestNow(Date::parse('2026-12-14 10:00:00', 'UTC')->setTimezone('America/Los_Angeles'));

    $entry = Entry::find()->id($entryId)->status(null)->firstOrFail();
    $entry->setFieldValue('relatedEntries', []);
    expect(Elements::saveElement($entry, propagate: false))->toBeTrue();

    expect(DB::table(Table::CHANGEDFIELDS)
        ->where('elementId', $entryId)
        ->where('fieldId', $field->id)
        ->pluck('dateUpdated', 'siteId')
        ->map(fn (string $date): string => substr($date, 0, 19))
        ->sortKeys()
        ->all())->toBe([
            $entry->siteId => '2026-12-14 10:00:00',
            $secondSite->id => '2026-12-14 10:00:00',
        ]);
});
