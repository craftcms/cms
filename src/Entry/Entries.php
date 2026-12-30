<?php

declare(strict_types=1);

namespace CraftCms\Cms\Entry;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Element\Exceptions\UnsupportedSiteException;
use CraftCms\Cms\Element\Jobs\ResaveElements;
use CraftCms\Cms\Element\Jobs\UpdateElementSlugsAndUris;
use CraftCms\Cms\Element\Operations\ElementWrites;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Events\EntryMovedToSection;
use CraftCms\Cms\Entry\Events\EntryMovingToSection;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Enums\DefaultPlacement;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Shared\Exceptions\OperationAbortedException;
use CraftCms\Cms\Structure\Enums\Mode;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\BulkOps;
use CraftCms\Cms\Support\Facades\CacheInvalidator;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Structures;
use CraftCms\Cms\Support\Query;
use Exception;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * @since 6.0.0
 */
#[Scoped]
class Entries
{
    /**
     * @var array<int,array<string,Entry|false>>
     */
    private array $singleEntries = [];

    public function __construct(
        private readonly Elements $elements,
    ) {}

    /**
     * Returns an entry by its ID.
     *
     * ```php
     * $entry = \CraftCms\Cms\Support\Facades\Entries::getEntryById($entryId);
     * ```
     *
     * @param  int  $entryId  The entry’s ID.
     * @param  int|string|int[]|null  $siteId  The site(s) to fetch the entry in.
     *                                         Defaults to the current site.
     * @param  array<string, array<array-key, int|string>|bool|int|string|null>  $criteria
     * @return Entry|null The entry with the given ID, or `null` if an entry could not be found.
     */
    public function getEntryById(int $entryId, array|int|string|null $siteId = null, array $criteria = []): ?Entry
    {
        if (! $entryId) {
            return null;
        }

        // Get the structure ID
        $criteria['structureId'] ??= DB::table(Table::ENTRIES, 'entries')
            ->join(Table::SECTIONS.' as sections', 'sections.id', 'entries.sectionId')
            ->where('entries.id', $entryId)
            ->value('sections.structureId');

        return $this->elements->getElementById($entryId, Entry::class, $siteId, $criteria);
    }

    /**
     * Returns an array of Single section entries which match a given list of section handles.
     *
     * @param  string[]  $handles
     * @return array<string,Entry>
     */
    public function getSingleEntriesByHandle(array $handles): array
    {
        $entries = [];
        $siteId = Sites::getCurrentSite()->id;
        $missingEntries = [];

        $this->singleEntries[$siteId] ??= [];

        foreach ($handles as $handle) {
            if (isset($this->singleEntries[$siteId][$handle])) {
                if ($this->singleEntries[$siteId][$handle] !== false) {
                    $entries[$handle] = $this->singleEntries[$siteId][$handle];
                }
            } else {
                $missingEntries[] = $handle;
            }
        }

        if ($missingEntries === []) {
            return $entries;
        }

        /** @var array<string,Section> $singleSections */
        $singleSections = Sections::getSectionsByType(SectionType::Single)->keyBy('handle');
        $fetchSectionIds = [];
        $fetchSectionHandles = [];
        foreach ($missingEntries as $handle) {
            if (isset($singleSections[$handle])) {
                $fetchSectionIds[] = $singleSections[$handle]->id;
                $fetchSectionHandles[] = $handle;
            } else {
                $this->singleEntries[$siteId][$handle] = false;
            }
        }

        if ($fetchSectionIds !== []) {
            $fetchedEntries = Entry::find()
                ->sectionId($fetchSectionIds)
                ->siteId($siteId)
                ->all();

            /** @var array<string,Entry> $fetchedEntries */
            $fetchedEntries = Arr::keyBy($fetchedEntries, fn (Entry $entry): ?string => $entry->getSection()->handle);

            foreach ($fetchSectionHandles as $handle) {
                if (isset($fetchedEntries[$handle])) {
                    $this->singleEntries[$siteId][$handle] = $fetchedEntries[$handle];
                    $entries[$handle] = $fetchedEntries[$handle];
                } else {
                    $this->singleEntries[$siteId][$handle] = false;
                }
            }
        }

        return $entries;
    }

    public function refreshSingleEntries(): void
    {
        $this->singleEntries = [];
    }

