<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Jobs\ApplyNewPropagationMethod;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Models\User;
use Illuminate\Support\Facades\DB;

it('initializes duplicatedElementIds as empty array', function (): void {
    $job = new ApplyNewPropagationMethod(
        elementType: EntryElement::class,
    );

    expect($job->duplicatedElementIds)->toBe([]);
});

it('provides a description', function (): void {
    $job = new ApplyNewPropagationMethod(
        elementType: EntryElement::class,
    );

    $description = $job->getDescription();

    expect($description)->toContain('propagation method');
});

it('keeps parent URIs when splitting structure entries across sites', function (): void {
    $siteA = Sites::getPrimarySite()->id;
    $siteB = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [
        $siteA => '{parent.uri}/{slug}',
        $siteB => '{parent.uri}/{slug}',
    ]);
    saveEntryWithSlug($section, $entryType, 'first', [$siteA, $siteB]);
    $parent = saveEntryWithSlug($section, $entryType, 'parent', [$siteA, $siteB]);
    $child = saveEntryWithSlug($section, $entryType, 'child', [$siteA, $siteB], $parent->id);
    expect(elementUri($child->id, $siteA))->toBe('parent/child');

    Section::findOrFail($section->id)->update(['propagationMethod' => PropagationMethod::None]);
    Sections::refreshSections();
    new ApplyNewPropagationMethod(
        elementType: EntryElement::class,
        criteria: ['sectionId' => $section->id, 'structureId' => $section->structureId],
    )->handle();

    $copy = EntryElement::find()->sectionId($section->id)->siteId($siteB)->slug('child')->one();
    expect($copy->id)->not->toBe($child->id)
        ->and(elementUri($child->id, $siteA))->toBe('parent/child')
        ->and($copy->uri)->toBe('parent/child');
});

it('duplicates entries into sites they no longer propagate to', function (): void {
    $primarySite = Sites::getPrimarySite();
    $secondarySite = Site::factory()->create();
    $thirdSite = Site::factory()->create();
    Sites::refreshSites();

    $section = Section::factory()
        ->withEntryTypes($entryType = EntryType::factory()->create())
        ->create([
            'propagationMethod' => PropagationMethod::All,
            'maxAuthors' => 2,
            'enableVersioning' => false,
        ]);

    foreach ([$secondarySite, $thirdSite] as $site) {
        SectionSiteSettings::factory()->create([
            'sectionId' => $section->id,
            'siteId' => $site->id,
        ]);
    }
    Sections::refreshSections();

    $entry = Entry::factory()
        ->forSection($section)
        ->forEntryType($entryType)
        ->createElement(['title' => 'Primary title']);
    $first = User::factory()->admin()->createElement();
    $second = User::factory()->admin()->createElement();
    $authors = [$second->id, $first->id];
    $entry->setAuthorIds($authors);
    expect(Elements::saveElement($entry))->toBeTrue();

    $secondaryEntry = EntryElement::find()->id($entry->id)->siteId($secondarySite->id)->one();
    expect($secondaryEntry->getAuthorIds())->toBe($authors);
    $secondaryEntry->title = 'Secondary title';
    Elements::saveElement($secondaryEntry);

    $editor = User::factory()->withPermissions([
        "editSite:$thirdSite->uid",
        "viewEntries:$section->uid",
        "viewPeerEntries:$section->uid",
        "saveEntries:$section->uid",
        "savePeerEntries:$section->uid",
    ])->createElement(['admin' => false]);
    $original = EntryElement::find()->id($entry->id)->siteId($thirdSite->id)->one();
    expect($editor->can('save', $original))->toBeTrue()
        ->and($editor->can('changeAuthor', $original))->toBeFalse();

    $section->update(['propagationMethod' => PropagationMethod::None]);
    Sections::refreshSections();

    new ApplyNewPropagationMethod(
        elementType: EntryElement::class,
        criteria: ['sectionId' => $section->id],
    )->handle();

    $siteRows = DB::table(Table::ELEMENTS_SITES)
        ->join(Table::ENTRIES, 'entries.id', '=', 'elements_sites.elementId')
        ->join(Table::ELEMENTS, 'elements.id', '=', 'elements_sites.elementId')
        ->whereNull('elements.dateDeleted')
        ->where('entries.sectionId', $section->id)
        ->orderBy('elements_sites.siteId')
        ->get(['elements_sites.elementId', 'elements_sites.siteId', 'elements_sites.title']);

    expect($siteRows)->toHaveCount(3)
        ->and($siteRows[0]->elementId)->toBe($entry->id)
        ->and($siteRows[0]->siteId)->toBe($primarySite->id)
        ->and($siteRows[0]->title)->toBe('Primary title')
        ->and($siteRows[1]->elementId)->not->toBe($entry->id)
        ->and($siteRows[1]->siteId)->toBe($secondarySite->id)
        ->and($siteRows[1]->title)->toBe('Secondary title');

    $copy = EntryElement::find()->id($siteRows[2]->elementId)->siteId($thirdSite->id)->one();
    expect($editor->can('save', $copy))->toBeTrue()
        ->and($editor->can('changeAuthor', $copy))->toBeFalse();

    $siteAuthors = $siteRows->map(fn ($row) => EntryElement::find()->id($row->elementId)->siteId($row->siteId)->one()->getAuthorIds());
    expect($siteAuthors->all())->toBe([$authors, $authors, $authors]);
});
