<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Data\Site as SiteData;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;

const GENERATED_FIELD_UID = '7a2f4c1e-3b5d-4e6f-8a9b-0c1d2e3f4a5b';

/**
 * Creates an entry in both sites whose localized relation field relates a different entry in each.
 *
 * @return array{0: EntryElement, 1: EntryElement, 2: EntryElement}
 */
function createSourceWithSiteValues(Field $field, SiteData $primarySite, Site $secondarySite): array
{
    $fieldLayout = FieldLayout::factory()->forField($field)->create();
    $fieldLayout->update(['config' => [...$fieldLayout->config, 'generatedFields' => [[
        'uid' => GENERATED_FIELD_UID,
        'name' => 'Related Title',
        'handle' => 'relatedTitle',
        'template' => "{{ object.relatedEntries.one().title ?? '' }}",
    ]]]]);
    $entryType = EntryType::factory()->create(['fieldLayoutId' => $fieldLayout->id]);
    $section = Section::factory()->withEntryTypes($entryType)->create();
    SectionSiteSettings::factory()->create([
        'sectionId' => $section->id,
        'siteId' => $secondarySite->id,
    ]);
    Fields::invalidateCaches();
    Fields::refreshFields();

    [$primaryTarget, $secondaryTarget, $source] = array_map(function () use ($section, $entryType, $primarySite, $secondarySite) {
        $entry = Entry::factory()->forSection($section)->forEntryType($entryType)->createElement();
        $entry->setEnabledForSite([$primarySite->id => true, $secondarySite->id => true]);
        expect(Elements::saveElement($entry))->toBeTrue();

        return $entry;
    }, range(1, 3));

    $source->setFieldValue('relatedEntries', [$primaryTarget->id]);
    expect(Elements::saveElement($source))->toBeTrue();

    $secondarySiteSource = entryQuery()->siteId($secondarySite->id)->id($source->id)->status(null)->one();
    $secondarySiteSource->setFieldValue('relatedEntries', [$secondaryTarget->id]);
    expect(Elements::saveElement($secondarySiteSource))->toBeTrue();

    return [$source, $primaryTarget, $secondaryTarget];
}