    /**
     * Move entry to a different section.
     *
     *
     * @throws Exception
     * @throws InvalidElementException
     * @throws Throwable
     * @throws UnsupportedSiteException
     */
    public function moveEntryToSection(Entry $entry, Section $section): bool
    {
        // todo: what about revisions or drafts that might be of a type that's not compatible with the new section?
        event(new EntryMovingToSection($entry, $section));

        // Make sure the element exists
        if (! $entry->id) {
            throw new Exception('Attempting to move an unsaved element.');
        }

        // and that it's not a nested entry
        if ($entry->getPrimaryOwnerId() !== null) {
            throw new Exception('Attempting to move a nested element.');
        }

        $sectionEntryTypeIds = array_map(fn (EntryType $entryType): ?int => $entryType->id, $section->getEntryTypes());

        if (! in_array($entry->typeId, $sectionEntryTypeIds, true)) {
            throw new Exception('Entry type is not supported by the target section.');
        }

        // Ensure all fields have been normalized
        $entry->getFieldValues();

        $oldSection = $entry->getSection();
        $oldSiteIds = array_column(ElementHelper::supportedSitesForElement($entry), 'siteId');

        // move to new section
        $entry->sectionId = $section->id;

        // Validate
        $entry->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        $entry->validate();

        // If there are any errors on the URI, re-validate as disabled
        if ($entry->errors()->has('uri') && $entry->enabled) {
            $entry->enabled = false;
            $entry->validate();
        }

        // When moving to a section that allows for less authors than the entry has, allow the move.
        // The error will be shown the next time that entry is saved.
        if ($entry->errors()->has('authorIds')) {
            $entry->errors()->forget('authorIds');
        }

        if ($entry->errors()->isNotEmpty()) {
            throw new InvalidElementException($entry,
                'Element '.$entry->id.' could not be moved because it doesn\'t validate.');
        }

        // prevents revision from being created
        $entry->resaving = true;

        BulkOps::ensure(function () use (
            $entry,
            $section,
            $oldSection,
            $oldSiteIds,
        ): void {
            DB::beginTransaction();
            try {
                // Start with $entry’s site
                if (! $this->elements->saveElement($entry, false, false)) {
                    throw new InvalidElementException($entry,
                        'Element '.$entry->id.' could not be moved for site '.$entry->siteId);
                }

                $draftsQuery = Entry::find()
                    ->draftOf($entry)
                    ->provisionalDrafts(null)
                    ->status(null)
                    ->site('*')
                    ->unique();

                $revisionsQuery = Entry::find()
                    ->revisionOf($entry)
                    ->status(null)
                    ->site('*')
                    ->unique();

                if (
                    $entry->getIsCanonical() &&
                    in_array(SectionType::Structure, [$oldSection->type, $section->type])
                ) {
                    // if we're moving it from a Structure section, remove it from the structure
                    if ($oldSection->type === SectionType::Structure) {
                        // Find the entry’s children in each site, which may differ with custom propagation
                        $structuredEntry = Entry::find()
                            ->id($entry->id)
                            ->siteId($entry->siteId)
                            ->structureId($oldSection->structureId)
                            ->status(null)
                            ->one();
                        $childIdsBySite = [];

                        if ($structuredEntry) {
                            foreach ($oldSection->getSiteIds() as $siteId) {
                                $childIds = Entry::find()
                                    ->structureId($oldSection->structureId)
                                    ->descendantOf($structuredEntry)
                                    ->descendantDist(1)
                                    ->siteId($siteId)
                                    ->status(null)
                                    ->ids();

                                if (! empty($childIds)) {
                                    $childIdsBySite[$siteId] = $childIds;
                                }
                            }
                        }

                        Structures::remove($oldSection->structureId, $entry);

                        // The children move up a level, so their URIs may no longer reference the entry.
                        // Each site gets its own job, so descendants are updated wherever their parent’s URI changes.
                        foreach ($childIdsBySite as $siteId => $childIds) {
                            dispatch(new UpdateElementSlugsAndUris(
                                elementType: Entry::class,
                                elementId: $childIds,
                                siteId: $siteId,
                                updateOtherSites: false,
                            ))->afterCommit();
                        }

                        // remove drafts and revisions from the structure, too
                        $draftsQuery->cursor()->each(function (Entry $draft) use ($oldSection): void {
                            if ($draft->lft) {
                                Structures::remove($oldSection->structureId, $draft);
                            }
                        });

                        $revisionsQuery->cursor()->each(function (Entry $revision) use ($oldSection): void {
                            if ($revision->lft) {
                                Structures::remove($oldSection->structureId, $revision);
                            }
                        });
                    }

                    // if we're moving it to a Structure section, place it at the root
                    if ($section->type === SectionType::Structure) {
                        if ($section->defaultPlacement === DefaultPlacement::Beginning) {
                            Structures::prependToRoot($section->structureId, $entry, Mode::Insert);
                        } else {
                            Structures::appendToRoot($section->structureId, $entry, Mode::Insert);
                        }
                    }
                }

                // Give the entry’s other sites the new section’s URI formats, without propagating its content
                $localizedEntries = Entry::find()
                    ->id($entry->id)
                    ->siteId(['not', $entry->siteId])
                    ->drafts($entry->getIsDraft())
                    ->provisionalDrafts($entry->isProvisionalDraft)
                    ->status(null)
                    ->archived($entry->archived)
                    ->all();

                foreach ($localizedEntries as $localized) {
                    try {
                        $this->elements->updateElementSlugAndUri($localized, false, false);
                    } catch (OperationAbortedException) {
                        // Keep the site’s current URI, as propagation does
                    }
                }

                // Add the entry to the new section’s sites it isn’t in yet, as propagation would
                $entry->newSiteIds = [];
                $existingSiteIds = DB::table(Table::ELEMENTS_SITES)
                    ->where('elementId', $entry->id)
                    ->pluck('siteId')
                    ->all();
                $siteIds = array_column(ElementHelper::supportedSitesForElement($entry), 'siteId');

                $siteElements = [$entry->siteId => $entry];

                foreach ($localizedEntries as $localized) {
                    $siteElements[$localized->siteId] = $localized;
                }

                foreach (array_diff($siteIds, $existingSiteIds) as $siteId) {
                    $siteElements[$siteId] = $this->elements->propagateElement($entry, $siteId, false);
                }

                app(ElementWrites::class)->afterPropagate($entry, false, $siteElements);
                $entry->newSiteIds = [];

                // now assign drafts & revisions to the new section too, including archived and trashed ones
                $ids = DB::table(Table::ELEMENTS)
                    ->where('canonicalId', $entry->id)
                    ->pluck('id')
                    ->all();

                if (! empty($ids)) {
                    DB::table(Table::ENTRIES)
                        ->whereIn('id', $ids)
                        ->update([
                            'sectionId' => $section->id,
                            'dateUpdated' => Query::prepareDateForDb(now()),
                        ]);

                    // Resave them if the sites changed, so they drop or gain the same sites
                    if (
                        array_diff($oldSiteIds, $siteIds) ||
                        array_diff($siteIds, $oldSiteIds) ||
                        array_diff($oldSection->getSiteIds(), $section->getSiteIds()) ||
                        array_diff($section->getSiteIds(), $oldSection->getSiteIds()) ||
                        $oldSection->propagationMethod !== $section->propagationMethod
                    ) {
                        // Archived elements need their own job, since queries can’t match archived and unarchived elements at once
                        foreach ([false, true] as $archived) {
                            dispatch(new ResaveElements(
                                elementType: Entry::class,
                                criteria: [
                                    'id' => $ids,
                                    'siteId' => $section->getSiteIds(),
                                    'preferSites' => [$entry->siteId],
                                    'unique' => true,
                                    'status' => null,
                                    'archived' => $archived,
                                    'trashed' => null,
                                    'drafts' => null,
                                    'provisionalDrafts' => null,
                                    'revisions' => null,
                                ],
                                updateSearchIndex: true,
                            ))->afterCommit();
                        }
                    }
                }

                DB::commit();
            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }

            // Invalidate after commit so a listener exception can't undo the move, but before BulkOpCompleted.
            CacheInvalidator::invalidateTags([sprintf('element::%s::section:%s', Entry::class, $oldSection->id)]);
        });

        event(new EntryMovedToSection($entry, $section));

        return true;
    }

    /**
     * Reassigns entries to a new author.
     *
     * @param  int|int[]  $oldUserId
     * @return int The number of affected entries
     */
    public function reassignEntries(int|array $oldUserId, int $newUserId): int
    {
        $oldUserIds = Arr::wrap($oldUserId);

        if (in_array($newUserId, $oldUserIds, true)) {
            throw new InvalidArgumentException('The new author must be different from the old author.');
        }

        $count = DB::table(Table::ENTRIES_AUTHORS)
            ->whereIn('authorId', $oldUserIds)
            ->whereNotIn('entryId', function (Builder $query) use ($newUserId): void {
                // Wrap the subquery in an extra derived table so MySQL doesn't
                // treat it as selecting from the table being updated.
                $query->fromSub(function (Builder $query) use ($newUserId): void {
                    $query->select('entryId')
                        ->from(Table::ENTRIES_AUTHORS, 'ea2')
                        ->where('authorId', $newUserId);
                }, 'ea2');
            })
            ->update([
                'authorId' => $newUserId,
            ]);

        ElementCaches::invalidateForElementType(Entry::class);

        return $count;
    }
}
