<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Section\Data\Section as SectionData;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Structure\Models\Structure;
use CraftCms\Cms\Structure\Models\StructureElement;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sections;
use Illuminate\Support\Facades\DB;

function createStructureHierarchy(int $levels = 3): array
{
    if ($levels < 2) {
        throw new InvalidArgumentException('Structure hierarchies require at least 2 levels.');
    }

    $structure = Structure::factory()->create();
    $structure->structureElements()->delete();

    $root = EntryModel::factory()->create();

    $rootNode = new StructureElement([
        'structureId' => $structure->id,
        'elementId' => $root->id,
    ]);
    $rootNode->makeRoot();

    $childrenIds = [];
    $nestedIds = [];
    $branchParent = $rootNode;

    for ($level = 1; $level < $levels; $level++) {
        $entry = EntryModel::factory()->create();
        $node = new StructureElement([
            'structureId' => $structure->id,
            'elementId' => $entry->id,
        ]);
        $node->appendTo($branchParent);

        $branchParent = $node;

        if ($level === 1) {
            $childrenIds[] = $entry->id;

            continue;
        }

        $nestedIds[] = $entry->id;
    }

    $sibling = EntryModel::factory()->create();

    $siblingNode = new StructureElement([
        'structureId' => $structure->id,
        'elementId' => $sibling->id,
    ]);
    $siblingNode->appendTo($rootNode);

    $childrenIds[] = $sibling->id;

    $root = structuredEntry($root->id, $structure->id);
    $children = array_map(
        fn (int $entryId): EntryElement => structuredEntry($entryId, $structure->id),
        $childrenIds,
    );
    $nested = array_map(
        fn (int $entryId): EntryElement => structuredEntry($entryId, $structure->id),
        $nestedIds,
    );

    return [
        'structure' => $structure,
        'root' => $root,
        'children' => $children,
        'nested' => $nested,
        'elements' => [$root, ...$children, ...$nested],
    ];
}

function structuredEntry(int $entryId, int $structureId): EntryElement
{
    /** @var EntryElement $entry */
    $entry = entryQuery()
        ->id($entryId)
        ->structureId($structureId)
        ->one();

    return $entry;
}

/**
 * Creates a section whose sites use the given URI formats.
 *
 * @param  array<int, string>  $uriFormats  URI formats indexed by site ID
 */
function createSectionWithUriFormats(
    SectionType $type,
    EntryType $entryType,
    array $uriFormats,
    PropagationMethod $propagationMethod = PropagationMethod::All,
): SectionData {
    $section = Section::factory()->withEntryTypes($entryType)->create([
        'type' => $type,
        'structureId' => $type === SectionType::Structure ? Structure::factory()->create()->id : null,
        'propagationMethod' => $propagationMethod,
    ]);
    $section->siteSettings()->delete();

    foreach ($uriFormats as $siteId => $uriFormat) {
        SectionSiteSettings::factory()->create([
            'sectionId' => $section->id,
            'siteId' => $siteId,
            'hasUrls' => true,
            'uriFormat' => $uriFormat,
        ]);
    }

    Sections::refreshSections();

    return Sections::getSectionById($section->id);
}

/**
 * Saves a new entry, placing it under the given parent in Structure sections.
 *
 * @param  int[]  $siteIds  The sites the entry should exist in, starting with the site it’s saved in
 */
function saveEntryWithSlug(SectionData $section, EntryType $entryType, string $slug, array $siteIds, ?int $parentId = null): EntryElement
{
    $entry = new EntryElement;
    $entry->siteId = $siteIds[0];
    $entry->sectionId = $section->id;
    $entry->typeId = $entryType->id;
    $entry->title = $slug;
    $entry->slug = $slug;
    $entry->setEnabledForSite(array_fill_keys($siteIds, true));
    $entry->setParentId($parentId);

    expect(Elements::saveElement($entry))->toBeTrue();

    return $entry;
}

function elementUri(int $elementId, int $siteId): ?string
{
    return DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $elementId)
        ->where('siteId', $siteId)
        ->value('uri');
}
